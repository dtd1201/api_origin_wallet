<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{DynamicConfirmationOutcomeContract as O, PayoutInstruction};
use App\Models\{Balance, IntegrationProvider, LedgerEntry, NiumDynamicIntent, NiumDynamicReservation, Transfer, User, UserProviderAccount};
use App\Services\Nium\{NiumDynamicPayoutQuoteService, NiumProviderAccountStateService, NiumService,
    NiumSgdLocalPayoutWorkflow, NiumTransferReviewService};
use App\Services\Nium\DynamicConfirmation\{DynamicConfirmationAttemptService, DynamicEvidenceFailure,
    DynamicFinancialAuthorityIssuer, DynamicFinancialEvidenceDiagnostics as Diagnostics, DynamicFinancialExecutionV2Executor, DynamicFinancialExecutionV2Request,
    DynamicFinancialExecutionV2Service, DynamicPayoutDispatcher, DynamicPayoutGate, DynamicPayoutWalletSnapshot,
    DynamicPayoutTransport, DynamicPayoutWireClaim, DynamicReservationLedger, SharedWalletWireCapacity, DynamicTransferConfirmationService,
    DynamicVerifiedPaymentApplication, SharedWalletFundsPolicy, SharedWalletReservationInvariant as Inventory};
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\LedgerService;
use Illuminate\Support\Facades\{Cache, DB, Http, Log};
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\{Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph, SharedFundsAuthoritySource};
use Tests\TestCase;

/** Real SQL journals, application Quote/Review and financial Confirm; synthetic provider ports only. */
final class SharedWalletFundsAdmissionTest extends TestCase
{
    use Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph;

