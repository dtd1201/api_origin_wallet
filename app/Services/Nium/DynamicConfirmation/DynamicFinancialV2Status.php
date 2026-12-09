<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation};
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Internal, read-only D4.7 adoption projection. No public route or financial admission. */
final class DynamicFinancialV2Status
{
    public function project(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r): array
    {
        DynamicFinancialExecutionV2Request::scope($i);
        if ($o->intent_id !== $i->id || $r->id !== $i->financial_reservation_id || $o->id !== $i->financial_outbox_id) {
            throw new \RuntimeException('dynamic_v2_financial_binding_changed');
        }
        $receipts = DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->orderBy('sequence')->get();
        $settlement = $receipts->firstWhere('kind', 'settlement');
        $actual = $settlement === null ? null : json_decode($settlement->document, true, 512, JSON_THROW_ON_ERROR);
        $refunds = $receipts->where('kind', 'refund')->map(static fn ($f) => [
            'receipt_id' => $f->id, 'amount' => $f->amount, 'currency' => 'USD',
            'provider_transaction_id' => json_decode($f->document, true)['actual_credit']['id'],
        ])->values()->all();
        $latest = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)
            ->orderByDesc('observed_at')->first();
        $verified = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)
            ->where('verified', true)->orderByDesc('observed_at')->first();
        $observed = $verified === null ? null : json_decode($verified->document, true, 512, JSON_THROW_ON_ERROR)['debit'];
        $unverified = $latest === null || (bool) $latest->verified ? null
            : (json_decode($latest->document, true, 512, JSON_THROW_ON_ERROR)['batch']['provider_record_projection'] ?? null);
        $providerDebit = null;
        if (is_array($unverified) && ($unverified['version'] ?? null) === 'nium-v1-financial-record-projection-v1'
            && ($unverified['posting_authorized'] ?? null) === false && ($unverified['financial_complete'] ?? null) === false
            && ($unverified['observed_remittance_debit']['currency'] ?? null) === 'USD'
            && is_string($unverified['observed_remittance_debit']['amount'] ?? null)
            && preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $unverified['observed_remittance_debit']['amount']) === 1) {
            $providerDebit = ['currency' => 'USD', 'amount' => $unverified['observed_remittance_debit']['amount']];
        }
        $observedTotal = null; $difference = null;
        if ($observed !== null && $observed['complete']) {
            $sum = BigDecimal::of($observed['principal']['amount']);
            foreach ($observed['fees'] as $fee) $sum = $sum->plus($fee['amount']);
            $observedTotal = (string) $sum;
            $difference = (string) $sum->minus($i->total_debit);
        }
        return ['version' => 'nium-dynamic-financial-status-v2', 'intent_id' => $i->id,
            'provider_status' => $o->provider_status, 'submission_state' => $o->state,
            'financial_state' => $o->financial_state, 'reservation_state' => $r->state,
            'customer_authorized' => $i->confirmed_terms['financial_authority']['terms'],
            'settlement_receipt_id' => $settlement?->id, 'actual_debit' => $actual['actual'] ?? null,
            'actual_total_usd' => $actual['actual_total_usd'] ?? null, 'refunds' => $refunds,
            'latest_verified_actual_debit' => $observed, 'observed_total_usd' => $observedTotal,
            'unverified_provider_debit' => $providerDebit,
            'unresolved_difference_usd' => $o->financial_state === 'discrepancy' ? $difference : null,
            'return_funds_pending' => $o->provider_status === 'RETURNED' && $refunds === [],
            'fully_reconciled' => $o->financial_state === 'settled' && $o->provider_status === 'PAID' && $o->exception_code === null,
            'exception_code' => $o->exception_code, 'risk_state' => $o->financial_risk_state,
            'latest_observation_id' => $latest?->id,
            'latest_observation_verified' => $latest !== null && (bool) $latest->verified,
            'recovery_scheduled' => $o->next_reconciliation_at !== null,
            'can_resubmit' => false, 'production_admission' => false];
    }
}
