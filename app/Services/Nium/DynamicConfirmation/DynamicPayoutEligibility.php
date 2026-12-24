<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\Beneficiary;
use App\Models\Balance;
use App\Models\NiumDynamicPayoutQuote;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumEntitlementEvidenceTransport;
use App\Services\Nium\NiumService;
use App\Services\Nium\NiumProviderAccountStateService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Domain\Nium\DynamicMultiCurrency\Financial\Decimal;
use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutAmountMode;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Client\Request;
use RuntimeException;

/** Runtime customer-scoped reads. No operator audit-collector configuration or catalogue promotion. */
final class DynamicPayoutEligibility
{
    // Retained customer supportedCorridors V1 fields, not the public catalogue.
    private const CORRIDOR_FIELDS = ['destination_currency', 'payout_method', 'destination_country',
        'routing_code_type', 'client_legal_entity', 'ignoreLookup'];

    public function __construct(private readonly NiumService $nium) {}

    /** Pre-registration discovery only. The registration adapter selects the same latest eligible account. */
    public function capabilityScope(User $user): array
    {
        OwnerFirst::outside();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_eligibility_network_requires_no_transaction');
        }
        $owner = $user->fresh(['kycProfile']);
        if ($owner === null) throw new RuntimeException('dynamic_entitlement_unavailable');
        $account = app(NiumProviderAccountStateService::class)->assertEligible($owner);
        $profile = $owner->kycProfile;
        $country = $profile?->applicant_type === 'business'
            ? ($profile->registered_country_code ?? $profile->country_code)
            : ($profile?->residence_country_code ?? $profile?->country_code);
        if ($owner->status !== 'active' || ! in_array($owner->kyc_status, ['approved', 'verified'], true)
            || ! in_array($profile?->status, ['approved', 'verified'], true)
            || ! in_array($profile?->applicant_type, ['individual', 'business'], true)
            || ! is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1
            || $account->provider?->code !== 'nium' || $account->provider?->status !== 'active'
            || $account->reconciliation_status !== 'reconciled'
            || ! DynamicAccountEligibility::permitsAuxiliaryObservations($account->compliance_status, $account->odd_status)
            || ! DynamicTransferConfirmationService::permitsRfi($account)
            || $account->customer_id_verified_at->isFuture() || $account->wallet_id_verified_at->isFuture()) {
            throw new RuntimeException('dynamic_entitlement_unavailable');
        }
        $environment = DynamicPayoutEnvironment::configured();
        return ['owner_id' => (int) $owner->id, 'provider_id' => (int) $account->provider_id,
            'provider_account_id' => (int) $account->id, 'customer' => $account->external_customer_id,
            'wallet' => $account->external_account_id, 'client' => $this->nium->clientId(),
            'origin' => $environment->origin, 'environment' => $environment->identity,
            'customer_verified_at' => $account->customer_id_verified_at->toISOString(),
            'wallet_verified_at' => $account->wallet_id_verified_at->toISOString(),
            'customer_type' => $profile->applicant_type === 'business' ? 'CORPORATE' : 'INDIVIDUAL',
            'customer_country' => $country, 'legal_entity' => \App\Services\Nium\NiumBeneficiaryService::CLIENT_LEGAL_ENTITY];
    }

    /** Customer-only listing: no full client scan and no financial authority acquisition. */
    public function customerCapabilities(User $user): array
    {
        $scope = $this->capabilityScope($user);
        $assertScope = function () use ($user, $scope): void {
            if ($this->capabilityScope($user) !== $scope) throw new RuntimeException('dynamic_eligibility_scope_changed');
        };
        $credential = DynamicFinancialV2BeneficiaryObservation::credentialScope();
        $key = 'nium:dynamic-customer-capabilities:v1:'.hash('sha256', json_encode([$scope, $credential], JSON_THROW_ON_ERROR));
        $ttl = DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors);
        $record = Cache::get($key);
        if (! $this->freshCapabilityRecord($record, $key, $scope, $ttl)) {
            $started = now();
            $path = $this->nium->path(NiumEntitlementEvidenceTransport::ENDPOINTS['customer_corridors'],
                ['client' => $scope['client'], 'customer' => $scope['customer']]);
            DynamicPayoutEnvironment::configured()->assertCustomerCorridorsReadEndpoint($path, $scope['client'], $scope['customer']);
            $budget = DynamicAcquisitionBudget::start()->boundedBy($started->copy()->addSeconds($ttl));
            $response = DynamicPreparationGet::run('dynamic_customer_corridor_listing', $path, [], $budget, $assertScope,
                function (DynamicPreparationGetAttempt $attempt) use ($path, $scope, $user, $assertScope) {
                    $sent = false;
                    $response = $this->nium->get(path: $path, query: [], user: $user,
                        operation: 'dynamic_customer_corridor_listing',
                        beforeDispatch: function (Request $request) use ($assertScope, $scope, $path, &$sent): void {
                            $assertScope();
                            if ($sent || $request->method() !== 'GET' || $request->url() !== $scope['origin'].$path) {
                                throw new RuntimeException('dynamic_eligibility_scope_changed');
                            }
                            $sent = true;
                        }, preparationAttempt: $attempt);
                    if (! $sent) throw new RuntimeException('dynamic_eligibility_scope_changed');
                    return $response;
                });
            if ($response->status() !== 200) throw new RuntimeException('dynamic_customer_corridors_unavailable');
            $body = $response->body();
            if (strlen($body) > 1048576) throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            $record = ['body' => $body, 'scope' => $scope, 'observed_at' => $started->toISOString(),
                'expires_at' => $started->copy()->addSeconds($ttl)->toISOString()];
            $record['signature'] = $this->capabilitySignature($key, $record);
        }
        try {
            ExactProviderJson::decode($record['body']);
            $typed = json_decode($record['body'], false, 64, JSON_THROW_ON_ERROR);
            if (! $typed instanceof \stdClass || ! is_array($typed->data ?? null)
                || count(array_filter($typed->data, static fn ($row) => $row instanceof \stdClass
                    && is_array($row->destination_country ?? null))) !== count($typed->data)) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            $body = json_decode($record['body'], true, 64, JSON_THROW_ON_ERROR);
            $projection = self::capabilityProjection($body);
        } catch (\Throwable $failure) {
            throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable', previous: $failure);
        }
        foreach (['clientHashId' => 'client', 'customerHashId' => 'customer', 'walletHashId' => 'wallet'] as $field => $name) {
            if (array_key_exists($field, $body) && $body[$field] !== $scope[$name]) throw new RuntimeException('dynamic_eligibility_scope_changed');
        }
        $assertScope();
        if (! $this->freshCapabilityRecord($record, $key, $scope, $ttl)
            || $credential !== DynamicFinancialV2BeneficiaryObservation::credentialScope()) {
            throw new RuntimeException('dynamic_customer_capability_evidence_expired');
        }
        // Reusing evidence never extends its original observation window.
        Cache::put($key, $record, new \DateTimeImmutable($record['expires_at']));
        return [...$projection, 'scope' => $scope, 'observed_at' => $record['observed_at'], 'expires_at' => $record['expires_at']];
    }

    /** Typed provider metadata remains distinct from the financial select()/equivalence contract. */
    public static function capabilityProjection(array $body): array
    {
        // Reuse the unpaginated V1 envelope contract. Unlike financial select(),
        // discovery distinguishes unknown string codes from broken record types.
        self::assertCustomerEnvelope($body);
        foreach ($body['data'] as $row) {
            if (! is_array($row) || ! is_string($row['destination_currency'] ?? null) || $row['destination_currency'] === ''
                || ! is_string($row['payout_method'] ?? null) || $row['payout_method'] === ''
                || ! is_array($row['destination_country'] ?? null) || ! array_is_list($row['destination_country'])
                || count(array_filter($row['destination_country'], static fn ($country) => is_string($country) && $country !== '')) !== count($row['destination_country'])) {
                // A malformed row poisons the complete response, including when
                // it belongs to an unsupported product. No partial verification.
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
        }
        $tuples = [];
        $unsupported = [];
        $unsupportedSchemaRecords = 0;
        foreach ($body['data'] as $row) {
            if (! in_array($row['payout_method'], ['LOCAL', 'SWIFT'], true)) {
                $unsupported[$row['payout_method']] = ($unsupported[$row['payout_method']] ?? 0) + 1;
                continue;
            }
            $reasons = [];
            $routing = $row['routing_code_type'] ?? null;
            if (! is_string($routing) || $routing === '') $reasons[] = 'routing_missing_or_invalid';
            elseif (! in_array($routing, ['SWIFT', 'BIC', 'ABA', 'ACH', 'SORT_CODE', 'SORTCODE', 'BSB', 'IFSC',
                'BANK_CODE', 'BANKCODE', 'BRANCH_CODE', 'BRANCHCODE'], true)) {
                $reasons[] = 'routing_unsupported';
            }
            if (preg_match('/^[A-Z]{3}$/D', $row['destination_currency']) !== 1) $reasons[] = 'currency_schema_unsupported';
            if (array_diff(array_keys($row), self::CORRIDOR_FIELDS) !== []) $reasons[] = 'provider_metadata_unsupported';
            if (array_key_exists('ignoreLookup', $row) && $row['ignoreLookup'] !== false) $reasons[] = 'lookup_semantics_unsupported';
            if (array_key_exists('client_legal_entity', $row)
                && (! is_array($row['client_legal_entity']) || ! array_is_list($row['client_legal_entity'])
                    || count(array_filter($row['client_legal_entity'], 'is_string')) !== count($row['client_legal_entity']))) {
                $reasons[] = 'legal_entity_schema_unsupported';
            }
            if ($row['destination_country'] === []) $reasons[] = 'destination_country_missing';
            if ($reasons !== [] || count(array_filter($row['destination_country'], static fn ($country) => preg_match('/^[A-Z]{2}$/D', $country) === 1)) !== count($row['destination_country'])) {
                $unsupportedSchemaRecords++;
            }
            foreach ($row['destination_country'] as $country) {
                $tupleReasons = $reasons;
                if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) $tupleReasons[] = 'country_schema_unsupported';
                $key = $country.'|'.$row['destination_currency'].'|'.$row['payout_method'];
                $tuples[$key] ??= ['destination_country' => $country, 'destination_currency' => $row['destination_currency'],
                    'payout_method' => $row['payout_method'], 'routing_variants' => [], 'reason_codes' => []];
                // Retain correlated metadata per variant rather than inventing one default routing code.
                $variant = array_intersect_key($row, array_flip(['routing_code_type', 'client_legal_entity', 'ignoreLookup']));
                ksort($variant, SORT_STRING);
                if (! in_array($variant, $tuples[$key]['routing_variants'], true)) $tuples[$key]['routing_variants'][] = $variant;
                $tuples[$key]['reason_codes'] = array_values(array_unique([...$tuples[$key]['reason_codes'], ...$tupleReasons]));
            }
        }
        ksort($tuples, SORT_STRING);
        ksort($unsupported, SORT_STRING);
        foreach ($tuples as &$tuple) {
            $tuple['status'] = $tuple['reason_codes'] === [] ? 'SUPPORTED_CANDIDATE' : 'UNSUPPORTED_SCHEMA_OR_ROUTING';
            $tuple['eligible'] = false;
            $tuple['payment_authorized'] = false;
        }
        unset($tuple);
        return ['status' => $body['data'] === [] ? 'ENTITLEMENT_UNAVAILABLE' : 'CANDIDATES_ONLY',
            'response_integrity' => 'VALID_ENVELOPE_AND_RECORD_TYPES', 'provider_record_count' => count($body['data']),
            'unsupported_product_methods' => $unsupported, 'unsupported_schema_records' => $unsupportedSchemaRecords,
            'tuples' => array_values($tuples), 'payment_authorized' => false];
    }

    private function freshCapabilityRecord(mixed $record, string $key, array $scope, int $ttl): bool
    {
        if (! is_array($record) || ! is_string($record['body'] ?? null) || ($record['scope'] ?? null) !== $scope
            || ! is_string($record['observed_at'] ?? null) || ! is_string($record['expires_at'] ?? null)
            || ! is_string($record['signature'] ?? null)) return false;
        $signature = $record['signature'];
        unset($record['signature']);
        if (! hash_equals($this->capabilitySignature($key, $record), $signature)) return false;
        try {
            $observed = new \DateTimeImmutable($record['observed_at']);
            $expires = new \DateTimeImmutable($record['expires_at']);
        } catch (\Throwable) { return false; }
        return $observed <= now()->toDateTimeImmutable() && $expires > now()->toDateTimeImmutable()
            && $expires > $observed && $expires <= $observed->modify('+'.$ttl.' seconds');
    }

    private function capabilitySignature(string $key, array $record): string
    {
        return hash_hmac('sha256', json_encode([$key, $record], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Customer-scoped corridor support only; pricing and instruction admission remain separate. */
    public function discover(User $user, Beneficiary $beneficiary, array $binding, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget ??= DynamicAcquisitionBudget::start();
        $budget->check();
        $this->assertDiscoveryScope($binding, $user, $beneficiary);
        $cacheKey = 'nium:dynamic-customer-corridors:v1:'.hash('sha256', json_encode([
            $binding, DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding),
        ], JSON_THROW_ON_ERROR));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && is_string($cached['body'] ?? null)
            && is_string($cached['expires_at'] ?? null) && now()->lessThan($cached['expires_at'])) {
            $body = $cached['body'];
        } else {
            $started = now();
            $body = $this->read($user, $beneficiary, $binding, 'customer_corridors', null, $started, listing: true, budget: $budget);
        }
        try {
            ExactProviderJson::decode($body);
            // Corridor metadata is typed, not money: retain JSON scalar types.
            $shape = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            if (! ($shape instanceof \stdClass) || ! is_array($shape->data ?? null)
                || count(array_filter($shape->data, static fn ($row): bool => $row instanceof \stdClass
                    && is_array($row->destination_country ?? null))) !== count($shape->data)) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable', previous: $exception);
        }
        foreach (['clientHashId' => 'client', 'customerHashId' => 'customer'] as $field => $key) {
            if (array_key_exists($field, $decoded) && $decoded[$field] !== $binding[$key]) {
                throw new RuntimeException('dynamic_eligibility_scope_changed');
            }
        }

        $corridors = self::corridorTuples($decoded);
        // Discovery retains incomplete observations. Execution still uses matchingRows()/select().
        $rows = self::discoveryMatchingRows($decoded, $binding['destination_country'], $beneficiary->currency, $beneficiary->payout_method);
        $listing = ['status' => $rows === [] ? 'NOT_LISTED' : 'LISTED', 'eligible' => false,
            'matches' => array_map(static fn (array $row): array => array_intersect_key($row, array_flip(self::CORRIDOR_FIELDS)), $rows),
            'reason_codes' => $rows === [] ? ['dynamic_customer_corridor_not_permitted'] : self::discoveryMetadataReasons($rows)];
        $budget ??= DynamicAcquisitionBudget::start();
        $budget->check();
        $this->assertDiscoveryScope($binding, $user, $beneficiary);
        if (isset($started)) {
            Cache::put($cacheKey, ['body' => $body, 'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors))->toISOString()],
                $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors)));
        }
        return [...$listing, 'corridors' => $corridors, 'response_sha256' => hash('sha256', $body)];
    }

    /** Safe destination discovery only. No catalogue, registration, schema or pricing authority is inferred. */
    public static function corridorTuples(array $body): array
    {
        self::assertCustomerEnvelope($body);
        $tuples = [];
        foreach ($body['data'] as $row) {
            if (! is_array($row) || ! is_string($row['destination_currency'] ?? null)
                || preg_match('/^[A-Z][A-Z0-9]*$/D', $row['destination_currency']) !== 1
                || ! is_string($row['payout_method'] ?? null)
                || preg_match('/^[A-Z][A-Z0-9_]*$/D', $row['payout_method']) !== 1
                || ! is_array($row['destination_country'] ?? null) || ! array_is_list($row['destination_country'])) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            foreach ($row['destination_country'] as $country) {
                if (! is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
                    throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
                }
                // Well-formed unsupported codes/rails are not malformed provider responses.
                // No currency/country catalogue or routing defaults are supplied locally.
                if (! in_array($row['payout_method'], ['LOCAL', 'SWIFT'], true)
                    || preg_match('/^[A-Z]{3}$/D', $row['destination_currency']) !== 1) continue;
                $key = $country.'|'.$row['destination_currency'].'|'.$row['payout_method'];
                $tuples[$key] = ['destination_country' => $country,
                    'destination_currency' => $row['destination_currency'], 'payout_method' => $row['payout_method']];
            }
        }
        ksort($tuples, SORT_STRING);
        foreach ($tuples as &$tuple) {
            $rows = self::discoveryMatchingRows($body, $tuple['destination_country'], $tuple['destination_currency'], $tuple['payout_method']);
            $reasons = [];
            if (count($rows) > 1 && ! self::equivalentRows($rows)) $reasons[] = 'dynamic_customer_corridor_ambiguous';
            $reasons = [...$reasons, ...self::discoveryMetadataReasons($rows)];
            $tuple = [...$tuple, 'customer_listing' => 'LISTED', 'eligible' => false,
                'reason_codes' => array_values(array_unique($reasons))];
        }
        unset($tuple);
        return array_values($tuples);
    }

    private static function assertCustomerEnvelope(array $body): void
    {
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data'])
            || count($body['data']) > 10000
            || (array_key_exists('totalPages', $body) && $body['totalPages'] !== 1 && $body['totalPages'] !== 0)
            || (array_key_exists('hasMore', $body) && $body['hasMore'] !== false)
            || ($body['nextPage'] ?? null) !== null) {
            // The retained V1 contract is an unpaginated data[] envelope. Never invent V3 paging for it.
            throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
        }
    }

    /** Only after corridorTuples() validates the envelope and every row's tuple identity. */
    private static function discoveryMatchingRows(array $body, string $country, string $currency, string $rail): array
    {
        // Preserve all selected records, including incomplete/conflicting evidence, before projection.
        return array_values(array_filter($body['data'], static fn (array $row): bool =>
            $row['destination_currency'] === $currency && $row['payout_method'] === $rail
            && in_array($country, $row['destination_country'], true)));
    }

    private static function discoveryMetadataReasons(array $rows): array
    {
        foreach ($rows as $row) {
            if (array_diff(array_keys($row), self::CORRIDOR_FIELDS) !== []
                || ! is_string($row['routing_code_type'] ?? null) || trim($row['routing_code_type']) === ''
                || (array_key_exists('client_legal_entity', $row)
                    && (! is_array($row['client_legal_entity']) || ! array_is_list($row['client_legal_entity'])
                        || count(array_filter($row['client_legal_entity'], 'is_string')) !== count($row['client_legal_entity'])))
                || (array_key_exists('ignoreLookup', $row) && $row['ignoreLookup'] !== false)) {
                return ['dynamic_customer_corridor_response_contract_unavailable'];
            }
        }
        return [];
    }

    public function assertDiscoveryScope(array $binding, User $user, Beneficiary $beneficiary): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_eligibility_network_requires_no_transaction');
        }
        $this->assertLocalScope($binding, $user, $beneficiary);
    }

    /** Existing local checks only; safe under owner locks, with no provider I/O. */
    public function assertLocalScope(array $binding, User $user, Beneficiary $beneficiary): void
    {
        $this->assertScope($binding, $user, $beneficiary);
        $account = UserProviderAccount::query()->findOrFail($binding['provider_account_id']);
        $wallet = Balance::query()->findOrFail($binding['balance_id']);
        $current = Beneficiary::query()->findOrFail($beneficiary->id);
        $owner = User::query()->findOrFail($user->id);
        if ($wallet->currency !== 'USD' || $account->status !== 'active' || strtolower((string) $account->provider_status) !== 'clear'
            || ! in_array($account->provider_sub_status, [null, ''], true) || $account->security_conflict_at !== null
            || $owner->status !== 'active' || ! in_array($owner->kyc_status, ['approved', 'verified'], true)
            || ! in_array($owner->kycProfile?->status, ['approved', 'verified'], true)
            || $owner->kycProfile?->applicant_type !== $user->kycProfile?->applicant_type
            || ! in_array($current->status, ['active', 'approved', 'verified'], true)
            || ! DynamicAccountEligibility::permitsAuxiliaryObservations($account->compliance_status, $account->odd_status)
            || ! DynamicTransferConfirmationService::permitsRfi($account) || $account->reconciliation_status !== 'reconciled'
            || $account->customer_id_verified_at === null || $account->wallet_id_verified_at === null
            || $account->customer_id_verified_at->isFuture() || $account->wallet_id_verified_at->isFuture()
            || (isset($binding['customer_verified_at']) && $binding['customer_verified_at'] !== $account->customer_id_verified_at->toISOString())
            || (isset($binding['wallet_verified_at']) && $binding['wallet_verified_at'] !== $account->wallet_id_verified_at->toISOString())
            || DynamicReceivingAccountBinding::fingerprintForBinding($current, $binding) !== DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding)) {
            throw new RuntimeException('dynamic_eligibility_scope_changed');
        }
    }

    public function observe(User $user, Beneficiary $beneficiary, NiumDynamicPayoutQuote $quote,
        string $legalEntity, array $amounts): array
    {
        $evidence = $this->options($user, $beneficiary, $quote->binding, $legalEntity, $quote->id,
            PayoutAmountMode::from($quote->binding['amount_mode']));
        self::assertAmounts($evidence['schema_observation'], $beneficiary->currency,
            PayoutAmountMode::from($quote->binding['amount_mode']), $amounts);

        return $evidence;
    }

    /** Customer-scoped options use the same authenticated tuple/schema as Review. */
    public function options(User $user, Beneficiary $beneficiary, array $binding,
        string $legalEntity, ?string $reference = null, ?PayoutAmountMode $mode = null,
        ?\DateTimeImmutable $evidenceDeadline = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_eligibility_network_requires_no_transaction');
        }
        $budget ??= DynamicAcquisitionBudget::start();
        $started = now();
        // Financial V2 may already have an earlier Details/fee/quote deadline.
        // Carry it into each GET; the options pair cannot start a new window for it.
        if ($evidenceDeadline !== null) $evidenceDeadline = min($evidenceDeadline, $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Options))->toDateTimeImmutable());
        if ($evidenceDeadline !== null) $budget = $budget->boundedBy($evidenceDeadline);
        $countryBinding = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($binding);
        $catalogue = null;
        if ($countryBinding !== []) {
            $catalogue = app(DynamicCorridorDiscovery::class)->listing($user, $beneficiary, $binding,
                fn () => $this->assertDiscoveryScope($binding, $user, $beneficiary), $budget);
            if ($catalogue['status'] !== 'LISTED') throw new RuntimeException('dynamic_client_corridor_not_listed');
            $evidenceDeadline = min($evidenceDeadline ?? new \DateTimeImmutable($catalogue['expires_at']), new \DateTimeImmutable($catalogue['expires_at']));
            $budget = $budget->boundedBy($evidenceDeadline);
        }
        $bodies = [];
        foreach (['customer_corridors', 'payout_schema'] as $endpoint) {
            $bodies[$endpoint] = $this->read($user, $beneficiary, $binding, $endpoint, $reference, $started,
                evidenceDeadline: $evidenceDeadline, budget: $budget);
            if ($endpoint === 'customer_corridors') {
                try {
                    ExactProviderJson::decode($bodies[$endpoint]);
                    $body = json_decode($bodies[$endpoint], true, 64, JSON_THROW_ON_ERROR);
                } catch (\Throwable $exception) {
                    throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable', previous: $exception);
                }
                foreach (['clientHashId' => 'client', 'customerHashId' => 'customer'] as $field => $key) {
                    if (array_key_exists($field, $body) && $body[$field] !== $binding[$key]) {
                        throw new RuntimeException('dynamic_eligibility_scope_changed');
                    }
                }
                $selected = self::select($body, $binding['destination_country'], $beneficiary->currency, $legalEntity, $beneficiary->payout_method);
                // CLEAR customer + authenticated exact V1 tuple establishes corridor
                // support. Spend may omit the optional OAS example metadata.
            } else {
                $schema = self::schemaObservation($bodies[$endpoint], [
                    ...array_intersect_key($binding, array_flip(['base_url', 'client', 'customer'])),
                    'currency' => $beneficiary->currency,
                    'path' => $this->nium->path(NiumEntitlementEvidenceTransport::ENDPOINTS[$endpoint],
                        ['client' => $binding['client'], 'customer' => $binding['customer'], 'currencyCode' => $beneficiary->currency]),
                    'query' => ['destinationCountry' => $binding['destination_country'], 'payoutMethod' => $beneficiary->payout_method],
                ], $mode);
                // schemaObservation validates the exact origin, endpoint, tuple
                // and returned dialect. A blanket origin grant supplies no evidence.
            }
        }
        $observation = ['version' => 'nium-customer-payout-v2',
            'selection' => $selected, 'currency_scales' => $schema['currency_scales'],
            'supported_amount_modes' => $schema['supported_amount_modes'],
            'schema_observation' => $schema,
            'customer_corridors_sha256' => hash('sha256', $bodies['customer_corridors']),
            'payout_schema_sha256' => hash('sha256', $bodies['payout_schema']),
            'observed_at' => now()->toISOString(), 'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Options))->toISOString(),
            'scope' => array_intersect_key($binding, array_flip(['base_url', 'client', 'customer', 'wallet',
                ...array_keys(\App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($binding)),
                ...(isset($binding['country_binding_version']) ? ['destination_country'] : [])]))];
        if ($catalogue !== null) {
            $observation['client_catalogue_sha256'] = $catalogue['response_sha256'];
            $observation['expires_at'] = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::utc(
                min(new \DateTimeImmutable($observation['expires_at']), $evidenceDeadline));
        }
        // Reusable schema/entitlement observation only. Its short local lifetime
        // is never financial validity or permission to issue verified terms.
        Cache::put(self::retainedOptionsKey($binding, $beneficiary), $observation, new \DateTimeImmutable($observation['expires_at']));
        return $observation;
    }

    /** Never refresh on a miss. Candidate orchestration cannot expand transport admission. */
    public function retainedOptions(array $binding, User $user, Beneficiary $beneficiary): ?array
    {
        $this->assertLocalScope($binding, $user, $beneficiary);
        return $this->validatedOptionsObservation($binding, Cache::get(self::retainedOptionsKey($binding, $beneficiary)));
    }

    /** Same scope/freshness checks, using the exact Financial V2 request's sealed observation. */
    public function retainedOptionsObservation(array $binding, User $user, Beneficiary $beneficiary, mixed $value): ?array
    {
        $this->assertLocalScope($binding, $user, $beneficiary);
        return $this->validatedOptionsObservation($binding, $value);
    }

    private function validatedOptionsObservation(array $binding, mixed $value): ?array
    {
        if (! is_array($value) || ($value['version'] ?? null) !== 'nium-customer-payout-v2'
            || ! is_string($value['expires_at'] ?? null) || ! is_string($value['observed_at'] ?? null)
            || ! is_array($value['scope'] ?? null) || ! is_array($value['currency_scales'] ?? null)
            || ! is_array($value['supported_amount_modes'] ?? null)) return null;
        if (isset($binding['country_binding_version']) && (! is_string($value['client_catalogue_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $value['client_catalogue_sha256']) !== 1)) return null;
        $scope = $value['scope'];
        $expected = array_intersect_key($binding, array_flip(['base_url', 'client', 'customer', 'wallet',
                ...array_keys(\App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($binding)),
                ...(isset($binding['country_binding_version']) ? ['destination_country'] : [])]));
        ksort($scope, SORT_STRING); ksort($expected, SORT_STRING);
        try {
            $observed = new \DateTimeImmutable($value['observed_at']);
            $expires = new \DateTimeImmutable($value['expires_at']);
        } catch (\Throwable) { return null; }
        if ($observed > now()->toDateTimeImmutable() || $expires <= now()->toDateTimeImmutable()
            || $expires <= $observed || $expires > $observed->modify('+'.DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Options).' seconds')
            || $scope !== $expected) return null;
        return $value;
    }

    private static function retainedOptionsKey(array $binding, Beneficiary $beneficiary): string
    {
        // Stable selectors, independent of optional metadata on historical bindings.
        return 'nium:dynamic:candidate-options:v1:'.hash('sha256', json_encode([
            $binding['base_url'], $binding['client'], $binding['customer'], $binding['wallet'],
            (string) $binding['owner'], (int) $binding['provider_account_id'], (int) $binding['balance_id'],
            (int) $beneficiary->id, DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding),
        ], JSON_THROW_ON_ERROR));
    }

    private function read(User $user, Beneficiary $beneficiary, array $binding, string $endpoint,
        ?string $reference, \Carbon\CarbonInterface $started, bool $listing = false,
        ?\DateTimeImmutable $evidenceDeadline = null, ?DynamicAcquisitionBudget $budget = null): string
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_eligibility_network_requires_no_transaction');
        }
        $this->assertScope($binding, $user, $beneficiary);
        if ($evidenceDeadline !== null) DynamicFinancialEvidenceDiagnostics::deadline('options', $evidenceDeadline);
        $path = $this->nium->path(NiumEntitlementEvidenceTransport::ENDPOINTS[$endpoint],
            ['client' => $binding['client'], 'customer' => $binding['customer'], 'currencyCode' => $beneficiary->currency]);
        $environment = DynamicPayoutEnvironment::configured();
        $query = $endpoint === 'payout_schema' ? ['destinationCountry' => $binding['destination_country'], 'payoutMethod' => $beneficiary->payout_method] : [];
        if ($endpoint === 'customer_corridors') {
            $environment->assertCustomerCorridorsReadEndpoint($path, $binding['client'], $binding['customer']);
        } else {
            $environment->payoutSchemaDialect($path, $query, $binding['client'], $binding['customer'], $beneficiary->currency);
        }
        $expectedUrl = $environment->origin.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $budget ??= DynamicAcquisitionBudget::start();
        $budget = $budget->boundedBy(DynamicEvidenceValidityPolicy::deadline(
            $listing ? DynamicEvidenceKind::Corridors : DynamicEvidenceKind::Options, $started));
        if ($evidenceDeadline !== null) $budget = $budget->boundedBy($evidenceDeadline);
        $operation = $listing ? 'dynamic_customer_corridor_listing' : 'dynamic_'.$endpoint;
        $response = DynamicPreparationGet::run($operation, $path, $query, $budget,
            fn () => $this->assertDiscoveryScope($binding, $user, $beneficiary),
            function (DynamicPreparationGetAttempt $attempt) use ($path, $query, $user, $listing, $endpoint, $reference, $beneficiary, $binding, $environment, $expectedUrl, $evidenceDeadline) {
            $dispatched = false;
            $response = $this->nium->get(path: $path,
            query: $query,
            user: $user, operation: $listing ? 'dynamic_customer_corridor_listing' : 'dynamic_'.$endpoint,
            externalReference: $reference ?? (string) $beneficiary->id,
            beforeDispatch: function (Request $request) use ($binding, $user, $beneficiary, $path, $query, $endpoint, $environment, $expectedUrl, $evidenceDeadline, &$dispatched): void {
                if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
                    throw new RuntimeException('dynamic_eligibility_network_requires_no_transaction');
                }
                $this->assertScope($binding, $user, $beneficiary);
                if ($endpoint === 'customer_corridors') {
                    $environment->assertCustomerCorridorsReadEndpoint($path, $binding['client'], $binding['customer']);
                } else {
                    $environment->payoutSchemaDialect($path, $query, $binding['client'], $binding['customer'], $beneficiary->currency);
                }
                if ($dispatched || $request->method() !== 'GET' || $request->url() !== $expectedUrl) {
                    throw new RuntimeException('dynamic_eligibility_scope_changed');
                }
                if ($evidenceDeadline !== null) DynamicFinancialEvidenceDiagnostics::deadline('options', $evidenceDeadline);
                $dispatched = true;
            }, preparationAttempt: $attempt);
            if (! $dispatched) throw new RuntimeException('dynamic_eligibility_scope_changed');
            return $response;
        });
        $this->assertScope($binding, $user, $beneficiary);
        if ($evidenceDeadline !== null) DynamicFinancialEvidenceDiagnostics::deadline('options', $evidenceDeadline);
        if ($response->status() !== 200 || strlen($response->body()) > 1048576
            || $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Options))->isPast()) {
            throw new RuntimeException('dynamic_'.$endpoint.'_unavailable');
        }
        return $response->body();
    }

    /** Preserve every matching row. A listing alone never authorizes an instruction. */
    public static function listing(array $body, string $country, string $currency, string $rail = 'LOCAL'): array
    {
        $matches = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(self::CORRIDOR_FIELDS)),
            self::matchingRows($body, $country, $currency, $rail));

        return ['status' => $matches === [] ? 'NOT_LISTED' : 'LISTED', 'eligible' => false,
            'matches' => $matches, 'reason_codes' => $matches === [] ? ['dynamic_customer_corridor_not_permitted'] : []];
    }

    /** Keep full records for equivalence checks, before the public listing projection. */
    private static function matchingRows(array $body, string $country, string $currency, string $rail): array
    {
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data'])) {
            throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
        }
        $matches = [];
        foreach ($body['data'] as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            if (($row['destination_currency'] ?? null) !== $currency
                || ($row['payout_method'] ?? null) !== $rail) continue;
            if (! is_array($row['destination_country'] ?? null) || ! array_is_list($row['destination_country'])) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            foreach ($row['destination_country'] as $value) {
                if (! is_string($value)) {
                    throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
                }
            }
            if (! in_array($country, $row['destination_country'], true)) continue;
            if (! is_string($row['routing_code_type'] ?? null)) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            if (array_key_exists('client_legal_entity', $row)
                && (! is_array($row['client_legal_entity']) || ! array_is_list($row['client_legal_entity'])
                || count(array_filter($row['client_legal_entity'], 'is_string')) !== count($row['client_legal_entity']))) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            if (array_key_exists('ignoreLookup', $row) && ! is_bool($row['ignoreLookup'])) {
                throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
            }
            $matches[] = $row;
        }
        return $matches;
    }

    /** Select one customer-scoped tuple, allowing only complete, proven duplicate records. */
    public static function select(array $body, string $country, string $currency, string $entity, string $rail = 'LOCAL'): array
    {
        $matches = self::matchingRows($body, $country, $currency, $rail);
        if ($matches === []) {
            throw new RuntimeException('dynamic_customer_corridor_not_permitted');
        }
        if (count($matches) > 1 && ! self::equivalentRows($matches)) {
            throw new RuntimeException('dynamic_customer_corridor_ambiguous');
        }
        // Use a representative only after every full matching record is proven equivalent.
        $row = $matches[0];
        // The caller supplies entity from the authenticated original registration
        // request. A missing corridor field neither supplies nor changes that entity.
        if (preg_match('/^[A-Z]{2}$/D', $entity) !== 1) {
            throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        }
        if (array_key_exists('client_legal_entity', $row)
            && ! in_array('LEGAL_ENTITY_'.$entity, $row['client_legal_entity'], true)) {
            throw new RuntimeException('dynamic_customer_corridor_not_permitted');
        }
        // Retain the existing refusal for an explicit unsupported lookup-bypass
        // flag. Absence has no assigned value and creates no lookup policy.
        if (array_key_exists('ignoreLookup', $row) && $row['ignoreLookup'] !== false) {
            throw new RuntimeException('dynamic_customer_corridor_response_contract_unavailable');
        }
        return ['legal_entity' => $entity, 'destination_country' => $country,
            'destination_currency' => $currency, 'payout_method' => $rail, 'routing_code_type' => $row['routing_code_type']];
    }

    private static function equivalentRows(array $rows): bool
    {
        $reference = null;
        foreach ($rows as $row) {
            // Optional metadata may be absent. Require the four core fields,
            // then compare complete records without inferring optional values.
            if (array_diff(['destination_currency', 'payout_method', 'destination_country', 'routing_code_type'], array_keys($row)) !== []
                || array_diff(array_keys($row), self::CORRIDOR_FIELDS) !== []
                || ! is_string($row['routing_code_type'] ?? null)
                || trim($row['routing_code_type']) === '') return false;
            ksort($row, SORT_STRING); // JSON object member order alone is immaterial.
            if ($reference !== null && $row !== $reference) return false;
            $reference = $row;
        }
        return true;
    }

    /** Structural/precision observation, never a partial JSON Schema instruction validator. */
    public static function schemaObservation(string $body, array $scope, ?PayoutAmountMode $mode = null): array
    {
        $environment = DynamicPayoutEnvironment::resolve($scope['base_url']);
        $currency = $scope['currency'];
        $dialect = $environment->payoutSchemaDialect($scope['path'], $scope['query'],
            $scope['client'], $scope['customer'], $currency);
        $spend = $environment->origin === 'https://api.spend.nium.com';
        try {
            $root = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            // Preserve the documented gateway string encoding without accepting it on Spend.
            if (! $spend && is_string($root)) {
                $body = $root;
                $root = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            }
            $schema = ExactProviderJson::decode($body);
        } catch (\Throwable $exception) {
            throw new RuntimeException('dynamic_payout_schema_contract_unavailable', previous: $exception);
        }
        if (! ($root instanceof \stdClass) || ($schema['$schema'] ?? null) !== $dialect
            || ($schema['type'] ?? null) !== 'object' || ! self::schemaProperties($root->properties ?? null)
            || ! self::requiredNames($root->required ?? null) || $root->required === []
            || (property_exists($root, 'allOf')
                && (! is_array($root->allOf) || ! array_is_list($root->allOf) || $root->allOf === []))) {
            throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
        }
        $amountRequirements = $root->required;
        foreach ($root->allOf ?? [] as $condition) {
            if (! ($condition instanceof \stdClass) || ! (($condition->if ?? null) instanceof \stdClass)
                || ! (($condition->then ?? null) instanceof \stdClass)) {
                throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
            }
            foreach ([$condition->if, $condition->then] as $branch) {
                if ((property_exists($branch, 'required') && ! self::requiredNames($branch->required))
                    || (property_exists($branch, 'properties') && ! self::schemaProperties($branch->properties))) {
                    throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
                }
            }
            // Retained AUD/JPY payout schemas add only beneficiary-name formatting.
            // Recognise that exact non-financial grammar, retaining both branches
            // for mandatory provider instruction validation; never evaluate a name
            // or promote this observation to financial authority here.
            // Retained evidence covers destination-only amount declarations.
            if (in_array('payout.destinationAmount', $root->required, true)
                && ! property_exists($root->properties, 'payout.sourceAmount')
                && self::beneficiaryNameFormattingCondition($condition)) {
                continue;
            }
            // Retain only the documented properties/const -> required subset.
            // This recognises structure, never evaluates or satisfies the condition.
            if (array_diff(array_keys(get_object_vars($condition)), ['if', 'then']) !== []
                || array_diff(array_keys(get_object_vars($condition->if)), ['properties', 'required']) !== []
                || array_diff(array_keys(get_object_vars($condition->then)), ['required']) !== []) {
                throw new RuntimeException('dynamic_payout_schema_conditional_unsupported');
            }
            foreach (($condition->if->properties ?? new \stdClass) as $property) {
                if (! ($property instanceof \stdClass) || ! property_exists($property, 'const')
                    || array_keys(get_object_vars($property)) !== ['const']
                    || (! is_scalar($property->const) && $property->const !== null)) {
                    throw new RuntimeException('dynamic_payout_schema_conditional_unsupported');
                }
            }
            // Amount names have the same documented meaning in required and
            // then.required. Retain the condition; do not assume its predicate
            // matches a registered-beneficiary request. Nium must validate the
            // exact remittance body, including its resolved beneficiary/remitter.
            $amountRequirements = [...$amountRequirements, ...($condition->then->required ?? [])];
        }
        if (array_diff(array_keys(get_object_vars($root)), ['$schema', '$id', 'type', 'title',
            'description', 'properties', 'required', 'allOf']) !== []) {
            throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
        }
        if (! property_exists($root->properties, 'payout.destinationAmount')) {
            throw new RuntimeException('dynamic_payout_schema_destination_amount_unverified');
        }
        // USD funding already has a two-decimal ceiling in the retained remittance
        // contract and FinalizedUsdPayoutPreparation. This is not source-mode evidence.
        // An explicit source property can narrow that ceiling, never widen it.
        $scales = ['USD' => 2];
        $limits = [];
        foreach (['payout.sourceAmount' => 'USD', 'payout.destinationAmount' => $currency] as $name => $code) {
            if (! property_exists($root->properties, $name)) continue;
            $property = $root->properties->{$name};
            if (! ($property instanceof \stdClass) || ($property->type ?? null) !== 'number'
                || array_diff(array_keys(get_object_vars($property)), ['$id', 'title', 'description',
                    'type', 'minimum', 'maximum', 'maximumDecimals']) !== []
                || ! in_array($property->maximumDecimals ?? null, [0, 1, 2, '0', '1', '2'], true)) {
                throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
            }
            $scales[$code] = (int) $property->maximumDecimals;
            $limits[$name] = [];
            foreach (['minimum', 'maximum'] as $bound) {
                if (property_exists($property, $bound)) {
                    $limits[$name][$bound] = self::schemaBound($property->{$bound}, $schema['properties'][$name][$bound],
                        // The retained draft-07 example encodes maximum as a string.
                        ! $spend && $bound === 'maximum');
                }
            }
            if (isset($limits[$name]['minimum'], $limits[$name]['maximum'])
                && BigDecimal::of($limits[$name]['minimum'])->isGreaterThan($limits[$name]['maximum'])) {
                throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
            }
        }
        // Precision properties alone establish no amount mode. A required amount
        // (possibly conditional) supplies a candidate for non-settling validation,
        // never executable eligibility. An unconditional opposite amount still
        // rules out our single-amount request. Provider validation evaluates all
        // predicates/requirements for the selected registered instruction.
        $modes = ! isset($scales['USD'], $scales[$currency]) ? [] : array_values(array_filter(PayoutAmountMode::cases(),
            static fn (PayoutAmountMode $candidate): bool => property_exists($root->properties, 'payout.'.$candidate->quoteField())
                && in_array('payout.'.$candidate->quoteField(), $amountRequirements, true)
                && ! in_array($candidate === PayoutAmountMode::Source ? 'payout.destinationAmount' : 'payout.sourceAmount',
                    $root->required, true)));
        $modes = array_map(static fn (PayoutAmountMode $candidate): string => $candidate->value, $modes);
        if ($mode !== null && ! in_array($mode->value, $modes, true)) {
            throw new RuntimeException($mode === PayoutAmountMode::Source
                ? 'dynamic_payout_source_amount_contract_unverified' : 'dynamic_payout_destination_amount_contract_unverified');
        }
        return ['schema_uri' => $dialect, 'currency_scales' => $scales,
            'supported_amount_modes' => $modes, 'amount_limits' => $limits,
            // Retain the exact constraints, including number types/tokens, for evidence.
            // The summary alone never validates a complete payout instruction.
            'schema_json' => $body,
            'required' => $schema['required'], 'allOf' => $schema['allOf'] ?? [],
            'source_amount_present' => property_exists($root->properties, 'payout.sourceAmount'),
            'instruction_validated' => false, 'eligible' => false, 'requires_instruction_validation' => true];
    }

    /** Exact checks on quote amounts, repeated from retained schema bytes under admission locks. */
    public static function assertAmounts(array $schema, string $destinationCurrency, PayoutAmountMode $mode, array $amounts): void
    {
        foreach (['USD' => $amounts['quoted_principal']['amount'], $destinationCurrency => $amounts['quoted_destination_amount']['amount']] as $currency => $amount) {
            if (! isset($schema['currency_scales'][$currency])
                || ! (new Decimal($amount))->fitsScale($schema['currency_scales'][$currency])) {
                throw new RuntimeException('dynamic_payout_amount_precision_unsupported');
            }
        }
        // JSON Schema property bounds apply to the field present in the exact
        // single-amount remittance body, not to an omitted opposite amount field.
        $amount = BigDecimal::of($amounts[$mode === PayoutAmountMode::Source ? 'quoted_principal' : 'quoted_destination_amount']['amount']);
        $limits = $schema['amount_limits']['payout.'.$mode->quoteField()];
        if ((isset($limits['minimum']) && $amount->isLessThan($limits['minimum']))
            || (isset($limits['maximum']) && $amount->isGreaterThan($limits['maximum']))) {
            throw new RuntimeException('dynamic_payout_amount_out_of_schema_bounds');
        }
    }

    private static function schemaBound(mixed $native, mixed $token, bool $legacyString): string
    {
        // Native decoding verifies JSON number vs string; only the exact token
        // participates in arithmetic. Bound parsing is resource limited, not rounded.
        if ((! is_int($native) && ! is_float($native) && ! ($legacyString && is_string($native)))
            || ! is_string($token) || strlen($token) > 1024
            || preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE]([+-]?[0-9]{1,4}))?$/D', $token, $matches) !== 1
            || abs((int) ($matches[1] ?? 0)) > 1024) {
            throw new RuntimeException('dynamic_payout_schema_contract_unavailable');
        }

        return (string) BigDecimal::of($token);
    }

    private static function requiredNames(mixed $names): bool
    {
        return is_array($names) && array_is_list($names)
            && count(array_filter($names, static fn ($name): bool => is_string($name) && $name !== '')) === count($names)
            && count(array_unique($names)) === count($names);
    }

    private static function schemaProperties(mixed $properties): bool
    {
        if (! ($properties instanceof \stdClass)) return false;
        foreach ($properties as $property) {
            // JSON Schema nodes are objects or boolean schemas, never scalar defaults.
            if (! ($property instanceof \stdClass) && ! is_bool($property)) return false;
        }
        return true;
    }

    /** Narrow audited grammar from retained payout logs 31322/30235, independent of currency. */
    private static function beneficiaryNameFormattingCondition(\stdClass $condition): bool
    {
        $accountType = 'beneficiary.beneficiary.accountType';
        $name = 'beneficiary.beneficiary.name';
        if (count(get_object_vars($condition)) !== 3
            || array_diff(array_keys(get_object_vars($condition)), ['if', 'then', 'else']) !== []
            || array_diff(array_keys(get_object_vars($condition->if)), ['required', 'properties']) !== []
            || ($condition->if->required ?? null) !== [$accountType]
            || ! (($condition->if->properties ?? null) instanceof \stdClass)
            || array_keys(get_object_vars($condition->if->properties)) !== [$accountType]
            || ! ($condition->if->properties->{$accountType} instanceof \stdClass)
            || get_object_vars($condition->if->properties->{$accountType}) !== ['const' => 'INDIVIDUAL']) {
            return false;
        }
        // These are the two verbatim provider patterns, not locally invented name
        // rules. A changed pattern/keyword requires new evidence instead of silently
        // broadening the accepted conditional language. No regex executes here.
        $patterns = [
            'then' => <<<'PATTERN'
^(?=^[A-Za-z0-9\r\n /\-?:().,'&+]{1,140}$) *\S+(?: +\S+)+ *$
PATTERN,
            'else' => <<<'PATTERN'
^[A-Za-z0-9\r\n /\-?:().,'&+]{1,140}$
PATTERN,
        ];
        foreach ($patterns as $branchName => $pattern) {
            $branch = $condition->{$branchName} ?? null;
            if (! ($branch instanceof \stdClass) || array_keys(get_object_vars($branch)) !== ['properties']
                || ! ($branch->properties instanceof \stdClass)
                || array_keys(get_object_vars($branch->properties)) !== [$name]) {
                return false;
            }
            $constraint = $branch->properties->{$name};
            if (! ($constraint instanceof \stdClass)
                || array_diff(array_keys(get_object_vars($constraint)), ['type', 'pattern', 'description']) !== []
                || ($constraint->type ?? null) !== 'string' || ($constraint->pattern ?? null) !== $pattern
                || ! is_string($constraint->description ?? null)) {
                return false;
            }
        }
        return true;
    }

    private function assertScope(array $binding, User $user, Beneficiary $beneficiary): void
    {
        $environment = DynamicPayoutEnvironment::configured();
        $environment->assertBinding($binding['base_url']);
        $account = UserProviderAccount::query()->find($binding['provider_account_id'] ?? null);
        $wallet = Balance::query()->find($binding['balance_id'] ?? null);
        $currentBeneficiary = Beneficiary::query()->find($beneficiary->id);
        if ($this->nium->clientId() !== $binding['client'] || $account === null || $wallet === null
            || $currentBeneficiary === null || (string) ($binding['owner'] ?? '') !== (string) $user->id
            || (string) ($binding['beneficiary_id'] ?? '') !== (string) $currentBeneficiary->id
            || (string) $account->user_id !== (string) $user->id || (string) $wallet->user_id !== (string) $user->id
            || (string) $currentBeneficiary->user_id !== (string) $user->id
            || (string) $currentBeneficiary->provider_id !== (string) $account->provider_id
            || (string) $wallet->provider_id !== (string) $account->provider_id
            || $account->provider?->code !== 'nium' || $account->provider?->status !== 'active'
            || $account->external_customer_id !== $binding['customer']
            || $account->external_account_id !== $binding['wallet'] || $wallet->external_account_id !== $binding['wallet']
            || $currentBeneficiary->country_code !== $beneficiary->country_code
            || $currentBeneficiary->bank_country_code !== $beneficiary->bank_country_code
            || $currentBeneficiary->currency !== $beneficiary->currency
            || $currentBeneficiary->payout_method !== $beneficiary->payout_method
            || preg_match('/^[A-Z][A-Z0-9_]*$/D', (string) $beneficiary->payout_method) !== 1
            || (isset($binding['payout_method']) && $binding['payout_method'] !== $currentBeneficiary->payout_method)
            || (isset($binding['destination_country']) && ! DynamicReceivingAccountBinding::matchesCountries($currentBeneficiary, $binding))
            || (isset($binding['destination_currency']) && $binding['destination_currency'] !== $currentBeneficiary->currency)) {
            throw new RuntimeException('dynamic_eligibility_scope_changed');
        }
    }
}
