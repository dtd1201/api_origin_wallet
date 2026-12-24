<?php

namespace App\Services\Nium;

use App\Models\{ApiRequestLog, Beneficiary, Transfer, UserProviderAccount};
use App\Services\Nium\DynamicConfirmation\{DynamicBeneficiaryDetailsEvidence, DynamicReceivingAccountBinding, DynamicRegisteredAccountEvidence, ExactProviderJson};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\{Crypt, DB};
use RuntimeException;
use Throwable;

/** Provider-derived Standard admission. No provider mutation or financial authority. */
final class NiumStandardUsdSwiftAdmission
{
    public const KEY = 'standard_usd_swift';
    public const CONTRACT = 'nium-standard-usd-swift-admission-v2';

    public function candidate(Beneficiary $b): bool
    {
        return preg_match('/^[A-Z]{2}$/D', (string) $b->country_code) === 1
            && preg_match('/^[A-Z]{2}$/D', $b->destinationCountry()) === 1
            && $b->currency === 'USD' && $b->payout_method === 'SWIFT'
            && in_array($b->beneficiary_type, ['business', 'company', 'corporate'], true);
    }

    public function projection(Beneficiary $b): array
    {
        try {
            try { $admission = $this->local($b); }
            catch (Throwable $failure) {
                // Selection must be able to prepare missing evidence. A resource
                // rendered inside a transaction remains strictly local.
                foreach (DB::getConnections() as $connection) {
                    if ($connection->transactionLevel() !== 0) throw $failure;
                    foreach ([$connection->getRawPdo(), $connection->getRawReadPdo()] as $pdo) {
                        if ($pdo instanceof \PDO && $pdo->inTransaction()) throw $failure;
                    }
                }
                $admission = $this->prepare($b);
            }
            $allowed = true;
        } catch (Throwable) { $allowed = false; }
        // Permanent business permission has no expiry. Only an actually retained
        // runtime snapshot can supply its projection lifetime; no synthetic date.
        $generic = $allowed && ($admission['contract_version'] ?? null) === self::CONTRACT;
        $expires = $allowed && ! $generic && config('nium_standard_usd_swift.authorization.mode') !== 'PERMANENT_CORRIDOR'
            ? config('nium_standard_usd_swift.authorization.valid_until') : null;
        if ($generic) {
            $context = $admission['provider_context'];
            $expires = (new \DateTimeImmutable($context['fetched_at']))->modify('+'.$context['ttl'].' seconds')->format(DATE_ATOM);
            $schemaExpires = (new \DateTimeImmutable($context['schema']['fetched_at']))->modify('+'.max(1,
                (int) config('services.nium.beneficiary_requirements_cache_seconds', 3600)).' seconds')->format(DATE_ATOM);
            if (new \DateTimeImmutable($schemaExpires) < new \DateTimeImmutable($expires)) $expires = $schemaExpires;
        }
        if ($allowed && isset($admission['customer_details']['expires_at'])
            && ($expires === null || new \DateTimeImmutable($admission['customer_details']['expires_at']) < new \DateTimeImmutable($expires))) {
            $expires = $admission['customer_details']['expires_at'];
        }
        return ['allowed' => $allowed, 'reason' => $allowed ? null : 'standard_usd_swift_admission_unavailable',
            'expires_at' => $expires,
            'authorization_mode' => $allowed ? ($generic ? 'PERMANENT_POPULATION' : config('nium_standard_usd_swift.authorization.mode', 'LEGACY_TEMPORARY')) : null,
            'beneficiary_id' => $b->id, 'provider_id' => $b->provider_id, 'company_country' => $b->country_code,
            'destination_country' => $b->destinationCountry(), 'source_currency' => 'USD', 'destination_currency' => $b->currency,
            'payout_method' => 'SWIFT'];
    }

    /** Local checks only, including when called under the existing owner locks. */
    public function local(Beneficiary $b, ?array $retainedDetails = null, ?array $retainedBinding = null): array
    {
        return $this->evaluate($b, false, $retainedDetails, $retainedBinding);
    }

    /** Explicit preparation before selection/store; never invoked by approval. */
    public function prepare(Beneficiary $b): array
    {
        OwnerFirst::outside();
        $prepared = $this->evaluate($b, true);
        // Recheck account, authorization and registration after any provider GET.
        $current = $this->local($b->fresh(['user', 'provider']), $prepared['customer_details'] ?? null, $prepared);
        if ($current !== $prepared) $this->deny();
        return $current;
    }

