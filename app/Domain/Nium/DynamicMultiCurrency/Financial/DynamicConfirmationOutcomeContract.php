<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use InvalidArgumentException;

/** UTF-8 canonical JSON v1: byte-sorted object keys, ordered arrays, exact scalar types.
 * No Unicode/decimal normalization. No floats, invalid UTF-8 or non-JSON objects.
 * Existing validated integer selectors may be JSON integers or digit strings; their types stay bound.
 * Empty objects use stdClass.
 */
final class DynamicConfirmationOutcomeContract
{
    public const VERSION = 'nium-dynamic-confirmation-outcome-v1';
    public const KEYS = ['provider_account_id', 'balance_id', 'beneficiary_id', 'destination_country',
        'destination_currency', 'payout_rail', 'amount_mode', 'entered_amount', 'instruction', 'authority_id',
        'authority_fingerprint', 'review_fingerprint', 'accepted', 'client_reference'];

    public static function request(int $owner, array $input): string
    {
        $keys = array_keys($input); sort($keys, SORT_STRING); $expected = self::KEYS; sort($expected, SORT_STRING);
        if ($keys !== $expected || $owner < 1 || $owner > 9007199254740991) self::invalid();
        foreach (['provider_account_id', 'balance_id', 'beneficiary_id'] as $key) {
            $id = $input[$key];
            if (! ((is_int($id) && $id > 0 && $id <= 9007199254740991)
                || (is_string($id) && preg_match('/^[1-9][0-9]{0,15}$/D', $id) === 1
                    && (strlen($id) < 16 || strcmp($id, '9007199254740991') <= 0)))) self::invalid();
        }
        foreach (['authority_id' => '/^[a-f0-9-]{36}$/Di', 'authority_fingerprint' => '/^[a-f0-9]{64}$/D',
            'review_fingerprint' => '/^[a-f0-9]{64}$/D', 'client_reference' => '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D',
            'entered_amount' => '/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,8})?$/D',
            'destination_country' => '/^[A-Z]{2}$/D', 'destination_currency' => '/^[A-Z]{3}$/D'] as $key => $pattern) {
            if (! is_string($input[$key]) || preg_match($pattern, $input[$key]) !== 1) self::invalid();
        }
        if (! \Illuminate\Support\Str::isUuid($input['authority_id'])
            || ! in_array($input['payout_rail'], ['LOCAL','SWIFT'], true)
            || ! in_array($input['amount_mode'], ['SOURCE_AMOUNT','DESTINATION_AMOUNT'], true)
            || ! in_array($input['accepted'], [true, 1, '1', 'true', 'yes', 'on'], true)
            || ! is_array($input['instruction'])) self::invalid();
        $instructionKeys = array_keys($input['instruction']); sort($instructionKeys, SORT_STRING);
        if ($instructionKeys !== ['comment','purpose_code','source_of_funds']) self::invalid();
        new PayoutInstruction($input['instruction']['purpose_code'], $input['instruction']['source_of_funds'], $input['instruction']['comment']);
        return self::canonical(['contract_version' => self::VERSION, 'authenticated_owner_id' => $owner, 'request' => $input]);
    }

    public static function digest(int $owner, array $input): string { return hash('sha256', self::request($owner, $input)); }

    public static function canonical(mixed $value): string
    {
        return self::encode($value, 0);
    }

    private static function encode(mixed $value, int $depth): string
    {
        if ($depth > 64) self::invalid();
        if (is_array($value)) {
            if (array_is_list($value)) return '['.implode(',', array_map(static fn ($item) => self::encode($item, $depth + 1), $value)).']';
            ksort($value, SORT_STRING);
            $pairs = [];
            foreach ($value as $key => $item) $pairs[] = self::encode((string) $key, $depth + 1).':'.self::encode($item, $depth + 1);
            return '{'.implode(',', $pairs).'}';
        }
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value); ksort($properties, SORT_STRING); $pairs = [];
            foreach ($properties as $key => $item) $pairs[] = self::encode((string) $key, $depth + 1).':'.self::encode($item, $depth + 1);
            return '{'.implode(',', $pairs).'}';
        }
        if (! (is_null($value) || is_bool($value) || is_string($value)
            || (is_int($value) && abs($value) <= 9007199254740991))) self::invalid();
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    private static function invalid(): never { throw new InvalidArgumentException('dynamic_confirmation_identity_invalid'); }
}
