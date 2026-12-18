<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use App\Services\Nium\DynamicConfirmation\DynamicFinancialAuthorityIssuer;
use DateTimeImmutable;

/**
 * Immutable issued authority, separate from Candidates and historical contracts.
 * No raw-array factory/restore, status promotion or persistence admission exists.
 * Authority alone is not customer consent or permission to dispatch.
 */
final readonly class VerifiedFinancialAuthorityV2
{
    public const VERSION = 'nium-verified-financial-authority-v2';

    private function __construct(private array $document) {}

    /** The final issuer must resolve trusted evidence; callers cannot supply a document. */
    public static function issueUsing(DynamicFinancialAuthorityIssuer $issuer,
        FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): self
    {
        return new self(FinancialAuthorityV2Contract::canonical($issuer->evaluate($request, $at)));
    }

    /** Recheck original financial evidence and separate live funds; never hydrate a caller document. */
    public static function issueForCommittedExecutionUsing(DynamicFinancialAuthorityIssuer $issuer,
        FinancialAuthorityRequestV2 $request, DateTimeImmutable $at, string $intentId): self
    {
        return new self(FinancialAuthorityV2Contract::canonical($issuer->evaluateForCommittedExecution($request, $at, $intentId)));
    }

    public function snapshot(): array { return $this->document; }
    public function fingerprint(): string { return FinancialAuthorityV2Contract::hash($this->document); }
    public function scope(): array { return $this->document['terms']['scope']; }

    /** Financial admissibility only. D4.4 must revalidate current trusted evidence under owner locks. */
    public function assertBinding(FinancialAuthorityRequestV2 $request, string $fingerprint, DateTimeImmutable $at): void
    {
        if (! hash_equals($this->fingerprint(), $fingerprint)
            || ! hash_equals($this->document['request_sha256'], $request->fingerprint())) {
            FinancialAuthorityV2Contract::refuse('dynamic_financial_terms_changed');
        }
        if ($at < FinancialAuthorityV2Contract::instant($this->document['issued_at'])
            || $at >= FinancialAuthorityV2Contract::instant($this->document['terms']['valid_until'])) {
            FinancialAuthorityV2Contract::refuse('dynamic_confirmation_evidence_expired');
        }
    }

    /** Until the coordinated persistence/consent/execution transition is implemented. */
    public function assertExecutable(): never
    {
        FinancialAuthorityV2Contract::refuse('dynamic_verified_authority_execution_not_integrated');
    }

    public function __serialize(): array
    {
        FinancialAuthorityV2Contract::refuse('dynamic_authority_native_serialization_forbidden');
    }

    public function __unserialize(array $data): void
    {
        FinancialAuthorityV2Contract::refuse('dynamic_authority_native_serialization_forbidden');
    }
}
