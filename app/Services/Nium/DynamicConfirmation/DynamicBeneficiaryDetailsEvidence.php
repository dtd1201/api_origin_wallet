<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{Beneficiary, User, UserProviderAccount};
use App\Services\Nium\{NiumProviderAccountStateService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Cache, Crypt, DB};
use RuntimeException;
use Throwable;

/** Short-lived, sealed runtime evidence; never imports operator diagnostic flags. */
final class DynamicBeneficiaryDetailsEvidence
{
    public function __construct(private readonly NiumService $nium,
        private readonly NiumProviderAccountStateService $accounts,
        private readonly DynamicBeneficiaryReceivingSchema $schemas) {}

    public function snapshot(Beneficiary $beneficiary, UserProviderAccount $account, array $binding,
        array $registered, bool $refresh = false, ?DynamicAcquisitionBudget $budget = null): array
    {
        DynamicBeneficiaryDetailsResponse::expected($registered); // Fail before I/O for insufficient local inputs.
        $scope = $this->scope($beneficiary, $account, $binding, $registered);
        $registration = DynamicRegistrationBankNameEvidence::load($beneficiary, $account, $binding, $registered);
        $key = 'nium:dynamic:beneficiary:v3:'.hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
        $budget ??= DynamicAcquisitionBudget::start();
        $sealed = Cache::store('database')->get($key);
        $cached = $this->cached($sealed, $scope, $registered, $registration, $refresh);
        if ($cached !== null) return $cached;
        if (! $refresh) throw new RuntimeException('dynamic_beneficiary_evidence_missing');
        $budget->check(); // Explicit preparation only, never retained Confirm or financial locks.
        $lock = Cache::store('database')->lock($key.':refresh', DynamicEvidenceValidityPolicy::REFRESH_LEASE_SECONDS);
        $waitStarted = app(DynamicEvidenceClock::class)->monotonicNs();
        while (! $lock->get()) {
            DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'concurrent_refresh', $budget);
            if ((app(DynamicEvidenceClock::class)->monotonicNs() - $waitStarted) / 1000000 >= DynamicEvidenceValidityPolicy::REFRESH_WAIT_MS
                || $budget->remainingMs() <= DynamicEvidenceValidityPolicy::POLL_MS) {
                DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'refresh_wait_exhausted', $budget);
                throw new DynamicEvidenceFailure('refresh_wait_exhausted', 'dynamic_beneficiary_evidence_missing');
            }
            $budget->sleepMs(DynamicEvidenceValidityPolicy::POLL_MS);
            $this->assertRefreshScope($scope, $beneficiary, $account, $binding, $registered);
            $latest = Cache::store('database')->get($key);
            $cached = $this->cached($latest, $scope, $registered, $registration, true);
            if ($cached !== null) return $cached;
        }
        try {
            $budget->check();
            $this->assertRefreshScope($scope, $beneficiary, $account, $binding, $registered);
            // Explicit reread/validate state. Expiry here permits a refresh, while
            // corruption never does. No recursive loss of refresh permission.
            $sealed = Cache::store('database')->get($key);
            $cached = $this->cached($sealed, $scope, $registered, $registration, true);
            if ($cached !== null) return $cached;
            $started = now();
            $budget = $budget->boundedBy(DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::Beneficiary, $started));
            $credential = $this->credential();
            $user = User::query()->findOrFail($account->user_id);
            if ($this->accounts->assertEligible($user)->id !== $account->id) $this->refuse();
            $schema = $this->read($scope, $scope['schema_path'], $scope['schema_query'], 'dynamic_beneficiary_binding_schema',
                $user, $beneficiary, $account, $binding, $registered, $credential, $budget);
            $schemaAt = now()->toISOString();
            $this->schemas->validate($schema, $registered, $scope, $schemaAt);
            $budget->check();
            $body = $this->read($scope, $scope['path'], [], 'dynamic_beneficiary_details',
                $user, $beneficiary, $account, $binding, $registered, $credential, $budget);
            $budget->check();
            $snapshot = ['version' => 3, 'scope' => $scope, 'response_json' => $body,
                'response_sha256' => hash('sha256', $body), 'schema_json' => $schema,
                'schema_sha256' => hash('sha256', $schema), 'schema_observed_at' => $schemaAt,
                'requested_at' => $started->toISOString(), 'observed_at' => now()->toISOString(),
                'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Beneficiary))->toISOString()];
            $registration = DynamicRegistrationBankNameEvidence::load($beneficiary->fresh(), $account->fresh(), $binding, $registered);
            $snapshot = $this->validated($snapshot, $registered, $registration);
            $budget->check();
            $this->publish($lock, $key, $sealed, $snapshot, \Carbon\CarbonImmutable::parse($snapshot['expires_at']));
            return $snapshot;
        } catch (Throwable $exception) {
            // Never negative-cache contention/lost ownership or overwrite another
            // refresh's result. Store only a fixed safe failure category.
            if (! ($exception instanceof DynamicEvidenceFailure && in_array($exception->category,
                ['concurrent_refresh', 'refresh_wait_exhausted'], true))) {
                $category = DynamicFinancialEvidenceDiagnostics::category($exception);
                try {
                    $this->publish($lock, $key, $sealed, ['scope' => $scope, 'error' => true, 'category' => $category,
                        'expires_at' => now()->addSeconds(DynamicEvidenceValidityPolicy::NEGATIVE_SECONDS)->toISOString()],
                        now()->addSeconds(DynamicEvidenceValidityPolicy::NEGATIVE_SECONDS));
                } catch (Throwable) {
                    DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'cache_persistence_failure', $budget);
                }
            }
            throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable', previous: $exception);
        } finally {
            $lock->release();
        }
    }

    private function cached(mixed $sealed, array $scope, array $registered,
        DynamicRegistrationBankNameEvidence $registration, bool $refresh): ?array
    {
        if ($sealed === null) {
            DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'cache_miss');
            return null;
        }
        try { $cached = is_string($sealed) ? json_decode(Crypt::decryptString($sealed), true, 64, JSON_THROW_ON_ERROR) : null; }
        catch (Throwable) { $this->refuse(); }
        if (! is_array($cached) || ($cached['scope'] ?? null) !== $scope || ! is_string($cached['expires_at'] ?? null)) $this->refuse();
        if (isset($cached['error'])) {
            if (($cached['error'] !== true) || ! is_string($cached['category'] ?? 'unavailable')) $this->refuse();
            DynamicFinancialEvidenceDiagnostics::assertCategory($cached['category'] ?? 'unavailable');
            if (now()->lessThan($cached['expires_at'])) {
                DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'negative_cache');
                DynamicFinancialEvidenceDiagnostics::event('beneficiary', $cached['category'] ?? 'unavailable');
                throw new RuntimeException('dynamic_beneficiary_evidence_missing',
                    previous: new RuntimeException('dynamic_beneficiary_evidence_negative_cache'));
            }
            return null;
        }
        try { return $this->validated($cached, $registered, $registration); }
        catch (RuntimeException $failure) {
            if ($failure->getMessage() !== 'dynamic_beneficiary_evidence_expired') throw $failure;
            DynamicFinancialEvidenceDiagnostics::event('beneficiary', 'expired');
            if (! $refresh) throw $failure;
            return null;
        }
    }

    private function assertRefreshScope(array $scope, Beneficiary $beneficiary, UserProviderAccount $account,
        array $binding, array $registered): void
    {
        if ($this->scope($beneficiary->fresh(), $account->fresh(), $binding, $registered) !== $scope) {
            throw new DynamicEvidenceFailure('scope_mutation', 'dynamic_beneficiary_evidence_scope_changed');
        }
        DynamicRegistrationBankNameEvidence::load($beneficiary->fresh(), $account->fresh(), $binding, $registered);
        $current = $beneficiary->fresh();
        if ($current === null || ! in_array($current->status, ['active', 'approved', 'verified'], true)
            || $this->accounts->assertEligible(User::query()->findOrFail($account->user_id))->id !== $account->id) {
            throw new DynamicEvidenceFailure('scope_mutation', 'dynamic_beneficiary_evidence_scope_changed');
        }
    }

    /** Fence publication with the database lease row, not a racy owner check then put.
     * No provider I/O occurs in this short cache-only transaction.
     */
    private function publish(\Illuminate\Contracts\Cache\Lock $lock, string $key, mixed $previous,
        array $value, \DateTimeInterface $until): void
    {
        $store = Cache::store('database')->getStore();
        if (! ($store instanceof \Illuminate\Cache\DatabaseStore)) $this->refuse();
        $connection = $store->getLockConnection() ?? $store->getConnection();
        $connection->transaction(function () use ($connection, $store, $lock, $key, $previous, $value, $until): void {
            $row = $connection->table(config('cache.stores.database.lock_table') ?: 'cache_locks')
                ->where('key', $store->getPrefix().$key.':refresh')->lockForUpdate()->first();
            if ($row === null || $row->owner !== $lock->owner() || $row->expiration <= now()->getTimestamp()
                || Cache::store('database')->get($key) !== $previous) {
                throw new DynamicEvidenceFailure('concurrent_refresh', 'dynamic_beneficiary_evidence_missing');
            }
            if (! Cache::store('database')->put($key, Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR)), $until)) {
                throw new DynamicEvidenceFailure('cache_persistence_failure', 'dynamic_beneficiary_evidence_integrity_failure');
            }
        }, 1);
    }

    /** Revalidate a sealed, request-retained observation without consulting/replacing the shared slot. */
    public function retained(Beneficiary $beneficiary, UserProviderAccount $account, array $binding,
        array $registered, array $snapshot): array
    {
        if (($snapshot['scope'] ?? null) !== $this->scope($beneficiary, $account, $binding, $registered)) {
            throw new RuntimeException('dynamic_beneficiary_evidence_scope_changed');
        }
        $registration = DynamicRegistrationBankNameEvidence::load($beneficiary, $account, $binding, $registered);
        return $this->validated($snapshot, $registered, $registration);
    }

    /** Identity includes original bytes, provenance, credential scope, timestamps and semantic binding. */
    public static function observation(array $snapshot): array
    {
        return ['observation_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'scope_sha256' => hash('sha256', json_encode($snapshot['scope'], JSON_THROW_ON_ERROR)),
            'response_sha256' => $snapshot['response_sha256'], 'schema_sha256' => $snapshot['schema_sha256'],
            'binding_sha256' => $snapshot['binding_sha256'], 'requested_at' => $snapshot['requested_at'],
            'observed_at' => $snapshot['observed_at'], 'expires_at' => $snapshot['expires_at']];
    }

    private function read(array $scope, string $path, array $query, string $operation, User $user,
        Beneficiary $beneficiary, UserProviderAccount $account, array $binding, array $registered, string $credential, DynamicAcquisitionBudget $budget): string
    {
        OwnerFirst::outside();
        $url = $scope['origin'].$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $response = DynamicPreparationGet::run($operation, $path, $query, $budget,
            fn () => $this->assertRefreshScope($scope, $beneficiary, $account, $binding, $registered),
            function (DynamicPreparationGetAttempt $attempt) use ($path, $query, $user, $operation, $beneficiary, $scope, $account, $binding, $registered, $credential, $url) {
            $dispatched = false;
            $response = $this->nium->get(path: $path, query: $query, user: $user, operation: $operation,
            externalReference: (string) $beneficiary->id,
            beforeDispatch: function (Request $request) use ($scope, $beneficiary, $account, $binding, $registered, $credential, $url, &$dispatched): void {
                OwnerFirst::outside();
                if ($dispatched || $this->scope($beneficiary->fresh(), $account->fresh(), $binding, $registered) !== $scope
                    || $this->credential() !== $credential || $request->method() !== 'GET' || $request->url() !== $url
                    || $request->toPsrRequest()->getHeader('x-api-key') !== [$credential]) $this->refuse();
                $dispatched = true;
            }, preparationAttempt: $attempt);
            if (! $dispatched) $this->refuse();
            return $response;
        });
        if ($response->status() !== 200) {
            throw new DynamicEvidenceFailure(in_array($response->status(), [429, 500, 502, 503, 504], true)
                ? 'retry_exhausted' : 'unavailable', 'dynamic_beneficiary_evidence_integrity_failure');
        }
        if (strlen($response->body()) > 1048576
            || $this->scope($beneficiary->fresh(), $account->fresh(), $binding, $registered) !== $scope
            || $this->credential() !== $credential
            || $this->accounts->assertEligible($user->fresh())->id !== $account->id) $this->refuse();
        return $response->body();
    }

    private function validated(array $snapshot, array $registered, DynamicRegistrationBankNameEvidence $registration): array
    {
        foreach (['requested_at', 'observed_at', 'expires_at', 'schema_observed_at'] as $field) {
            if (! is_string($snapshot[$field] ?? null)
                || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D', $snapshot[$field])) $this->refuse();
        }
        $requested = \Carbon\CarbonImmutable::parse($snapshot['requested_at']);
        $observed = \Carbon\CarbonImmutable::parse($snapshot['observed_at']);
        $expires = \Carbon\CarbonImmutable::parse($snapshot['expires_at']);
        if (($snapshot['version'] ?? null) !== 3 || ! is_string($snapshot['response_json'] ?? null)
            || ! is_string($snapshot['schema_json'] ?? null)
            || ($snapshot['schema_sha256'] ?? null) !== hash('sha256', $snapshot['schema_json'])
            || ($snapshot['response_sha256'] ?? null) !== hash('sha256', $snapshot['response_json'])
            || now()->lessThan($requested) || now()->lessThan($observed) || $observed->lessThan($requested)
            || \Carbon\CarbonImmutable::parse($snapshot['schema_observed_at'])->lessThan($requested)
            || \Carbon\CarbonImmutable::parse($snapshot['schema_observed_at'])->greaterThan($observed)
            || ! $expires->greaterThan($observed)
            || $expires->greaterThan($requested->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Beneficiary)))) $this->refuse();
        $scope = $snapshot['scope'];
        $schemaHash = $this->schemas->validate($snapshot['schema_json'], $registered, $scope, $snapshot['schema_observed_at']);
        $matched = DynamicBeneficiaryDetailsResponse::verify($snapshot['response_json'], $registered,
            $scope['beneficiary'], $scope['client'], $scope['customer'], $registration);
        $fingerprint = hash('sha256', json_encode(['scope' => $scope, 'schema_sha256' => $schemaHash,
            'receiving_account' => $matched], JSON_THROW_ON_ERROR));
        if (isset($snapshot['binding_sha256']) && $snapshot['binding_sha256'] !== $fingerprint) $this->refuse();
        if (now()->greaterThanOrEqualTo($expires)) throw new RuntimeException('dynamic_beneficiary_evidence_expired');
        return [...$snapshot, 'binding_sha256' => $fingerprint];
    }

    private function scope(Beneficiary $beneficiary, UserProviderAccount $account, array $binding, array $registered): array
    {
        $generalStandard = ($binding['standard_admission_contract'] ?? null) === \App\Services\Nium\NiumStandardUsdSwiftAdmission::CONTRACT;
        if (isset($binding['standard_admission_contract']) && ! $generalStandard) $this->refuse();
        $environment = DynamicPayoutEnvironment::configured();
        $environment->assertBinding($binding['base_url']);
        $client = $this->nium->clientId();
        if ($client !== $binding['client'] || $account->external_customer_id !== $binding['customer']
            || (string) $account->id !== (string) ($binding['provider_account_id'] ?? '')
            || (string) $account->user_id !== (string) ($binding['owner'] ?? '')
            || (string) $beneficiary->id !== (string) ($binding['beneficiary_id'] ?? '')
            || (string) $account->user_id !== (string) $beneficiary->user_id
            || (string) $account->provider_id !== (string) $beneficiary->provider_id
            || $account->provider?->code !== 'nium' || $account->provider?->status !== 'active'
            || ! is_string($account->external_customer_id) || $account->external_customer_id === ''
            || ! is_string($beneficiary->external_beneficiary_id) || $beneficiary->external_beneficiary_id === ''
            || (array_key_exists('standard_usd_swift_bank_country', $binding) ? $beneficiary->country_code !== $binding['destination_country']
                : ! DynamicReceivingAccountBinding::matchesCountries($beneficiary, $binding))
            || $beneficiary->currency !== $binding['destination_currency'] || $beneficiary->payout_method !== $binding['payout_method']
            || ($generalStandard ? DynamicReceivingAccountBinding::fingerprintWithCountries($beneficiary)
                : DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding)) !== $binding['current_receiving_record_sha256']) $this->refuse();
        $path = '/api/v2/client/'.urlencode($client).'/customer/'.urlencode($account->external_customer_id)
            .'/beneficiaries/'.urlencode($beneficiary->external_beneficiary_id);
        $customerType = User::query()->findOrFail($account->user_id)->kycProfile?->applicant_type;
        $destinationCountry = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($binding) === []
            ? $beneficiary->country_code : $beneficiary->destinationCountry();
        $beneficiaryType = $beneficiary->beneficiary_type;
        if (array_key_exists('standard_usd_swift_bank_country', $binding)) {
            // The legacy adapter keeps its exact meaning; V2 Standard binds actual countries.
            if ((! $generalStandard && ($binding['standard_usd_swift_bank_country'] !== 'BH'
                    || $beneficiary->country_code !== 'HK' || $beneficiary->bank_country_code !== 'BH'))
                || $binding['standard_usd_swift_bank_country'] !== $beneficiary->destinationCountry()
                || $beneficiary->currency !== 'USD' || $beneficiary->payout_method !== 'SWIFT'
                || ! in_array($beneficiaryType, ['business', 'company', 'corporate'], true)
                || ($registered['beneficiaryCountryCode'] ?? null) !== $beneficiary->country_code
                || ($registered['destinationCountry'] ?? null) !== $beneficiary->destinationCountry()
                || ($registered['destinationCurrency'] ?? null) !== 'USD'
                || ($registered['payoutMethod'] ?? null) !== 'SWIFT'
                // Registration uses title case; corridor/schema queries use uppercase.
                || ($registered['beneficiaryAccountType'] ?? null) !== 'Corporate') $this->refuse();
            $destinationCountry = $beneficiary->destinationCountry();
            $beneficiaryType = 'business';
        }
        if (! in_array($customerType, ['individual', 'business'], true)
            || ! in_array($beneficiaryType, ['individual', 'business'], true)) $this->refuse();
        $routingTypes = [];
        foreach ([1, 2] as $slot) {
            if (isset($registered['routingCodeType'.$slot])) {
                $type = $registered['routingCodeType'.$slot];
                if (! is_string($type) || trim($type) === '') $this->refuse();
                $routingTypes[] = strtoupper($type);
            }
        }
        $routingTypes = array_values(array_unique($routingTypes));
        sort($routingTypes, SORT_STRING);
        $schemaPath = '/api/v2/client/'.urlencode($client).'/customer/'.urlencode($account->external_customer_id)
            .'/currency/'.urlencode($beneficiary->currency).'/validationSchemas';
        if ($this->nium->path((string) config('services.nium.beneficiary_validation_schema_endpoint'),
            ['client' => $client, 'customer' => $account->external_customer_id, 'currencyCode' => $beneficiary->currency]) !== $schemaPath) $this->refuse();
        return ['origin' => $environment->origin, 'method' => 'GET', 'path' => $path,
            'schema_path' => $schemaPath, 'schema_query' => ['destinationCountry' => $destinationCountry,
                'destinationCurrency' => $beneficiary->currency, 'payoutMethod' => $beneficiary->payout_method,
                'beneficiaryAccountType' => $beneficiaryType === 'business' ? 'CORPORATE' : 'INDIVIDUAL',
                'customerType' => $customerType === 'business' ? 'CORPORATE' : 'INDIVIDUAL', 'routingCodeType' => $routingTypes],
            'owner' => (string) $account->user_id, 'provider_id' => (string) $account->provider_id,
            'account_id' => (string) $account->id, 'client' => $client, 'customer' => $account->external_customer_id,
            'beneficiary_id' => (string) $beneficiary->id, 'beneficiary' => $beneficiary->external_beneficiary_id,
            'receiving_sha256' => $binding['current_receiving_record_sha256'],
            'registration_log_id' => $binding['registration_log_id'],
            'registration_request_sha256' => $binding['registration_request_sha256'],
            'registration_response_sha256' => $binding['registration_response_sha256'],
            'credential_sha256' => hash('sha256', $this->credential())];
    }

    private function credential(): string
    {
        $value = config('services.nium.auth.header_value');
        if (strtolower((string) config('services.nium.auth.mode')) !== 'header'
            || strtolower(trim((string) config('services.nium.auth.header_name'))) !== 'x-api-key'
            || ! is_string($value) || trim($value) === '') $this->refuse();
        return $value;
    }

    private function refuse(): never
    {
        throw new RuntimeException('dynamic_beneficiary_evidence_integrity_failure');
    }
}