    private function evaluate(Beneficiary $b, bool $refresh, ?array $retainedDetails = null, ?array $retainedBinding = null): array
    {
        try {
            if (config('nium_standard_usd_swift.enabled') !== true || ! $this->candidate($b)
                || $b->status !== 'active' || ! filled($b->external_beneficiary_id)
                || $b->provider?->code !== 'nium' || $b->provider?->status !== 'active') $this->deny();
            app(NiumTransferPolicy::class)->assertHkBusinessCustomer($b->user);
            // Reuse the existing Admin approval policy; do not admit amounts
            // which that policy could allow to skip approval.
            if (config('wallet.ledger.enabled', true) !== true
                || config('wallet.transfer_controls.require_admin_approval', true) !== true
                || NiumPayoutFxLockContract::decimal(config('wallet.transfer_controls.approval_threshold_amount', 0)) !== '0') $this->deny();
            $account = UserProviderAccount::query()->where('user_id', $b->user_id)
                ->where('provider_id', $b->provider_id)->latest('id')->firstOrFail();
            if (app(NiumProviderAccountStateService::class)->assertEligible($b->user)->id !== $account->id) $this->deny();
            if ($account->status !== 'active' || strtolower((string) $account->provider_status) !== 'clear'
                || $account->reconciliation_status !== 'reconciled' || $account->security_conflict_at !== null
                || $account->customer_id_verified_at === null || $account->wallet_id_verified_at === null
                || $account->provider_ids_verified_at === null || $account->provider_ids_verified_at->isFuture()
                || $account->customer_id_verified_at->isFuture()
                || $account->wallet_id_verified_at->isFuture()
                || ! filled($account->external_customer_id) || ! filled($account->external_account_id)) $this->deny();
            $scope = $this->scope($b, $account);
            // An old seal always keeps its exact authorization reader, even after activation.
            $generic = $retainedBinding === null ? config('nium_standard_usd_swift.population_enabled') === true
                : ($retainedBinding['contract_version'] ?? null) === self::CONTRACT;
            if (isset($retainedBinding['contract_version']) && $retainedBinding['contract_version'] !== self::CONTRACT) $this->deny();
            $approval = config('nium_standard_usd_swift.'.($generic ? 'population_authorization' : 'authorization'));
            if ($generic) {
                if (config('nium_standard_usd_swift.population_enabled') !== true) $this->deny();
                $this->assertAuthorization($b, $scope, $approval, true);
            } else {
                // Historical permission remains exactly HK company / BH bank.
                if ($b->country_code !== 'HK' || $b->bank_country_code !== 'BH') $this->deny();
                $this->assertAuthorization($b, $scope, $approval);
            }

            $evidence = app(NiumBeneficiaryPayoutMethodResolver::class)->successfulRequestEvidence($b);
            $log = $evidence === null ? null : ApiRequestLog::query()->find($evidence->apiRequestLogId);
            $exchange = $log?->niumExchangeEvidence;
            $path = app(NiumService::class)->path((string) config('services.nium.beneficiary_endpoint'),
                ['client' => $scope['client'], 'customer' => $scope['customer']]);
            $url = $scope['origin'].preg_replace('~/(client|customer)/[^/]+~', '/$1/[REDACTED]', $path);
            if ($exchange === null || $evidence->payoutMethod !== 'SWIFT'
                || $log->created_at->isFuture() || $log->created_at->lessThan($account->customer_id_verified_at)
                || ! $exchange->response_received || $exchange->capture_version !== 1
                || $exchange->request_method !== 'POST' || $exchange->request_url !== $url
                || hash('sha256', $exchange->raw_request_body) !== $exchange->request_body_sha256
                || hash('sha256', $exchange->raw_response_body) !== $exchange->response_body_sha256) $this->deny();
            $request = ExactProviderJson::decode($exchange->raw_request_body);
            if (($request['beneficiaryCountryCode'] ?? null) !== $b->country_code || ($request['destinationCountry'] ?? null) !== $b->destinationCountry()
                || NiumReceivingAccountIdentity::fromPayload($request) === null) $this->deny();
            $context = null;
            if ($generic) {
                $contexts = app(NiumStandardBeneficiaryDataContext::class);
                if (($request['destinationCurrency'] ?? null) !== $b->currency || ($request['payoutMethod'] ?? null) !== 'SWIFT'
                    || ($request['beneficiaryAccountType'] ?? null) !== 'Corporate') $this->deny();
                if ($refresh) {
                    // Reuse authenticated client/customer discovery and the registration schema.
                    // Validate the exact saved registration payload without editing the beneficiary.
                    [$corridor, $schema] = app(NiumBeneficiaryService::class)->requirements($b, standard: true);
                    $schema->assertTrusted(max(1, (int) config('services.nium.beneficiary_requirements_cache_seconds', 3600)));
                    app(NiumBeneficiaryPreflightValidator::class)->validate(
                        [...json_decode($exchange->raw_request_body, true, 64, JSON_THROW_ON_ERROR),
                            'customerType' => $schema->dimensions['customerType']], $corridor, $schema);
                    $context = $b->standardCreateEvidence;
                } else $context = $retainedBinding['provider_context'] ?? null;
                $contexts->assertCurrent($b, $context, requireSchema: true);
                $countries = $context['corridor']['customerCountry'] ?? null;
                $countries = is_string($countries) ? [$countries] : $countries;
                if (! is_array($countries) || ! array_is_list($countries)
                    || ! in_array($this->senderCountry($b), $countries, true)
                    || (array_key_exists('ignoreLookup', $context['corridor']) && $context['corridor']['ignoreLookup'] !== false)) $this->deny();
            }
            $envelope = ExactProviderJson::decode($exchange->raw_response_body);
            $response = $envelope;
            if (array_key_exists('data', $envelope)) {
                if (! is_array($envelope['data']) || array_is_list($envelope['data'])) $this->deny();
                $response = $envelope['data'];
            }
            // An absent key permits evidence acquisition; explicit null or a
            // contradictory echo in either envelope never permits a fallback.
            foreach ([$envelope, $response] as $echo) {
                foreach (['clientHashId' => $scope['client'], 'customerHashId' => $scope['customer']] as $field => $expected) {
                    if (array_key_exists($field, $echo) && $echo[$field] !== $expected) $this->deny();
                }
            }
            $binding = ['client' => $scope['client'], 'registration_log_id' => $log->id,
                'registration_request_sha256' => $exchange->request_body_sha256,
                'registration_response_sha256' => $exchange->response_body_sha256];
            $details = null;
            $registeredEvidence = app(DynamicRegisteredAccountEvidence::class);
            if (! array_key_exists('customerHashId', $response)) {
                // The existing Dynamic evidence contract names the saved company
                // country destination_country. Only its Standard schema adapter
                // uses the separately bound bank country for provider discovery.
                $detailsBinding = [...$binding, 'base_url' => $scope['origin'], 'owner' => $scope['owner'],
                    'provider_account_id' => $scope['provider_account_id'], 'customer' => $scope['customer'],
                    'beneficiary_id' => (string) $b->id, 'destination_country' => $b->country_code,
                    'destination_currency' => $b->currency, 'payout_method' => $b->payout_method,
                    'standard_usd_swift_bank_country' => $b->destinationCountry(),
                    ...($generic ? ['standard_admission_contract' => self::CONTRACT] : []),
                    'current_receiving_record_sha256' => $generic ? DynamicReceivingAccountBinding::fingerprintWithCountries($b)
                        : DynamicReceivingAccountBinding::fingerprint($b)];
                if ($refresh) {
                    // Capture returns the exact verified observation; no later
                    // shared-cache reread can substitute a different snapshot.
                    $observation = $registeredEvidence->capture($b, $account, $detailsBinding);
                    $details = $observation->details();
                } else {
                    $details = $retainedDetails ?? app(DynamicBeneficiaryDetailsEvidence::class)->snapshot(
                        $b, $account, $detailsBinding, json_decode($exchange->raw_request_body, true, 64, JSON_THROW_ON_ERROR));
                }
                if ($details === null) $this->deny();
                $registered = $registeredEvidence->inspect($b, $account, $detailsBinding, false, $details);
            } else {
                if ($retainedDetails !== null) $this->deny();
                $registered = $registeredEvidence->inspect($b, $account, $binding);
            }
            if ($registered['reason_codes'] !== []) $this->deny();
            return ['scope' => $scope, 'approval_sha256' => hash('sha256', json_encode($approval, JSON_THROW_ON_ERROR)),
                'registration' => $binding, 'receiving_sha256' => $generic ? DynamicReceivingAccountBinding::fingerprintWithCountries($b)
                    : DynamicReceivingAccountBinding::fingerprint($b),
                ...($generic ? ['contract_version' => self::CONTRACT, 'provider_context' => $context,
                    'sender' => ['regulatory_region' => 'HK', 'country' => $this->senderCountry($b), 'type' => 'BUSINESS'],
                    'bank_country' => $b->bank_country_code] : []),
                ...($details !== null ? ['customer_details' => $details] : [])];
        } catch (Throwable $e) {
            throw new RuntimeException('standard_usd_swift_admission_unavailable', previous: $e);
        }
    }

