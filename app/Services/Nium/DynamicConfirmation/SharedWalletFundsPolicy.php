<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\Balance;
use Brick\Math\BigDecimal;

/**
 * Exact capacity calculation, never evidence issuance or a money writer.
 * Callers authenticate the provider observation and validate owned obligations.
 * Business-owner-confirmed semantics: authenticated Nium spendable is usable P.
 * Admission is min(L-R, P); this does not prove inclusion of individual holds.
 * Wire coordination/freshness is enforced separately at the submission boundary.
 */
final class SharedWalletFundsPolicy
{
    /** Candidate/legacy local-only check; grants no executable provider authority. */
    public static function assertLocal(Balance $wallet, string $debit,
        string $refusal = 'dynamic_insufficient_available_funds'): void
    {
        DynamicFinancialEvidenceDiagnostics::stage('funds', function () use ($wallet, $debit, $refusal): void {
            [$available] = self::books($wallet, 'dynamic_reservation_balance_inconsistent');
            if ($available->isLessThan(DynamicReservationLedger::storage($debit, true))) self::refuse('insufficient_local_funds', $refusal);
        });
    }

    public static function assertNew(Balance $wallet, string $debit, bool $requireProvider = true,
        string $refusal = 'dynamic_insufficient_available_funds',
        string $booksRefusal = 'dynamic_reservation_balance_inconsistent'): void
    {
        DynamicFinancialEvidenceDiagnostics::stage('funds', function () use ($wallet, $debit, $requireProvider, $refusal, $booksRefusal): void {
            [$available, , $provider] = self::capacity($wallet, $requireProvider, $booksRefusal);
            $amount = BigDecimal::of(DynamicReservationLedger::storage($debit, true));
            if ($available->isLessThan($amount)) self::refuse('insufficient_local_funds', $refusal);
            if ($provider !== null && $provider->isLessThan($amount)) self::refuse('insufficient_provider_funds', $refusal);
        });
    }

    /** Own obligation must be an exact open member of the current validated inventory. */
    public static function assertReserved(Balance $wallet, string $debit, string $sourceType, string $sourceId, bool $requireProvider = true,
        string $refusal = 'dynamic_v2_wallet_accounting_inconsistent'): void
    {
        DynamicFinancialEvidenceDiagnostics::stage('funds', function () use ($wallet, $debit, $sourceType, $sourceId, $requireProvider, $refusal): void {
            [, $reserved, $provider] = self::capacity($wallet, $requireProvider, $refusal);
            $amount = BigDecimal::of(DynamicReservationLedger::storage($debit, true));
            $inventory = SharedWalletReservationInvariant::inventory($wallet);
            $own = $inventory['commitments'][$sourceType.':'.$sourceId] ?? null;
            if ($own === null || ! BigDecimal::of($own['outstanding'])->isEqualTo($amount)
                || ! BigDecimal::of($inventory['reserved'])->isEqualTo($reserved)) {
                self::refuse('inconsistent_wallet_accounting', $refusal);
            }
            // Exact own hold authorizes execution even when A=0. Peers remain held
            // locally; the shared wire coordinator arbitrates fresh P one request at a time.
            if ($provider !== null && $provider->isLessThan($amount)) self::refuse('insufficient_provider_funds', $refusal);
        });
    }

    /** max(0, min(A, P)); optional provider preserves nonexecuting/legacy local-only checks. */
    public static function effectiveAvailable(Balance $wallet, bool $requireProvider = true): BigDecimal
    {
        [$available, , $provider] = self::capacity($wallet, $requireProvider, 'dynamic_reservation_balance_inconsistent');
        if ($provider !== null && $provider->isLessThan($available)) $available = $provider;
        return $available->isNegative() ? BigDecimal::zero()->toScale(8) : $available;
    }

    private static function capacity(Balance $wallet, bool $requireProvider, string $booksRefusal): array
    {
        [$available, $reserved] = self::books($wallet, $booksRefusal);
        $raw = $wallet->raw_data ?? [];
        $provider = ! $requireProvider && ! isset($raw['provider_available_balance']) ? null
            : BigDecimal::of(DynamicProviderBalance::normalize($raw['provider_available_balance'] ?? null));
        // Never accept an inclusion boolean/amount from raw_data, a status, or a caller.
        // Closed obligations are excluded by existing journals/shared invariant, not by P or a balance delta.
        return [$available, $reserved, $provider];
    }

    private static function books(Balance $wallet, string $booksRefusal): array
    {
        try {
            $ledger = BigDecimal::of(DynamicReservationLedger::storage((string) $wallet->ledger_balance));
            $reserved = BigDecimal::of(DynamicReservationLedger::storage((string) $wallet->reserved_balance));
            $available = BigDecimal::of(DynamicReservationLedger::storage((string) $wallet->available_balance));
        } catch (\InvalidArgumentException|\RuntimeException) {
            self::refuse('inconsistent_wallet_accounting', $booksRefusal);
        }
        if (! $ledger->minus($reserved)->isEqualTo($available)) self::refuse('inconsistent_wallet_accounting', $booksRefusal);
        return [$available, $reserved];
    }

    private static function refuse(string $category, string $refusal): never
    { throw new DynamicEvidenceFailure($category, $refusal); }
}
