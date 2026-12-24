<?php

namespace App\Services\Nium;

use RuntimeException;

/** Pure provider facts; never infers a category, account number or funding rail. */
final class NiumVirtualAccountFacts
{
    private const FIELDS = [
        'accountName' => 'account_name',
        'fullBankName' => 'bank_name',
        'bankName' => 'provider_bank_name',
        'bankAddress' => 'bank_address',
        'accountType' => 'provider_account_type',
        'accountCategory' => 'provider_account_category',
    ];

    public function parse(array $item): array
    {
        $facts = [];
        foreach (self::FIELDS as $field => $column) {
            $value = $this->stringFact($item[$field] ?? null, $field === 'bankAddress' ? 16000 : 255, $field === 'bankAddress');
            if ($value !== null) {
                $facts[$column] = $value;
            }
        }
        foreach ([1 => ['routing_code_type', 'routing_code_value'], 2 => ['routing_code_type_2', 'routing_code_value_2']] as $number => [$typeColumn, $valueColumn]) {
            $type = $this->stringFact($item['routingCodeType'.$number] ?? null);
            $value = $this->stringFact($item['routingCodeValue'.$number] ?? null);
            if (($type === null) !== ($value === null)) {
                throw new RuntimeException('Incomplete VA routing-code pair; existing details were preserved.');
            }
            if ($type !== null) {
                $facts[$typeColumn] = $type;
                $facts[$valueColumn] = $value;
            }
        }

        return $facts;
    }

    private function stringFact(mixed $value, int $limit = 255, bool $multiline = false): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $controls = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (! is_string($value) || strlen($value) > $limit || preg_match($controls, $value)) {
            throw new RuntimeException('Malformed VA banking detail field.');
        }

        return $value;
    }
}
