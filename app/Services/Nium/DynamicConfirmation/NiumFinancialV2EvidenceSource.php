<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};
use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Billing movements are authoritative; initial debit completeness additionally requires FX-only authority. */
final class NiumFinancialV2EvidenceSource implements DynamicFinancialV2EvidenceSource
{
    public const PAID_STATUS_CONTRACT = 'NIUM_SUPPORT_1199310_BILLING_FX_ONLY_DEBIT_WITH_AUTHENTICATED_PAID_STATUS';

    public function attest(NiumDynamicIntent $intent, NiumDynamicPayoutOutbox $outbox, array $batch): array
    {
        if (isset($batch['records'], $batch['response_sha256'], $batch['observed_at'], $batch['complete'])) {
            $binding = DynamicFinancialV2EvidenceIssuer::binding($intent, $outbox);
            try {
                $observed = C::instant($batch['observed_at']);
                if ($observed > now()->toDateTimeImmutable() || $observed < $outbox->submission_started_at->toDateTimeImmutable()) {
                    throw new RuntimeException('dynamic_v2_financial_observation_time_invalid');
                }
                // Ephemeral request verification for the observed authCode/STAN order dialect.
                // The immutable receipt binding below retains its existing schema and contents.
                $projectionBinding = [...$binding, ...DynamicTransactionCorrelation::forIntent($intent, $outbox)];
                $projection = (new NiumFinancialV2RecordProjection)->project($projectionBinding, $batch);
            } catch (RuntimeException $exception) {
                // Preserve the established default-deny contract for unsupported
                // snapshots (including complete status-only synthetic batches).
                throw new RuntimeException('dynamic_v2_financial_provider_evidence_incomplete', 0, $exception);
            }
            if (($projection['wallet_amount_authority'] ?? null) !== 'NIUM_BILLING_FIELDS_1199310') {
                throw new UnverifiedNiumFinancialObservation($projection);
            }
            if ($projection['observed_remittance_reversals'] !== [] || $projection['observed_fee_reversals'] !== []) {
                $settlement = DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $intent->id)
                    ->where('kind', 'settlement')->first();
                if ($settlement !== null) {
                    $original = json_decode($settlement->document, true, flags: JSON_THROW_ON_ERROR)['actual'];
                    try { $credits = (new NiumFinancialV2RecordProjection)->creditsForSettlement($binding, $projection, $original); }
                    catch (RuntimeException $exception) { throw new RejectedFinancialV2Evidence($projection, $exception); }
                    if ($credits !== []) {
                        return ['version' => 'nium-internal-financial-observation-v2', 'binding' => $binding,
                            'observed_at' => $batch['observed_at'],
                            'contract_reference' => 'NIUM_V1_TRANSACTION_RESPONSE_2026_11_23_DOCUMENTED_RETURN_CREDITS',
                            'response_sha256' => $batch['response_sha256'], 'batch_sha256' => C::hash($batch), 'complete' => true,
                            'provider_status' => $projection['provider_status'],
                            // The existing immutable debit is checked again under OwnerFirst by accounting.
                            'debit' => ['complete' => false, 'principal' => null, 'fees' => [], 'destination' => null],
                            'credits' => $credits];
                    }
                }
            }
            $authority = $intent->confirmed_terms['financial_authority'];
            \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::assertDocument($authority);
            $terms = $authority['terms'];
            if (isset($terms['fee_absence']) && $terms['fees'] === [] && $authority['complete_fee_ids'] === []) {
                \App\Domain\Nium\DynamicMultiCurrency\Financial\FxOnlyFeeEvidence::assert(
                    $terms['fee_absence'], $terms['scope'], $terms['fee_configuration']);
                if ($projection['observed_fee_debits'] !== []) {
                    throw new RejectedFinancialV2Evidence($projection, new RuntimeException('dynamic_v2_actual_debit_discrepancy'));
                }
                // PAID plus Settled wallet movement and the conditional no-fee
                // authority establish this debit. Pagination alone cannot do so.
                // A return observed before original settlement leaves HOLD intact.
                $status = $projection['provider_status'];
                // The authenticated remittance status pipeline can already have
                // established PAID while the wallet record's root stays Approved.
                // Labels alone supply no authority; all financial checks above still apply.
                $usesPaidStatus = $status === 'APPROVED' && $outbox->provider_status === 'PAID';
                if ($usesPaidStatus) $status = 'PAID';
                // The additional authorization dialect must also recheck PAID under lock when
                // the GET itself says PAID: a concurrent RETURNED observation still takes precedence.
                $recheckPaid = $usesPaidStatus
                    || $projection['order_correlation_basis'] === 'IMMUTABLE_REQUEST_AUTHORIZATION_PAIR';
                if ($status === 'PAID' && $projection['observed_remittance_reversals'] === []
                    && $projection['observed_fee_reversals'] === []) {
                    return ['version' => 'nium-internal-financial-observation-v2', 'binding' => $binding,
                        'observed_at' => $batch['observed_at'], 'contract_reference' => $recheckPaid ? self::PAID_STATUS_CONTRACT
                            : 'NIUM_SUPPORT_1199310_BILLING_FX_ONLY_DEBIT',
                        'response_sha256' => $batch['response_sha256'], 'batch_sha256' => C::hash($batch), 'complete' => true,
                        'provider_status' => $status,
                        'debit' => ['complete' => true, 'principal' => ['id' => $projection['remittance_authorization_code'],
                            'original_reference' => $binding['provider_reference'], 'direction' => 'DEBIT', 'currency' => 'USD',
                            'amount' => $projection['observed_remittance_debit']['amount']], 'fees' => [],
                            'destination' => $projection['observed_destination']], 'credits' => []];
                }
            }
            // The executor retains the original batch as unavailable evidence.
            // Missing semantics are pending, not a contradictory verified receipt.
            // A paginated list is not an exhaustive financial receipt contract.
            throw new UnverifiedNiumFinancialObservation($projection);
        }
        throw new RuntimeException('dynamic_v2_financial_provider_evidence_incomplete');
    }
}