    /** Business permission covers this fixed population, never one customer's identity. */
    public function businessScope(Beneficiary $b): array
    {
        return ['provider_id' => (string) $b->provider_id,
            'origin' => rtrim((string) config('services.nium.base_url'), '/'),
            'client' => app(NiumService::class)->clientId(), 'customer_region' => 'HK', 'customer_type' => 'BUSINESS',
            'company_country' => 'HK', 'destination_country' => 'BH', 'beneficiary_type' => 'CORPORATE',
            'source_currency' => 'USD', 'destination_currency' => 'USD', 'payout_method' => 'SWIFT'];
    }

    /** V3 policy has no destination allowlist; exact runtime/provider evidence still gates each tuple. */
    public function genericBusinessScope(Beneficiary $b): array
    {
        return ['provider_id' => (string) $b->provider_id,
            'origin' => rtrim((string) config('services.nium.base_url'), '/'), 'client' => app(NiumService::class)->clientId(),
            'customer_region' => 'HK', 'customer_country' => 'HK', 'customer_type' => 'BUSINESS',
            'beneficiary_type' => 'CORPORATE', 'destination_policy' => 'AUTHENTICATED_PROVIDER_SUPPORTED',
            'source_currency' => 'USD', 'destination_currency' => 'USD', 'payout_method' => 'SWIFT'];
    }

