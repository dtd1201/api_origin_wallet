<?php

namespace App\Services\Nium;

use App\Models\ApiRequestLog;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\BeneficiaryOperation;
use App\Models\IntegrationProvider;
use App\Models\UserProviderAccount;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use DateTimeImmutable;
use Throwable;

/** Read-only legacy evidence verification; new reservations live in encrypted operation receipts. */
final class NiumBeneficiaryCreateIdentity
{
    public function snapshot(Beneficiary $beneficiary, ?array $payload = null): array
    {
        $scope = $this->scope($beneficiary->user_id, $beneficiary->provider_id);
        try {
            $payload ??= app(NiumBeneficiaryService::class)->receivingAccountBinding($beneficiary);
            $identity = NiumReceivingAccountIdentity::fromPayload($payload);
        } catch (Throwable) {
            // Preflight may still infer a routing type; reserve UNKNOWN until the
            // validated effective payload is supplied at mutation authorization.
            $identity = null;
        }
        return ['version' => 1, 'scope' => $scope, 'account' => $identity,
            'conflict_token' => NiumReceivingAccountIdentity::conflictToken($payload['beneficiaryAccountNumber'] ?? null),
            'payload_sha256' => isset($payload) ? $this->payloadHash($payload) : null];
    }

    public function bind(array $snapshot, BeneficiaryOperation $operation): array
    {
        return [...$snapshot, 'binding' => $operation->only([
            'id', 'user_id', 'provider_id', 'beneficiary_id', 'generation', 'request_id', 'request_hash', 'baseline_hash',
        ])];
    }

    public function independent(array $candidate, BeneficiaryOperation $operation): bool
    {
        $original = $this->original($operation);
        return $candidate['scope'] !== null && ($original['scope'] ?? null) === $candidate['scope']
            && NiumReceivingAccountIdentity::relation($candidate['account'], $original['account'] ?? null) === 'independent_account';
    }

    /** Read-only comparison. UNKNOWN remains UNKNOWN under the request-scoped policy. */
    public function assessment(array $candidate, BeneficiaryOperation $operation): array
    {
        $original = $this->original($operation);
        $verified = $original !== null && ($original['scope'] ?? null) === ($candidate['scope'] ?? null);
        $relation = $verified ? NiumReceivingAccountIdentity::relation($candidate['account'], $original['account'] ?? null) : 'unknown';
        $conflict = $relation === 'same_account';
        // Mutable old rows may support a conservative DENIAL, never independence.
        $old = $original['account'] ?? null;
        $fallback = null;
        if ($old === null) {
            $row = Beneficiary::query()->whereKey($operation->beneficiary_id)
                ->where('user_id', $operation->user_id)->where('provider_id', $operation->provider_id)->first();
            if ($row !== null) {
                $fallback = $this->snapshot($row);
                $old = $fallback['account'];
            }
        }
        $leftToken = $candidate['conflict_token'] ?? $candidate['account']['account'] ?? null;
        $oldToken = $original['conflict_token'] ?? $original['account']['account'] ?? $fallback['conflict_token'] ?? null;
        if ($leftToken !== null && $oldToken !== null) $conflict = $conflict || $leftToken === $oldToken;
        $left = $candidate['account'] ?? null;
        if ($left !== null && $old !== null) {
            $conflict = $conflict || $left['account'] === $old['account'];
            if ($left['type'] === 'account_number' && $old['type'] === 'account_number') {
                $conflict = $conflict || ltrim($left['account'], '0') === ltrim($old['account'], '0');
            }
            if ($left['type'] !== $old['type'] && ($left['routing']['SWIFT'] ?? null) !== null
                && ($left['routing']['SWIFT'] ?? null) === ($old['routing']['SWIFT'] ?? null)) {
                $iban = $left['type'] === 'iban' ? $left : $old;
                $domestic = $left['type'] === 'account_number' ? $left : $old;
                $conflict = $conflict || $domestic['account'] === substr($iban['account'], 4);
            }
        }
        $hash = $original['authorized_payload_sha256'] ?? $original['payload_sha256'] ?? $fallback['payload_sha256'] ?? null;
        return ['relation' => $relation, 'verified_original' => $verified, 'known_account_conflict' => $conflict,
            'exact_provider_request' => is_string($hash) && is_string($candidate['payload_sha256'] ?? null)
                && hash_equals($hash, $candidate['payload_sha256'])];
    }

