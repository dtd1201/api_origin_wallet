<?php

namespace App\Services\Nium;

/** Conflict comparison only. Never rewrites the receiving instructions sent to Nium. */
final class NiumReceivingAccountIdentity
{
    // Deliberately bounded IBAN support; unsupported country formats stay UNKNOWN.
    private const IBAN_LENGTHS = ['GB' => 22, 'DE' => 22, 'FR' => 27, 'NL' => 18, 'ES' => 24,
        'IT' => 27, 'BE' => 16, 'CH' => 21, 'AT' => 20, 'IE' => 22, 'PT' => 25, 'LU' => 20,
        'AE' => 23, 'BH' => 22, 'SA' => 24, 'PL' => 28, 'DK' => 18, 'NO' => 15, 'FI' => 18, 'SE' => 24];

    private const FIELDS = [
        'clientLegalEntity', 'destinationCountry', 'destinationCurrency', 'payoutMethod',
        'beneficiaryAccountNumber', 'beneficiaryBankCode', 'beneficiaryBankName', 'beneficiaryBankAccountType',
        'routingCodeType1', 'routingCodeValue1', 'routingCodeType2', 'routingCodeValue2',
        'beneficiaryAccountType', 'beneficiaryName', 'beneficiaryAlias', 'beneficiaryEmail',
        'beneficiaryContactCountryCode', 'beneficiaryContactNumber', 'beneficiaryPostcode',
        'beneficiaryAddress', 'beneficiaryCity', 'beneficiaryCountryCode', 'beneficiaryState',
        'remitterBeneficiaryRelationship', 'beneficiaryIdentificationType', 'beneficiaryIdentificationValue',
        'beneficiaryContactName', 'beneficiaryEntityType', 'beneficiaryDob', 'beneficiaryEstablishmentDate', 'beneficiaryName_local',
    ];