    private function senderCountry(Beneficiary $b): ?string
    {
        return $b->user->kycProfile?->registered_country_code ?? $b->user->kycProfile?->country_code;
    }

    private function assertAuthorization(Beneficiary $b, array $runtimeScope, mixed $approval, bool $generic = false): void
    {
        if (! is_array($approval)
            || ($approval['evidence_source'] ?? null) !== 'NIUM'
            || ($approval['wallet_debit_model'] ?? null) !== 'PRINCIPAL_ONLY'
            || ! is_string($approval['evidence_sha256'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $approval['evidence_sha256'])
            || ! is_string($approval['approved_by'] ?? null) || trim($approval['approved_by']) === ''
            || ! is_string($approval['reference'] ?? null) || trim($approval['reference']) === '') $this->deny();

        // Version markers never fall back to legacy validation, even if malformed.
        if (array_key_exists('schema_version', $approval) || array_key_exists('mode', $approval)
            || array_key_exists('population', $approval)) {
            $keys = ['schema_version', 'mode', 'population', 'scope', 'approved_by', 'reference', 'valid_from',
                'wallet_debit_model', 'evidence_source', 'evidence_sha256', 'evidence_reference',
                'fee_policy_basis', 'provider_fee_applicability'];
            if (array_diff(array_keys($approval), $keys) !== [] || array_diff($keys, array_keys($approval)) !== []
                || $approval['schema_version'] !== ($generic ? 3 : 2)
                || $approval['mode'] !== ($generic ? 'PERMANENT_POPULATION' : 'PERMANENT_CORRIDOR')
                || $approval['population'] !== 'ALL_ELIGIBLE' || ! is_array($approval['scope'])
                || $approval['fee_policy_basis'] !== 'BUSINESS_OWNER_APPROVED'
                || $approval['provider_fee_applicability'] !== 'CUSTOMER_SPECIFIC_ASSIGNMENT_UNVERIFIED'
                || ! is_string($approval['evidence_reference']) || trim($approval['evidence_reference']) === '') $this->deny();
            // JSON object key order does not change scope meaning; values and keys remain exact.
            $actual = $approval['scope'];
            $expected = $generic ? $this->genericBusinessScope($b) : $this->businessScope($b);
            if ($generic && $this->senderCountry($b) !== 'HK') $this->deny();
            ksort($actual);
            ksort($expected);
            if ($actual !== $expected || $this->effectiveUtc($approval['valid_from']) > now()->toDateTimeImmutable()) $this->deny();
            // Evidence provenance/digest retain the existing reviewed-evidence contract.
            // They do not prove zero provider fees, fee completeness or per-customer assignment.
            return;
        }

        // Preserve the legacy scope, parsing and boundary behavior. Never infer permanence.
        if ($generic || ($approval['scope'] ?? null) !== $runtimeScope
            || ! is_string($approval['valid_from'] ?? null) || ! is_string($approval['valid_until'] ?? null)
            || new \DateTimeImmutable($approval['valid_from']) > now()->toDateTimeImmutable()
            || new \DateTimeImmutable($approval['valid_until']) <= now()->toDateTimeImmutable()) $this->deny();
    }

    private function effectiveUtc(mixed $value): \DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D', $value)) $this->deny();
        $date = \DateTimeImmutable::createFromFormat(str_contains($value, '.') ? '!Y-m-d\TH:i:s.u\Z' : '!Y-m-d\TH:i:s\Z',
            $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) $this->deny();
        return $date;
    }

