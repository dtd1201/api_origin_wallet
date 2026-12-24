<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C,
    FinancialSnapshotV2, PayoutAmountMode, PayoutInstruction};
use App\Models\Beneficiary;
use App\Services\Nium\DynamicConfirmation\DynamicReceivingAccountBinding as Receiving;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NiumDynamicCountryBindingTest extends TestCase
{
    private function beneficiary(?string $bank = 'SG'): Beneficiary
    {
        return new Beneficiary(['user_id' => 1, 'provider_id' => 2, 'external_beneficiary_id' => 'synthetic-payee',
            'beneficiary_type' => 'business', 'country_code' => 'HK', 'bank_country_code' => $bank,
            'currency' => 'EUR', 'payout_method' => 'LOCAL', 'status' => 'active']);
    }

    private function scope(Beneficiary $payee, bool $historical = false): array
    {
        return ['owner_id' => 1, 'provider_id' => 2, 'provider_account_id' => 3, 'balance_id' => 4, 'beneficiary_id' => 5,
            'provider_origin' => 'https://gatewaysandbox.nium.com', 'environment' => 'sandbox',
            'client' => 'synthetic-client', 'customer' => 'synthetic-customer', 'wallet' => 'synthetic-wallet',
            'receiving_account_id' => 'synthetic-payee', 'receiving_account_sha256' => $historical
                ? Receiving::fingerprint($payee) : Receiving::fingerprintWithCountries($payee),
            ...($historical ? [] : Receiving::countries($payee)), 'source_currency' => 'USD',
            'destination_country' => $payee->destinationCountry(), 'destination_currency' => 'EUR', 'payout_rail' => 'LOCAL'];
    }

    public static function countryChanges(): array
    { return [['country_code', 'DE'], ['bank_country_code', 'NZ'], ['bank_country_code', null]]; }

    #[DataProvider('countryChanges')]
    public function test_either_country_changes_receiving_and_authority_request_digests(string $field, ?string $country): void
    {
        $payee = $this->beneficiary(); $scope = $this->scope($payee);
        $instruction = new PayoutInstruction('SUPP', 'BUSINESS', 'Synthetic country fixture');
        $request = new FinancialAuthorityRequestV2($scope, PayoutAmountMode::Source, '10', $instruction);
        $payee->setAttribute($field, $country);
        $changed = new FinancialAuthorityRequestV2($this->scope($payee), PayoutAmountMode::Source, '10', $instruction);
        $this->assertFalse(Receiving::matchesCountries($payee, $scope));
        $this->assertNotSame($scope['receiving_account_sha256'], Receiving::fingerprintWithCountries($payee));
        $this->assertNotSame($request->fingerprint(), $changed->fingerprint());
    }

    public function test_null_fallback_is_retained_and_binding_null_to_same_explicit_bank_invalidates_authority(): void
    {
        $payee = $this->beneficiary(null); $scope = $this->scope($payee);
        $this->assertSame('HK', $scope['destination_country']);
        $this->assertNull($scope['bank_country']);
        $this->assertTrue(Receiving::matchesCountries($payee, $scope));
        $payee->bank_country_code = 'HK';
        $this->assertFalse(Receiving::matchesCountries($payee, $scope));
        $this->assertNotSame($scope['receiving_account_sha256'], Receiving::fingerprintWithCountries($payee));
    }

    public static function snapshotVersions(): array { return [[false], [true]]; }

    #[DataProvider('snapshotVersions')]
    public function test_candidate_snapshot_restores_without_relabeling_country_contract(bool $historical): void
    {
        $scope = $this->scope($this->beneficiary(null), $historical);
        $snapshot = FinancialSnapshotV2::unknown($scope, PayoutAmountMode::Source, '10', str_repeat('a', 64),
            ['USD' => 2, 'EUR' => 2], [], new \DateTimeImmutable('2026-12-23T00:00:00Z'));
        $restored = FinancialSnapshotV2::restore($snapshot->snapshot(), $snapshot->fingerprint());
        $this->assertSame($snapshot->fingerprint(), $restored->fingerprint());
        $this->assertSame(C::canonical($scope), $restored->scope());
        $this->assertSame($historical ? [] : C::countryBinding($scope), C::countryBinding($restored->scope()));
    }

    public static function malformedCountries(): array
    {
        return [['country_binding_version', 99], ['country_binding_version', '2'], ['bank_country', ''],
            ['beneficiary_country', null], ['destination_country', 'HK']];
    }

    #[DataProvider('malformedCountries')]
    public function test_malformed_country_extension_never_downgrades_to_historical(string $key, mixed $value): void
    {
        $scope = $this->scope($this->beneficiary()); $scope[$key] = $value;
        $this->expectException(RuntimeException::class);
        FinancialSnapshotV2::scopeFingerprint($scope);
    }

    public function test_partial_extension_is_rejected(): void
    {
        $scope = $this->scope($this->beneficiary()); unset($scope['bank_country']);
        $this->expectException(RuntimeException::class);
        FinancialSnapshotV2::scopeFingerprint($scope);
    }

    public function test_historical_receiving_digest_keeps_its_original_bytes_and_cannot_authorize_split_countries(): void
    {
        $payee = $this->beneficiary(null); $scope = $this->scope($payee, true);
        $legacy = Receiving::fingerprint($payee);
        $payee->bank_country_code = 'SG';
        $this->assertSame($legacy, Receiving::fingerprint($payee));
        $this->assertSame($legacy, Receiving::fingerprintForBinding($payee, $scope));
        $this->assertFalse(Receiving::matchesCountries($payee, $scope));
    }
}
