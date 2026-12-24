<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\ApiRequestLog;
use App\Models\Beneficiary;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumBeneficiaryService;
use RuntimeException;
use Illuminate\Support\Facades\DB;

/** Checks original authenticated registration bytes, not editable provider_verified flags. */
final class DynamicRegisteredAccountEvidence
{
    public function __construct(private readonly NiumBeneficiaryService $beneficiaries,
        private readonly DynamicBeneficiaryDetailsEvidence $details) {}

    public function inspect(Beneficiary $beneficiary, UserProviderAccount $account, array $quoteBinding, bool $refresh = false, ?array $retainedDetails = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        $captured = null;
        return $this->evaluate($beneficiary, $account, $quoteBinding, $refresh, $retainedDetails, false, $captured, $budget);
    }

    /** Capture at the first binding evaluation, never by a later shared-slot reread. */
    public function capture(Beneficiary $beneficiary, UserProviderAccount $account, array $binding, ?DynamicAcquisitionBudget $budget = null): DynamicFinancialV2BeneficiaryObservation
    {
        OwnerFirst::outside();
        $credential = DynamicFinancialV2BeneficiaryObservation::credentialScope();
        $details = null;
        $registration = $this->evaluate($beneficiary, $account, $binding, true, null, true, $details, $budget);
        if ($registration['reason_codes'] !== []) throw new RuntimeException($registration['reason_codes'][0]);
        $observation = new DynamicFinancialV2BeneficiaryObservation($registration, $details, $credential);
        $observation->withinCredentialScope(static fn () => null);
        return $observation;
    }

    private function evaluate(Beneficiary $beneficiary, UserProviderAccount $account, array $quoteBinding,
        bool $refresh, ?array $retainedDetails, bool $capture, ?array &$captured, ?DynamicAcquisitionBudget $budget = null): array
    {
        if (DB::transactionLevel() > 0) OwnerFirst::current([$account->user_id, $beneficiary->user_id]);
        $log = ApiRequestLog::query()->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->findOrFail($quoteBinding['registration_log_id']);
        $exchange = $log->niumExchangeEvidence()->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        if ($log->user_id !== $beneficiary->user_id || $log->provider_id !== $beneficiary->provider_id
            || ! $log->is_success || $exchange === null || ! $exchange->response_received
            || $log->client_hash_id !== $quoteBinding['client']
            || hash('sha256', $exchange->raw_request_body) !== $quoteBinding['registration_request_sha256']
            || hash('sha256', $exchange->raw_response_body) !== $quoteBinding['registration_response_sha256']) {
            throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        }
        $registered = ExactProviderJson::decode($exchange->raw_request_body);
        $envelope = ExactProviderJson::decode($exchange->raw_response_body);
        $response = $envelope;
        if (array_key_exists('data', $envelope)) {
            if (! is_array($envelope['data']) || array_is_list($envelope['data'])) {
                throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
            }
            $response = $envelope['data'];
        }
        if (($response['beneficiaryHashId'] ?? null) !== $beneficiary->external_beneficiary_id
            || (array_key_exists('beneficiaryHashId', $envelope)
                && $envelope['beneficiaryHashId'] !== $beneficiary->external_beneficiary_id)) {
            throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        }
        $current = $this->beneficiaries->receivingAccountBinding($beneficiary);
        // Normalize serialization only, including numeric tokens. Never normalize
        // account identifiers, leading zeroes, names or routing values.
        $current = ExactProviderJson::decode(json_encode($current, JSON_THROW_ON_ERROR));
        $payloadMatches = self::canonical($registered) === self::canonical($current);
        $scopeMatches = true;
        foreach ([$envelope, $response] as $echo) {
            foreach (['clientHashId' => $quoteBinding['client'], 'customerHashId' => $account->external_customer_id] as $field => $expected) {
                if (array_key_exists($field, $echo) && $echo[$field] !== $expected) $scopeMatches = false;
            }
        }
        $customerBound = $scopeMatches && ($response['customerHashId'] ?? null) === $account->external_customer_id;
        $details = null;
        // Never use a GET to overrule an explicit contradictory/null registration
        // echo. The fallback is only for old successful registrations without it.
        if ($payloadMatches && $scopeMatches && ! array_key_exists('customerHashId', $response)) {
            try {
                $registeredDetails = json_decode($exchange->raw_request_body, true, 64, JSON_THROW_ON_ERROR);
                $details = $retainedDetails === null
                    ? $this->details->snapshot($beneficiary, $account, $quoteBinding, $registeredDetails, $refresh, $budget)
                    : $this->details->retained($beneficiary, $account, $quoteBinding, $registeredDetails, $retainedDetails);
                $customerBound = ! isset($quoteBinding['beneficiary_customer_binding_sha256'])
                    || hash_equals($quoteBinding['beneficiary_customer_binding_sha256'], $details['binding_sha256']);
            } catch (\Throwable $failure) {
                if ($capture) throw $failure; // Preserve the internal cause for safe stage diagnostics.
                // Safe categories only; never log provider bodies, bank details, credential hashes or keys.
                try { \Illuminate\Support\Facades\Log::notice('Dynamic beneficiary evidence refused.', [
                    'category' => in_array($failure->getMessage(), ['dynamic_beneficiary_evidence_expired',
                        'dynamic_beneficiary_evidence_missing', 'dynamic_beneficiary_evidence_scope_changed',
                        'dynamic_beneficiary_evidence_integrity_failure'], true) ? $failure->getMessage() : 'dynamic_beneficiary_evidence_invalid']);
                } catch (\Throwable) {}
                $customerBound = false;
            }
        }
        if ($capture && $customerBound) $captured = $details;
        return ['current_record_sha256' => DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $quoteBinding),
            'legal_entity' => $registered['clientLegalEntity'] ?? null,
            'registered_request_sha256' => $exchange->request_body_sha256,
            'registered_response_sha256' => $exchange->response_body_sha256,
            'payload_matches' => $payloadMatches, 'customer_scope_confirmed' => $customerBound,
            ...($details !== null && $customerBound ? ['customer_binding_sha256' => $details['binding_sha256']] : []),
            // Observation metadata is opt-in through the retained V2 path; default/V1 projections stay byte-compatible.
            ...($details !== null && $customerBound && ($retainedDetails !== null || $capture)
                ? ['details_observation' => DynamicBeneficiaryDetailsEvidence::observation($details)] : []),
            'reason_codes' => [...($payloadMatches ? [] : ['dynamic_registered_account_payload_changed']),
                ...($customerBound ? [] : ['dynamic_registered_account_customer_scope_unavailable'])]];
    }

    /** Read-only under locks. The raw provider response stays in sealed internal evidence. */
    public function bindingObservation(Beneficiary $beneficiary, UserProviderAccount $account, array $binding): ?array
    {
        if (! isset($binding['beneficiary_customer_binding_sha256'])) return null;
        $result = $this->inspect($beneficiary, $account, $binding);
        if ($result['reason_codes'] !== []) throw new RuntimeException($result['reason_codes'][0]);
        $exchange = ApiRequestLog::query()->findOrFail($binding['registration_log_id'])->niumExchangeEvidence;
        $snapshot = $this->details->snapshot($beneficiary, $account, $binding,
            json_decode($exchange->raw_request_body, true, 64, JSON_THROW_ON_ERROR));
        if (! hash_equals($binding['beneficiary_customer_binding_sha256'], $snapshot['binding_sha256'])) {
            throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable');
        }
        return $snapshot;
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(static fn ($item) => is_array($item) ? self::canonical($item) : $item, $value);
    }
}