    private IntegrationProvider $provider;
    private User $owner;
    private UserProviderAccount $account;
    private Balance $wallet;
    private string $providerSpendable = '10000';
    private DynamicFinancialExecutionV2Service $execution;
    private DynamicVerifiedPaymentApplication $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config()->set([
            'cache.default' => 'array', 'services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.client_id' => 'funds-client',
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'synthetic-funds-key'],
            'services.nium.webhook' => ['static_header_name' => 'x-partner-key', 'static_header_value' => 'synthetic-partner'],
            'services.nium.wallet_balance_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}',
            'services.nium.transfer_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance',
            'services.nium.regulatory_region' => null, 'services.nium.payout_fx_enabled' => true,
            'nium_dynamic_quotes.quote_contract_enabled' => true, 'nium_dynamic_quotes.confirmation_contract_enabled' => true,
            'nium_dynamic_confirmation.enabled' => true, 'nium_dynamic_confirmation.automatic_dispatch_enabled' => true,
            'nium_dynamic_payouts.reconciliation_enabled' => true, 'wallet.ledger.enabled' => true,
            'wallet.transfer_controls.require_admin_approval' => true, 'wallet.transfer_controls.approval_threshold_amount' => 0,
        ]);
        Cache::flush();
        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Synthetic Nium', 'status' => 'active']);
        $this->owner = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $this->owner->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $this->owner->kycProfile()->create(['status' => 'approved', 'applicant_type' => 'business',
            'legal_name' => 'Synthetic HK Business', 'registered_country_code' => 'HK', 'country_code' => 'HK',
            'address_line1' => '1 Fixture Road', 'city' => 'Hong Kong', 'metadata' => ['nium_region' => 'HK']]);
        $this->account = $this->owner->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'funds-customer', 'external_account_id' => 'funds-wallet', 'status' => 'active',
            'provider_status' => 'clear', 'rfi_status' => 'not_required', 'reconciliation_status' => 'reconciled',
            'customer_id_verified_at' => now()->subMinute(), 'wallet_id_verified_at' => now()->subMinute(),
            'provider_ids_verified_at' => now()->subMinute()]);
        $this->wallet = $this->owner->balances()->create(['provider_id' => $this->provider->id,
            'external_account_id' => 'funds-wallet', 'currency' => 'USD', 'ledger_balance' => '10000',
            'available_balance' => '10000', 'reserved_balance' => '0', 'as_of' => now()]);
        Http::fake(function ($request) {
            OwnerFirst::outside();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $this->assertSame('GET', $request->method());
            $this->assertSame('https://gatewaysandbox.nium.com/api/v1/client/funds-client/customer/funds-customer/wallet/funds-wallet', $request->url());
            return Http::response([['currency' => 'USD', 'balance' => $this->providerSpendable, 'withHoldingBalance' => '0']]);
        });
        $this->mockRecoveryTransport(); // Recovery GET port refuses all submit calls.
        $issuer = new DynamicFinancialAuthorityIssuer(new SharedFundsAuthoritySource);
        $this->execution = new DynamicFinancialExecutionV2Service(app(DynamicReservationLedger::class), $issuer);
        $this->payments = new DynamicVerifiedPaymentApplication($issuer, $this->execution,
            app(NiumProviderAccountStateService::class), app(NiumService::class), app(NiumDynamicPayoutQuoteService::class));
        $this->capture();
    }

    private function capture(): array
    { return app(DynamicPayoutWalletSnapshot::class)->refresh($this->owner, $this->wallet->fresh()); }

    /** Only initial books are fixture-written; all subsequent holds/closures use real services. */
    private function initialCapacity(string $ledger, string $provider): void
    {
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->wallet->update(['ledger_balance' => $ledger, 'available_balance' => $ledger,
            'raw_data' => DynamicPayoutWalletSnapshot::invalidatedRaw($this->wallet->fresh()->raw_data ?? [])]);
        $this->providerSpendable = $provider;
        $this->capture();
    }

    private function assertNewAmount(string $amount): void
    {
        OwnerFirst::users([$this->owner->id], function () use ($amount): void {
            app(DynamicReservationLedger::class)->assertAvailableForReservation($this->wallet->fresh(), $amount);
        });
    }

    private function inventory(): array
    {
        return OwnerFirst::users([$this->owner->id], fn () => Inventory::inventory(
            $this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id)));
    }

    private function sgdTransfer(string $amount): Transfer
    {
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => 'individual', 'full_name' => 'Synthetic SGD Payee', 'country_code' => 'SG',
            'bank_country_code' => 'SG', 'currency' => 'SGD', 'payout_method' => 'LOCAL', 'status' => 'active']);
        return $this->owner->transfers()->create(['provider_id' => $this->provider->id, 'beneficiary_id' => $payee->id,
            'transfer_no' => 'FUNDS-SGD-'.Str::uuid(), 'client_reference' => 'funds-sgd-'.Str::uuid(),
            'transfer_type' => 'payout', 'source_currency' => 'USD', 'target_currency' => 'SGD',
            'source_amount' => $amount, 'status' => 'approval_required']);
    }

    private function fundsFailure(callable $work, string $category): DynamicEvidenceFailure
    {
        try { $work(); $this->fail('Expected a classified funds refusal.'); }
        catch (DynamicEvidenceFailure $e) {
            $this->assertSame('dynamic_insufficient_available_funds', $e->getMessage());
            $this->assertSame($category, $e->category);
            return $e;
        }
    }

    private function prepare(string $amount = '6.20', string $currency = 'JPY', ?string $residence = null,
        ?string $destination = null, ?string $method = null): array
    {
        $country = $destination ?? ($currency === 'JPY' ? 'JP' : 'DE');
        $rail = $method ?? ($currency === 'JPY' ? 'SWIFT' : 'LOCAL');
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'external_beneficiary_id' => 'funds-payee-'.Str::uuid(), 'beneficiary_type' => 'business',
            'full_name' => 'Synthetic Funds Payee', 'company_name' => 'Synthetic Funds Payee', 'country_code' => $residence ?? $country,
            'bank_country_code' => $country, 'currency' => $currency, 'payout_method' => $rail, 'status' => 'active',
            'account_number' => '1234567890', 'bank_name' => 'Synthetic Bank', 'swift_bic' => 'ABCD'.$country.'22']);
        $input = ['provider_account_id' => $this->account->id, 'balance_id' => $this->wallet->id,
            'beneficiary_id' => $payee->id, 'destination_country' => $country, 'destination_currency' => $currency,
            'payout_rail' => $rail, 'amount_mode' => 'SOURCE_AMOUNT', 'entered_amount' => $amount];
        $instruction = new PayoutInstruction('SUPP', 'BUSINESS', 'Synthetic funds regression');
        $before = LedgerEntry::query()->count();
        $quote = $this->payments->quote($this->owner, $input, $instruction);
        $this->assertSame('VERIFIED', $quote['status']);
        $review = $this->payments->review($this->owner, [...$input,
            'authority_id' => $quote['authority_id'], 'authority_fingerprint' => $quote['authority_fingerprint']], $instruction);
        $this->assertSame('REVIEWED', $review['status']);
        $this->assertSame($before, LedgerEntry::query()->count(), 'Quote/Review must never create a hold.');
        $input = [...$input, 'instruction' => ['purpose_code' => 'SUPP', 'source_of_funds' => 'BUSINESS',
            'comment' => 'Synthetic funds regression'], 'authority_id' => $review['authority_id'],
            'authority_fingerprint' => $review['authority_fingerprint'], 'review_fingerprint' => $review['review_fingerprint'],
            'accepted' => true, 'client_reference' => 'funds-'.Str::uuid()];
        O::request((int) $this->owner->id, $input);
        return [$input, $review];
    }

    private function confirmPrepared(array $input): NiumDynamicIntent
    {
        app(DynamicConfirmationAttemptService::class)->begin($this->owner, $input);
        $consent = $this->execution->consent($this->owner, $input['authority_id'],
            $input['authority_fingerprint'], $input['client_reference']);
        // Test boundary: run the real financial Confirm without its post-commit dispatch callback.
        // Public Quote/Review ran with automatic dispatch enabled. Runtime defaults are untouched.
        config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', false);
        try { return $this->execution->confirm($this->owner, $consent, $input['authority_fingerprint'], $input['client_reference']); }
        finally { config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', true); }
    }

    public static function countryBindings(): array
    {
        return [['HK', 'SG', 'SGD', 'LOCAL'], ['HK', 'SG', 'SGD', 'SWIFT'],
            ['HK', 'NZ', 'NZD', 'SWIFT'], ['DE', 'AU', 'AUD', 'LOCAL'],
            ['GB', 'GB', 'GBP', 'LOCAL'], ['JP', 'JP', 'JPY', 'SWIFT']];
    }

    #[DataProvider('countryBindings')]
    public function test_country_facts_survive_quote_review_confirmation_and_outbox_reader(string $residence, string $bank, string $currency, string $rail): void
    {
        [$input, $review] = $this->prepare('10', $currency, $residence, $bank, $rail);
        $this->assertSame(2, $review['country_binding_version']);
        $this->assertSame($residence, $review['beneficiary_country']);
        $this->assertSame($bank, $review['bank_country']);
        $intent = $this->confirmPrepared($input);
        $scope = DynamicFinancialExecutionV2Request::scope($intent);
        $this->assertSame($residence, $scope['beneficiary_country']);
        $this->assertSame($bank, $scope['bank_country']);
        $this->assertSame($bank, $scope['destination_country']);
        $wire = json_decode(DynamicFinancialExecutionV2Request::json($intent, (string) Str::uuid()), true, 64, JSON_THROW_ON_ERROR);
        $this->assertSame($scope['receiving_account_id'], $wire['beneficiary']['id']);
        $this->assertSame($intent->quote_id, $wire['payout']['quoteId']);
        $this->assertSame('USD', $wire['payout']['sourceCurrency']);
        $this->assertSame($intent->id, $this->confirmPrepared($input)->id);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'hold')->count());
        $status = app(\App\Services\Nium\DynamicConfirmation\DynamicPaymentReadService::class)->customer($this->owner, $intent->id);
        $this->assertSame($residence, $status['beneficiary']['country_code']);
        $this->assertSame($bank, $status['beneficiary']['destination_country_code']);
    }

    public static function countryDrift(): array
    { return [['country_code', 'DE'], ['bank_country_code', 'NZ'], ['bank_country_code', null]]; }

    #[DataProvider('countryDrift')]
    public function test_either_country_changing_invalidates_reviewed_authority(string $field, ?string $value): void
    {
        [$input] = $this->prepare('10', 'EUR', 'HK', 'SG', 'LOCAL');
        \App\Models\Beneficiary::query()->findOrFail($input['beneficiary_id'])->update([$field => $value]);
        try { $this->confirmPrepared($input); $this->fail('Changed country admitted authority.'); }
        catch (RuntimeException $failure) { $this->assertSame('dynamic_financial_terms_changed', $failure->getMessage()); }
        $this->assertSame(0, NiumDynamicIntent::query()->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'hold')->count());
    }

    public function test_settled_eur_then_jpy_quote_review_and_financial_confirm(): void
    {
        $eur = $this->dynamicGraph();
        $this->reconcileNow($eur);
        $this->assertSame('consumed', NiumDynamicReservation::query()->findOrFail($eur->financial_reservation_id)->state);
        $this->providerSpendable = '9782.42';
        $this->capture();
        [$input, $review] = $this->prepare();
        $this->assertSame('6.2', $review['financial_values']['total_usd_debit']);
        $this->assertSame('1000', $review['financial_values']['quoted_destination_amount']);
        $this->assertNull($review['financial_values']['recipient_net']); // Existing SWIFT SHA disclosure remains intact.
        $this->assertSame([], $review['financial_values']['fees']);
        $jpy = $this->confirmPrepared($input);
        $this->assertSame('6.20000000', $jpy->total_debit);
        $this->assertSame('6.20000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('COMMITTED', app(DynamicConfirmationAttemptService::class)->outcome($this->owner, $input['client_reference'])['outcome']);
        $this->reconcileNow($eur); // Settled accounting replay has no second debit.
        $this->assertSame(1, LedgerEntry::query()->where('source_id', $eur->financial_reservation_id)->where('entry_type', 'debit')->count());
        $this->assertSame(Inventory::TERMINAL_ACCOUNTED,
            $this->inventory()['commitments']['nium_dynamic_reservation:'.$eur->financial_reservation_id]['classification']);
    }

    public function test_sequential_confirms_and_exact_retry_create_only_one_hold_each(): void
    {
        [$one] = $this->prepare('100', 'EUR');
        $first = $this->confirmPrepared($one);
        $this->assertSame($first->id, $this->confirmPrepared($one)->id);
        [$two] = $this->prepare('200', 'EUR');
        $this->confirmPrepared($two);
        $this->assertSame(2, NiumDynamicIntent::query()->count());
        $this->assertSame(2, LedgerEntry::query()->where('entry_type', 'hold')->count());
        $this->assertSame('300.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('9700.00000000', $this->wallet->fresh()->available_balance);
    }

    public function test_multiple_normal_processing_peers_allow_another_payment_and_standard_hold(): void
    {
        $this->initialCapacity('10000', '500');
        $this->dynamicGraph('EUR'); $this->dynamicGraph('JPY');
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, 'funds-wallet');
        [$next] = $this->prepare();
        $this->confirmPrepared($next);
        $standard = $this->standardHold('100');
        $this->assertSame('approval_required', $standard->status);
        $this->assertSame('541.36000000', $this->wallet->fresh()->reserved_balance);
    }

    public static function standardStates(): array
    { return ['pending admin' => [false], 'sent to bank is not inclusion' => [true]]; }

    #[DataProvider('standardStates')]
    public function test_current_production_shaped_standard_hold_uses_available_without_double_subtraction(bool $sent): void
    {
        $this->initialCapacity('4219.42', '3219.42');
        $standard = $this->standardHold('1000');
        if ($sent) $standard->update(['status' => 'submitted', 'provider_status' => 'SENT_TO_BANK']);
        $this->assertSame('3219.42000000', $this->wallet->fresh()->available_balance);
        $this->assertSame('3219.42000000', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        foreach (['6.20', '2000', '2500', '3000', '3219.42'] as $amount) $this->assertNewAmount($amount);
        $this->fundsFailure(fn () => $this->assertNewAmount('3219.43'), 'insufficient_local_funds');
        [$input] = $this->prepare();
        $this->confirmPrepared($input);
        $this->assertSame('1006.20000000', $this->wallet->fresh()->reserved_balance);
    }

    public function test_historical_books_use_explicitly_synthetic_provider_amount_not_an_incident_claim(): void
    {
        $this->initialCapacity('110219.42', '200000'); // Synthetic control P, intentionally different from the newly reported retained amount.
        foreach (['51000', '55000', '1000'] as $amount) $this->standardHold($amount);
        $this->assertSame('107000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('3219.42000000', $this->wallet->fresh()->available_balance);
        [$input] = $this->prepare('3000', 'EUR');
        $this->confirmPrepared($input);
        $this->assertSame('219.42000000', $this->wallet->fresh()->available_balance);
    }

    public function test_historical_available_is_unchanged_by_accounting_closure_of_old_holds(): void
    {
        $this->initialCapacity('110219.42', '200000');
        $one = $this->standardHold('55000'); $two = $this->standardHold('51000');
        $last = $this->standardHold('1000');
        $last->update(['status' => 'pending', 'provider_status' => 'SENT_TO_BANK']);
        // BF37.12F operator reports this P in raw response 48027. This fake scoped GET
        // recreates amounts only: it is NOT the redacted Production response or its hash/inclusion proof.
        $this->providerSpendable = '3219.42'; $this->capture();
        $this->assertNewAmount('6.20');
        $this->assertSame('3219.42000000', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        $this->assertSame('107000.00000000', $this->inventory()['unreflected']);
        foreach ([$one, $two] as $transfer) {
            OwnerFirst::transfer($transfer, function () use ($transfer): void {
                $transfer->update(['status' => 'completed', 'provider_status' => 'PAID']);
                app(LedgerService::class)->applyTransferTerminalStatus($transfer);
            });
        }
        $this->capture();
        $this->assertSame('4219.42000000', $this->wallet->fresh()->ledger_balance);
        $this->assertSame('3219.42000000', $this->wallet->fresh()->available_balance);
        $this->assertSame('3219.42000000', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        $inventory = $this->inventory();
        $this->assertSame('1000.00000000', $inventory['unreflected']);
        $this->assertSame('0.00000000', $inventory['reflected']);
        $this->assertSame(Inventory::TERMINAL_ACCOUNTED, $inventory['commitments']['transfer:'.$one->id]['classification']);
        $this->assertSame(Inventory::PROVIDER_REFLECTION_UNVERIFIED, $inventory['commitments']['transfer:'.$last->id]['classification']);
        [$next] = $this->prepare(); $this->confirmPrepared($next);
    }

    public function test_3000_is_admitted_with_authenticated_3219_42_and_no_open_obligations(): void
    {
        $this->initialCapacity('4219.42', '3219.42');
        [$input] = $this->prepare('3000', 'EUR');
        $this->confirmPrepared($input);
        $this->assertSame('3000.00000000', $this->wallet->fresh()->reserved_balance);
        // This establishes available capacity without claiming an existing commitment is reflected.
    }

    public function test_mixed_standard_and_dynamic_unknown_commitments_share_one_provider_ceiling(): void
    {
        $this->initialCapacity('10000', '2000');
        $this->standardHold('1000');
        $this->dynamicGraph();
        $this->assertNewAmount('2000');
        $this->fundsFailure(fn () => $this->assertNewAmount('2000.01'), 'insufficient_provider_funds');
        $this->assertSame('1217.58000000', $this->wallet->fresh()->reserved_balance);
    }

    public static function shortages(): array
    {
        return ['local' => ['100', '1000', '100.01', 'insufficient_local_funds'],
            'provider' => ['1000', '100', '100.01', 'insufficient_provider_funds']];
    }

    #[DataProvider('shortages')]
    public function test_distinct_shortages_keep_public_code(string $ledger, string $provider, string $debit, string $category): void
    {
        $this->initialCapacity($ledger, $provider);
        $this->fundsFailure(fn () => $this->prepare($debit, 'EUR'), $category);
        $this->assertSame(0, NiumDynamicIntent::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_exact_capacity_can_execute_its_own_reservation_with_zero_local_available(): void
    {
        $this->initialCapacity('100', '100');
        [$input] = $this->prepare('100', 'EUR');
        $intent = $this->confirmPrepared($input);
        $this->assertSame('0.00000000', $this->wallet->fresh()->available_balance);
        OwnerFirst::users([$this->owner->id], fn () => $this->execution->revalidateCommitted($intent));
        $this->assertSame('100.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_sgd_standard_new_and_reserved_funds_keep_the_existing_approval_workflow(): void
    {
        $this->initialCapacity('100', '100');
        $transfer = $this->sgdTransfer('100');
        $reviews = app(NiumTransferReviewService::class);
        $workflow = app(NiumSgdLocalPayoutWorkflow::class);
        $reviews->ensureFreshBalance($transfer); $workflow->assertFunding($transfer);
        $hold = app(LedgerService::class)->reserveTransfer($transfer);
        $transfer = $transfer->fresh();
        $reviews->ensureFreshBalance($transfer); $workflow->assertFunding($transfer);
        $this->assertSame('0.00000000', $this->wallet->fresh()->available_balance);
        $this->assertSame('approval_required', $transfer->status);
        $this->assertSame($hold->id, app(LedgerService::class)->reserveTransfer($transfer)->id);
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->providerSpendable = '70'; $this->capture();
        $this->expectExceptionMessage('Insufficient available USD source-wallet balance for this payment.');
        $reviews->ensureFreshBalance($transfer);
    }

    public function test_standard_pending_then_standard_and_dynamic_pending_then_sgd_use_the_shared_inventory(): void
    {
        $first = $this->sgdTransfer('100');
        app(LedgerService::class)->reserveTransfer($first);
        $first->refresh()->update(['status' => 'pending', 'provider_status' => 'SENT_TO_BANK',
            'external_transfer_id' => 'SYNTHETIC-STANDARD-REFERENCE', 'submitted_at' => now()]);
        $second = $this->sgdTransfer('200');
        $hold = app(LedgerService::class)->reserveTransfer($second);
        $this->assertSame($hold->id, app(LedgerService::class)->reserveTransfer($second->fresh())->id);
        $dynamic = $this->dynamicGraph();
        $third = $this->sgdTransfer('300');
        app(LedgerService::class)->reserveTransfer($third);
        $inventory = $this->inventory();
        $this->assertSame('817.58000000', $inventory['reserved']);
        $this->assertSame($inventory['reserved'], $inventory['unreflected']);
        $this->assertSame(Inventory::PROVIDER_REFLECTION_UNVERIFIED, $inventory['commitments']['transfer:'.$first->id]['classification']);
        $this->assertSame(Inventory::LOCAL_ONLY, $inventory['commitments']['transfer:'.$second->id]['classification']);
        $this->assertSame(Inventory::PROVIDER_REFLECTION_UNVERIFIED,
            $inventory['commitments']['nium_dynamic_reservation:'.$dynamic->financial_reservation_id]['classification']);
        $this->assertSame('approval_required', $third->fresh()->status);
    }

    public static function normalProviderStatuses(): array
    { return array_map(fn ($status) => [$status], ['ACCEPTED', 'PENDING', 'PROCESSING', 'APPROVED', 'PAID']); }

    #[DataProvider('normalProviderStatuses')]
    public function test_bound_normal_peer_status_never_grants_inclusion_or_a_blanket_lock(string $status): void
    {
        $peer = $this->dynamicGraph();
        OwnerFirst::users([$this->owner->id], fn () => DynamicPayoutDispatcher::persist(
            $peer->outbox()->firstOrFail()->forceFill(['provider_status' => $status])));
        // Keep the real owned graph and bound synthetic POST receipt. The status alone is not clearance.
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, 'funds-wallet');
        $inventory = $this->inventory();
        $this->assertSame('0.00000000', $inventory['reflected']);
        $this->assertSame('217.58000000', $inventory['unreflected']);
        $this->assertSame(Inventory::PROVIDER_REFLECTION_UNVERIFIED,
            $inventory['commitments']['nium_dynamic_reservation:'.$peer->financial_reservation_id]['classification']);
        [$next] = $this->prepare(); $this->confirmPrepared($next);
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
        $this->assertSame(0, DB::table('nium_dynamic_v2_financial_receipts')->count());
        $this->assertSame('223.78000000', $this->wallet->fresh()->reserved_balance);
    }

    public function test_paid_peer_without_bound_operation_evidence_stays_fenced(): void
    {
        $peer = $this->dynamicGraph();
        OwnerFirst::users([$this->owner->id], fn () => DynamicPayoutDispatcher::persist(
            $peer->outbox()->firstOrFail()->forceFill(['provider_status' => 'PAID', 'financial_evidence' => null])));
        $this->assertSame('217.58000000', $this->inventory()['unreflected']);
        $this->expectExceptionMessage('dynamic_wallet_has_unresolved_payout');
        $this->prepare();
    }

    public function test_reserved_check_keeps_local_peer_hold_and_checks_only_own_current_provider_debit(): void
    {
        $this->initialCapacity('1000', '1000');
        $peer = $this->standardHold('400');
        [$input] = $this->prepare('600', 'EUR'); $intent = $this->confirmPrepared($input);
        $this->assertSame('0.00000000', $this->wallet->fresh()->available_balance);
        OwnerFirst::users([$this->owner->id], fn () => $this->execution->revalidateCommitted($intent));
        $this->providerSpendable = '599.99999999'; $this->capture();
        // Reserved policy checks current funds independently of the synthetic quote fixture's monotonic P rule.
        try {
            OwnerFirst::users([$this->owner->id], fn () => SharedWalletFundsPolicy::assertReserved(
                $this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id), '600',
                'nium_dynamic_reservation', $intent->financial_reservation_id));
            $this->fail('Own debit exceeds current provider capacity.');
        } catch (DynamicEvidenceFailure $e) { $this->assertSame('insufficient_provider_funds', $e->category); }
        $this->assertSame('400.00000000', $this->inventory()['commitments']['transfer:'.$peer->id]['outstanding']);
        $this->assertSame('1000.00000000', $this->wallet->fresh()->reserved_balance);
    }

    public static function changedStandardFunding(): array
    { return ['provider ceiling' => ['provider'], 'stale snapshot' => ['stale'], 'missing provider' => ['missing']]; }

    #[DataProvider('changedStandardFunding')]
    public function test_locked_sgd_dispatch_rechecks_funds_without_provider_io(string $change): void
    {
        $this->initialCapacity('1000', '1000');
        $this->standardHold('400');
        $own = $this->sgdTransfer('600'); app(LedgerService::class)->reserveTransfer($own);
        $reviews = app(NiumTransferReviewService::class);
        OwnerFirst::transfer($own, fn () => $reviews->assertReserved($own->fresh()));
        $raw = $this->wallet->fresh()->raw_data;
        if ($change === 'provider') $raw['provider_available_balance'] = '599.99999999';
        elseif ($change === 'missing') unset($raw['provider_available_balance']);
        else $raw['provider_balance_as_of'] = now()->subMinutes(6)->toISOString();
        $this->wallet->update(['raw_data' => $raw]);
        $httpCalls = Http::recorded()->count();
        try {
            OwnerFirst::transfer($own, fn () => $reviews->assertReserved($own->fresh()));
            $this->fail('Locked dispatch reused obsolete funding.');
        } catch (RuntimeException $e) {
            $this->assertSame(match ($change) {
                'provider' => 'Insufficient available USD source-wallet balance for this payment.',
                'missing' => 'dynamic_authoritative_wallet_balance_unavailable',
                default => 'A fresh balance for the bound NIUM USD source wallet is required before dispatch.',
            }, $e->getMessage());
        }
        $this->assertSame($httpCalls, Http::recorded()->count());
        $this->assertSame('1000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertNull($own->fresh()->provider_operation_key);
    }

    public static function invalidOwnCommitments(): array
    { return ['missing' => ['missing'], 'wrong amount' => ['amount'], 'closed' => ['closed']]; }

    #[DataProvider('invalidOwnCommitments')]
    public function test_peer_total_cannot_substitute_for_an_exact_open_own_obligation(string $case): void
    {
        $own = $this->standardHold('100'); $this->standardHold('200');
        if ($case === 'closed') app(LedgerService::class)->releaseTransferHold($own);
        try {
            OwnerFirst::users([$this->owner->id], fn () => SharedWalletFundsPolicy::assertReserved(
                $this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id), $case === 'amount' ? '50' : '100',
                'transfer', $case === 'missing' ? '999999999' : (string) $own->id));
            $this->fail('Peer R substituted for a missing, closed or mismatched own obligation.');
        } catch (DynamicEvidenceFailure $e) { $this->assertSame('inconsistent_wallet_accounting', $e->category); }
    }

    public static function submissionOutcomes(): array { return ['accepted' => [true], 'unknown' => [false]]; }

    #[DataProvider('submissionOutcomes')]
    public function test_real_executor_and_wire_claim_replay_never_create_a_second_submission(bool $accepted): void
    {
        $this->initialCapacity('100', '100');
        [$input] = $this->prepare('100', 'EUR'); $intent = $this->confirmPrepared($input);
        $transport = Mockery::mock(DynamicPayoutTransport::class);
        $transport->shouldReceive('submit')->once()->andReturnUsing(function ($i, $o, DynamicPayoutWireClaim $wire) use ($accepted): array {
            OwnerFirst::outside(); $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $scope = DynamicFinancialExecutionV2Request::scope($i);
            $url = $scope['provider_origin'].'/api/v1/client/'.$scope['client'].'/customer/'.$scope['customer']
                .'/wallet/'.$scope['wallet'].'/remittance';
            $wire->authorize('POST', $url, $o->request_json, ['x-idempotency-id' => $o->operation_key], true);
            $this->assertSame(1, $o->fresh()->attempts);
            $this->assertNotNull($o->fresh()->submission_started_at);
            return $accepted ? ['http_status' => 200, 'provider_reference' => 'SYNTHETIC-FUNDS-RT',
                'correlation_valid' => true, 'operation_key' => $o->operation_key, 'request_sha256' => $o->request_sha256,
                'scope' => $scope, 'response_sha256' => hash('sha256', 'synthetic accepted response')]
                : ['reason' => 'dynamic_v2_provider_submission_unknown'];
        });
        $executor = new DynamicFinancialExecutionV2Executor($this->execution, $transport);
        $dispatcher = new DynamicPayoutDispatcher(new DynamicTransferConfirmationService(app(DynamicReservationLedger::class)), $transport, $executor);
        $dispatcher->dispatch($intent->financial_outbox_id); $dispatcher->dispatch($intent->financial_outbox_id);
        $this->assertSame($intent->id, $this->confirmPrepared($input)->id);
        $outbox = $intent->outbox()->firstOrFail();
        $this->assertSame($accepted ? 'submitted' : 'ambiguous', $outbox->state);
        $this->assertSame(1, $outbox->attempts);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'hold')->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
        $inventory = $this->inventory();
        $this->assertSame('100.00000000', $inventory['unreflected']);
        $this->assertSame($accepted ? Inventory::PROVIDER_REFLECTION_UNVERIFIED : Inventory::AMBIGUOUS_OR_CONTRADICTORY,
            $inventory['commitments']['nium_dynamic_reservation:'.$intent->financial_reservation_id]['classification']);
        if (! $accepted) {
            $this->expectExceptionMessage('dynamic_wallet_has_unresolved_payout');
            DynamicPayoutGate::assertWalletClear((int) $this->provider->id, 'funds-wallet');
        }
    }

    public function test_old_authenticated_snapshot_does_not_exclude_new_hold_or_fabricated_inclusion_flags(): void
    {
        $this->initialCapacity('2000', '1000');
        $original = $this->wallet->fresh()->raw_data['dynamic_authenticated_availability'];
        $this->standardHold('600');
        $raw = $this->wallet->fresh()->raw_data;
        $raw['reflected_commitments'] = '600'; $raw['provider_reserved_balance'] = '0';
        $raw['commitments_reflected'] = true;
        $this->wallet->update(['raw_data' => $raw]);
        app(DynamicPayoutWalletSnapshot::class)->retained($this->owner, $this->wallet->fresh(), $this->account, $original);
        $this->assertSame('1000.00000000', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        $this->assertNewAmount('1000');
        $this->fundsFailure(fn () => $this->assertNewAmount('1000.01'), 'insufficient_provider_funds');
        $this->assertSame('600.00000000', $this->inventory()['unreflected']);
    }

    public static function badProviderAmounts(): array
    {
        return ['missing' => [null], 'float' => [3219.42], 'boolean' => [true], 'exponent' => ['1e3'],
            'negative' => ['-1'], 'inexact scale' => ['1.000000001'], 'overflow' => ['1000000000000']];
    }

    #[DataProvider('badProviderAmounts')]
    public function test_missing_or_inexact_provider_mirror_cannot_grant_funds(mixed $providerAmount): void
    {
        $raw = $this->wallet->fresh()->raw_data;
        unset($raw['provider_available_balance']);
        if ($providerAmount !== null) $raw['provider_available_balance'] = $providerAmount;
        $this->wallet->update(['raw_data' => $raw]);
        $this->expectExceptionMessage('dynamic_authoritative_wallet_balance_unavailable');
        $this->assertNewAmount('1');
    }

    public function test_exact_eight_decimal_boundary_has_no_rounding_or_float_capacity(): void
    {
        $this->initialCapacity('1.00000003', '0.00000003');
        $this->assertSame('0.00000003', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        $this->assertNewAmount('0.00000003');
        $this->fundsFailure(fn () => $this->assertNewAmount('0.00000004'), 'insufficient_provider_funds');
    }

    public static function claimStates(): array { return ['not started' => [false], 'submission started' => [true]]; }

    #[DataProvider('claimStates')]
    public function test_local_claim_is_safe_only_before_submission_starts(bool $started): void
    {
        $intent = $this->dynamicGraph('EUR', submitted: false);
        OwnerFirst::users([$this->owner->id], function () use ($intent, $started): void {
            $outbox = $intent->outbox()->firstOrFail();
            DynamicPayoutDispatcher::persist($outbox->forceFill(['state' => 'eligible']));
            $key = (string) Str::uuid(); $json = DynamicFinancialExecutionV2Request::json($intent, $key);
            DynamicPayoutDispatcher::persist($outbox->forceFill(['state' => 'claimed', 'claim_token' => (string) Str::uuid(),
                'claimed_at' => now(), 'operation_key' => $key, 'request_json' => $json, 'request_sha256' => hash('sha256', $json)]));
            if ($started) DynamicPayoutDispatcher::persist($outbox->forceFill(['attempts' => 1, 'submission_started_at' => now()]));
        });
        if ($started) {
            $this->expectExceptionMessage('dynamic_wallet_has_unresolved_payout');
            DynamicPayoutGate::assertWalletClear((int) $this->provider->id, 'funds-wallet');
        } else {
            $this->assertSame(Inventory::LOCAL_ONLY,
                $this->inventory()['commitments']['nium_dynamic_reservation:'.$intent->financial_reservation_id]['classification']);
            [$next] = $this->prepare(); $this->confirmPrepared($next);
            $this->assertSame('223.78000000', $this->wallet->fresh()->reserved_balance);
        }
    }

    public function test_expired_real_snapshot_has_specific_diagnostic_category(): void
    {
        $this->travel(31)->seconds();
        try {
            app(DynamicPayoutWalletSnapshot::class)->current($this->owner, $this->wallet->fresh(), $this->account);
            $this->fail('Expired snapshot accepted.');
        } catch (DynamicEvidenceFailure $e) {
            $this->assertSame('stale_provider_snapshot', $e->category);
            $this->assertSame('dynamic_wallet_authenticated_snapshot_unavailable', $e->getMessage());
        }
    }

    public static function snapshotMutations(): array
    { return ['wallet' => ['wallet'], 'customer' => ['customer'], 'client' => ['client'], 'provider' => ['provider_id'],
        'owner' => ['owner'], 'revision' => ['local_revision'], 'contradictory mirror' => ['mirror']]; }

    #[DataProvider('snapshotMutations')]
    public function test_mismatched_snapshot_fails_closed(string $field): void
    {
        $raw = $this->wallet->fresh()->raw_data;
        if ($field === 'mirror') $raw['provider_available_balance'] = '9999.99';
        else $raw['dynamic_authenticated_availability'][$field] = $field === 'local_revision' ? (string) Str::uuid() : 'another-scope';
        $this->wallet->update(['raw_data' => $raw]);
        $this->expectExceptionMessage('dynamic_wallet_snapshot_binding_changed');
        $this->prepare();
    }

    public static function invalidReservations(): array
    { return ['unexplained total' => ['unexplained'], 'orphan journal' => ['orphan'],
        'contradictory closure' => ['contradictory'], 'duplicate hold' => ['duplicate']]; }

    #[DataProvider('invalidReservations')]
    public function test_invalid_inventory_is_rejected_before_a_new_intent_is_inserted(string $kind): void
    {
        if ($kind === 'unexplained') $this->wallet->update(['reserved_balance' => '1', 'available_balance' => '9999']);
        elseif ($kind === 'orphan') {
            LedgerEntry::query()->create(['balance_id' => $this->wallet->id, 'user_id' => $this->owner->id,
                'provider_id' => $this->provider->id, 'currency' => 'USD', 'entry_type' => 'hold', 'status' => 'posted',
                'reference' => 'transfer:999999:hold', 'source_type' => 'transfer', 'source_id' => '999999',
                'amount' => '-1', 'balance_after' => '9999', 'posted_at' => now()]);
        } elseif ($kind === 'duplicate') {
            $transfer = $this->standardHold('100');
            $hold = LedgerEntry::query()->where('source_type', 'transfer')->where('source_id', (string) $transfer->id)->firstOrFail();
            $hold->replicate()->fill(['reference' => $hold->reference.':duplicate'])->save();
        } else $this->standardHold('100')->update(['status' => 'completed']);
        try { $this->prepare(); $this->fail('Invalid inventory admitted a new authority.'); }
        catch (RuntimeException $e) { $this->assertNotSame('dynamic_insufficient_available_funds', $e->getMessage()); }
        $this->assertSame(0, NiumDynamicIntent::query()->count());
        $this->assertSame(0, DB::table('nium_dynamic_verified_authorities')->count());
    }

    public function test_classified_confirm_refusal_can_close_negative_receipt_after_rollback(): void
    {
        $this->initialCapacity('1000', '1000');
        [$input] = $this->prepare('600', 'EUR');
        $this->standardHold('600');
        $failure = $this->fundsFailure(fn () => $this->confirmPrepared($input), 'insufficient_local_funds');
        $attempts = app(DynamicConfirmationAttemptService::class);
        $this->assertNull($attempts->rejectAfterRollback($this->owner, $input,
            new DynamicEvidenceFailure('integrity', 'dynamic_insufficient_available_funds')));
        $receipt = $attempts->rejectAfterRollback($this->owner, $input, $failure);
        $this->assertSame('DEFINITIVELY_REJECTED', $receipt['outcome']);
        $this->assertSame('NONE', $receipt['committed_financial_obligation']);
        $this->assertSame(0, NiumDynamicIntent::query()->count());
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'hold')->count());
        $this->expectExceptionMessage('dynamic_confirmation_permanently_fenced');
        $this->confirmPrepared($input);
    }

    public function test_funds_diagnostics_use_only_fixed_fields_and_codes(): void
    {
        Log::spy();
        $failure = $this->fundsFailure(fn () => $this->assertNewAmount('10000.01'), 'insufficient_local_funds');
        $this->assertSame('dynamic_insufficient_available_funds', Diagnostics::failureCode($failure));
        Log::shouldHaveReceived('log')->withArgs(function ($level, $message, $fields): bool {
            if (($fields['category'] ?? null) !== 'insufficient_local_funds') return false;
            $this->assertSame('notice', $level);
            $this->assertSame('nium.dynamic_financial_evidence.stage', $message);
            $this->assertEqualsCanonicalizing(['stage', 'category', 'elapsed_ms', 'internal_code'], array_keys($fields));
            $this->assertSame('funds', $fields['stage']);
            $this->assertSame('dynamic_insufficient_available_funds', $fields['internal_code']);
            return true;
        })->once();
    }

    public function test_existing_review_uses_lower_fresh_spendable_after_normal_standard_acceptance(): void
    {
        $this->initialCapacity('2000', '1000');
        $peer = $this->standardHold('300');
        [$input] = $this->prepare('600', 'EUR');
        app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, function () use ($peer): void {
            OwnerFirst::users([$this->owner->id], function () use ($peer): void {
                SharedWalletWireCapacity::consume($this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id),
                    '300', 'transfer', (string) $peer->id);
                $peer->update(['status' => 'submitting', 'provider_operation_key' => 'synthetic-reviewed-peer']);
            });
            SharedWalletWireCapacity::assertStarted((int) $this->provider->id, 'funds-wallet');
            OwnerFirst::users([$this->owner->id], fn () => $peer->update(['status' => 'pending', 'provider_status' => 'SENT_TO_BANK',
                'external_transfer_id' => 'SYNTHETIC-REVIEWED-PEER', 'submitted_at' => now()]));
        });
        $this->providerSpendable = '700'; $this->capture();
        $this->assertSame('700.00000000', (string) SharedWalletFundsPolicy::effectiveAvailable($this->wallet->fresh()));
        $intent = $this->confirmPrepared($input);
        $this->assertSame('600.00000000', $intent->total_debit);
        $this->assertSame('900.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame('0.00000000', $this->inventory()['reflected']);
        $this->fundsFailure(fn () => $this->assertNewAmount('700.01'), 'insufficient_provider_funds');
    }

    public function test_delay_after_durable_start_cannot_send_with_an_expired_provider_snapshot(): void
    {
        $own = $this->standardHold('100');
        try {
            app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, function () use ($own): void {
                OwnerFirst::users([$this->owner->id], fn () => SharedWalletWireCapacity::consume(
                    $this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id), '100', 'transfer', (string) $own->id));
                $this->travel(31)->seconds();
                SharedWalletWireCapacity::assertStarted((int) $this->provider->id, 'funds-wallet');
                $this->fail('Stale wire was authorized.');
            });
            $this->fail('Expired provider snapshot passed.');
        } catch (DynamicEvidenceFailure $e) { $this->assertSame('stale_provider_snapshot', $e->category); }
        $this->assertSame('100.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
    }

    public function test_wire_boundary_cannot_be_used_without_a_live_wallet_session(): void
    {
        $own = $this->standardHold('100');
        $this->expectExceptionMessage('dynamic_wire_capacity_claim_missing');
        OwnerFirst::users([$this->owner->id], fn () => SharedWalletWireCapacity::consume(
            $this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id), '100', 'transfer', (string) $own->id));
    }

    public function test_normal_standard_peer_is_allowed_but_unknown_standard_peer_fences_both_flows(): void
    {
        $peer = $this->standardHold('100');
        $peer->update(['status' => 'pending', 'provider_status' => 'SENT_TO_BANK']);
        DynamicPayoutGate::assertWalletClear((int) $this->provider->id, 'funds-wallet');
        $peer->update(['status' => 'submission_unknown']);
        $httpCalls = Http::recorded()->count();
        try {
            app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, fn () => $this->fail('Unknown outcome was bypassed.'));
            $this->fail('Unknown Standard submission was not fenced.');
        } catch (RuntimeException $e) { $this->assertSame('dynamic_wallet_has_unresolved_payout', $e->getMessage()); }
        $this->assertSame($httpCalls, Http::recorded()->count());
        $this->assertNull($peer->fresh()->provider_operation_key);
        $this->assertSame('100.00000000', $this->wallet->fresh()->reserved_balance);
    }

    public function test_snapshot_read_started_before_wire_cannot_publish_across_the_wire_revision(): void
    {
        $own = $this->standardHold('100');
        $crossWire = false;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function () use ($own, &$crossWire) {
            if (! $crossWire) {
                $crossWire = true;
                app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, function () use ($own): void {
                    OwnerFirst::users([$this->owner->id], function () use ($own): void {
                        SharedWalletWireCapacity::consume($this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id),
                            '100', 'transfer', (string) $own->id);
                        $own->update(['status' => 'submitting', 'provider_operation_key' => 'synthetic-crossing-read']);
                    });
                    SharedWalletWireCapacity::assertStarted((int) $this->provider->id, 'funds-wallet');
                    OwnerFirst::users([$this->owner->id], fn () => $own->update(['status' => 'pending',
                        'submitted_at' => now(), 'external_transfer_id' => 'SYNTHETIC-ACCEPTED']));
                });
            }
            return Http::response([['currency' => 'USD', 'balance' => '10000', 'withHoldingBalance' => '0']]);
        });
        $this->expectExceptionMessage('dynamic_wallet_snapshot_binding_changed');
        $this->capture();
    }

    public function test_wire_session_is_not_reentrant_and_releases_after_an_exception(): void
    {
        try {
            app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, function (): void {
                app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, fn () => $this->fail('Nested wire was admitted.'));
            });
            $this->fail('Nested sender was not refused.');
        } catch (RuntimeException $e) { $this->assertSame('dynamic_wallet_has_unresolved_payout', $e->getMessage()); }
        $this->assertSame('released', app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, fn () => 'released'));
    }

    /** Independent PG sessions exercise the actual shared capacity guard and real owned journals.
     * Only provider spendable and accepted HTTP outcomes are synthetic; no settlement is simulated.
     */
    public static function wireParticipants(): array
    { return ['Standard/Standard' => [false], 'Standard/Dynamic' => [true]]; }

    #[DataProvider('wireParticipants')]
    public function test_two_independent_postgres_wire_senders_cannot_reuse_low_provider_capacity(bool $dynamicCompetitor): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) $this->markTestSkipped('pcntl and posix are required.');
        $this->initialCapacity('2000', $dynamicCompetitor ? '700' : '1000');
        $holds = [$this->standardHold('600'), $dynamicCompetitor ? $this->dynamicGraph(submitted: false) : $this->standardHold('600')];
        $directory = sys_get_temp_dir().'/bf3712g-wire-'.Str::uuid();
        $this->assertTrue(mkdir($directory, 0700));
        file_put_contents($directory.'/provider', $dynamicCompetitor ? '700' : '1000');
        $children = [];
        DB::disconnect();
        try {
            foreach ($holds as $index => $own) {
                $pid = pcntl_fork();
                if ($pid === -1) throw new RuntimeException('Wire fixture could not fork.');
                if ($pid === 0) {
                    DB::purge();
                    try {
                        DB::statement("SET lock_timeout = '8s'"); DB::statement("SET statement_timeout = '12s'");
                        Http::swap(new \Illuminate\Http\Client\Factory);
                        Http::preventStrayRequests();
                        Http::fake(function () use ($directory) {
                            OwnerFirst::outside();
                            $this->assertSame(0, DB::transactionLevel());
                            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
                            return Http::response([['currency' => 'USD', 'balance' => trim(file_get_contents($directory.'/provider')), 'withHoldingBalance' => '0']]);
                        });
                        file_put_contents($directory.'/ready-'.$index, (string) DB::selectOne('SELECT pg_backend_pid() AS pid', [], false)->pid);
                        $deadline = microtime(true) + 8;
                        while (! is_file($directory.'/go')) {
                            if (microtime(true) > $deadline) throw new RuntimeException('Wire barrier expired.');
                            usleep(10000);
                        }
                        // A contending sender is deferred, then must read P again after acceptance.
                        $deadline = microtime(true) + 8;
                        do {
                            try {
                                app(SharedWalletWireCapacity::class)->run($this->wallet->fresh(), null, function () use ($own, $directory, $index): void {
                                    $dynamic = $own instanceof NiumDynamicIntent;
                                    $debit = $dynamic ? (string) $own->total_debit : (string) $own->source_amount;
                                    OwnerFirst::users([$this->owner->id], function () use ($own, $index, $dynamic, $debit): void {
                                        if ($dynamic) {
                                            $o = $own->outbox()->firstOrFail();
                                            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'eligible']));
                                            $key = (string) Str::uuid(); $json = DynamicFinancialExecutionV2Request::json($own, $key);
                                            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'claimed', 'claim_token' => (string) Str::uuid(),
                                                'claimed_at' => now(), 'operation_key' => $key, 'request_json' => $json, 'request_sha256' => hash('sha256', $json)]));
                                        } else app(LedgerService::class)->assertTransferReserved($own->fresh(), 'funds-wallet');
                                        SharedWalletWireCapacity::consume($this->wallet->newQuery()->lockForUpdate()->findOrFail($this->wallet->id),
                                            $debit, $dynamic ? 'nium_dynamic_reservation' : 'transfer',
                                            $dynamic ? $own->financial_reservation_id : (string) $own->id);
                                        if ($dynamic) DynamicPayoutDispatcher::persist($o->forceFill(['attempts' => 1, 'submission_started_at' => now()]));
                                        else $own->fresh()->update(['status' => 'submitting', 'provider_operation_key' => 'synthetic-wire-'.$index]);
                                    });
                                    SharedWalletWireCapacity::assertStarted((int) $this->provider->id, 'funds-wallet');
                                    OwnerFirst::outside();
                                    $this->assertSame(0, DB::transactionLevel());
                                    // Simulated sole POST: its accepted debit changes the next authenticated GET.
                                    file_put_contents($directory.'/wire-'.$index, $debit);
                                    $remaining = (string) \Brick\Math\BigDecimal::of(trim(file_get_contents($directory.'/provider')))->minus($debit);
                                    file_put_contents($directory.'/provider', $remaining, LOCK_EX);
                                    usleep(150000);
                                    OwnerFirst::users([$this->owner->id], function () use ($own, $dynamic, $index): void {
                                        if (! $dynamic) {
                                            $own->fresh()->update(['status' => 'pending', 'external_transfer_id' => 'SYNTHETIC-WIRE-'.$index, 'submitted_at' => now()]);
                                            return;
                                        }
                                        $o = $own->outbox()->firstOrFail();
                                        DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'submitted', 'provider_reference' => 'SYNTHETIC-DYNAMIC-'.$index,
                                            'provider_status' => 'ACCEPTED', 'next_reconciliation_at' => now(), 'financial_evidence' => [
                                                'kind' => 'POST', 'correlated' => true, 'http_status' => 200, 'operation_key' => $o->operation_key,
                                                'request_sha256' => $o->request_sha256, 'response_sha256' => hash('sha256', 'synthetic cross-flow acceptance'),
                                                'observed_at' => now()->toISOString()]]));
                                    });
                                });
                                $result = 'accepted';
                                break;
                            } catch (DynamicEvidenceFailure $e) { $result = $e->category; break; }
                            catch (RuntimeException $e) {
                                if ($e->getMessage() !== 'dynamic_wallet_has_unresolved_payout' || microtime(true) > $deadline) throw $e;
                                usleep(20000);
                            }
                        } while (true);
                    } catch (\Throwable $e) { $result = 'unexpected:'.$e::class.':'.$e->getMessage(); }
                    file_put_contents($directory.'/result-'.$index, $result);
                    DB::disconnect();
                    exit(0);
                }
                $children[] = $pid;
            }
            $deadline = microtime(true) + 10;
            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                if (microtime(true) > $deadline) $this->fail('Wire sessions did not reach the barrier.');
                usleep(10000);
            }
            $this->assertNotSame(file_get_contents($directory.'/ready-0'), file_get_contents($directory.'/ready-1'));
            file_put_contents($directory.'/go', 'go');
            $deadline = microtime(true) + 20;
            foreach ($children as $pid) {
                do {
                    $state = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($state === $pid) break;
                    if ($state === -1 || microtime(true) > $deadline) $this->fail('Concurrent wire did not finish.');
                    usleep(10000);
                } while (true);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            $this->assertEqualsCanonicalizing(['accepted', 'insufficient_provider_funds'],
                [file_get_contents($directory.'/result-0'), file_get_contents($directory.'/result-1')]);
            $this->assertCount(1, glob($directory.'/wire-*'));
            DB::purge();
            $reserved = $dynamicCompetitor ? '817.58000000' : '1200.00000000';
            $this->assertSame($reserved, $this->wallet->fresh()->reserved_balance);
            $this->assertSame($dynamicCompetitor ? '1182.42000000' : '800.00000000', $this->wallet->fresh()->available_balance);
            $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
            $submittedDynamic = \App\Models\NiumDynamicPayoutOutbox::query()->where('state', 'submitted')->count();
            $this->assertSame(1, Transfer::query()->where('status', 'pending')->count() + $submittedDynamic);
            if (! $dynamicCompetitor) $this->assertSame(1, Transfer::query()->where('status', 'approval_required')->count());
            $this->assertSame($reserved, $this->inventory()['reserved']);
        } finally {
            foreach ($children as $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === 0) { posix_kill($pid, SIGKILL); pcntl_waitpid($pid, $status); }
            }
            foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
            rmdir($directory);
            DB::purge();
        }
    }

    public static function concurrentWriters(): array
    {
        return ['dynamic local ceiling' => [false, false], 'standard and dynamic local ceiling' => [true, false],
            'dynamic provider ceiling' => [false, true], 'standard and dynamic provider ceiling' => [true, true]];
    }

    #[DataProvider('concurrentWriters')]
    public function test_two_independent_postgres_confirmations_cannot_overspend(bool $standardCompetitor, bool $providerLimited): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) $this->markTestSkipped('pcntl and posix are required for independent concurrent sessions.');
        $this->initialCapacity($providerLimited ? '2000' : '1000', '1000');
        [$one] = $this->prepare('600', 'EUR'); [$two] = $this->prepare('600', 'EUR');
        $standard = $standardCompetitor ? $this->sgdTransfer('600') : null;
        $consents = [];
        foreach ([$one, $two] as $input) {
            app(DynamicConfirmationAttemptService::class)->begin($this->owner, $input);
            $consents[] = $this->execution->consent($this->owner, $input['authority_id'], $input['authority_fingerprint'], $input['client_reference']);
        }
        $directory = sys_get_temp_dir().'/bf3712d-'.Str::uuid();
        $this->assertTrue(mkdir($directory, 0700));
        $children = [];
        DB::disconnect(); // No inherited live PostgreSQL socket crosses fork.
        try {
            foreach ([$one, $two] as $index => $input) {
                $pid = pcntl_fork();
                if ($pid === -1) throw new RuntimeException('Concurrent fixture could not fork.');
                if ($pid === 0) {
                    DB::purge();
                    try {
                        DB::statement("SET lock_timeout = '8s'"); DB::statement("SET statement_timeout = '12s'");
                        file_put_contents($directory.'/ready-'.$index, (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
                        $deadline = microtime(true) + 8;
                        while (! is_file($directory.'/go')) {
                            if (microtime(true) > $deadline) throw new RuntimeException('Concurrent fixture barrier expired.');
                            usleep(10000);
                        }
                        config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', false);
                        if ($standardCompetitor && $index === 1) {
                            $hold = app(LedgerService::class)->reserveTransfer($standard->fresh());
                            $result = ['outcome' => 'committed', 'hold' => $hold->id];
                        } else {
                            $intent = $this->execution->confirm($this->owner, $consents[$index], $input['authority_fingerprint'], $input['client_reference']);
                            $result = ['outcome' => 'committed', 'intent' => $intent->id];
                        }
                    } catch (DynamicEvidenceFailure $e) { $result = ['outcome' => $e->category]; }
                    catch (RuntimeException $e) {
                        $result = $e->getMessage() === 'Insufficient available balance for this transfer.'
                            ? ['outcome' => 'insufficient_local_funds']
                            : ['outcome' => 'unexpected', 'type' => $e::class, 'code' => $e->getMessage()];
                    }
                    catch (\Throwable $e) { $result = ['outcome' => 'unexpected', 'type' => $e::class, 'code' => $e->getMessage()]; }
                    file_put_contents($directory.'/result-'.$index, json_encode($result, JSON_THROW_ON_ERROR));
                    DB::disconnect();
                    exit(0);
                }
                $children[$index] = $pid;
            }
            $deadline = microtime(true) + 10;
            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                if (microtime(true) > $deadline) $this->fail('Concurrent sessions did not reach the barrier.');
                usleep(10000);
            }
            $this->assertNotSame(file_get_contents($directory.'/ready-0'), file_get_contents($directory.'/ready-1'));
            file_put_contents($directory.'/go', 'go');
            $deadline = microtime(true) + 20;
            foreach ($children as $pid) {
                do {
                    $state = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($state === $pid) break;
                    if ($state === -1 || microtime(true) > $deadline) $this->fail('Concurrent Confirm did not finish.');
                    usleep(10000);
                } while (true);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            $results = array_map(fn ($n) => json_decode(file_get_contents($directory.'/result-'.$n), true, 32, JSON_THROW_ON_ERROR), [0, 1]);
            $this->assertEqualsCanonicalizing(['committed', $providerLimited ? 'committed' : 'insufficient_local_funds'], array_column($results, 'outcome'));
            DB::purge();
            $this->assertSame($providerLimited ? '1200.00000000' : '600.00000000', $this->wallet->fresh()->reserved_balance);
            $this->assertSame($providerLimited ? '800.00000000' : '400.00000000', $this->wallet->fresh()->available_balance);
            $this->assertSame($providerLimited ? 2 : 1, LedgerEntry::query()->where('entry_type', 'hold')->count());
            $this->assertSame($providerLimited ? ($standardCompetitor ? 1 : 2) : ($standardCompetitor && isset($results[1]['hold']) ? 0 : 1), NiumDynamicIntent::query()->count());
            $this->assertSame($providerLimited ? '1200.00000000' : '600.00000000', $this->inventory()['unreflected']);
        } finally {
            foreach ($children as $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === 0) { posix_kill($pid, SIGKILL); pcntl_waitpid($pid, $status); }
            }
            foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
            rmdir($directory);
            DB::purge();
        }
    }
}
