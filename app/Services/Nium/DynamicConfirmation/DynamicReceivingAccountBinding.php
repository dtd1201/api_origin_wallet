<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\Beneficiary;

final class DynamicReceivingAccountBinding
{
    public static function candidateIds(iterable $beneficiaries, array $tuple, string $owner, string $provider): array
    {
        $ids = [];
        foreach ($beneficiaries as $beneficiary) {
            if ((string) $beneficiary->user_id === $owner && (string) $beneficiary->provider_id === $provider
                && self::matchesTuple($beneficiary, $tuple)) $ids[] = (int) $beneficiary->id;
        }
        sort($ids, SORT_NUMERIC);
        return array_values(array_unique($ids));
    }

    /** Each variant is an explicit saved record. Names and bank details never infer another currency/rail. */
    public static function matchesTuple(Beneficiary $beneficiary, array $tuple): bool
    {
        return is_string($beneficiary->external_beneficiary_id) && trim($beneficiary->external_beneficiary_id) !== ''
            && $beneficiary->external_beneficiary_id === trim($beneficiary->external_beneficiary_id)
            && in_array($beneficiary->status, ['active', 'approved', 'verified'], true)
            && $beneficiary->country_code === ($tuple['destination_country'] ?? null)
            && $beneficiary->currency === ($tuple['destination_currency'] ?? null)
            && $beneficiary->payout_method === ($tuple['payout_method'] ?? null);
    }

    /** Exact editable-record binding; a trusted adapter supplies the REGISTERED hash. */
    public static function fingerprint(Beneficiary $beneficiary): string
    {
        $fields = ['user_id', 'provider_id', 'external_beneficiary_id', 'beneficiary_type',
            'full_name', 'company_name', 'country_code', 'currency', 'payout_method',
            'bank_name', 'bank_code', 'branch_code', 'account_number', 'iban', 'swift_bic',
            'address_line1', 'address_line2', 'city', 'state', 'postal_code'];
        $binding = ['version' => 'nium-dynamic-receiving-account-v1'];
        foreach ($fields as $field) {
            $value = $beneficiary->getAttribute($field);
            $binding[$field] = $value === null ? null : (string) $value;
        }
        // Provider-specific account/routing fields can also live in raw_data.
        $binding['provider_details'] = self::canonical($beneficiary->raw_data);

        return hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
