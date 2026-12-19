<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Models\Beneficiary;
use App\Models\User;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEligibility;
use App\Services\Wallet\Concurrency\OwnerFirst;
use RuntimeException;

/** Selection/readiness projection over the existing customer and registration adapters. */
final class NiumDynamicBeneficiaryOptions
{
    public function __construct(private readonly DynamicPayoutEligibility $eligibility,
        private readonly NiumBeneficiaryService $beneficiaries) {}

    public function options(User $user, array $input): array
    {
        OwnerFirst::outside();
        $observation = $this->eligibility->customerCapabilities($user);
        $scope = $observation['scope'];
        $provider = \App\Support\PrimaryProvider::resolveForRequest($scope['provider_id']);
        $provider->assertSupportsCapability('beneficiary');
        // Never expose provider customer/client/wallet identifiers in the public projection.
        unset($observation['scope']);
        $country = $input['destination_country'] ?? null;
        $currency = $input['destination_currency'] ?? null;
        $method = $input['payout_method'] ?? null;
        $candidates = array_values(array_filter($observation['tuples'], static fn (array $tuple): bool =>
            $tuple['status'] === 'SUPPORTED_CANDIDATE'));
        $countries = $this->values($candidates, 'destination_country');
        $countryTuples = array_values(array_filter($candidates, static fn ($tuple) => $country === null || $tuple['destination_country'] === $country));
        $currencyTuples = array_values(array_filter($countryTuples, static fn ($tuple) => $currency === null || $tuple['destination_currency'] === $currency));
        $result = [...$observation, 'source_currency' => 'USD', 'provider_id' => $scope['provider_id'],
            'provider_account_id' => $scope['provider_account_id'], 'countries' => $countries,
            'currencies' => $country === null ? [] : $this->values($countryTuples, 'destination_currency'),
            'payout_methods' => $currency === null ? [] : $this->values($currencyTuples, 'payout_method'),
            'selection' => ['beneficiary_country' => $input['country_code'] ?? null, 'destination_country' => $country,
                'destination_currency' => $currency, 'payout_method' => $method, 'beneficiary_type' => $input['beneficiary_type'] ?? null],
            'registration_eligible' => false, 'eligibility_scope' => 'BENEFICIARY_REQUIREMENTS_ONLY',
            'confirmable' => false, 'fields' => [], 'routing_code_types' => [],
            'payment' => self::paymentClassification($currency, $input['country_code'] ?? null, $country)];
        if (! isset($input['beneficiary_type'])) return $result;
        $selected = array_values(array_filter($currencyTuples, static fn ($tuple) => $tuple['payout_method'] === $method));
        if (count($selected) !== 1) throw new NiumUnsupportedBeneficiaryCorridor('Customer corridor is not a supported candidate.');

        // The existing HTTP create path uses this exact pipeline, including strict
        // client paging, customer/type intersection, schema provenance and identity policy.
        $beneficiary = new Beneficiary(['user_id' => $user->id, 'provider_id' => $scope['provider_id'],
            'country_code' => $input['country_code'], 'bank_country_code' => $country, 'currency' => $currency,
            'beneficiary_type' => $input['beneficiary_type'], 'raw_data' => ['nium' => ['payoutMethod' => $method]]]);
        $beneficiary->setRelation('user', $user->fresh(['kycProfile', 'profile']));
        [$corridor, $schema] = $this->beneficiaries->requirements($beneficiary, standard: true);
        $registrationScope = $beneficiary->standardCreateEvidence['scope'] ?? [];
        foreach (['user_id' => 'owner_id', 'provider_id' => 'provider_id', 'provider_account_id' => 'provider_account_id',
            'client' => 'client', 'customer' => 'customer', 'origin' => 'origin', 'customer_verified_at' => 'customer_verified_at'] as $field => $binding) {
            if (($registrationScope[$field] ?? null) !== $scope[$binding]) throw new RuntimeException('dynamic_eligibility_scope_changed');
        }
        $customerRouting = [];
        foreach ($selected[0]['routing_variants'] as $variant) {
            if (isset($variant['client_legal_entity']) && ! in_array($scope['legal_entity'], $variant['client_legal_entity'], true)) continue;
            $customerRouting[] = $variant['routing_code_type'];
        }
        if ($schema->routingCodeTypes === [] || array_diff($schema->routingCodeTypes, $customerRouting) !== []) {
            throw new NiumUnsupportedBeneficiaryCorridor('Current customer routing does not match registration evidence.');
        }
        $customerCountries = $corridor['customerCountry'] ?? null;
        $customerCountries = is_string($customerCountries) ? [$customerCountries] : $customerCountries;
        if (! is_array($customerCountries) || ! array_is_list($customerCountries)
            || count(array_filter($customerCountries, static fn ($value) => is_string($value) && preg_match('/^[A-Z]{2}$/D', $value) === 1)) !== count($customerCountries)
            || ! in_array($scope['customer_country'], $customerCountries, true)) {
            throw new NiumUnsupportedBeneficiaryCorridor('Client customer-country context is not verified.');
        }
        $expectedType = in_array($input['beneficiary_type'], ['business', 'company', 'corporate'], true) ? 'CORPORATE' : 'INDIVIDUAL';
        foreach (['destinationCountry' => $country, 'destinationCurrency' => $currency, 'payoutMethod' => $method,
            'customerType' => $scope['customer_type'], 'beneficiaryAccountType' => $expectedType] as $name => $value) {
            if (($schema->dimensions[$name] ?? null) !== $value) throw new RuntimeException('dynamic_eligibility_scope_changed');
        }
        if ($this->eligibility->capabilityScope($user) !== $scope || now()->greaterThanOrEqualTo($observation['expires_at'])) {
            throw new RuntimeException('dynamic_customer_capability_evidence_expired');
        }
        $schema->assertTrusted((int) config('services.nium.beneficiary_requirements_cache_seconds', 3600));
        $context = $beneficiary->standardCreateEvidence;
        $expires = min(new \DateTimeImmutable($observation['expires_at']),
            (new \DateTimeImmutable($schema->fetchedAt))->modify('+'.max(1, (int) config('services.nium.beneficiary_requirements_cache_seconds', 3600)).' seconds'),
            (new \DateTimeImmutable($context['fetched_at']))->modify('+'.$context['ttl'].' seconds'));
        if ($expires <= now()->toDateTimeImmutable()) throw new RuntimeException('dynamic_customer_capability_evidence_expired');
        return [...$result, 'status' => 'READY_FOR_REGISTRATION', 'registration_eligible' => true,
            'expires_at' => $expires->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'dimensions' => $schema->dimensions, 'routing_code_types' => $schema->routingCodeTypes, 'fields' => $schema->fields,
            'schema_observed_at' => $schema->fetchedAt,
            'client_requirements' => array_intersect_key($corridor, array_flip(['mandatoryDataRequirement',
                'supportingDocuments', 'minimumAmount', 'maximumAmount', 'limitCurrency', 'accountVerification', 'fxSource', 'deliveryTAT'])),
            'registration' => ['endpoint' => '/api/user/users/'.$user->id.'/beneficiaries',
                'requires_client_request_id' => true, 'revalidation_required' => true,
                'country_code' => $input['country_code'], 'bank_country_code' => $country, 'currency' => $currency,
                'beneficiary_type' => $input['beneficiary_type'], 'raw_data' => ['nium' => ['payoutMethod' => $method]]]];
    }

