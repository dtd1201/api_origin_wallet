<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

final class DynamicEvidenceValidityPolicy
{
    public const ACQUISITION_SECONDS = 180;
    public const REFRESH_LEASE_SECONDS = 210;
    public const REFRESH_WAIT_MS = 5000;
    public const POLL_MS = 100;
    public const NEGATIVE_SECONDS = 10;
    public const MIN_ATTEMPT_MS = 1000; // Reserve at least one second before starting another stage.

    public static function seconds(DynamicEvidenceKind $kind): int
    {
        // Availability is a spendability constraint without a provider balance
        // lock. Preserve its existing, stricter freshness bound.
        return $kind === DynamicEvidenceKind::Wallet ? 30 : 180;
    }

    public static function deadline(DynamicEvidenceKind $kind, \DateTimeInterface $original): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($original)->modify('+'.self::seconds($kind).' seconds');
    }
}
