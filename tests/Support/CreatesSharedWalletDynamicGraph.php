<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C,
    FinancialSnapshotV2, PayoutAmountMode, PayoutInstruction};
use App\Models\{Beneficiary, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation, Transfer};
use App\Services\Nium\DynamicConfirmation\{DynamicFinancialExecutionV2Contract as Contract,
    DynamicFinancialExecutionV2Request, DynamicPayoutDispatcher, DynamicPayoutReconciler, DynamicPayoutTransport,
    DynamicReservationLedger};
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\LedgerService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;

/** Synthetic immutable graphs admitted by real PostgreSQL constraints; no trigger bypass. */
trait CreatesSharedWalletDynamicGraph
{
    private function standardHold(string $amount): Transfer
    {
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => 'business', 'full_name' => 'Synthetic Standard Payee', 'country_code' => 'HK',
            'bank_country_code' => 'HK', 'currency' => 'USD', 'payout_method' => 'SWIFT', 'status' => 'active']);
        $transfer = $this->owner->transfers()->create(['provider_id' => $this->provider->id, 'beneficiary_id' => $payee->id,
            'transfer_no' => 'SHARED-'.Str::uuid(), 'client_reference' => 'shared-'.Str::uuid(), 'transfer_type' => 'payout',
            'source_currency' => 'USD', 'target_currency' => 'USD', 'source_amount' => $amount, 'status' => 'approval_required']);
        app(LedgerService::class)->reserveTransfer($transfer);
        return $transfer->fresh();
    }

    private function dynamicGraph(string $currency = 'EUR', bool $submitted = true): NiumDynamicIntent
    {
        $country = ['EUR' => 'DE', 'JPY' => 'JP', 'AUD' => 'AU'][$currency];
        $rate = ['EUR' => '1', 'JPY' => '100', 'AUD' => '2'][$currency];
        $destination = (string) BigDecimal::of('217.58')->multipliedBy($rate);
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => 'business', 'full_name' => 'Synthetic Dynamic Payee', 'country_code' => $country,
            'bank_country_code' => $country, 'currency' => $currency, 'payout_method' => 'LOCAL', 'status' => 'active',
            'external_beneficiary_id' => 'shared-payee-'.Str::uuid()]);
        $intent = OwnerFirst::users([$this->owner->id], function () use ($payee, $currency, $country, $rate, $destination) {
            $wallet = $this->wallet->fresh();
            $scope = ['owner_id' => (int) $this->owner->id, 'provider_id' => (int) $this->provider->id,
                'provider_account_id' => (int) $this->account->id, 'balance_id' => (int) $wallet->id,
                'beneficiary_id' => (int) $payee->id, 'provider_origin' => 'https://gatewaysandbox.nium.com',
                'environment' => 'sandbox', 'client' => config('services.nium.client_id'),
                'customer' => $this->account->external_customer_id, 'wallet' => $wallet->external_account_id,
                'receiving_account_id' => $payee->external_beneficiary_id, 'receiving_account_sha256' => hash('sha256', 'synthetic receiving account'),
                'source_currency' => 'USD', 'destination_country' => $country, 'destination_currency' => $currency, 'payout_rail' => 'LOCAL'];
            $instruction = new PayoutInstruction('SUPP', 'BUSINESS', 'Synthetic shared reservation regression');
            $request = new FinancialAuthorityRequestV2($scope, PayoutAmountMode::Source, '217.58', $instruction);
            $issued = C::utc(now()->subSecond()->toDateTimeImmutable());
            $until = C::utc(now()->addMinutes(20)->toDateTimeImmutable());
            $configuration = hash('sha256', 'synthetic explicit fee configuration');
            $quoteHash = hash('sha256', 'synthetic provider quote');
            $references = [];
            foreach (['BUSINESS_POLICY','CONFIGURATION','COMPLETE_FEES','PROVIDER_AMOUNTS','QUOTE',
                'ELIGIBILITY','WALLET','PRECISION','EXECUTION_VALIDITY'] as $kind) {
                $references[] = ['id' => 'fixture-'.$kind, 'kind' => $kind,
                    'response_sha256' => in_array($kind, ['CONFIGURATION','COMPLETE_FEES'], true) ? $configuration : $quoteHash,
                    'contract_reference' => match ($kind) {
                        'BUSINESS_POLICY' => 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY',
                        'COMPLETE_FEES' => 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02', default => 'SYNTHETIC_'.$kind,
                    }, 'scope_sha256' => FinancialSnapshotV2::scopeFingerprint($scope), 'request_sha256' => $request->fingerprint(),
                    'observed_at' => $issued, 'valid_from' => $issued, 'valid_until' => $until];
            }
            usort($references, fn ($a, $b) => strcmp($a['id'], $b['id']));
            $terms = ['scope' => $scope, 'amount_mode' => 'SOURCE_AMOUNT', 'input_amount' => '217.58',
                'instruction_sha256' => $request->instructionSha256(), 'principal' => '217.58',
                'provider_instruction' => ['currency' => 'USD', 'amount' => '217.58'], 'fees' => [],
                'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0',
                'fx' => ['quote_id' => 'quote-'.Str::uuid(), 'rate' => $rate, 'source_amount' => '217.58',
                    'destination_amount' => $destination, 'expires_at' => $until, 'evidence_id' => 'fixture-QUOTE'],
                'total_usd_debit' => '217.58', 'recipient_gross' => $destination, 'recipient_net' => $destination,
                'fee_configuration' => ['evidence_id' => 'fixture-CONFIGURATION', 'fingerprint' => $configuration],
                'evidence' => array_map(function ($r) { unset($r['kind'], $r['scope_sha256'], $r['request_sha256']); return $r; }, $references),
                'valid_until' => $until, 'fee_absence' => ['version' => 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1',
                    'configuration_sha256' => $configuration, 'plan_reference' => $configuration.'#response[0]',
                    'source_currency' => 'USD', 'destination_currency' => $currency, 'payout_method' => 'LOCAL',
                    'clarification' => 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02',
                    'selection_basis' => 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY', 'provider_customer_assignment' => 'UNVERIFIED']];
            $authority = C::canonical(['version' => 'nium-verified-financial-authority-v2', 'authority' => 'VERIFIED',
                'execution' => 'NOT_INTEGRATED', 'fx_requirement' => 'REQUIRED', 'issued_at' => $issued,
                'request_sha256' => $request->fingerprint(), 'context_sha256' => hash('sha256', 'synthetic owned context'),
                'fee_plan' => ['id' => $configuration.'#response[0]', 'version' => $configuration,
                    'assignment_evidence_id' => 'fixture-BUSINESS_POLICY', 'configuration_evidence_id' => 'fixture-CONFIGURATION'],
                'complete_fee_ids' => [], 'calculation' => 'NIUM_PROVIDER_RETURNED_AMOUNTS_V1',
                'fx_fee_treatment' => 'INCORPORATED_IN_QUOTED_RATE', 'currency_scales' => ['USD' => 2, $currency => $currency === 'JPY' ? 0 : 2],
                'evidence_references' => $references, 'terms' => $terms]);
            [$a, $c, $x, $id, $r, $o] = array_map(fn () => (string) Str::uuid(), range(1,6));
            $reference = 'fixture-'.Str::uuid();
            $at = C::utc(now()->toDateTimeImmutable());
            $quoteKey = NiumDynamicIntent::quoteConsumptionKey((int) $this->provider->id, 'sandbox', $scope['client'], $scope['customer'], $terms['fx']['quote_id']);
            DB::table('nium_dynamic_verified_authorities')->insert(['id' => $a, 'user_id' => $this->owner->id,
                'provider_id' => $this->provider->id, 'provider_account_id' => $this->account->id,
                'balance_id' => $wallet->id, 'beneficiary_id' => $payee->id, 'fingerprint' => C::hash($authority),
                'request_fingerprint' => $request->fingerprint(), 'quote_consumption_key' => $quoteKey,
                'document' => $this->graphJson($authority), 'request' => $this->graphJson([...$request->snapshot(), 'remittance' => $instruction->snapshot()]),
                'financial_valid_until' => $until, 'quote_expires_at' => $until, 'created_at' => $at]);
            $consent = Contract::consent($a, $authority, (string) $this->owner->id, $reference, $at);
            DB::table('nium_dynamic_verified_consents')->insert(['id' => $c, 'authority_id' => $a, 'user_id' => $this->owner->id,
                'authority_fingerprint' => C::hash($authority), 'reference_sha256' => hash('sha256', $reference),
                'fingerprint' => C::hash($consent), 'binding' => $this->graphJson($consent), 'consented_at' => $at]);
            $document = Contract::intent($a, $c, $x, $authority, $instruction->snapshot());
            $intent = NiumDynamicIntent::query()->forceCreate(['id' => $id, 'user_id' => $this->owner->id,
                'provider_id' => $this->provider->id, 'provider_account_id' => $this->account->id, 'balance_id' => $wallet->id,
                'beneficiary_id' => $payee->id, 'execution_contract_version' => 2, 'financial_authority_id' => $a,
                'financial_consent_id' => $c, 'financial_consumption_id' => $x, 'financial_reservation_id' => $r,
                'financial_outbox_id' => $o, 'financial_valid_until' => $until, 'client_reference' => $reference,
                'reference_sha256' => hash('sha256', $reference), 'request_fingerprint' => C::hash(['version' => Contract::VERSION,
                    'owner' => (string) $this->owner->id, 'consent_id' => $c, 'accepted_fingerprint' => C::hash($authority), 'reference' => $reference]),
                'terms_fingerprint' => C::hash($document), 'quote_consumption_key' => $quoteKey, 'quote_id' => $terms['fx']['quote_id'],
                'quote_expires_at' => $until, 'customer' => $scope['customer'], 'source_wallet' => $scope['wallet'],
                'amount_mode' => 'SOURCE_AMOUNT', 'source_currency' => 'USD', 'destination_currency' => $currency,
                'total_debit' => '217.58', 'consent_actor_id' => $this->owner->id, 'consented_at' => $at,
                'confirmed_terms' => $document, 'consent_binding' => $consent, 'admission_evidence' => ['dispatch' => 'DENIED'], 'created_at' => $at]);
            DB::table('nium_dynamic_verified_consumptions')->insert(['id' => $x, 'authority_id' => $a, 'consent_id' => $c,
                'user_id' => $this->owner->id, 'authority_fingerprint' => C::hash($authority), 'consent_fingerprint' => C::hash($consent),
                'quote_consumption_key' => $quoteKey, 'intent_id' => $id, 'reservation_id' => $r, 'outbox_id' => $o, 'consumed_at' => $at]);
            $hold = app(DynamicReservationLedger::class)->reserve($intent, $wallet, $r);
            NiumDynamicReservation::query()->forceCreate(['id' => $r, 'intent_id' => $id, 'balance_id' => $wallet->id,
                'currency' => 'USD', 'amount' => '217.58', 'state' => 'held', 'hold_entry_id' => $hold->id, 'created_at' => $at]);
            NiumDynamicPayoutOutbox::query()->forceCreate(['id' => $o, 'intent_id' => $id,
                'reservation_id' => $r, 'terms_fingerprint' => $intent->terms_fingerprint, 'state' => 'held',
                'dispatchable' => false, 'attempts' => 0, 'created_at' => $at]);
            return $intent;
        });
        // Creation's deferred graph requires held/non-dispatchable at its own commit.
        // Submission markers belong to a later owner transaction, as in the real executor.
        if ($submitted) {
            OwnerFirst::users([$this->owner->id], function () use ($intent) {
                $outbox = $intent->outbox()->firstOrFail();
                DynamicPayoutDispatcher::persist($outbox->forceFill(['state' => 'eligible']));
                $key = (string) Str::uuid(); $json = DynamicFinancialExecutionV2Request::json($intent, $key);
                DynamicPayoutDispatcher::persist($outbox->forceFill(['state' => 'claimed', 'claim_token' => (string) Str::uuid(),
                    'claimed_at' => now(), 'operation_key' => $key, 'request_json' => $json, 'request_sha256' => hash('sha256', $json)]));
                DynamicPayoutDispatcher::persist($outbox->forceFill(['attempts' => 1, 'submission_started_at' => now()]));
                DynamicPayoutDispatcher::persist($outbox->forceFill(['state' => 'submitted', 'provider_reference' => 'RT'.str_replace('-', '', $outbox->id),
                    'provider_status' => 'ACCEPTED', 'next_reconciliation_at' => now(), 'financial_evidence' => [
                        'kind' => 'POST', 'correlated' => true, 'http_status' => 200, 'operation_key' => $key,
                        'request_sha256' => hash('sha256', $json), 'response_sha256' => hash('sha256', 'synthetic acceptance'), 'observed_at' => now()->toISOString()]]));
            });
        }
        return $intent;
    }

    private function providerBatch(NiumDynamicIntent $i): array
    {
        $o = $i->outbox()->firstOrFail(); $t = $i->confirmed_terms['financial_authority']['terms'];
        $row = ['clientHashId' => config('services.nium.client_id'), 'customerHashId' => $i->customer,
            'walletHashId' => $i->source_wallet, 'authCode' => 'AUTH'.str_replace('-', '', $o->id),
            'systemReferenceNumber' => $o->provider_reference, 'externalId' => $o->operation_key,
            'transactionType' => 'Remittance_Debit', 'labels' => ['beneficiaryId' => $t['scope']['receiving_account_id']],
            'debit' => true, 'status' => 'PAID', 'settlementStatus' => 'Settled', 'billingCurrencyCode' => 'USD',
            'billingAmount' => '217.58', 'transactionCurrencyCode' => $i->destination_currency, 'transactionAmount' => $t['recipient_net']];
        return ['complete' => true, 'records' => [$row], 'response_sha256' => [C::hash($row)], 'observed_at' => now()->toISOString()];
    }

    private function mockRecoveryTransport(?callable $change = null): void
    {
        $transport = Mockery::mock(DynamicPayoutTransport::class);
        $transport->shouldNotReceive('submit');
        $transport->shouldReceive('transactions')->andReturnUsing(function ($intent) use ($change) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $batch = $this->providerBatch($intent);
            return $change === null ? $batch : $change($batch);
        });
        $this->app->instance(DynamicPayoutTransport::class, $transport);
    }

    private function reconcileNow(NiumDynamicIntent $i): void
    {
        OwnerFirst::users([$this->owner->id], function () use ($i) {
            $o = $i->outbox()->firstOrFail();
            DynamicPayoutDispatcher::persist($o->forceFill(['next_reconciliation_at' => now()->subSecond()]));
        });
        app(DynamicPayoutReconciler::class)->reconcile($i->financial_outbox_id);
    }

    private function graphJson(array $value): string
    { return json_encode(C::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); }
}
