<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Internal exact serialization/validation shared by the new authority boundary. */
final class FinancialAuthorityV2Contract
{
    /** Optional only for historical scopes. A partial/unknown extension never downgrades to V1. */
    public static function countryBinding(array $scope): array
    {
        $keys = ['country_binding_version', 'beneficiary_country', 'bank_country'];
        $binding = array_intersect_key($scope, array_flip($keys));
        if ($binding === []) return [];
        self::keys($binding, $keys);
        if ($binding['country_binding_version'] !== 2
            || ! is_string($binding['beneficiary_country'])
            || preg_match('/^[A-Z]{2}$/D', $binding['beneficiary_country']) !== 1
            || ($binding['bank_country'] !== null && (! is_string($binding['bank_country'])
                || preg_match('/^[A-Z]{2}$/D', $binding['bank_country']) !== 1))
            || ($scope['destination_country'] ?? null) !== ($binding['bank_country'] ?? $binding['beneficiary_country'])) {
            self::refuse('dynamic_country_binding_invalid');
        }
        return self::canonical($binding);
    }

    public static function canonical(array $value): array
    {
        if (! array_is_list($value)) ksort($value, SORT_STRING);
        $copy = [];
        foreach ($value as $key => $item) $copy[$key] = is_array($item) ? self::canonical($item) : $item;
        return $copy; // Detach caller-owned array references, too.
    }

    public static function hash(array $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public static function keys(mixed $value, array $keys): void
    {
        if (! is_array($value) || array_diff(array_keys($value), $keys) !== []
            || array_diff($keys, array_keys($value)) !== []) self::refuse('dynamic_authority_evidence_invalid');
    }

    public static function text(mixed $value): void
    {
        if (! is_string($value) || $value === '' || trim($value) !== $value || strlen($value) > 512
            || preg_match('/[\x00-\x1F\x7F]/', $value)) self::refuse('dynamic_authority_evidence_invalid');
    }

    public static function digest(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) {
            self::refuse('dynamic_authority_evidence_invalid');
        }
    }

    public static function instant(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value) !== 1) {
            self::refuse('dynamic_financial_validity_unverified');
        }
        try { $at = new DateTimeImmutable($value); } catch (\Throwable) {
            self::refuse('dynamic_financial_validity_unverified');
        }
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            self::refuse('dynamic_financial_validity_unverified');
        }
        return $at;
    }

    public static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function decimal(mixed $value, bool $positive = false): Decimal
    {
        if (! is_string($value) || strlen($value) > 128) self::refuse('dynamic_authority_amount_invalid');
        $amount = new Decimal($value);
        if ($positive && $amount->isZero()) self::refuse('dynamic_authority_amount_invalid');
        return $amount;
    }

    public static function money(mixed $value, string $currency, array $scales, bool $positive = false): string
    {
        $amount = self::decimal($value, $positive);
        if (! isset($scales[$currency]) || ! is_int($scales[$currency]) || $scales[$currency] < 0
            || $scales[$currency] > 8 || ! $amount->fitsScale($scales[$currency]) || ! $amount->fitsScale(8)
            || strlen(explode('.', $amount->value)[0]) > 12) {
            self::refuse('dynamic_amount_not_exactly_representable_in_wallet_ledger');
        }
        return $amount->value;
    }

    public static function refuse(string $reason): never { throw new RuntimeException($reason); }
}