    public static function fromPayload(array $payload): ?array
    {
        // Unknown additional fields, proxy/card/sweep instructions and conversions
        // cannot establish bank-account independence under this versioned contract.
        if (array_diff(array_keys($payload), self::FIELDS) !== []
            || ($payload['clientLegalEntity'] ?? null) !== NiumBeneficiaryService::CLIENT_LEGAL_ENTITY
            || ! is_string($payload['payoutMethod'] ?? null) || ! is_string($payload['destinationCountry'] ?? null)
            || ! in_array(strtoupper($payload['payoutMethod']), ['LOCAL', 'SWIFT'], true)) return null;
        $country = strtoupper($payload['destinationCountry']);
        $account = self::token($payload['beneficiaryAccountNumber'] ?? null);
        if (! preg_match('/^[A-Z]{2}$/D', $country) || $account === null) return null;

        $type = 'account_number';
        if (preg_match('/^[A-Z]{2}[0-9]{2}/', $account)) {
            if (! self::validIban($account)) return null;
            $type = 'iban';
        }
        $routing = [];
        foreach ([1, 2] as $slot) {
            $rawType = $payload['routingCodeType'.$slot] ?? null;
            $rawValue = $payload['routingCodeValue'.$slot] ?? null;
            if ($rawType === null && $rawValue === null) continue;
            if (! is_string($rawType)) return null;
            $routeType = match (strtoupper($rawType)) {
                'SWIFT', 'BIC' => 'SWIFT', 'ABA', 'ACH' => 'ABA',
                'SORT_CODE', 'SORTCODE' => 'SORT_CODE', 'BSB' => 'BSB', 'IFSC' => 'IFSC',
                'BANK_CODE', 'BANKCODE' => 'BANK_CODE', 'BRANCH_CODE', 'BRANCHCODE' => 'BRANCH_CODE',
                default => null,
            };
            $value = self::token($rawValue);
            if ($routeType === null || $value === null) return null;
            if ($routeType === 'SWIFT') {
                if (! preg_match('/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $value)) return null;
                // Branch changes never prove independence. BIC8 and BIC11 XXX
                // identify the same institution; retain only that bank namespace.
                $value = substr($value, 0, 8);
            }
            if (isset($routing[$routeType]) && $routing[$routeType] !== $value) return null;
            $routing[$routeType] = $value;
        }
        if ($routing === [] || array_keys($routing) === ['BRANCH_CODE']
            || (strtoupper($payload['payoutMethod']) === 'SWIFT' && ! isset($routing['SWIFT']))) return null;
        if (isset($payload['beneficiaryBankCode'])) {
            $bankCode = self::token($payload['beneficiaryBankCode']);
            $bic = $bankCode !== null && preg_match('/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $bankCode)
                ? substr($bankCode, 0, 8) : null;
            if ($bankCode === null || (! in_array($bankCode, $routing, true)
                && ($bic === null || ($routing['SWIFT'] ?? null) !== $bic))) return null;
        }
        ksort($routing);
        return ['type' => $type, 'account' => $account, 'country' => $country, 'routing' => $routing];
    }

    public static function relation(?array $left, ?array $right): string
    {
        foreach ([$left, $right] as $identity) {
            if ($identity === null || ! in_array($identity['type'] ?? null, ['account_number', 'iban'], true)
                || ! is_string($identity['account'] ?? null) || self::token($identity['account']) !== $identity['account']
                || ! is_string($identity['country'] ?? null) || ! preg_match('/^[A-Z]{2}$/D', $identity['country'])
                || ! is_array($identity['routing'] ?? null) || $identity['routing'] === []
                || array_keys($identity['routing']) === ['BRANCH_CODE']
                || ($identity['type'] === 'account_number' && preg_match('/^[A-Z]{2}[0-9]{2}/', $identity['account']))
                || ($identity['type'] === 'iban' && ! self::validIban($identity['account']))) return 'unknown';
            foreach ($identity['routing'] as $kind => $value) {
                if (! in_array($kind, ['SWIFT', 'ABA', 'SORT_CODE', 'BSB', 'IFSC', 'BANK_CODE', 'BRANCH_CODE'], true)
                    || ! is_string($value) || self::token($value) !== $value
                    || ($kind === 'SWIFT' && ! preg_match('/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}$/D', $value))) return 'unknown';
            }
        }
        // Neither currency, rail, bank spelling nor changed routing may turn an
        // equal account identifier into proof of independence.
        if ($left['account'] === $right['account']) {
            return $left['type'] === 'iban' || ($left['type'] === $right['type']
                && $left['country'] === $right['country'] && $left['routing'] === $right['routing'])
                ? 'same_account' : 'unknown';
        }
        // A captured request verifies the submitted instructions, not a bank's
        // canonical account/alias mapping. Different BICs or an IBAN checksum
        // cannot supply that missing evidence for a mixed identity comparison.
        if ($left['type'] !== $right['type']) return 'unknown';
        if ($left['type'] === 'iban') return 'independent_account'; // Two distinct checksum-valid IBANs.
        // Preserve zeros in the identity. A padding-only difference is NOT proof
        // of independence, even though this contract does not remove those zeros.
        if (ltrim($left['account'], '0') === ltrim($right['account'], '0')) return 'unknown';
        if ($left['country'] !== $right['country']
            || array_keys($left['routing']) !== array_keys($right['routing'])) return 'unknown';
        return 'independent_account';
    }

    /** Denial-only token: does not establish routing validity or independence. */
    public static function conflictToken(mixed $value): ?string
    {
        return self::token($value);
    }

    private static function token(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 150) return null;
        // Collapse only ASCII display separators for conservative conflict checks.
        // Letter case, spaces and hyphens never establish a different account.
        $value = strtoupper(preg_replace('/[\x09-\x0D \-]/', '', $value));
        return preg_match('/^[A-Z0-9]{1,100}$/D', $value) ? $value : null;
    }

    private static function validIban(string $value): bool
    {
        if ((self::IBAN_LENGTHS[substr($value, 0, 2)] ?? null) !== strlen($value)
            || ! preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/D', $value)) return false;
        return self::checksum($value);
    }

    /** Input syntax/checksum only; never grants account independence or a corridor. */
    public static function validSubmittedIban(mixed $value): bool
    {
        $value = self::token($value);
        if ($value === null || strlen($value) < 15 || strlen($value) > 34
            || ! preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/D', $value)) return false;
        $length = self::IBAN_LENGTHS[substr($value, 0, 2)] ?? null;
        return ($length === null || $length === strlen($value)) && self::checksum($value);
    }

    private static function checksum(string $value): bool
    {
        $reordered = substr($value, 4).substr($value, 0, 4);
        $mod = 0;
        foreach (str_split($reordered) as $character) {
            foreach (str_split(ctype_alpha($character) ? (string) (ord($character) - 55) : $character) as $digit) {
                $mod = ($mod * 10 + (int) $digit) % 97;
            }
        }
        return $mod === 1;
    }
}
