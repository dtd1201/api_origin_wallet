<?php

namespace App\Services\Nium;

use App\Models\Beneficiary;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEligibility;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Standard registration data only. Never authorizes a payout or infers account independence. */
final class NiumStandardBeneficiaryDataContext
{
    public function __construct(private readonly NiumService $nium, private readonly NiumSupportedCorridorService $corridors,
        private readonly NiumBeneficiaryCreateIdentity $identities) {}

    public function scope(Beneficiary $beneficiary): array
    {
        $scope = $this->identities->snapshot($beneficiary)['scope'];
        if ($scope === null) throw new RuntimeException('Beneficiary customer scope is unverified.');
        return $scope;
    }

    public function acquire(Beneficiary $beneficiary, string $method): array
    {
        $scope = $this->scope($beneficiary);
        // Configured rows are never provider entitlement for this path.
        $corridor = $this->corridors->assertSupported($beneficiary, $method, [], allowConfigured: false, standard: true);
        $endpoint = NiumEntitlementEvidenceTransport::ENDPOINTS['customer_corridors'];
        $key = 'nium:standard-beneficiary-customer:v1:'.hash('sha256', json_encode([$scope, $endpoint], JSON_THROW_ON_ERROR));
        $ttl = max(1, min(3600, (int) config('services.nium.supported_corridors_cache_seconds', 3600)));
        $customer = Cache::remember($key, $ttl, function () use ($beneficiary, $scope, $endpoint): array {
            $started = now()->toISOString();
            $response = $this->nium->get($this->nium->path($endpoint, ['client' => $scope['client'], 'customer' => $scope['customer']]), [], $beneficiary->user);
            if (! $response->successful()) throw new RuntimeException('Nium customer corridors unavailable.');
            ExactProviderJson::decode($response->body());
            $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            // Reuse the retained V1 envelope validator; do not invent V3 paging for V1.
            DynamicPayoutEligibility::corridorTuples($data);
            foreach (['clientHashId' => 'client', 'customerHashId' => 'customer'] as $field => $name) {
                if (array_key_exists($field, $data) && $data[$field] !== $scope[$name]) throw new RuntimeException('Nium customer corridor scope mismatch.');
            }
            $record = ['data' => $data, 'fetched_at' => $started, 'response_sha256' => hash('sha256', $response->body()), 'scope' => $scope];
            return [...$record, 'signature' => $this->sign($record)];
        });
        $signature = $customer['signature'] ?? '';
        unset($customer['signature']);
        if (! is_string($signature) || ! hash_equals($this->sign($customer), $signature) || ($customer['scope'] ?? null) !== $scope) {
            throw new RuntimeException('Nium customer corridor evidence is unverified.');
        }
        $this->fresh($customer['fetched_at'] ?? null, $ttl);
        $data = $customer['data'];
        $types = [];
        foreach ($data['data'] as $row) {
            if ($row['destination_currency'] !== strtoupper($beneficiary->currency) || $row['payout_method'] !== strtoupper($method)
                || ! in_array(strtoupper($beneficiary->destinationCountry()), $row['destination_country'], true)) continue;
            if (array_diff(array_keys($row), ['destination_currency', 'payout_method', 'destination_country', 'routing_code_type', 'client_legal_entity', 'ignoreLookup']) !== []
                || ! is_string($row['routing_code_type'] ?? null) || trim($row['routing_code_type']) === ''
                || (array_key_exists('ignoreLookup', $row) && $row['ignoreLookup'] !== false)) {
                throw new RuntimeException('Nium customer corridor contract is incomplete or conflicting.');
            }
            if (array_key_exists('client_legal_entity', $row)) {
                if (! is_array($row['client_legal_entity']) || ! array_is_list($row['client_legal_entity'])
                    || count(array_filter($row['client_legal_entity'], 'is_string')) !== count($row['client_legal_entity'])) {
                    throw new RuntimeException('Nium customer legal entity evidence is invalid.');
                }
                if (! in_array(NiumBeneficiaryService::CLIENT_LEGAL_ENTITY, $row['client_legal_entity'], true)) continue;
            }
            $types[] = strtoupper(trim($row['routing_code_type']));
        }
        $clientTypes = array_map(static fn (string $type): string => strtoupper(trim($type)), (array) ($corridor['routingCodeType'] ?? []));
        $types = array_values(array_unique(array_intersect($clientTypes, $types)));
        sort($types);
        if ($types === []) throw new NiumUnsupportedBeneficiaryCorridor('The customer has no matching verified receiving corridor.');
        $corridor['routingCodeType'] = $types;
        $record = ['version' => 1, 'scope' => $scope, 'company_country' => $beneficiary->country_code,
            'corridor' => $corridor, 'customer_response_sha256' => $customer['response_sha256'],
            'fetched_at' => min($customer['fetched_at'], $corridor['_provider_fetched_at']), 'ttl' => $ttl];
        return [...$record, 'signature' => $this->sign($record)];
    }

