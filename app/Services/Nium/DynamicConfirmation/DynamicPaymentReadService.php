<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics as S;
use App\Models\{Beneficiary, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation, User};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Coherent audience allowlists over the existing version-specific readers. Never acquires evidence. */
final class DynamicPaymentReadService
{
    public function __construct(private readonly DynamicPayoutCustomerStatus $historical, private readonly DynamicFinancialV2Status $financial) {}

    public function customer(User $owner, string $id): array
    {
        return $this->locked((int) $owner->id, $id, function ($i,$o,$r): array {
            return (int) $i->execution_contract_version === 2 ? $this->v2($i,$o,$r) : $this->historical->project($i,$o,$r);
        });
    }

    public function admin(string $id): array
    {
        $owner = NiumDynamicIntent::query()->findOrFail($id)->user_id;
        return $this->locked((int) $owner,$id, function ($i,$o,$r): array {
            $customer = $this->v2($i,$o,$r); $f = $this->financial->project($i,$o,$r);
            $user = User::query()->findOrFail($i->user_id); $payee = Beneficiary::query()->findOrFail($i->beneficiary_id);
            $t = $i->confirmed_terms['financial_authority']['terms']; $s = $t['scope']; $swift = $s['payout_rail'] === 'SWIFT';
            return ['id' => $i->id, 'status_contract_version' => $swift ? 'nium-dynamic-admin-status-v3' : 'nium-dynamic-admin-status-v2',
                ...($swift ? ['financial_semantics' => S::fields($t['quoted_destination_amount'])] : []), 'record_type' => 'PAYMENT_INTENT',
                'customer' => ['id' => (int) $i->user_id,'name' => $user->full_name,'email' => $user->email],
                'beneficiary' => ['id' => (int) $i->beneficiary_id,'name' => $payee->company_name ?: $payee->full_name], 'client_reference' => $i->client_reference,
                'contract' => ['version' => $i->confirmed_terms['version'],'interpretation' => 'VERIFIED_V2','v2_authority' => true],
                'corridor' => ['source_currency' => 'USD','destination_country' => $s['destination_country'],'destination_currency' => $s['destination_currency'],'payout_rail' => $s['payout_rail']],
                'amount_mode' => $i->amount_mode,
                'amounts' => ['classification' => 'VERIFIED_CUSTOMER_CONSENT','source_input' => $i->amount_mode === 'SOURCE_AMOUNT' ? $this->money('USD',$t['input_amount']) : null,
                    'destination_input' => $i->amount_mode === 'DESTINATION_AMOUNT' ? $this->money($i->destination_currency,$t['input_amount']) : null,
                    'principal' => $customer['principal'],'authorized_debit' => $this->money('USD',$t['total_usd_debit']), 'destination' => $customer['destination_amount'],
                    'historical_fee' => null,'provider_fee_classification' => 'VERIFIED_CONSENT_COMPONENTS','provider_fees' => $customer['provider_fees'], 'recipient_net' => $swift ? null : $customer['destination_amount']],
                'reservation' => ['state' => $r->state,'amount' => $this->money('USD',$r->amount),'debit_posted' => $r->debit_entry_id !== null,'released_at' => $this->utc($r->released_at)],
                'dispatch' => ['state' => $o->state,'attempts' => $o->attempts,'provider_reference' => $o->provider_reference,'provider_status' => $o->provider_status,
                    'outcome_uncertain' => $o->attempts === 1 && ($o->state === 'ambiguous' || $o->provider_reference === null)],
                'accounting' => ['financial_state' => $o->financial_state,'risk_state' => $o->financial_risk_state,'reconciled' => $f['fully_reconciled'],
                    'exception_code' => $o->exception_code,'provider_minus_customer_usd' => $f['unresolved_difference_usd'], 'destination_minus_estimate' => null,
                    'observed_wallet_debit_usd' => $f['observed_total_usd'],'observed_wallet_debits' => $f['observed_total_usd'] === null ? null : [$this->money('USD',$f['observed_total_usd'])], 'binding_supported' => true],
                'financial_v2' => ['observed_principal' => ($f['latest_verified_actual_debit']['complete'] ?? false) ? $this->money('USD',$f['latest_verified_actual_debit']['principal']['amount']) : null,
                    'unverified_provider_debit' => $f['unverified_provider_debit'],
                    'observed_fees' => ($f['latest_verified_actual_debit']['complete'] ?? false) ? array_map(fn ($fee) => $this->money('USD',$fee['amount']),$f['latest_verified_actual_debit']['fees']) : null,
                    'actual_principal' => $f['actual_debit'] === null ? null : $this->money('USD',$f['actual_debit']['principal']['amount']),
                    'actual_fees' => $f['actual_debit'] === null ? null : array_map(fn ($fee) => $this->money('USD',$fee['amount']),$f['actual_debit']['fees']),
                    'actual_debit_usd' => $f['actual_total_usd'],'actual_refund_usd' => $customer['actual_refund_usd'],'refunds' => $customer['refunds'],
                    'return_funds_pending' => $f['return_funds_pending'],'latest_observation_verified' => $f['latest_observation_verified'],
                    'settlement_receipt_id' => $f['settlement_receipt_id'],'can_resubmit' => false],
                'recovery' => ['informational_only' => true,'reference_present' => $o->provider_reference !== null, 'read_only_reconciliation_eligible' => false,
                    'automatic_reconciliation_eligible' => $o->attempts === 1 && $o->provider_reference !== null && $o->next_reconciliation_at !== null,
                    'scheduled' => $o->next_reconciliation_at !== null,'attempts' => $o->reconciliation_attempts,'next_at' => $this->utc($o->next_reconciliation_at),'claimed_at' => $this->utc($o->reconciliation_claimed_at)],
                'times' => ['created_at' => $this->utc($i->created_at),'consented_at' => $this->utc($i->consented_at),'quote_expires_at' => $this->utc($i->quote_expires_at),
                    'claimed_at' => $this->utc($o->claimed_at),'submission_started_at' => $this->utc($o->submission_started_at),'reconciled_at' => $this->utc($o->reconciled_at)]];
        });
    }