    public function payloadHash(array $payload): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) ksort($value);
            foreach ($value as &$item) if (is_array($item)) $item = $sort($item);
            return $value;
        };
        return hash('sha256', json_encode($sort($payload), JSON_THROW_ON_ERROR));
    }

    private function original(BeneficiaryOperation $operation): ?array
    {
        try {
            if ((string) $operation->active_beneficiary_id !== (string) $operation->beneficiary_id
                || (int) BeneficiaryOperation::query()->where('beneficiary_id', $operation->beneficiary_id)->max('generation') !== (int) $operation->generation) return null;
            $receipt = $operation->receipt ?? [];
            if (array_key_exists('create_identity', $receipt)) {
                $original = $receipt['create_identity'];
                if (! is_array($original) || ($original['version'] ?? null) !== 1) return null;
                $expected = $operation->only(['id', 'user_id', 'provider_id', 'beneficiary_id', 'generation', 'request_id', 'request_hash', 'baseline_hash']);
                $expected['baseline_hash'] = $receipt['claim_baseline_hash'] ?? $operation->baseline_hash;
                foreach ($expected as $field => $value) {
                    if (! is_scalar($original['binding'][$field] ?? null)
                        || (string) $original['binding'][$field] !== (string) $value) return null;
                }
                if (! empty($operation->dispatch_steps['create'])
                    && (! is_string($original['authorized_payload_sha256'] ?? null)
                        || ! preg_match('/^[a-f0-9]{64}$/D', $original['authorized_payload_sha256']))) return null;
            } else {
                $original = $this->legacy($operation)['identity'];
            }
            return $original;
        } catch (Throwable) {
            // Missing/decryption-invalid/conflicting evidence never becomes permission.
            return null;
        }
    }

    private function scope(int $userId, int $providerId): ?array
    {
        // Match the Nium adapter's latest-account selection. The actual customer
        // is also pinned and checked at mutation authorization before transport.
        $account = UserProviderAccount::query()->where('user_id', $userId)->where('provider_id', $providerId)->latest('id')->first();
        $client = (string) config('services.nium.client_id', '');
        $origin = rtrim((string) config('services.nium.base_url', ''), '/');
        if ($account === null || ! is_string($account->external_customer_id) || trim($account->external_customer_id) === ''
            || $account->customer_id_verified_at === null || $client === '' || $origin === '') return null;
        return ['user_id' => $userId, 'provider_id' => $providerId, 'provider_account_id' => $account->id,
            'client' => $client, 'customer' => $account->external_customer_id, 'origin' => $origin,
            'customer_verified_at' => $account->customer_id_verified_at->toISOString()];
    }

    /** Safe read-only projection; shares the exact verifier used by admission. */
    public function inspectLegacy(BeneficiaryOperation $operation, array $expected = []): array
    {
        try {
            $result = $this->legacy($operation, $expected);
            return ['status' => $result['identity'] === null ? 'FAIL' : 'PASS', 'reason' => $result['reason']];
        } catch (Throwable) {
            // Do not expose decrypted values, SQL bindings or exception messages.
            return ['status' => 'FAIL', 'reason' => 'EVIDENCE_UNREADABLE'];
        }
    }

    private function unavailable(string $reason): array
    {
        return ['identity' => null, 'reason' => $reason];
    }

    private function legacy(BeneficiaryOperation $operation, array $expected = []): array
    {
        foreach (['id', 'user_id', 'provider_id', 'beneficiary_id', 'generation', 'request_id', 'state'] as $field) {
            if (array_key_exists($field, $expected) && (string) $operation->{$field} !== (string) $expected[$field]) {
                return $this->unavailable('INCIDENT_BINDING_MISMATCH');
            }
        }
        if (array_key_exists('create_identity', $operation->receipt ?? [])) return $this->unavailable('NOT_LEGACY');
        if (! in_array($operation->state, ['running', 'ambiguous', 'result_recorded'], true)
            || ! in_array($operation->action, ['create', 'update'], true)
            || (string) $operation->active_beneficiary_id !== (string) $operation->beneficiary_id
            || (int) BeneficiaryOperation::query()->where('beneficiary_id', $operation->beneficiary_id)->max('generation') !== (int) $operation->generation
            || ! Beneficiary::query()->whereKey($operation->beneficiary_id)->where('user_id', $operation->user_id)
                ->where('provider_id', $operation->provider_id)->exists()
            || ! IntegrationProvider::query()->whereKey($operation->provider_id)->where('code', 'nium')->exists()) {
            return $this->unavailable('OPERATION_BINDING_INVALID');
        }
        if (empty($operation->dispatch_steps['create'])) return $this->unavailable('CREATE_NOT_AUTHORIZED');
        $scope = $this->scope($operation->user_id, $operation->provider_id);
        if ($scope === null) return $this->unavailable('CUSTOMER_SCOPE_UNVERIFIABLE');
        $account = UserProviderAccount::query()->find($scope['provider_account_id']);
        if (isset($expected['provider_account_id']) && (string) $account?->id !== (string) $expected['provider_account_id']) {
            return $this->unavailable('PROVIDER_ACCOUNT_BINDING_INVALID');
        }
        $bindingFailure = $this->historicalCustomerBinding($account, $operation);
        if ($bindingFailure !== null) return $this->unavailable($bindingFailure);
        $logs = ApiRequestLog::query()->where('user_id', $operation->user_id)->where('provider_id', $operation->provider_id)
            ->where('external_reference', (string) $operation->beneficiary_id)->where('operation', 'beneficiary_create')
            ->where('request_method', 'POST')->where('request_headers->x-request-id', $operation->request_id)->get();
        if ($logs->count() !== 1) return $this->unavailable('ORIGINAL_REQUEST_NOT_UNIQUE');
        $log = $logs->first();
        $exchange = $log->niumExchangeEvidence;
        if ((isset($expected['api_request_log_id']) && (string) $log->id !== (string) $expected['api_request_log_id'])
            || (isset($expected['evidence_id']) && (string) $exchange?->id !== (string) $expected['evidence_id'])) {
            return $this->unavailable('INCIDENT_BINDING_MISMATCH');
        }
        if ($log->client_hash_id !== $scope['client'] || $log->request_started_at === null
            || $log->request_started_at->lessThan($operation->created_at)
            || $log->request_started_at->lessThan($scope['customer_verified_at'])
            || ! str_starts_with($log->request_url, $scope['origin'].'/')
            || ! str_ends_with((string) parse_url($log->request_url, PHP_URL_PATH), '/beneficiaries')) {
            return $this->unavailable('REQUEST_SCOPE_MISMATCH');
        }
        if ($exchange === null || $exchange->capture_version !== 1 || $exchange->request_method !== 'POST'
            || $exchange->request_url !== $log->request_url || ! is_string($exchange->raw_request_body)
            || $exchange->request_byte_length !== strlen($exchange->raw_request_body)
            || ! is_string($exchange->request_body_sha256)
            || ! hash_equals($exchange->request_body_sha256, hash('sha256', $exchange->raw_request_body))) {
            return $this->unavailable('REQUEST_CAPTURE_INVALID');
        }
        $headers = $exchange->request_headers;
        if (($headers['x-request-id'] ?? null) !== [$operation->request_id]
            || ! is_string($exchange->request_headers_sha256)
            || ! hash_equals($exchange->request_headers_sha256, hash('sha256', json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))) {
            return $this->unavailable('REQUEST_HEADERS_INVALID');
        }
        try {
            $payload = ExactProviderJson::decode($exchange->raw_request_body);
            $typed = json_decode($exchange->raw_request_body, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->unavailable('REQUEST_JSON_INVALID');
        }
        // Account identifiers must have been JSON strings, never number-token casts.
        if (! is_string($typed['beneficiaryAccountNumber'] ?? null)) return $this->unavailable('RECEIVING_IDENTITY_UNSUPPORTED');
        foreach (['routingCodeType1', 'routingCodeValue1', 'routingCodeType2', 'routingCodeValue2', 'beneficiaryBankCode'] as $field) {
            if (array_key_exists($field, $typed) && ! is_string($typed[$field])) return $this->unavailable('RECEIVING_IDENTITY_UNSUPPORTED');
        }
        $identity = NiumReceivingAccountIdentity::fromPayload($payload);
        if ($identity === null) return $this->unavailable('RECEIVING_IDENTITY_UNSUPPORTED');
        return ['identity' => ['version' => 1, 'scope' => $scope, 'account' => $identity,
            'payload_sha256' => $this->payloadHash($payload)], 'reason' => 'LEGACY_IDENTITY_VERIFIED'];
    }

    /** Existing account-specific state audits attest the customer verification epoch.
     * Ordinary synchronization changes updated_at, but preserves this epoch/identity.
     * No row is updated, and current ID presence alone is never historical proof.
     */
    private function historicalCustomerBinding(?UserProviderAccount $account, BeneficiaryOperation $operation): ?string
    {
        if ($account === null || (string) $account->user_id !== (string) $operation->user_id
            || (string) $account->provider_id !== (string) $operation->provider_id
            || $account->created_at === null || $account->created_at->greaterThan($operation->created_at)) {
            return 'PROVIDER_ACCOUNT_BINDING_INVALID';
        }
        if ($account->customer_id_verified_at === null || $account->customer_id_verified_at->greaterThan($operation->created_at)
            || $account->security_conflict_at !== null || filled($account->security_conflict_reason)) {
            return 'CUSTOMER_HISTORY_CONFLICT';
        }
        $fingerprint = substr(hash('sha256', trim($account->external_customer_id)), 0, 16);
        $audits = AuditLog::query()->where('entity_type', 'user_provider_account')->where('entity_id', (string) $account->id)
            ->where('action', 'like', 'provider_account.%')->orderBy('created_at')->orderBy('id')->get();
        $anchor = null;
        foreach ($audits as $index => $audit) {
            $state = $audit->new_data;
            if ($audit->action === 'provider_account.nium_state_changed'
                && (string) $audit->user_id === (string) $account->user_id
                && $audit->created_at !== null && $audit->created_at->lessThanOrEqualTo($operation->created_at)
                && $audit->created_at->greaterThanOrEqualTo($account->created_at)
                && $audit->created_at->greaterThanOrEqualTo($account->customer_id_verified_at)
                && is_array($state) && ($state['external_customer_id_fingerprint'] ?? null) === $fingerprint
                && $this->sameVerifiedAt($state['customer_id_verified_at'] ?? null, $account)
                && in_array($state['source'] ?? null, [
                    'nium_v5_customer_create_response', 'nium_v5_customer_get_response',
                    'nium_v5_customer_list_response', 'nium_v5_duplicate_external_id_recovery',
                    'nium_webhook_notification:customer_status_webhook',
                    'nium_webhook_notification:customer_entity_kyc_status',
                    'nium_webhook_notification:customer_compliance_status',
                    'nium_webhook_notification:customer_odd_status_webhook',
                    'nium_webhook_notification:card_customer_registration_webhook',
                ], true)) {
                $anchor = $index;
                break;
            }
        }
        if ($anchor === null) return 'HISTORICAL_CUSTOMER_BINDING_MISSING';
        foreach ($audits->slice($anchor) as $index => $audit) {
            if ((string) $audit->user_id !== (string) $account->user_id) return 'PROVIDER_ACCOUNT_BINDING_INVALID';
            // This ordinary failure audit has no identity projection and changes
            // only backoff metadata. All other unrecognized transitions fail closed.
            if ($audit->action === 'provider_account.nium_scheduled_reconciliation_failed'
                && (string) ($audit->new_data['provider_account_id'] ?? '') === (string) $account->id) continue;
            if (! in_array($audit->action, ['provider_account.nium_state_changed', 'provider_account.nium_reconciliation_failed'], true)) {
                return 'CUSTOMER_HISTORY_CONFLICT';
            }
            foreach (['old_data', 'new_data'] as $side) {
                $state = $audit->{$side};
                if (! is_array($state)) return 'CUSTOMER_HISTORY_CONFLICT';
                // Initial assignment may start from an unverified empty/current ID.
                if ($index === $anchor && $side === 'old_data' && ! isset($state['customer_id_verified_at'])
                    && (! isset($state['external_customer_id_fingerprint']) || $state['external_customer_id_fingerprint'] === $fingerprint)) continue;
                if (($state['external_customer_id_fingerprint'] ?? null) !== $fingerprint
                    || ! $this->sameVerifiedAt($state['customer_id_verified_at'] ?? null, $account)
                    || ($state['security_conflict'] ?? null) !== false || isset($state['security_conflict_at'])) {
                    return 'CUSTOMER_HISTORY_CONFLICT';
                }
            }
        }
        return null;
    }

    private function sameVerifiedAt(mixed $value, UserProviderAccount $account): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) return false;
        try {
            return (new DateTimeImmutable($value))->format('U.u') === $account->customer_id_verified_at->format('U.u');
        } catch (Throwable) {
            return false;
        }
    }
}
