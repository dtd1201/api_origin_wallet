<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};
use Illuminate\Database\Query\Builder;

/** Shared correlation decisions. Observation compatibility never supplies financial order authority. */
final class DynamicTransactionCorrelation
{
    public const POLICY = 'dynamic-transaction-correlation-v2';

    public static function orderMatches(array $row, string $reference): bool
    {
        return ($row['systemReferenceNumber'] ?? null) === $reference;
    }

    /** Financial adapter only; read-model association alone never establishes this match. */
    public static function billingOrderMatches(array $binding, array $row): bool
    {
        $decision = self::assess($binding, $row);
        if ($decision['financial_order_correlated']) return true;

        // The authenticated POST binds the saved order reference to the exact outbound request.
        // The observed wallet dialect corroborates that pair with its authCode AND STAN.
        // This is a compound match, not a universal order/auth alias or externalId-only fallback.
        if ($decision['reference_state'] !== 'absent' || array_key_exists('system_reference_number', $row)
            || ! $decision['observation_correlated']
            || ! $decision['read_model_associated'] || ($binding['outbound_request_verified'] ?? false) !== true
            || $decision['movement_id'] !== $binding['provider_reference']
            || ($row['systemTraceAuditNumber'] ?? null) !== $binding['provider_reference']) return false;
        foreach (['tradeOrderId', 'clientReferenceNumber'] as $field) {
            if (array_key_exists($field, $row['labels']) && $row['labels'][$field] !== $binding['operation_key']) return false;
        }
        return true;
    }

    public static function verified(NiumDynamicIntent $intent, array $row, string $reference): bool
    {
        $binding = self::forIntent($intent, $intent->outbox);
        return $binding['provider_reference'] === $reference && self::assess($binding, $row)['financial_order_correlated'];
    }

    /** Ephemeral projection only. Never add keys to immutable financial receipt/consent binding. */
    public static function forIntent(NiumDynamicIntent $intent, NiumDynamicPayoutOutbox $outbox): array
    {
        $binding = ['scope' => DynamicFinancialExecutionV2Request::scope($intent),
            'provider_reference' => $outbox->provider_reference, 'operation_key' => $outbox->operation_key,
            'outbound_request_verified' => false, 'outbound_external_id' => null, 'outbound_request_sha256' => null];
        try {
            // Existing guard verifies V2 graph, exact saved bytes/hash, and regenerated immutable wire request.
            DynamicFinancialV2EvidenceIssuer::binding($intent, $outbox);
            $request = ExactProviderJson::decode($outbox->request_json);
            if (($request['externalId'] ?? null) !== $outbox->operation_key
                || ($request['payout']['tradeOrderID'] ?? null) !== $outbox->operation_key) return $binding;
            $binding['outbound_request_verified'] = true;
            $binding['outbound_external_id'] = $request['externalId'];
            $binding['outbound_request_sha256'] = $outbox->request_sha256;
        } catch (\Throwable) {
            // Mapping of an independent observation is possible; order/status promotion is not.
        }
        return $binding;
    }

