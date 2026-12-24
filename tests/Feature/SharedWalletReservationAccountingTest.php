<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\{Balance, IntegrationProvider, LedgerEntry, NiumDynamicIntent, NiumDynamicReservation, User, UserProviderAccount};
use App\Services\Nium\DynamicConfirmation\{DynamicFinancialExecutionV2Executor, DynamicPayoutDispatcher,
    DynamicFinancialExecutionV2Request, DynamicFinancialExecutionV2Service, DynamicFinancialV2EvidenceIssuer, DynamicFinancialV2EvidenceSource,
    DynamicPayoutGate, DynamicPayoutTransport, DynamicWalletCommitmentPolicy, SharedWalletReservationInvariant};
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\LedgerService;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\{Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph};
use Tests\TestCase;

/** Dedicated disposable PostgreSQL only. Provider transport is mocked; no real Nium calls. */
final class SharedWalletReservationAccountingTest extends TestCase
{
    use Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph;

    private IntegrationProvider $provider;
    private User $owner;
    private UserProviderAccount $account;
    private Balance $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set(['services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.client_id' => 'shared-fixture-client', 'wallet.ledger.enabled' => true,
            'nium_dynamic_payouts.reconciliation_enabled' => true]);
        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Synthetic Nium', 'status' => 'active']);
        $this->owner = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $this->account = $this->owner->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'shared-fixture-customer', 'external_account_id' => 'shared-fixture-wallet', 'status' => 'active']);
        $this->wallet = $this->owner->balances()->create(['provider_id' => $this->provider->id,
            'external_account_id' => $this->account->external_account_id, 'currency' => 'USD', 'ledger_balance' => '110437',
            'available_balance' => '110437', 'reserved_balance' => '0', 'as_of' => now(),
            'raw_data' => ['provider_available_balance' => '200000']]);
        $this->mockRecoveryTransport();
    }

    private function assertSharedBooks(): void
    {
        OwnerFirst::users([$this->owner->id], function () {
            SharedWalletReservationInvariant::assertConsistent($this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id));
        });
    }

    private function markRollback(NiumDynamicIntent $intent): void
    {
        // Simulates the historical fallback marker in this disposable database only.
        OwnerFirst::users([$this->owner->id], function () use ($intent) {
            $o = $intent->outbox()->firstOrFail();
            DynamicPayoutDispatcher::persist($o->forceFill(['exception_code' => 'dynamic_v2_accounting_write_rolled_back']));
        });
    }

    private function moneyState(): array
    {
        $state = [];
        foreach (['balances', 'transfers', 'ledger_entries', 'nium_dynamic_reservations',
            'nium_dynamic_v2_financial_receipts', 'nium_dynamic_v2_financial_movements'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $state;
    }

    private function assertWalletBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dynamic_wallet_has_unresolved_payout');
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, $this->wallet->external_account_id);
    }

    public function test_dynamic_only_wallet_and_first_settlement_remain_valid(): void
    {
        $i = $this->dynamicGraph();
        $this->assertSharedBooks();
        $this->assertSame('217.58000000', $this->wallet->fresh()->reserved_balance);
        $this->reconcileNow($i);
        $this->assertSame('settled', $i->outbox()->firstOrFail()->financial_state);
        $this->assertSame('0.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSharedBooks();
    }

    public function test_committed_legacy_v2_recovery_preserves_original_digest_after_country_drift(): void
    {
        $intent = $this->dynamicGraph();
        $document = $intent->confirmed_terms; $digest = $intent->terms_fingerprint;
        $scope = DynamicFinancialExecutionV2Request::scope($intent);
        $this->assertArrayNotHasKey('country_binding_version', $scope);
        \App\Models\Beneficiary::query()->findOrFail($intent->beneficiary_id)->update(['country_code' => 'HK', 'bank_country_code' => 'SG']);
        config()->set('nium_dynamic_confirmation.enabled', false);
        $retry = app(DynamicFinancialExecutionV2Service::class)->confirm($this->owner, $intent->financial_consent_id,
            $document['authority_fingerprint'], $intent->client_reference);
        $this->assertSame($intent->id, $retry->id);
        $this->reconcileNow($intent);
        $this->reconcileNow($intent);
        $this->assertSame('settled', $intent->outbox()->sole()->financial_state);
        $this->assertSame($digest, $intent->fresh()->terms_fingerprint);
        $this->assertSame($document, $intent->fresh()->confirmed_terms);
        $this->assertSame(1, LedgerEntry::query()->where('source_id', $intent->financial_reservation_id)->where('entry_type', 'debit')->count());
        $this->assertSharedBooks();
    }

    public function test_standard_only_production_shaped_holds_explain_exact_reserved_balance(): void
    {
        $this->wallet->update(['ledger_balance' => '110219.42', 'available_balance' => '110219.42']);
        foreach (['51000','55000','1000'] as $amount) $this->standardHold($amount);
        $before = $this->moneyState();
        $this->assertSharedBooks();
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('107000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('3219.42000000', $this->wallet->fresh()->available_balance);
        $this->assertSame(0, NiumDynamicReservation::query()->where('state', 'held')->count());
    }

    public function test_mixed_first_settlement_consumes_only_its_own_reservation(): void
    {
        foreach (['51000','55000','1000'] as $amount) $this->standardHold($amount);
        $holds = DB::table('transfers')->orderBy('id')->get()->toJson();
        $holdEntries = DB::table('ledger_entries')->where('source_type', 'transfer')->orderBy('id')->get()->toJson();
        $i = $this->dynamicGraph();
        $this->assertSharedBooks();
        $this->assertSame('107217.58000000', $this->wallet->fresh()->reserved_balance);
        $this->reconcileNow($i);
        $this->assertSame('settled', $i->outbox()->firstOrFail()->financial_state);
        $this->assertSame('consumed', NiumDynamicReservation::query()->findOrFail($i->financial_reservation_id)->state);
        $this->assertSame('107000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('110219.42000000', $this->wallet->fresh()->ledger_balance);
        $this->assertSame('3219.42000000', $this->wallet->fresh()->available_balance);
        $this->assertSame($holds, DB::table('transfers')->orderBy('id')->get()->toJson());
        $this->assertSame($holdEntries, DB::table('ledger_entries')->where('source_type', 'transfer')->orderBy('id')->get()->toJson());
        $this->assertSharedBooks();
    }

    public function test_supported_get_recovery_clears_stale_exception_without_any_new_financial_effect(): void
    {
        $i = $this->dynamicGraph();
        $this->reconcileNow($i); // Original settlement precedes the unrelated Standard holds.
        foreach (['51000','55000','1000'] as $amount) $this->standardHold($amount);
        $this->markRollback($i);
        $before = $this->moneyState();
        $oldObservationIds = DB::table('nium_dynamic_v2_financial_observations')->pluck('id')->all();
        $this->reconcileNow($i);
        $this->assertNull($i->outbox()->firstOrFail()->exception_code);
        $this->assertSame($before, $this->moneyState());
        $this->reconcileNow($i);
        $this->assertSame($before, $this->moneyState());
        $this->assertSame(1, DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->count());
        $this->assertSame(1, LedgerEntry::query()->where('source_id', $i->financial_reservation_id)->where('entry_type', 'debit')->count());
        $this->assertEqualsCanonicalizing($oldObservationIds, DB::table('nium_dynamic_v2_financial_observations')->whereIn('id', $oldObservationIds)->pluck('id')->all());
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, $this->wallet->external_account_id);
        Http::assertNothingSent(); // Mocked transport never calls the real HTTP client.
    }

    public function test_existing_targeted_reconciliation_command_uses_the_same_get_only_recovery(): void
    {
        $i = $this->dynamicGraph();
        $this->reconcileNow($i);
        $this->standardHold('51000');
        $this->markRollback($i);
        OwnerFirst::users([$this->owner->id], function () use ($i) {
            DynamicPayoutDispatcher::persist($i->outbox()->firstOrFail()->forceFill(['next_reconciliation_at' => now()->subSecond()]));
        });
        $before = $this->moneyState();
        $this->artisan('nium:reconcile-dynamic-payment', ['intent' => $i->id])->assertExitCode(0);
        $this->assertNull($i->outbox()->firstOrFail()->exception_code);
        $this->assertSame($before, $this->moneyState());
    }

    public function test_unexplained_reserved_balance_is_rejected_even_when_book_equation_balances(): void
    {
        $this->standardHold('1000');
        $this->wallet->fresh()->update(['reserved_balance' => '1001', 'available_balance' => '109436']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dynamic_v2_financial_books_inconsistent');
        $this->assertSharedBooks();
    }

    public static function badBooks(): array
    {
        return [['ledger_balance', '-1'], ['reserved_balance', '-1'], ['available_balance', '-1'], ['available_balance', '1']];
    }

    #[DataProvider('badBooks')]
    public function test_negative_or_inconsistent_wallet_books_are_rejected(string $field, string $value): void
    {
        $this->wallet->update([$field => $value]);
        $this->expectException(RuntimeException::class);
        $this->assertSharedBooks();
    }

    public static function invalidHolds(): array
    {
        return [['duplicate'], ['orphan'], ['missing_journal'], ['unknown_source'], ['dangling_closure'], ['terminal_without_closure']];
    }

    #[DataProvider('invalidHolds')]
    public function test_duplicate_orphan_or_contradictory_standard_obligations_fail_closed(string $case): void
    {
        $t = $this->standardHold('1000');
        $entry = LedgerEntry::query()->where('source_type', 'transfer')->where('source_id', (string) $t->id)->firstOrFail();
        match ($case) {
            'duplicate' => $entry->replicate()->fill(['reference' => $entry->reference.':duplicate'])->save(),
            'orphan' => $entry->update(['source_id' => '999999999']),
            'missing_journal' => $entry->delete(),
            'unknown_source' => $entry->update(['source_type' => 'unknown']),
            'dangling_closure' => $t->update(['raw_data' => ['wallet' => [...$t->raw_data['wallet'], 'debit_reference' => 'transfer:'.$t->id.':debit']]]),
            'terminal_without_closure' => $t->update(['status' => 'completed']),
        };
        $this->expectException(RuntimeException::class);
        $this->assertSharedBooks();
    }

    public static function invalidBindings(): array
    { return [['owner'], ['provider'], ['balance'], ['wallet'], ['currency'], ['transfer_owner'], ['transfer_currency']]; }

    #[DataProvider('invalidBindings')]
    public function test_cross_owner_provider_balance_wallet_or_currency_is_rejected(string $case): void
    {
        $t = $this->standardHold('1000');
        $e = LedgerEntry::query()->where('source_type', 'transfer')->where('source_id', (string) $t->id)->firstOrFail();
        $otherOwner = User::factory()->create();
        $otherProvider = IntegrationProvider::query()->create(['code' => 'synthetic-other', 'name' => 'Other', 'status' => 'active']);
        $otherBalance = $this->owner->balances()->create(['provider_id' => $this->provider->id, 'external_account_id' => 'other-wallet',
            'currency' => 'USD', 'ledger_balance' => '0', 'available_balance' => '0', 'reserved_balance' => '0', 'as_of' => now()]);
        match ($case) {
            'owner' => $e->update(['user_id' => $otherOwner->id]),
            'provider' => $e->update(['provider_id' => $otherProvider->id]),
            'balance' => $e->update(['balance_id' => $otherBalance->id]),
            'wallet' => $e->update(['raw_data' => [...$e->raw_data, 'wallet_id' => 'other-wallet']]),
            'currency' => $e->update(['currency' => 'EUR']),
            'transfer_owner' => $t->update(['user_id' => $otherOwner->id]),
            'transfer_currency' => $t->update(['source_currency' => 'EUR']),
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(match ($case) {
            'wallet' => 'Transfer financial identity or amount does not match its frozen journal.',
            'transfer_owner', 'transfer_currency' => 'Transfer reservation wallet ownership is inconsistent.',
            default => 'dynamic_v2_financial_books_inconsistent',
        });
        $this->assertSharedBooks();
    }

    public function test_standard_debit_and_release_close_obligations_without_double_counting(): void
    {
        $consumed = $this->standardHold('1000');
        $released = $this->standardHold('2000');
        $this->standardHold('3000');
        app(LedgerService::class)->settleTransfer($consumed);
        app(LedgerService::class)->releaseTransferHold($released);
        $before = $this->moneyState();
        $this->assertSharedBooks();
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('3000.00000000', $this->wallet->fresh()->reserved_balance);
    }

    public function test_terminal_standard_status_cannot_contradict_the_posted_closure(): void
    {
        $t = $this->standardHold('1000');
        app(LedgerService::class)->releaseTransferHold($t);
        $t->update(['status' => 'completed']);
        $this->expectException(RuntimeException::class);
        $this->assertSharedBooks();
    }

    public function test_unsent_dynamic_release_and_consumed_dynamic_are_not_reserved_twice(): void
    {
        $consumed = $this->dynamicGraph(); $this->reconcileNow($consumed);
        $released = $this->dynamicGraph('AUD', false);
        OwnerFirst::users([$this->owner->id], function () use ($released) {
            DynamicPayoutDispatcher::persist($released->outbox()->firstOrFail()->forceFill([
                'state' => 'exception', 'exception_code' => 'dynamic_v2_expired_before_submission']));
        });
        app(DynamicFinancialExecutionV2Executor::class)->recoverInterrupted($released->financial_outbox_id);
        $this->standardHold('1000');
        $this->assertSharedBooks();
        $this->assertSame('released', NiumDynamicReservation::query()->findOrFail($released->financial_reservation_id)->state);
        $this->assertSame('1000.00000000', $this->wallet->fresh()->reserved_balance);
    }

    public function test_verified_full_refund_keeps_consumed_reservation_out_of_reserved_total(): void
    {
        $i = $this->dynamicGraph(); $this->reconcileNow($i); $this->standardHold('1000');
        $this->mockRecoveryTransport(static function ($batch) {
            $batch['records'][0]['status'] = 'RETURNED';
            $batch['records'][] = [...$batch['records'][0], 'authCode' => 'REFUND-EXACT',
                'transactionType' => 'Remittance_Reversal', 'debit' => false,
                'originalAuthorizationCode' => $batch['records'][0]['authCode']];
            return $batch;
        });
        $this->reconcileNow($i);
        $this->assertSame('refunded', $i->outbox()->firstOrFail()->financial_state);
        $this->assertSame('consumed', NiumDynamicReservation::query()->findOrFail($i->financial_reservation_id)->state);
        $this->assertSame('1000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSharedBooks();
        $before = $this->moneyState();
        $this->reconcileNow($i);
        $this->assertSame($before, $this->moneyState());
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, $this->wallet->external_account_id);
    }

    public static function missingFinancialEvidence(): array
    { return [['billing'], ['incomplete_batch'], ['conflicting_debit'], ['contradictory_refund']]; }

    #[DataProvider('missingFinancialEvidence')]
    public function test_missing_or_contradictory_current_evidence_cannot_clear_rollback(string $case): void
    {
        $i = $this->dynamicGraph(); $this->reconcileNow($i); $this->standardHold('1000'); $this->markRollback($i);
        $before = $this->moneyState();
        $this->mockRecoveryTransport(static function ($batch) use ($case) {
            if ($case === 'billing') unset($batch['records'][0]['billingAmount']);
            if ($case === 'incomplete_batch') $batch['complete'] = false;
            if ($case === 'conflicting_debit') $batch['records'][0]['billingAmount'] = '217.59';
            if ($case === 'contradictory_refund') $batch['records'][] = [...$batch['records'][0],
                'authCode' => 'REFUND-CONFLICT', 'transactionType' => 'Remittance_Reversal', 'debit' => false,
                'originalAuthorizationCode' => $batch['records'][0]['authCode'], 'billingAmount' => '999999'];
            return $batch;
        });
        $this->reconcileNow($i);
        $this->assertNotNull($i->outbox()->firstOrFail()->exception_code);
        $this->assertSame($before, $this->moneyState());
        $this->assertWalletBlocked();
    }

    public function test_unknown_dynamic_recovery_still_blocks_the_wallet(): void
    {
        $this->standardHold('1000');
        $i = $this->dynamicGraph('EUR', false);
        OwnerFirst::users([$this->owner->id], function () use ($i) {
            // Follow the same claim/start sequence as the shared submitted fixture,
            // then retain an unknown outcome before any provider acceptance.
            $o = $i->outbox()->firstOrFail();
            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'eligible']));
            $key = (string) Str::uuid(); $json = DynamicFinancialExecutionV2Request::json($i, $key);
            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'claimed', 'claim_token' => (string) Str::uuid(),
                'claimed_at' => now(), 'operation_key' => $key, 'request_json' => $json, 'request_sha256' => hash('sha256', $json)]));
            DynamicPayoutDispatcher::persist($o->forceFill(['attempts' => 1, 'submission_started_at' => now()]));
            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'ambiguous',
                'exception_code' => 'dynamic_v2_provider_submission_unknown', 'next_reconciliation_at' => now(),
                'financial_evidence' => ['kind' => 'POST', 'http_status' => null, 'response_sha256' => null,
                    'operation_key' => $key, 'request_sha256' => hash('sha256', $json), 'correlated' => false,
                    'observed_at' => now()->toISOString(), 'settlement_authorized' => false]]));
        });
        $o = $i->outbox()->firstOrFail();
        $this->assertSame('ambiguous', $o->state);
        $this->assertSame(1, $o->attempts);
        $this->assertNotNull($o->submission_started_at);
        $this->assertNull($o->provider_reference);
        $this->assertNull($o->provider_status);
        $this->assertSame('dynamic_v2_provider_submission_unknown', $o->exception_code);
        $this->assertSame('pending', $o->financial_state);
        $this->assertSame('PROVIDER_ACCOUNTING_UNVERIFIED', $o->financial_risk_state);
        $this->assertSame('held', NiumDynamicReservation::query()->findOrFail($i->financial_reservation_id)->state);
        $this->assertSame('1217.58000000', $this->wallet->fresh()->reserved_balance);
        $this->assertWalletBlocked();
    }

    public function test_incomplete_verified_repeat_without_credit_cannot_clear_existing_rollback(): void
    {
        $i = $this->dynamicGraph(); $this->reconcileNow($i); $this->markRollback($i);
        $before = $this->moneyState();
        // Exercise the existing incomplete-debit dialect through the real issuer/parser.
        // This test-only source is never bound to an application HTTP/configuration adapter.
        $source = new class implements DynamicFinancialV2EvidenceSource {
            public function attest(NiumDynamicIntent $intent, \App\Models\NiumDynamicPayoutOutbox $outbox, array $batch): array
            {
                return ['version' => 'nium-internal-financial-observation-v2',
                    'binding' => DynamicFinancialV2EvidenceIssuer::binding($intent, $outbox),
                    'observed_at' => $batch['observed_at'], 'contract_reference' => 'SYNTHETIC_INCOMPLETE_REPEAT',
                    'response_sha256' => $batch['response_sha256'],
                    'batch_sha256' => \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::hash($batch),
                    'complete' => true, 'provider_status' => 'PAID',
                    'debit' => ['complete' => false, 'principal' => null, 'fees' => [], 'destination' => null], 'credits' => []];
            }
        };
        $this->app->instance(DynamicFinancialExecutionV2Executor::class, new DynamicFinancialExecutionV2Executor(
            app(DynamicFinancialExecutionV2Service::class), app(DynamicPayoutTransport::class), new DynamicFinancialV2EvidenceIssuer($source)));
        $this->reconcileNow($i);
        $this->assertSame('dynamic_v2_accounting_write_rolled_back', $i->outbox()->firstOrFail()->exception_code);
        $this->assertSame($before, $this->moneyState());
        $this->assertWalletBlocked();
    }

    public function test_database_financial_graph_fence_rejects_a_mutated_dynamic_hold(): void
    {
        $i = $this->dynamicGraph();
        $r = NiumDynamicReservation::query()->findOrFail($i->financial_reservation_id);
        $this->expectException(\Illuminate\Database\QueryException::class);
        OwnerFirst::users([$this->owner->id], static function () use ($r) {
            DB::table('ledger_entries')->where('id', $r->hold_entry_id)->update(['amount' => '-1']);
        });
    }

    public function test_authenticated_pending_commitment_accepts_valid_standard_holds(): void
    {
        $this->standardHold('51000'); $this->standardHold('55000'); $this->standardHold('1000');
        $i = $this->dynamicGraph(); $before = $this->moneyState();
        DynamicWalletCommitmentPolicy::assertNormalSubmitted($i->financial_outbox_id, (int) $this->provider->id, $this->wallet->external_account_id);
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, $this->wallet->external_account_id);
        $this->assertSame($before, $this->moneyState());
    }

    public function test_verifier_requires_an_authenticated_owner_transaction(): void
    {
        $this->expectException(RuntimeException::class);
        SharedWalletReservationInvariant::assertConsistent($this->wallet->fresh());
    }
}
