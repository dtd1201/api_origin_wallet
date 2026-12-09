<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;

/** Original wall and monotonic clocks survive narrowing, pagination, waits and retries. */
final class DynamicAcquisitionBudget
{
    private function __construct(private readonly DynamicEvidenceClock $clock,
        private readonly int $startedNs, private readonly \DateTimeImmutable $startedAt,
        private readonly \DateTimeImmutable $deadline, private readonly ?\Closure $authorization,
        private readonly string $credential) {}

    public static function start(?\Closure $authorization = null): self
    {
        $clock = app(DynamicEvidenceClock::class);
        $at = $clock->now();
        return new self($clock, $clock->monotonicNs(), $at,
            $at->modify('+'.DynamicEvidenceValidityPolicy::ACQUISITION_SECONDS.' seconds'), $authorization,
            DynamicFinancialV2BeneficiaryObservation::credentialScope());
    }

    public function boundedBy(\DateTimeInterface $deadline): self
    {
        return new self($this->clock, $this->startedNs, $this->startedAt,
            min($this->deadline, \DateTimeImmutable::createFromInterface($deadline)), $this->authorization, $this->credential);
    }

    public function requiring(\Closure $authorization): self
    {
        $previous = $this->authorization;
        return new self($this->clock, $this->startedNs, $this->startedAt, $this->deadline,
            static function () use ($previous, $authorization): void {
                if ($previous !== null) $previous();
                $authorization();
            }, $this->credential);
    }

    public function remainingMs(): int
    {
        $wall = ((float) $this->deadline->format('U.u') - (float) $this->clock->now()->format('U.u')) * 1000;
        $monotonic = DynamicEvidenceValidityPolicy::ACQUISITION_SECONDS * 1000 - $this->elapsedMs();
        // Also account for a narrowed deadline with monotonic time if wall time moves backwards.
        $originalWindow = ((float) $this->deadline->format('U.u') - (float) $this->startedAt->format('U.u')) * 1000;
        return max(0, (int) floor(min($wall, $monotonic, $originalWindow - $this->elapsedMs())));
    }

    public function elapsedMs(): int { return (int) (($this->clock->monotonicNs() - $this->startedNs) / 1000000); }

    public function check(): void
    {
        OwnerFirst::outside();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new \RuntimeException('dynamic_eligibility_network_requires_no_transaction');
        }
        if ($this->remainingMs() < DynamicEvidenceValidityPolicy::MIN_ATTEMPT_MS) {
            throw new DynamicEvidenceFailure('acquisition_deadline');
        }
        if ($this->credential !== DynamicFinancialV2BeneficiaryObservation::credentialScope()) {
            throw new DynamicEvidenceFailure('credential_mutation', 'dynamic_financial_terms_changed');
        }
        if ($this->authorization !== null) ($this->authorization)();
        if ($this->remainingMs() < DynamicEvidenceValidityPolicy::MIN_ATTEMPT_MS) throw new DynamicEvidenceFailure('acquisition_deadline');
        if ($this->credential !== DynamicFinancialV2BeneficiaryObservation::credentialScope()) {
            throw new DynamicEvidenceFailure('credential_mutation', 'dynamic_financial_terms_changed');
        }
    }

    public function sleepMs(int $milliseconds): void
    {
        $this->check();
        if ($milliseconds < 0 || $milliseconds + DynamicEvidenceValidityPolicy::MIN_ATTEMPT_MS > $this->remainingMs()) {
            throw new DynamicEvidenceFailure('acquisition_deadline');
        }
        $this->clock->sleepMs($milliseconds);
        $this->check();
    }
}