    public static function movementId(array $row): ?string
    {
        $id = $row['authCode'] ?? null;
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id) === 1 ? $id : null;
    }

    public static function movementCounts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? self::movementId($row) : null;
            if ($id !== null) $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        return $counts;
    }

    public static function scopeMatches(array $row, array $scope): bool
    {
        foreach (['clientHashId' => 'client', 'customerHashId' => 'customer', 'walletHashId' => 'wallet'] as $field => $key) {
            if (! is_string($scope[$key] ?? null) || ($row[$field] ?? null) !== $scope[$key]) return false;
        }
        return true;
    }

    public static function candidate(array $binding, array $row): bool
    {
        $reference = $binding['provider_reference'] ?? null;
        return is_string($reference) && ($reference === ($row['systemReferenceNumber'] ?? null)
            || $reference === ($row['authCode'] ?? null)
            || (is_string($row['externalId'] ?? null) && $row['externalId'] === ($binding['operation_key'] ?? null)));
    }

    public static function remittanceCandidate(array $binding, array $row): bool
    {
        return in_array($row['transactionType'] ?? null, ['Remittance_Debit', 'Remittance_Debit_External'], true)
            && self::candidate($binding, $row);
    }

    /** Supplied conflicting values must never be hidden by an absent-field fallback. */
    public static function contradictory(array $binding, array $row): bool
    {
        $s = $binding['scope'];
        foreach (['clientHashId' => 'client', 'customerHashId' => 'customer', 'walletHashId' => 'wallet'] as $field => $key) {
            if (array_key_exists($field, $row) && $row[$field] !== ($s[$key] ?? null)) return true;
        }
        if (array_key_exists('systemReferenceNumber', $row) && ! self::orderMatches($row, (string) ($binding['provider_reference'] ?? ''))) return true;
        if (isset($row['labels']) && ! is_array($row['labels'])) return true;
        if (is_array($row['labels'] ?? null) && array_key_exists('beneficiaryId', $row['labels'])
            && $row['labels']['beneficiaryId'] !== ($s['receiving_account_id'] ?? null)) return true;
        if (array_key_exists('beneficiaryId', $row) && $row['beneficiaryId'] !== ($s['receiving_account_id'] ?? null)) return true;
        if (isset($row['externalId']) && $row['externalId'] !== ($binding['operation_key'] ?? null)) return true;
        return false;
    }

    /** Pure decision over an authenticated caller's binding. No amount/status can upgrade its authority. */
    public static function assess(array $binding, array $row, int $movementCount = 1): array
    {
        $state = ! array_key_exists('systemReferenceNumber', $row) ? 'absent'
            : ($row['systemReferenceNumber'] === null ? 'null' : 'value');
        $result = ['policy' => self::POLICY, 'reference_state' => $state, 'movement_id' => self::movementId($row),
            'observation_correlated' => false, 'financial_order_correlated' => false,
            'read_model_associated' => false, 'association_basis' => null,
            'basis' => null, 'reason' => 'dynamic_v2_recovery_unresolved'];
        if ($movementCount !== 1 || $result['movement_id'] === null || self::contradictory($binding, $row)) {
            return [...$result, 'reason' => 'dynamic_v2_recovery_correlation_mismatch'];
        }
        $s = $binding['scope']; $reference = $binding['provider_reference'] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) !== 1
            || ! self::scopeMatches($row, $s) || ! is_array($row['labels'] ?? null)
            || ($row['labels']['beneficiaryId'] ?? null) !== ($s['receiving_account_id'] ?? null)
            || ! in_array($row['transactionType'] ?? null, ['Remittance_Debit', 'Remittance_Debit_External'], true)
            || (array_key_exists('debit', $row) && $row['debit'] !== true)
            || (array_key_exists('outbound_request_verified', $binding) && $binding['outbound_request_verified'] !== true)) return $result;
        $billing = array_key_exists('billingAmount', $row) || array_key_exists('billingCurrencyCode', $row);
        $outboundVerified = ($binding['outbound_request_verified'] ?? false) === true && ($row['debit'] ?? null) === true;
        $exactExternal = $outboundVerified && is_string($row['externalId'] ?? null)
            && $row['externalId'] === ($binding['outbound_external_id'] ?? null)
            && $row['externalId'] === ($binding['operation_key'] ?? null);
        if (self::orderMatches($row, $reference)) {
            return [...$result, 'observation_correlated' => true, 'financial_order_correlated' => ($row['debit'] ?? null) === true,
                'read_model_associated' => $outboundVerified,
                'association_basis' => $outboundVerified ? 'SYSTEM_REFERENCE_NUMBER' : null,
                'basis' => 'SYSTEM_REFERENCE_NUMBER', 'reason' => null];
        }
        // Association is a read-only identity decision, independent of financial order authority.
        // It does not require authCode or STAN to equal an order reference.
        if ($state === 'absent' && $billing && $exactExternal) {
            $result = [...$result, 'read_model_associated' => true, 'association_basis' => 'IMMUTABLE_EXTERNAL_ID'];
        }
        if ($state !== 'absent' || $result['movement_id'] !== $reference) return $result;
        if ($billing) {
            // Supported status observation only: exact outbound externalId AND complete scoped binding.
            // Neither authCode==RT nor STAN==RT alone establishes an order alias for financial use.
            if (($binding['outbound_request_verified'] ?? false) !== true || ($row['debit'] ?? null) !== true
                || ! is_string($row['externalId'] ?? null) || $row['externalId'] !== ($binding['outbound_external_id'] ?? null)) return $result;
            return [...$result, 'observation_correlated' => true, 'basis' => 'EXACT_OUTBOUND_STATUS_OBSERVATION',
                'reason' => 'dynamic_v2_billing_order_contract_unverified'];
        }
        // Preserve established status-only historical compatibility; this does not admit billing settlement.
        return [...$result, 'observation_correlated' => true, 'basis' => 'HISTORICAL_STATUS_OBSERVATION', 'reason' => null];
    }

    /** Only ingestion's verified, owner-scoped marker can suppress a provider row in the unified read feed. */
    public static function excludeLinked(Builder $query, string $table = 'transactions'): void
    {
        $query->whereNotExists(function (Builder $q) use ($table): void {
            $q->selectRaw('1')->from('nium_dynamic_intents as di')
                ->join('nium_dynamic_payout_outbox as po', 'po.intent_id', '=', 'di.id')
                ->where('di.execution_contract_version', 2)
                ->whereColumn('po.id', 'di.financial_outbox_id')->whereColumn('po.reservation_id', 'di.financial_reservation_id')
                ->where('po.attempts', 1)->whereNotNull('po.submission_started_at')
                ->whereColumn('di.user_id', $table.'.user_id')->whereColumn('di.provider_id', $table.'.provider_id')
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,verified_intent_id}' = di.id::text")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,provider_reference}' = po.provider_reference")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,wallet}' = di.source_wallet")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,customer}' = di.customer")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,client}' = di.confirmed_terms #>> '{financial_authority,terms,scope,client}'")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,receiving_account_id}' = di.confirmed_terms #>> '{financial_authority,terms,scope,receiving_account_id}'")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,operation_key}' = po.operation_key::text")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,request_sha256}' = po.request_sha256")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,outbound_external_id}' = po.operation_key::text")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,movement_id}' = {$table}.external_transaction_id")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,version}' = 'dynamic-wallet-billing-v1'")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,correlation,policy}' = 'dynamic-transaction-correlation-v2'")
                ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,correlation,read_model_associated}' = 'true'")
                ->where(function (Builder $basis) use ($table): void {
                    $basis->where(function (Builder $strict) use ($table): void {
                        $strict->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,correlation,association_basis}' = 'SYSTEM_REFERENCE_NUMBER'")
                            ->whereRaw("{$table}.raw_data ->> 'system_reference_number' = po.provider_reference");
                    })->orWhere(function (Builder $external) use ($table): void {
                        $external->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,correlation,association_basis}' = 'IMMUTABLE_EXTERNAL_ID'")
                            ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,correlation,reference_state}' = 'absent'")
                            ->whereRaw("{$table}.raw_data #>> '{dynamic_wallet_mapping,observed_external_id}' = po.operation_key::text");
                    });
                });
        });
    }
}
