<?php

namespace App\Services\Nium;

use App\Models\Beneficiary;
use App\Services\Nium\DynamicConfirmation\DynamicCorridorDiscovery;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use Illuminate\Support\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class NiumSupportedCorridorService
{
    public function __construct(private readonly NiumService $niumService) {}

    /** Discover only the bank payout methods already supported by the wizard. */
    public function beneficiaryPayoutMethods(Beneficiary $beneficiary, bool $allowConfigured = true, bool $standard = false): array
    {
        $methods = [];
        foreach (['LOCAL', 'SWIFT'] as $method) {
            try {
                $this->assertSupported($beneficiary, $method, [], allowConfigured: $allowConfigured, standard: $standard);
                $methods[] = $method;
            } catch (NiumUnsupportedBeneficiaryCorridor) {
                // A successful lookup without an exact match does not admit this method.
            }
        }
        if ($methods === []) {
            throw new NiumUnsupportedBeneficiaryCorridor('No supported bank payout method exists for these beneficiary details.');
        }

        return $methods;
    }

    public function assertSupported(Beneficiary $beneficiary, string $payoutMethod, array $routingTypes,
        bool $allowConfigured = true, ?array $recorded = null, bool $refresh = false, bool $standard = false): array
    {
        // Opt-in strict evidence is confined to Standard registration; payout callers retain their contract.
        if ($standard) $allowConfigured = false;
        if ($standard && $recorded !== null) throw new RuntimeException('Standard registration requires verified provider discovery, not supplied corridor rows.');
        $accountType = in_array(strtolower((string) $beneficiary->beneficiary_type), ['company', 'business', 'corporate'], true)
            ? 'CORPORATE'
            : 'INDIVIDUAL';
        // Payout policy uses the KYC applicant type. Prefer the same authoritative
        // record here; older beneficiary-only integrations can lack a KYC profile.
        $customer = $beneficiary->user;
        $customerTypeValue = $customer?->kycProfile?->applicant_type
            ?? $customer?->profile?->user_type;
        $customerType = in_array(strtolower((string) $customerTypeValue), ['company', 'business', 'corporate'], true)
            ? 'CORPORATE'
            : 'INDIVIDUAL';
        $criteria = [
            'destinationCountry' => strtoupper($beneficiary->destinationCountry()),
            'destinationCurrency' => strtoupper($beneficiary->currency),
            'payoutMethod' => strtoupper($payoutMethod),
            'beneficiaryAccountType' => $accountType,
            'customerType' => $customerType,
            'page' => 0,
            'size' => 500,
            'order' => 'ASC',
        ];
        $corridors = $recorded ?? ($allowConfigured ? (array) config('services.nium.supported_corridors', []) : []);

        if ($corridors === [] && $recorded === null) {
            $endpoint = (string) config('services.nium.supported_corridors_endpoint', '');
            if ($endpoint === '') {
                throw new RuntimeException('Nium supported-corridor lookup is not configured.');
            }

            $cacheKey = ($standard ? 'nium:supported-corridor:v5:' : 'nium:supported-corridor:v4:').hash('sha256', json_encode([
                $criteria,
                $this->niumService->clientId(),
                config('services.nium.base_url'),
                $endpoint,
            ]));
            $fetch = function () use ($endpoint, $criteria, $beneficiary, $standard, $cacheKey): array {
                $started = now()->toISOString();
                $read = function (int $page) use ($endpoint, $criteria, $beneficiary, $standard): array {
                    $response = $this->niumService->get(
                        path: $this->niumService->path($endpoint, ['client' => $this->niumService->clientId()]),
                        query: [...$criteria, 'page' => $page, 'size' => $standard ? 100 : 500],
                        user: $beneficiary->user,
                    );

                    if (! $response->successful() || ! is_array($response->json())) {
                        throw new RuntimeException('Nium supported-corridor lookup failed.');
                    }

                    $data = $response->json();
                    if ($standard) {
                        ExactProviderJson::decode($response->body());
                        if (array_key_exists('clientHashId', $data) && $data['clientHashId'] !== $this->niumService->clientId()) {
                            throw new RuntimeException('Nium client corridor scope mismatch.');
                        }
                    }

                    return $data;
                };
                if (! $standard) {
                    $data = $read(0);
                    return array_is_list($data) ? $data : (array) ($data['content'] ?? []);
                }
                $rows = DynamicCorridorDiscovery::collectPages($read);
                return ['rows' => $rows, 'fetched_at' => $started,
                    'signature' => hash_hmac('sha256', json_encode([$cacheKey, $rows, $started], JSON_THROW_ON_ERROR), (string) config('app.key'))];
            };
            $corridors = $refresh ? $fetch() : Cache::remember($cacheKey,
                $standard ? max(1, min(3600, (int) config('services.nium.supported_corridors_cache_seconds', 3600)))
                    : (int) config('services.nium.supported_corridors_cache_seconds', 3600), $fetch);
            if ($standard) {
                $rows = $corridors['rows'] ?? null;
                $fetched = $corridors['fetched_at'] ?? null;
                if (! is_array($rows) || ! is_string($fetched) || ! is_string($corridors['signature'] ?? null)
                    || ! hash_equals(hash_hmac('sha256', json_encode([$cacheKey, $rows, $fetched], JSON_THROW_ON_ERROR), (string) config('app.key')), $corridors['signature'])
                    || Carbon::parse($fetched)->isFuture()
                    || Carbon::parse($fetched)->lt(now()->subSeconds(max(1, min(3600, (int) config('services.nium.supported_corridors_cache_seconds', 3600)))))) {
                    throw new RuntimeException('Nium client corridor evidence is stale or unverified.');
                }
                $corridors = $rows;
                $providerFetchedAt = $fetched;
            }
        }

        unset($criteria['page'], $criteria['size'], $criteria['order']);

        $matchesCriteria = function ($corridor) use ($criteria): bool {
            if (! is_array($corridor)) {
                return false;
            }

            foreach ($criteria as $key => $value) {
                if (strtoupper((string) Arr::get($corridor, $key)) !== $value) {
                    return false;
                }
            }

            return true;
        };

        if ($standard) {
            $matches = collect($corridors)->filter($matchesCriteria);
            // Do not let provider row order choose between contradictory capabilities.
            $canonical = static function (array $row) use (&$canonical): array {
                if (! array_is_list($row)) ksort($row);
                return array_map(static fn ($value) => is_array($value) ? $canonical($value) : $value, $row);
            };
            $meanings = $matches->map(fn (array $row) => json_encode($canonical($row), JSON_THROW_ON_ERROR))->unique();
            if ($meanings->count() > 1) throw new RuntimeException('Nium client corridor capabilities are ambiguous.');
            $match = $matches->first();
        } else {
            $match = collect($corridors)->first($matchesCriteria);
        }

        if (! is_array($match)) {
            throw new NiumUnsupportedBeneficiaryCorridor('The Nium beneficiary corridor, payout method, or account type is not supported.');
        }

        $allowedRouting = array_values(array_filter(array_map('strtoupper', (array) ($match['routingCodeType'] ?? []))));
        if (is_string($match['routingCodeType'] ?? null)) {
            $allowedRouting = [strtoupper($match['routingCodeType'])];
        }

        if ($routingTypes !== [] && $allowedRouting === []) {
            throw new RuntimeException('Nium corridor is missing authoritative routing types.');
        }

        foreach ($routingTypes as $routingType) {
            if ($allowedRouting !== [] && ! in_array(strtoupper($routingType), $allowedRouting, true)) {
                throw new RuntimeException('The beneficiary routing type is not supported for this Nium corridor.');
            }
        }

        return isset($providerFetchedAt) ? [...$match, '_provider_fetched_at' => $providerFetchedAt] : $match;
    }
}