    public static function paymentClassification(?string $currency, ?string $residence, ?string $destination): array
    {
        $same = $currency === 'USD';
        $split = $residence !== null && $destination !== null && $residence !== $destination;
        return ['flow' => $currency === null ? null : ($same ? 'SAME_CURRENCY' : 'CROSS_CURRENCY'),
            'source_currency' => 'USD', 'destination_currency' => $currency,
            'dynamic_readiness' => $currency === null ? 'SELECTION_REQUIRED'
                : ($same ? 'SAME_CURRENCY_NOT_SUPPORTED' : ($split ? 'SPLIT_COUNTRY_NOT_SUPPORTED' : 'FINANCIAL_VALIDATION_REQUIRED')),
            'pipeline' => $currency === null ? null : ($same ? 'STANDARD_EXISTING_SCOPE_ONLY' : 'DYNAMIC_FINANCIAL_V2_VERIFIED'),
            'standard_admission_evaluated' => false, 'financial_authority' => 'NOT_EVALUATED',
            'payment_authorized' => false, 'confirmable' => false, 'fees' => null,
            'requires_verified_quote_review_confirmation' => $currency !== null && ! $same && ! $split];
    }

    private function values(array $tuples, string $field): array
    {
        $values = array_values(array_unique(array_column($tuples, $field)));
        sort($values, SORT_STRING);
        return $values;
    }
}
