<?php

namespace Tests\Unit;

use App\Services\Nium\NiumReceivingAccountIdentity as Identity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NiumReceivingAccountIdentityTest extends TestCase
{
    private static function payload(): array
    {
        return ['clientLegalEntity' => 'HK', 'destinationCountry' => 'HK', 'destinationCurrency' => 'USD',
            'payoutMethod' => 'SWIFT', 'beneficiaryAccountNumber' => '00123456789',
            'routingCodeType1' => 'SWIFT', 'routingCodeValue1' => 'HKBCHKHH'];
    }

    public static function comparisons(): array
    {
        return [
            'different account' => [['beneficiaryAccountNumber' => '9988776655'], 'independent_account'],
            'different bank and account' => [['beneficiaryAccountNumber' => '9988776655', 'routingCodeValue1' => 'SCBLHKHH'], 'independent_account'],
            'bank change alone is not independence' => [['routingCodeValue1' => 'SCBLHKHH'], 'unknown'],
            'name address email' => [['beneficiaryName' => 'Changed', 'beneficiaryAddress' => 'Changed', 'beneficiaryEmail' => 'changed@example.test'], 'same_account'],
            'formatting' => [['beneficiaryAccountNumber' => "00 123-456\t789"], 'same_account'],
            'BIC11 default branch' => [['routingCodeValue1' => 'hkbchkhhxxx'], 'same_account'],
            'BIC11 other branch' => [['routingCodeValue1' => 'HKBCHKHH123'], 'same_account'],
            'BIC11 bank code alias' => [['beneficiaryBankCode' => 'HKBCHKHHXXX'], 'same_account'],
            'conflicting bank code' => [['beneficiaryBankCode' => 'SCBLHKHH'], 'unknown'],
            'routing alias' => [['routingCodeType1' => 'BIC'], 'same_account'],
            'currency and rail' => [['destinationCurrency' => 'HKD', 'payoutMethod' => 'LOCAL'], 'same_account'],
            'zeros are not independence' => [['beneficiaryAccountNumber' => '123456789'], 'unknown'],
            'different country domestic scope' => [['destinationCountry' => 'SG', 'beneficiaryAccountNumber' => '9988776655'], 'unknown'],
            'missing account' => [['beneficiaryAccountNumber' => null], 'unknown'],
            'numeric JSON account' => [['beneficiaryAccountNumber' => 123456789], 'unknown'],
            'proxy' => [['proxyType' => 'EMAIL', 'proxyValue' => 'private@example.test'], 'unknown'],
            'card' => [['encryptedBeneficiaryCardToken' => 'private'], 'unknown'],
            'sweep' => [['autoSweepPayoutAccount' => true], 'unknown'],
            'unknown additional routing' => [['unknownRoutingIdentity' => 'private'], 'unknown'],
            'unknown routing type' => [['routingCodeType1' => 'UNKNOWN'], 'unknown'],
            'missing routing' => [['routingCodeType1' => null, 'routingCodeValue1' => null], 'unknown'],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_identity_relation_uses_receiving_instructions_only(array $changes, string $expected): void
    {
        $left = Identity::fromPayload(self::payload());
        $right = Identity::fromPayload([...self::payload(), ...$changes]);
        $this->assertSame('00123456789', $left['account']);
        $this->assertSame($expected, Identity::relation($left, $right));
    }

    public function test_local_bank_routing_and_swift_methods_share_account_protection(): void
    {
        $local = [...self::payload(), 'destinationCountry' => 'IN', 'payoutMethod' => 'LOCAL', 'routingCodeType1' => 'IFSC',
            'routingCodeValue1' => 'HDFC0001234', 'beneficiaryBankCode' => 'HDFC0001234'];
        $this->assertSame('independent_account', Identity::relation(Identity::fromPayload($local),
            Identity::fromPayload([...$local, 'beneficiaryAccountNumber' => '9988776655'])));
        $this->assertSame('unknown', Identity::relation(Identity::fromPayload($local), Identity::fromPayload(self::payload())));
    }

    public function test_malformed_persisted_routing_or_account_type_cannot_establish_independence(): void
    {
        $identity = Identity::fromPayload(self::payload());
        foreach ([['routing' => ['SWIFT' => 'INVALID']], ['routing' => ['BRANCH_CODE' => '123']],
            ['account' => 'GB82WEST12345698765432', 'type' => 'account_number']] as $changes) {
            $this->assertSame('unknown', Identity::relation($identity, [...$identity, ...$changes]));
        }
    }

    public function test_iban_formatting_checksum_and_domestic_alias_are_conservative(): void
    {
        $iban = [...self::payload(), 'beneficiaryAccountNumber' => 'GB82 WEST 1234 5698 7654 32'];
        $identity = Identity::fromPayload($iban);
        $this->assertSame('iban', $identity['type']);
        $this->assertSame('same_account', Identity::relation($identity, Identity::fromPayload([...$iban, 'beneficiaryAccountNumber' => 'gb82west12345698765432'])));
        $this->assertSame('independent_account', Identity::relation($identity,
            Identity::fromPayload([...$iban, 'beneficiaryAccountNumber' => 'GB29NWBK60161331926819'])));
        $this->assertNull(Identity::fromPayload([...$iban, 'beneficiaryAccountNumber' => 'GB00WEST12345698765432']));
        $this->assertSame('unknown', Identity::relation($identity, Identity::fromPayload(self::payload())));
    }
}