    public function withSchema(array $record, NiumBeneficiaryRequirementsResult $schema): array
    {
        $signature = $record['signature'] ?? '';
        unset($record['signature']);
        if (! hash_equals($this->sign($record), $signature)) throw new RuntimeException('Provider context integrity failure.');
        $record['schema'] = ['fetched_at' => $schema->fetchedAt, 'scope' => $schema->scope, 'fingerprint' => $schema->schemaFingerprint];
        return [...$record, 'signature' => $this->sign($record)];
    }

    public function assertCurrent(Beneficiary $beneficiary, ?array $record, bool $requireSchema = false): void
    {
        if ($record === null) throw new RuntimeException('Standard beneficiary provider evidence is missing.');
        $signature = $record['signature'] ?? '';
        unset($record['signature']);
        if (! is_string($signature) || ! hash_equals($this->sign($record), $signature) || ($record['version'] ?? null) !== 1
            || ($record['scope'] ?? null) !== $this->scope($beneficiary)
            || ($record['company_country'] ?? null) !== $beneficiary->country_code) throw new RuntimeException('Standard beneficiary evidence binding changed.');
        $account = app(NiumProviderAccountStateService::class)->assertEligible($beneficiary->user);
        if ((int) $account->provider_id !== (int) $beneficiary->provider_id
            || (int) $account->id !== (int) $record['scope']['provider_account_id']) {
            throw new RuntimeException('Standard beneficiary eligible provider account changed.');
        }
        $this->fresh($record['fetched_at'] ?? null, min($record['ttl'], max(1, (int) config('services.nium.supported_corridors_cache_seconds', 3600))));
        if ($requireSchema || isset($record['schema'])) {
            if (($record['schema']['scope'] ?? null) !== ['scope' => $record['scope'], 'company_country' => $record['company_country']]) {
                throw new RuntimeException('Standard schema customer scope mismatch.');
            }
            $this->fresh($record['schema']['fetched_at'] ?? null, max(1, (int) config('services.nium.beneficiary_requirements_cache_seconds', 3600)));
        }
        $row = $record['corridor'];
        $beneficiary->user->load('kycProfile', 'profile');
        $beneficiaryType = in_array(strtolower($beneficiary->beneficiary_type), ['company', 'business', 'corporate'], true) ? 'CORPORATE' : 'INDIVIDUAL';
        $type = $beneficiary->user->kycProfile?->applicant_type ?? $beneficiary->user->profile?->user_type;
        $customerType = in_array(strtolower((string) $type), ['company', 'business', 'corporate'], true) ? 'CORPORATE' : 'INDIVIDUAL';
        foreach (['destinationCountry' => strtoupper($beneficiary->destinationCountry()), 'destinationCurrency' => strtoupper($beneficiary->currency),
            'payoutMethod' => strtoupper((string) data_get($beneficiary->raw_data, 'nium.payoutMethod', data_get($beneficiary->raw_data, 'nium.payout_method', 'SWIFT'))),
            'beneficiaryAccountType' => $beneficiaryType, 'customerType' => $customerType] as $field => $value) {
            if (strtoupper((string) ($row[$field] ?? '')) !== $value) throw new RuntimeException('Standard beneficiary corridor context changed.');
        }
    }

    private function fresh(mixed $value, int $ttl): void
    {
        if (! is_string($value)) throw new RuntimeException('Provider evidence timestamp is missing.');
        $time = Carbon::parse($value);
        if ($time->isFuture() || $time->lt(now()->subSeconds($ttl))) throw new RuntimeException('Provider evidence is stale.');
    }

    private function sign(array $record): string
    {
        return hash_hmac('sha256', json_encode($record, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
