<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use Brick\Math\BigDecimal;

/** Supported V1 transaction fields, projected for D51 audit. NEVER a posting attestation. */
final class NiumFinancialV2RecordProjection
{
    public function project(array $binding, array $batch): array
    {
        foreach ($batch['records'] ?? [] as $row) {
            if (is_array($row) && (array_key_exists('billingAmount', $row) || array_key_exists('billingCurrencyCode', $row)
                || array_key_exists('systemReferenceNumber', $row))) return $this->billingProjection($binding, $batch);
        }
        // Historical projection stays readable. Its settlement fields grant no new posting authority.
        return [...$this->historicalProjection($binding, $batch), 'wallet_amount_authority' => 'HISTORICAL_OBSERVATION_ONLY'];
    }

    private function historicalProjection(array $binding, array $batch): array
    {
        $reference = $binding['provider_reference'] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) !== 1) {
            C::refuse('dynamic_v2_recovery_unresolved'); // No amount/date/externalId reference discovery.
        }
        if (($batch['complete'] ?? null) !== true || ! is_array($batch['records'] ?? null)
            || ! array_is_list($batch['records']) || ! is_array($batch['response_sha256'] ?? null)
            || ! array_is_list($batch['response_sha256']) || $batch['response_sha256'] === []) {
            C::refuse('dynamic_v2_financial_provenance_incomplete');
        }
        foreach ($batch['response_sha256'] as $hash) C::digest($hash);
        C::instant($batch['observed_at'] ?? null);
        $s = $binding['scope']; $ids = []; $remit = null; $fees = []; $returns = []; $feeReversals = []; $remittanceReversals = [];
        foreach ($batch['records'] as $row) {
            if (! is_array($row) || ($row['clientHashId'] ?? null) !== $s['client']
                || ($row['customerHashId'] ?? null) !== $s['customer'] || ($row['walletHashId'] ?? null) !== $s['wallet']
                || ! is_string($row['authCode'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['authCode']) !== 1
                || isset($ids[$row['authCode']]) || (isset($row['labels']) && ! is_array($row['labels']))) {
                C::refuse('dynamic_v2_recovery_correlation_mismatch');
            }
            $ids[$row['authCode']] = true;
            $top = $row['originalAuthorizationCode'] ?? null;
            $label = $row['labels']['originalAuthorizationCode'] ?? null;
            if ($top !== null && $label !== null && $top !== $label) C::refuse('dynamic_fee_linkage_conflict');
            $linked = ($top ?? $label) === $reference;
            if ($row['authCode'] === $reference) {
                if (! in_array($row['transactionType'] ?? null, ['Remittance_Debit', 'Remittance_Debit_External'], true)
                    || ($row['labels']['beneficiaryId'] ?? null) !== $s['receiving_account_id']
                    || (isset($row['externalId']) && $row['externalId'] !== $binding['operation_key'])) {
                    C::refuse('dynamic_v2_recovery_correlation_mismatch');
                }
                $remit = $row;
            } elseif (($row['transactionType'] ?? null) === 'Fee_Debit') {
                if ($top === null && $label === null) C::refuse('dynamic_fee_linkage_unavailable');
                if ($linked) $fees[] = $row;
            } elseif (($row['transactionType'] ?? null) === 'Fee_Reversal') {
                // The Fees contract documents this type. Resolve literal links
                // after all fee rows are collected; page/row order grants nothing.
                $feeReversals[] = ['row' => $row, 'original' => $top ?? $label];
            } elseif ($linked && ($row['transactionType'] ?? null) === 'Remittance_Reversal') {
                // TransactionResponseDTO documents the reversal's original auth
                // code; Customer Account Statements identifies remittance returns.
                $credit = ['observed_reference' => $row['authCode'], 'transaction_type' => $row['transactionType'],
                    'movement' => $this->amount($row, false)];
                $returns[] = $credit; // Historical observation key, retained for compatibility.
                $remittanceReversals[] = [...$credit, 'original_authorization_code' => $top ?? $label];
            } elseif ($linked) {
                C::refuse('dynamic_v2_financial_movement_unsupported');
            }
        }
        if ($remit === null) C::refuse('dynamic_v2_recovery_unresolved');
        $status = $remit['status'] ?? null;
        if (! is_string($status) || ! in_array($status, ['PENDING','APPROVED','PAID','RETURNED','REJECTED','FAILED','CANCELLED'], true)) {
            C::refuse('dynamic_v2_financial_status_unsupported');
        }
        $principal = $this->amount($remit, true);
        if (BigDecimal::of($principal['amount'])->isLessThanOrEqualTo(0)
            || ($remit['transactionCurrencyCode'] ?? null) !== $s['destination_currency']) {
            C::refuse('dynamic_destination_amount_evidence_missing');
        }
        $destination = $this->decimal($remit['settlementTransactionAmount'] ?? null, true);
        $feeRows = []; $feeReferences = []; $sum = BigDecimal::of($principal['amount']);
        foreach ($fees as $fee) {
            $name = $fee['labels']['feeName'] ?? null;
            if ($name !== 'REMIT_BANK_FEE') C::refuse('dynamic_v2_financial_movement_unsupported');
            $amount = $this->amount($fee, true);
            $feeRows[] = ['observed_reference' => $fee['authCode'], 'fee_name' => $name, 'movement' => $amount];
            $feeReferences[$fee['authCode']] = true;
            $sum = $sum->plus($amount['amount']);
        }
        $observedFeeReversals = [];
        foreach ($feeReversals as $candidate) {
            $original = $candidate['original']; $row = $candidate['row'];
            if ($original !== $reference && (! is_string($original) || ! isset($feeReferences[$original]))) continue;
            if (($row['labels']['feeName'] ?? null) !== 'REMIT_BANK_FEE') C::refuse('dynamic_v2_financial_movement_unsupported');
            if (isset($row['labels']['beneficiaryId']) && $row['labels']['beneficiaryId'] !== $s['receiving_account_id']) {
                C::refuse('dynamic_v2_recovery_correlation_mismatch');
            }
            // Projection alone grants no posting authority. Credit admission
            // separately requires the linked fee in an immutable settlement.
            // Never derive a credit amount from the original fee or return status.
            $observedFeeReversals[] = ['observed_reference' => $row['authCode'], 'transaction_type' => 'Fee_Reversal',
                'original_authorization_code' => $original,
                'link_kind' => $original === $reference ? 'REMITTANCE_RECORD' : 'FEE_DEBIT_RECORD',
                'fee_name' => $row['labels']['feeName'], 'movement' => $this->amount($row, false)];
        }
        return ['version' => 'nium-v1-financial-record-projection-v1', 'financial_authority' => 'UNVERIFIED',
            'posting_authorized' => false, 'provider_reference' => $reference, 'provider_status' => $status,
            'response_sha256' => $batch['response_sha256'], 'observed_at' => $batch['observed_at'],
            'observed_remittance_debit' => $principal, 'observed_fee_debits' => $feeRows,
            // This is only the sum of rows observed, not an exhaustive actual debit.
            // Missing fee evidence cannot create a zero fee or a principal classification.
            'observed_linked_debit_sum_usd' => $feeRows === [] ? null : (string) $sum,
            'observed_destination' => ['currency' => $s['destination_currency'], 'amount' => $destination],
            'observed_fee_reversals' => $observedFeeReversals,
            'observed_remittance_reversals' => $remittanceReversals,
            'unclassified_return_records' => $returns, 'actual_total_usd_debit' => null,
            'verified_principal' => null, 'verified_fees' => null,
            'actual_refund_usd' => null, 'financial_complete' => false,
            'reason_codes' => [...($feeRows === [] ? ['dynamic_fee_records_missing'] : []),
                'dynamic_v2_financial_completeness_unverified', 'dynamic_v2_financial_movement_identity_unverified',
                ...($status === 'RETURNED' || $returns !== [] || $observedFeeReversals !== []
                    ? ['dynamic_v2_return_credit_contract_unverified'] : [])]];
    }

    /** Ticket 1199310 billing mapping. A complete list alone does not attest fee finality. */
    private function billingProjection(array $binding, array $batch): array
    {
        $reference = $binding['provider_reference'] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) !== 1) C::refuse('dynamic_v2_recovery_unresolved');
        if (($batch['complete'] ?? null) !== true || ! is_array($batch['records'] ?? null) || ! array_is_list($batch['records'])
            || ! is_array($batch['response_sha256'] ?? null) || ! array_is_list($batch['response_sha256'])
            || $batch['response_sha256'] === []) C::refuse('dynamic_v2_financial_provenance_incomplete');
        foreach ($batch['response_sha256'] as $hash) C::digest($hash);
        C::instant($batch['observed_at'] ?? null);
        $s = $binding['scope']; $ids = []; $remittances = []; $rows = [];
        foreach ($batch['records'] as $row) {
            if (! is_array($row) || ($row['clientHashId'] ?? null) !== $s['client']
                || ($row['customerHashId'] ?? null) !== $s['customer'] || ($row['walletHashId'] ?? null) !== $s['wallet']
                || ! is_string($row['authCode'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['authCode']) !== 1
                || isset($ids[$row['authCode']]) || (isset($row['labels']) && ! is_array($row['labels']))) C::refuse('dynamic_v2_recovery_correlation_mismatch');
            $ids[$row['authCode']] = true;
            if (isset($row['systemTraceAuditNumber'])) C::text($row['systemTraceAuditNumber']);
            $rows[] = $row;
            if (DynamicTransactionCorrelation::remittanceCandidate($binding, $row)) {
                if (! DynamicTransactionCorrelation::billingOrderMatches($binding, $row)) {
                    C::refuse('dynamic_v2_recovery_correlation_mismatch');
                }
                $remittances[] = $row;
            }
        }
        if (count($remittances) !== 1) C::refuse('dynamic_v2_recovery_correlation_mismatch');
        $remit = $remittances[0]; $auth = $remit['authCode'];
        if ((isset($remit['labels']['beneficiaryId']) && $remit['labels']['beneficiaryId'] !== $s['receiving_account_id'])
            || (isset($remit['externalId']) && $remit['externalId'] !== $binding['operation_key'])) C::refuse('dynamic_v2_recovery_correlation_mismatch');
        $status = DynamicProviderStatus::normalize($remit['status'] ?? null);
        if (! in_array($status, ['PENDING','APPROVED','PAID','RETURNED','REJECTED','FAILED','CANCELLED'], true)) C::refuse('dynamic_v2_financial_status_unsupported');
        $principal = $this->billingAmount($remit, true);
        if (($remit['transactionCurrencyCode'] ?? null) !== $s['destination_currency']) C::refuse('dynamic_destination_amount_evidence_missing');
        $destination = $this->decimal($remit['transactionAmount'] ?? $remit['cardTransactionAmount'] ?? null, true);
        if (isset($remit['transactionAmount'], $remit['cardTransactionAmount'])
            && ! BigDecimal::of($destination)->isEqualTo($this->decimal($remit['cardTransactionAmount'], true))) C::refuse('dynamic_destination_amount_evidence_missing');
        $fees = []; $reversals = []; $feeReversals = []; $feeIds = []; $sum = BigDecimal::of($principal['amount']);
        foreach ($rows as $row) {
            if ($row['authCode'] === $auth) continue;
            $top = $row['originalAuthorizationCode'] ?? null; $label = $row['labels']['originalAuthorizationCode'] ?? null;
            $original = $top ?? $label; $order = $row['systemReferenceNumber'] ?? null;
            $related = $order === $reference || $original === $auth;
            if ($top !== null && $label !== null && $top !== $label && $related) C::refuse('dynamic_fee_linkage_conflict');
            if ($original === $auth && $order !== null && $order !== $reference) C::refuse('dynamic_fee_linkage_conflict');
            if (($row['transactionType'] ?? null) === 'Fee_Reversal') { $feeReversals[] = $row; continue; }
            if (! $related) continue;
            $feeByOrder = ($row['transactionType'] ?? null) === 'Fee_Debit' && $original === null && $order === $reference;
            if ($original !== $auth && ! $feeByOrder) C::refuse('dynamic_fee_linkage_conflict');
            if (isset($row['labels']['beneficiaryId']) && $row['labels']['beneficiaryId'] !== $s['receiving_account_id']) C::refuse('dynamic_v2_recovery_correlation_mismatch');
            if (($row['transactionType'] ?? null) === 'Fee_Debit') {
                $name = $row['labels']['feeName'] ?? null;
                if (! in_array($name, \App\Services\Nium\FeeEvidence\CommonNiumFeePlan::REMITTANCE_FEES, true)) C::refuse('dynamic_v2_financial_movement_unsupported');
                $amount = $this->billingAmount($row, true); $feeIds[$row['authCode']] = true; $sum = $sum->plus($amount['amount']);
                $fees[] = ['observed_reference' => $row['authCode'], 'fee_name' => $name, 'movement' => $amount];
            } elseif (($row['transactionType'] ?? null) === 'Remittance_Reversal') {
                $reversals[] = ['observed_reference' => $row['authCode'], 'transaction_type' => 'Remittance_Reversal',
                    'original_authorization_code' => $original, 'movement' => $this->billingAmount($row, false),
                    'return_reason' => $this->safeReason($row['labels']['returnReason'] ?? null)];
            } else C::refuse('dynamic_v2_financial_movement_unsupported');
        }
        $observedFeeReversals = [];
        foreach ($feeReversals as $row) {
            $top = $row['originalAuthorizationCode'] ?? null; $label = $row['labels']['originalAuthorizationCode'] ?? null;
            $original = $top ?? $label; $order = $row['systemReferenceNumber'] ?? null;
            if ($order !== $reference && $original !== $auth && ! isset($feeIds[$original ?? ''])) continue;
            if (($top !== null && $label !== null && $top !== $label) || ($order !== null && $order !== $reference)) C::refuse('dynamic_fee_linkage_conflict');
            if (! isset($feeIds[$original ?? ''])) C::refuse('dynamic_fee_linkage_unavailable');
            if (isset($row['labels']['beneficiaryId']) && $row['labels']['beneficiaryId'] !== $s['receiving_account_id']) C::refuse('dynamic_v2_recovery_correlation_mismatch');
            $observedFeeReversals[] = ['observed_reference' => $row['authCode'], 'transaction_type' => 'Fee_Reversal',
                'original_authorization_code' => $original, 'link_kind' => 'FEE_DEBIT_RECORD',
                'fee_name' => $row['labels']['feeName'] ?? null, 'movement' => $this->billingAmount($row, false),
                'return_reason' => $this->safeReason($row['labels']['returnReason'] ?? null)];
        }
        return ['version' => 'nium-v1-financial-record-projection-v1', 'wallet_amount_authority' => 'NIUM_BILLING_FIELDS_1199310',
            'financial_authority' => 'UNVERIFIED', 'posting_authorized' => false, 'provider_reference' => $reference,
            'remittance_authorization_code' => $auth, 'provider_status' => $status,
            'order_correlation_basis' => array_key_exists('systemReferenceNumber', $remit)
                ? 'SYSTEM_REFERENCE_NUMBER' : 'IMMUTABLE_REQUEST_AUTHORIZATION_PAIR',
            'response_sha256' => $batch['response_sha256'], 'observed_at' => $batch['observed_at'],
            'observed_remittance_debit' => $principal, 'observed_fee_debits' => $fees, 'observed_linked_debit_sum_usd' => (string) $sum,
            'observed_destination' => ['currency' => $s['destination_currency'], 'amount' => $destination],
            'observed_fee_reversals' => $observedFeeReversals, 'observed_remittance_reversals' => $reversals,
            'unclassified_return_records' => $reversals, 'actual_total_usd_debit' => null,
            'verified_principal' => null, 'verified_fees' => null, 'actual_refund_usd' => null, 'financial_complete' => false,
            'reason_codes' => ['dynamic_v2_financial_completeness_unverified']];
    }

    private function safeReason(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 256 && trim($value) === $value
            && ! preg_match('/[\x00-\x1F\x7F<>]/', $value) ? $value : null;
    }

    private function billingAmount(array $row, bool $debit): array
    {
        if (($row['debit'] ?? null) !== $debit || ($row['billingCurrencyCode'] ?? null) !== 'USD'
            || ($row['settlementStatus'] ?? null) !== 'Settled') C::refuse('dynamic_wallet_debit_evidence_missing');
        // settlementAuthAmount/effectiveAuthAmount never substitute for billing evidence.
        return ['currency' => 'USD', 'amount' => $this->decimal($row['billingAmount'] ?? null, true)];
    }

    /** Official returned-webhook fields are bank observations, never wallet credit authority. */
    public function returnedWebhook(array $data, array $scope): array
    {
        $fields = [];
        foreach (['finalReturnedAmount', 'billingAmount', 'billingCurrency', 'transactionAmount', 'transactionCurrency',
            'systemReferenceNumber', 'externalId', 'clientHashId', 'customerHashId', 'walletHashId'] as $field) {
            $fields[$field] = $data[$field] ?? null;
        }
        foreach (['finalReturnedAmount', 'billingAmount', 'transactionAmount'] as $field) {
            $value = $fields[$field];
            if ($value === null) continue; // Older N1 deliveries may omit optional evidence.
            if (! is_string($value) || strlen($value) > 64
                || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1) {
                C::refuse('dynamic_return_observation_amount_invalid');
            }
        }
        foreach (['billingCurrency' => $scope['source_currency'], 'transactionCurrency' => $scope['destination_currency']] as $field => $currency) {
            if ($fields[$field] !== null && $fields[$field] !== $currency) C::refuse('dynamic_webhook_scope_unverified');
        }
        return ['version' => 'nium-returned-webhook-observation-v1', 'provider_status' => 'RETURNED',
            'fields' => $fields, 'wallet_credit_authorized' => false];
    }

    /** Map only GET credits against the immutable debit already posted by V2 accounting. */
    public function creditsForSettlement(array $binding, array $projection, array $original): array
    {
        $reference = $binding['provider_reference'];
        $principal = $original['principal'] ?? null;
        if (($original['complete'] ?? null) !== true || ! is_array($principal)
            || ($principal['id'] ?? null) !== ($projection['remittance_authorization_code'] ?? $reference)
            || ($principal['original_reference'] ?? null) !== $reference
            || ($principal['direction'] ?? null) !== 'DEBIT' || ($principal['currency'] ?? null) !== 'USD'
            || ! BigDecimal::of($projection['observed_remittance_debit']['amount'])->isEqualTo($principal['amount'])
            || ($original['destination']['currency'] ?? null) !== $projection['observed_destination']['currency']
            || ! BigDecimal::of($projection['observed_destination']['amount'])->isEqualTo($original['destination']['amount'])) {
            C::refuse('dynamic_v2_settled_debit_conflict');
        }
        $fees = array_column($original['fees'], null, 'id');
        foreach ($projection['observed_fee_debits'] as $fee) {
            $posted = $fees[$fee['observed_reference']] ?? null;
            if ($posted === null || ($posted['original_reference'] ?? null) !== $reference
                || ($posted['currency'] ?? null) !== 'USD' || ($posted['direction'] ?? null) !== 'DEBIT'
                || ! BigDecimal::of($fee['movement']['amount'])->isEqualTo($posted['amount'])) {
                C::refuse('dynamic_v2_settled_debit_conflict');
            }
        }
        $credits = $projection['observed_remittance_reversals'];
        foreach ($projection['observed_fee_reversals'] as $credit) {
            // A fee credit must identify an actual fee in the original settlement.
            // Direct-to-remittance fee links remain observations, not inferred allocations.
            if ($credit['link_kind'] === 'FEE_DEBIT_RECORD' && isset($fees[$credit['original_authorization_code']])) $credits[] = $credit;
        }
        return array_map(static fn (array $credit): array => ['id' => $credit['observed_reference'],
            'original_reference' => $reference, 'direction' => 'CREDIT', 'currency' => 'USD',
            'amount' => $credit['movement']['amount']], $credits);
    }

    private function amount(array $row, bool $debit): array
    {
        if (($row['debit'] ?? null) !== $debit || ($row['authCurrencyCode'] ?? null) !== 'USD'
            || ($row['settlementStatus'] ?? null) !== 'Settled') C::refuse('dynamic_wallet_debit_evidence_missing');
        return ['currency' => 'USD', 'amount' => $this->decimal($row['settlementAuthAmount'] ?? null, ! $debit)];
    }

    private function decimal(mixed $amount, bool $positive): string
    {
        if (! is_string($amount) || strlen($amount) > 64
            || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $amount) !== 1) C::refuse('dynamic_v2_financial_amount_invalid');
        C::decimal($amount, $positive);
        DynamicReservationLedger::storage($amount, $positive);
        return $amount; // Exact provider token, including trailing decimals.
    }
}