    private function locked(int $owner, string $id, callable $read): array
    {
        return OwnerFirst::users([$owner], function () use ($owner,$id,$read): array {
            $i = NiumDynamicIntent::query()->where('user_id',$owner)->lockForUpdate()->findOrFail($id);
            $r = NiumDynamicReservation::query()->where('intent_id',$id)->lockForUpdate()->sole();
            $o = NiumDynamicPayoutOutbox::query()->where('intent_id',$id)->lockForUpdate()->sole();
            return $read($i,$o,$r);
        });
    }

    private function v2(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r): array
    {
        S::assertDocument($i->confirmed_terms['financial_authority']);
        $f = $this->financial->project($i,$o,$r); $t = $f['customer_authorized']; $s = $t['scope']; $swift = $s['payout_rail'] === 'SWIFT';
        $fee = BigDecimal::zero(); foreach ($t['fees'] as $component) $fee = $fee->plus($component['amount']);
        $refunded = BigDecimal::zero(); foreach ($f['refunds'] as $credit) $refunded = $refunded->plus($credit['amount']);
        $status = match (true) {
            $o->financial_state === 'discrepancy' => 'requires_attention', $o->financial_state === 'released' => 'cancelled',
            $o->financial_state === 'refunded' => 'refunded', $o->provider_status === 'RETURNED' => 'returned',
            in_array($o->provider_status,['REJECTED','FAILED','CANCELLED','DECLINED','ERROR','BLOCKED','REVERSAL'],true) => 'failed',
            $f['fully_reconciled'] => 'paid', $o->state === 'claimed' && $o->attempts === 1 => 'processing', $o->state === 'ambiguous' || ($o->attempts === 1 && $o->provider_reference === null) => 'pending_provider_confirmation',
            $o->state === 'exception' => 'requires_attention', in_array($o->state,['held','eligible'],true) => 'queued', default => 'processing',
        };
        return ['id' => $i->id,'status_contract_version' => $swift ? 'nium-dynamic-customer-status-v3' : 'nium-dynamic-customer-status-v2',
            ...($swift ? ['payout_rail' => 'SWIFT', ...S::fields($t['quoted_destination_amount'])] : []),'execution_contract_version' => 2,'client_reference' => $i->client_reference,
            'beneficiary' => ['id' => (int) $i->beneficiary_id,'country_code' => $s['beneficiary_country'] ?? $s['destination_country'],
                ...(isset($s['country_binding_version']) ? ['bank_country_code' => $s['bank_country'],
                    'destination_country_code' => $s['destination_country']] : [])], 'source_currency' => 'USD','destination_currency' => $i->destination_currency,
            'amount_mode' => $i->amount_mode,'total_usd_debit' => $t['total_usd_debit'],'principal' => $this->money('USD',$t['principal']),
            'included_fee' => $this->money('USD',(string) $fee), 'provider_fees' => array_map(fn ($fee) => $this->money($fee['currency'],$fee['amount']),$t['fees']),
            'destination_amount' => $this->money($i->destination_currency,S::destination($t)), 'status' => $status,'provider_status' => $o->provider_status,
            'financial_state' => $o->financial_state, 'reservation_state' => $r->state,'financial_reconciled' => $f['fully_reconciled'],
            'actual_principal' => $f['actual_debit'] === null ? null : $this->money('USD',$f['actual_debit']['principal']['amount']),
            'actual_fees' => $f['actual_debit'] === null ? null : array_map(fn ($fee) => $this->money('USD',$fee['amount']),$f['actual_debit']['fees']),
            'actual_debit_usd' => $f['actual_total_usd'],'actual_refund_usd' => (string) $refunded,
            'refunds' => array_map(fn ($credit) => $this->money('USD',$credit['amount']),$f['refunds']), 'return_funds_pending' => $f['return_funds_pending'],
            'can_resubmit' => false,'progress' => match (true) {
                $o->financial_state === 'discrepancy' => 'FINANCIAL_EXCEPTION', $r->state === 'released' => 'UNSENT_RELEASED',
                $o->financial_state === 'refunded' => 'FULL_REFUND_RECEIVED', $o->financial_state === 'partially_refunded' => 'PARTIAL_REFUND_RECEIVED',
                $o->provider_status === 'RETURNED' => 'RETURNED_REFUND_PENDING', $f['fully_reconciled'] => 'SETTLED_RECONCILED',
                $o->provider_status === 'PAID' => 'PAID_ACCOUNTING_PENDING', $o->state === 'ambiguous' => 'SUBMISSION_UNKNOWN',
                $o->state === 'claimed' && $o->attempts === 1 => 'SUBMISSION_STARTED',
                $o->attempts === 1 && $o->provider_reference === null => 'SUBMISSION_UNKNOWN', $o->state === 'held' => 'CONFIRMED_RESERVED',
                in_array($o->state,['eligible','claimed'],true) => 'AWAITING_AUTOMATIC_SUBMISSION', default => 'PROVIDER_PROCESSING',
            },'message' => match ($status) {
                'paid' => $swift ? 'Nium reported the payout paid and your wallet debit is reconciled. The final amount credited by the recipient bank is not verified here.' : 'The provider reported payment and wallet accounting reconciled.',
                'pending_provider_confirmation' => 'The submission outcome is unknown. Funds remain reserved; do not submit again.',
                'queued' => 'Your funds are reserved. Automatic submission is pending.',
                'processing' => $o->provider_status === 'PAID' ? 'The provider reported payment. Wallet accounting is still being verified.' : 'This payment is being processed. Do not submit it again.',
                'returned' => $refunded->isZero() ? 'A return was reported. Actual returned funds are pending verification.' : 'A return was reported. Only the verified USD return credits shown have been credited.',
                'refunded' => 'Verified USD return credits equal the original wallet debit.',
                'cancelled' => 'This payment was not submitted. Its reserved funds were released.',
                'requires_attention','failed' => 'This payment requires support review. Do not submit it again.',
                default => 'This payment is being processed. Do not submit it again.',
            }, 'created_at' => $this->utc($i->created_at),'consented_at' => $this->utc($i->consented_at),'quote_expires_at' => $this->utc($i->quote_expires_at),
            'submission_started_at' => $this->utc($o->submission_started_at),'reconciled_at' => $this->utc($o->reconciled_at)];
    }
    private function money(string $currency, string $amount): array { return compact('currency','amount'); }
    private function utc(mixed $at): ?string { return $at === null ? null : CarbonImmutable::parse($at)->utc()->toISOString(); }
}
