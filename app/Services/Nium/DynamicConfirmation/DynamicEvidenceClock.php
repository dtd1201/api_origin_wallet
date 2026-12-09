<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Injectable only for deterministic offline tests; no process-global acquisition state. */
class DynamicEvidenceClock
{
    public function now(): \DateTimeImmutable { return now()->toDateTimeImmutable(); }
    public function monotonicNs(): int { return hrtime(true); }
    public function sleepMs(int $milliseconds): void { usleep($milliseconds * 1000); }
}
