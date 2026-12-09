<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FxOnlyFeeEvidence;
use App\Models\NiumDynamicIntent;
use App\Services\Nium\DynamicConfirmation\DynamicFinancialExecutionV2Request;
use Brick\Math\BigDecimal;

/** Read-only fee knowledge. Neither the storage value nor this metadata authorizes accounting. */
final class NiumDynamicFeeObservation
{
    public const VERSION = 'dynamic-wallet-fee-v1';

    /** $associated is supplied only after authenticated read association, not mere candidate recognition. */
    public static function project(array $row, string $billingCurrency, ?NiumDynamicIntent $associated = null): array
    {
        $fee = self::unknown();
        if ($associated !== null) {
            // Revalidate immutable consent, scope and fee-absence proof. No current-time expiry check:
            // an observation does not renew or issue authority, or change confirmed terms.
            try {
                $scope = DynamicFinancialExecutionV2Request::scope($associated);
                $authority = $associated->confirmed_terms['financial_authority'];
                $terms = $authority['terms'];
                if ($scope['source_currency'] === $billingCurrency && $terms['fees'] === []
                    && $authority['complete_fee_ids'] === []
                    && $authority['fx_fee_treatment'] === 'INCORPORATED_IN_QUOTED_RATE') {
                    FxOnlyFeeEvidence::assert($terms['fee_absence'], $scope, $terms['fee_configuration']);
                    $fee['separate_wallet_fee'] = ['amount' => '0', 'currency' => $billingCurrency];
                    $fee['wallet_fee_basis'] = 'IMMUTABLE_CONSENT_AND_VALIDATED_FEE_ABSENCE';
                    $fee['fx_markup'] = 'INCORPORATED_IN_QUOTED_RATE';
                }
            } catch (\RuntimeException) {
                // Incomplete/unverified fee authority remains unknown; never substitute provider omission.
            }
        }
        $observed = self::providerPair($row);
        $fee['provider_fee'] = $observed;
        $fee['knowledge'] = $observed !== null ? 'PROVIDER_FEE_OBSERVED'
            : ($fee['separate_wallet_fee'] !== null ? 'VERIFIED_ZERO_SEPARATE_WALLET_FEE' : 'UNKNOWN');
        $fee['authority_conflict'] = $observed !== null && $fee['separate_wallet_fee'] !== null
            && BigDecimal::of($observed['amount'])->isGreaterThan(0);
        // The existing NOT NULL column cannot represent unknown. Its compatibility zero is
        // hidden by every Dynamic transaction resource. A different-currency fee stays paired in metadata.
        $sameCurrency = $observed !== null && $observed['currency'] === $billingCurrency;
        return ['storage_amount' => $sameCurrency ? $observed['amount'] : '0', 'metadata' => $fee];
    }

    /** Allowlisted public projection; never expose consent documents, request hashes or raw payloads. */
    public static function publicObservation(array $mapping): array
    {
        $stored = $mapping['fee_observation'] ?? [];
        $fee = self::unknown();
        if (($stored['version'] ?? null) !== self::VERSION) return $fee;
        foreach (['knowledge', 'wallet_fee_basis', 'fx_markup'] as $key) {
            $allowed = match ($key) {
                'knowledge' => ['UNKNOWN', 'PROVIDER_FEE_OBSERVED', 'VERIFIED_ZERO_SEPARATE_WALLET_FEE'],
                'wallet_fee_basis' => ['UNVERIFIED', 'IMMUTABLE_CONSENT_AND_VALIDATED_FEE_ABSENCE'],
                'fx_markup' => ['UNVERIFIED', 'INCORPORATED_IN_QUOTED_RATE'],
            };
            if (in_array($stored[$key] ?? null, $allowed, true)) $fee[$key] = $stored[$key];
        }
        foreach (['provider_fee', 'separate_wallet_fee'] as $key) {
            $pair = $stored[$key] ?? null;
            if (is_array($pair)) $fee[$key] = self::providerPair(['feeAmount' => $pair['amount'] ?? null,
                'feeCurrencyCode' => $pair['currency'] ?? null]);
        }
        $fee['authority_conflict'] = ($stored['authority_conflict'] ?? false) === true;
        return $fee;
    }

    private static function unknown(): array
    {
        return ['version' => self::VERSION, 'knowledge' => 'UNKNOWN', 'provider_fee' => null,
            'separate_wallet_fee' => null, 'wallet_fee_basis' => 'UNVERIFIED', 'fx_markup' => 'UNVERIFIED',
            'intermediary_deductions' => 'UNVERIFIED', 'actual_posted_fee' => null,
            'authority_conflict' => false, 'posting_authorized' => false];
    }

    private static function providerPair(array $row): ?array
    {
        $amounts = array_intersect_key($row, array_flip(['fee', 'feeAmount']));
        $currencies = array_intersect_key($row, array_flip(['feeCurrency', 'feeCurrencyCode']));
        if ($amounts === [] || $currencies === []) return null;
        $amount = null;
        foreach ($amounts as $value) {
            if (! is_string($value) || strlen($value) > 64
                || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1) return null;
            $decimal = BigDecimal::of($value);
            if ($decimal->stripTrailingZeros()->getScale() > 8 || strlen(explode('.', $value)[0]) > 12
                || ($amount !== null && ! $decimal->isEqualTo($amount))) return null;
            $amount = $value;
        }
        $currency = null;
        foreach ($currencies as $value) {
            if (! is_string($value) || preg_match('/^[A-Z]{3}$/D', $value) !== 1
                || ($currency !== null && $value !== $currency)) return null;
            $currency = $value;
        }
        // Observation only: no inferred currency, markupAmount alias, fee completeness or posting claim.
        return ['amount' => $amount, 'currency' => $currency];
    }
}
