<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Nium\DynamicConfirmation\DynamicPayoutEligibility;
use App\Services\Nium\NiumDynamicBeneficiaryOptions;
use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, PayoutAmountMode, PayoutInstruction};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NiumDynamicCustomerCapabilityTest extends TestCase
{
    private static function row(array $changes = []): array
    {
        return [...['destination_currency' => 'SGD', 'payout_method' => 'LOCAL',
            'destination_country' => ['SG'], 'routing_code_type' => 'SWIFT'], ...$changes];
    }

    public function test_expands_countries_currencies_and_methods_without_inferring_rail_from_swift_routing(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [
            self::row(['destination_country' => ['SG', 'HK']]),
            self::row(['destination_country' => ['SG'], 'destination_currency' => 'USD']),
            self::row(['payout_method' => 'SWIFT']),
        ]]);
        $this->assertCount(4, $result['tuples']);
        $tuples = array_column($result['tuples'], null, 'destination_currency');
        $this->assertArrayHasKey('USD', $tuples);
        $local = array_values(array_filter($result['tuples'], fn ($tuple) => $tuple['payout_method'] === 'LOCAL'));
        $this->assertCount(3, $local);
        foreach ($local as $tuple) {
            $this->assertSame('SUPPORTED_CANDIDATE', $tuple['status']);
            $this->assertSame('SWIFT', $tuple['routing_variants'][0]['routing_code_type']);
            $this->assertFalse($tuple['eligible']);
        }
    }

    public function test_deduplicates_tuple_but_preserves_correlated_routing_variants(): void
    {
        $a = self::row(['client_legal_entity' => ['HK']]);
        $b = self::row(['routing_code_type' => 'BANK_CODE', 'client_legal_entity' => ['HK']]);
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [$a, $a, $b]]);
        $this->assertCount(1, $result['tuples']);
        $this->assertSame([
            ['client_legal_entity' => ['HK'], 'routing_code_type' => 'SWIFT'],
            ['client_legal_entity' => ['HK'], 'routing_code_type' => 'BANK_CODE'],
        ], $result['tuples'][0]['routing_variants']);
        $this->assertSame('SUPPORTED_CANDIDATE', $result['tuples'][0]['status']);
    }

    public function test_wallet_and_interac_are_unsupported_products_rather_than_malformed(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [
            self::row(), self::row(['payout_method' => 'WALLET']), self::row(['payout_method' => 'INTERAC']),
        ]]);
        $this->assertSame(['INTERAC' => 1, 'WALLET' => 1], $result['unsupported_product_methods']);
        $this->assertCount(1, $result['tuples']);
        $this->assertSame('VALID_ENVELOPE_AND_RECORD_TYPES', $result['response_integrity']);
    }

    #[DataProvider('unsupportedMetadata')]
    public function test_missing_and_unsupported_metadata_never_promote_tuple(array $changes): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [self::row($changes)]]);
        $this->assertSame('UNSUPPORTED_SCHEMA_OR_ROUTING', $result['tuples'][0]['status']);
        $this->assertNotEmpty($result['tuples'][0]['reason_codes']);
        $this->assertFalse($result['tuples'][0]['eligible']);
    }

    public static function unsupportedMetadata(): array
    {
        return [[['routing_code_type' => null]], [['routing_code_type' => '']], [['routing_code_type' => 'PROXY']],
            [['routing_code_type' => ['SWIFT']]], [['destination_currency' => 'USDT']],
            [['ignoreLookup' => true]], [['unknown_provider_semantics' => true]], [['client_legal_entity' => 'HK']]];
    }

    public function test_unsupported_variant_blocks_whole_tuple_without_discarding_the_variant(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [self::row(), self::row(['routing_code_type' => 'UNKNOWN'])]]);
        $this->assertCount(2, $result['tuples'][0]['routing_variants']);
        $this->assertSame('UNSUPPORTED_SCHEMA_OR_ROUTING', $result['tuples'][0]['status']);
    }

    #[DataProvider('malformedResponses')]
    public function test_malformed_response_is_not_partially_verified(array $body): void
    {
        $this->expectException(RuntimeException::class);
        DynamicPayoutEligibility::capabilityProjection($body);
    }

    public static function malformedResponses(): array
    {
        return [[[]], [['data' => 'invalid']], [['data' => [self::row(), null]]],
            [['data' => [self::row(), self::row(['destination_country' => ['SG', 42]])]]],
            [['data' => [self::row(['destination_currency' => null])]]],
            [['data' => [self::row()], 'hasMore' => true]],
            [['data' => [self::row()], 'totalPages' => 2]]];
    }

    public function test_empty_response_is_entitlement_unavailable(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => []]);
        $this->assertSame('ENTITLEMENT_UNAVAILABLE', $result['status']);
        $this->assertSame([], $result['tuples']);
        $this->assertFalse($result['payment_authorized']);
    }

    public function test_country_and_currency_codes_are_never_aliased(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [self::row([
            'destination_country' => ['UK'], 'destination_currency' => 'CNH',
        ])]]);
        $this->assertSame('UK', $result['tuples'][0]['destination_country']);
        $this->assertSame('CNH', $result['tuples'][0]['destination_currency']);
    }

    public function test_unknown_string_country_schema_is_preserved_without_claiming_malformed_provider_record(): void
    {
        $result = DynamicPayoutEligibility::capabilityProjection(['data' => [self::row(['destination_country' => ['USA']])]]);
        $this->assertSame('USA', $result['tuples'][0]['destination_country']);
        $this->assertSame('UNSUPPORTED_SCHEMA_OR_ROUTING', $result['tuples'][0]['status']);
        $this->assertContains('country_schema_unsupported', $result['tuples'][0]['reason_codes']);
        $this->assertSame(1, $result['unsupported_schema_records']);
    }

    public function test_same_currency_classification_does_not_grant_dynamic_or_standard_authority(): void
    {
        $result = NiumDynamicBeneficiaryOptions::paymentClassification('USD', 'HK', 'BH');
        $this->assertSame('SAME_CURRENCY', $result['flow']);
        $this->assertSame('SAME_CURRENCY_NOT_SUPPORTED', $result['dynamic_readiness']);
        $this->assertSame('STANDARD_EXISTING_SCOPE_ONLY', $result['pipeline']);
        $this->assertFalse($result['standard_admission_evaluated']);
        $this->assertFalse($result['confirmable']);
        $this->assertNull($result['fees']);
        $this->assertArrayNotHasKey('rate', $result);
    }

    public function test_existing_financial_v2_request_still_rejects_same_currency_after_classification(): void
    {
        NiumDynamicBeneficiaryOptions::paymentClassification('USD', 'HK', 'HK');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dynamic_authority_fx_required');
        new FinancialAuthorityRequestV2([
            'owner_id' => 1, 'provider_id' => 2, 'provider_account_id' => 3, 'balance_id' => 4, 'beneficiary_id' => 5,
            'provider_origin' => 'https://gatewaysandbox.nium.com', 'environment' => 'sandbox',
            'client' => 'synthetic-client', 'customer' => 'synthetic-customer', 'wallet' => 'synthetic-wallet',
            'receiving_account_id' => 'synthetic-beneficiary', 'receiving_account_sha256' => str_repeat('a', 64),
            'source_currency' => 'USD', 'destination_country' => 'HK', 'destination_currency' => 'USD', 'payout_rail' => 'SWIFT',
        ], PayoutAmountMode::Source, '10', new PayoutInstruction('synthetic-purpose', 'Corporate Account', 'Synthetic payment'));
    }

    public function test_cross_currency_uses_existing_verified_pipeline_without_financial_readiness_claim(): void
    {
        $result = NiumDynamicBeneficiaryOptions::paymentClassification('SGD', 'SG', 'SG');
        $this->assertSame('CROSS_CURRENCY', $result['flow']);
        $this->assertSame('DYNAMIC_FINANCIAL_V2_VERIFIED', $result['pipeline']);
        $this->assertSame('FINANCIAL_VALIDATION_REQUIRED', $result['dynamic_readiness']);
        $this->assertFalse($result['payment_authorized']);
        $this->assertFalse($result['confirmable']);
    }

    public function test_split_country_cross_currency_requires_verified_financial_authority(): void
    {
        $result = NiumDynamicBeneficiaryOptions::paymentClassification('SGD', 'HK', 'SG');
        $this->assertSame('FINANCIAL_VALIDATION_REQUIRED', $result['dynamic_readiness']);
        $this->assertTrue($result['requires_verified_quote_review_confirmation']);
        $this->assertFalse($result['payment_authorized']);
    }
}