    /** Exact per-transfer identity; unchanged for both authorization modes. */
    public function scope(Beneficiary $b, UserProviderAccount $a): array
    {
        return ['owner' => (string) $b->user_id, 'provider_id' => (string) $b->provider_id,
            'provider_account_id' => (string) $a->id, 'origin' => rtrim((string) config('services.nium.base_url'), '/'),
            'client' => app(NiumService::class)->clientId(), 'customer' => $a->external_customer_id,
            'wallet' => $a->external_account_id, 'customer_verified_at' => $a->customer_id_verified_at?->toISOString(),
            'wallet_verified_at' => $a->wallet_id_verified_at?->toISOString(),
            'provider_ids_verified_at' => $a->provider_ids_verified_at?->toISOString(),
            'company_country' => $b->country_code, 'destination_country' => $b->destinationCountry(), 'beneficiary_type' => 'CORPORATE',
            'source_currency' => 'USD', 'destination_currency' => 'USD', 'payout_method' => 'SWIFT'];
    }

    /** Called on official customer store, outside transactions. No remittance or FX request. */
    public function seal(Beneficiary $b, array $instruction): string
    {
        OwnerFirst::outside();
        $binding = $this->prepare($b);
        $corridor = $binding['provider_context']['corridor']
            ?? app(NiumSupportedCorridorService::class)->assertSupported($b, 'SWIFT', ['SWIFT'], false, null, true);
        $current = $this->local($b->fresh(['user', 'provider']), $binding['customer_details'] ?? null, $binding);
        if ($current !== $binding) $this->deny();
        return Crypt::encryptString(json_encode(['binding' => $binding, 'instruction' => $this->instruction($instruction),
            'corridor' => $corridor, 'observed_at' => now()->toISOString()], JSON_THROW_ON_ERROR));
    }

    /** Return the authenticated binding only after all sealed-transfer checks pass. */
    public function assertTransfer(Transfer $t): array
    {
        try {
            $saved = json_decode(Crypt::decryptString($t->raw_data[self::KEY] ?? ''), true, 64, JSON_THROW_ON_ERROR);
            if ($t->user_id !== $t->beneficiary->user_id || $t->provider_id !== $t->beneficiary->provider_id
                || $t->source_currency !== 'USD' || $t->target_currency !== 'USD' || $t->transfer_type !== 'payout'
                || $t->fx_quote_id !== null || $t->fx_rate !== null || $t->target_amount !== null
                || $t->source_bank_account_id !== null
                || $saved['binding'] !== $this->local($t->beneficiary, $saved['binding']['customer_details'] ?? null, $saved['binding'])
                || $saved['instruction'] !== $this->instruction($t->toArray())
                || new \DateTimeImmutable($saved['observed_at']) > now()->toDateTimeImmutable()
                || (new \DateTimeImmutable($saved['observed_at']))->modify('+'.max(1, min(3600,
                    (int) config('nium_standard_usd_swift.corridor_valid_seconds', 3600))).' seconds') <= now()->toDateTimeImmutable()) $this->deny();
            app(NiumSupportedCorridorService::class)->assertSupported($t->beneficiary, 'SWIFT', ['SWIFT'], false, [$saved['corridor']]);
            return $saved['binding'];
        } catch (Throwable $e) { throw new RuntimeException('standard_usd_swift_instruction_changed_or_expired', previous: $e); }
    }

    private function instruction(array $a): array
    {
        $out = [];
        foreach (['beneficiary_id', 'provider_id', 'user_id', 'source_currency',
            'target_currency', 'purpose_code', 'reference_text', 'client_reference'] as $key) $out[$key] = $a[$key] ?? null;
        foreach (['beneficiary_id', 'provider_id', 'user_id'] as $key) $out[$key] = (string) ($a[$key] ?? '');
        $out['source_amount'] = NiumPayoutFxLockContract::decimal($a['source_amount']);
        ksort($out);
        return $out;
    }

    private function deny(): never { throw new RuntimeException('standard_usd_swift_admission_unavailable'); }
}
