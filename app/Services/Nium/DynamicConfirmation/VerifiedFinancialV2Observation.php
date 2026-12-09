<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};

/** An in-process issued capability. Audit JSON cannot hydrate financial posting authority. */
final readonly class VerifiedFinancialV2Observation
{
    private function __construct(private array $document) {}

    public static function issueUsing(DynamicFinancialV2EvidenceIssuer $issuer, NiumDynamicIntent $i,
        NiumDynamicPayoutOutbox $o, array $batch): self
    {
        return new self($issuer->evaluate($i, $o, $batch));
    }

    public function snapshot(): array { return $this->document; }
    public function fingerprint(): string { return C::hash($this->document); }

    public function assertBinding(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o): void
    {
        if ($this->document['binding'] !== DynamicFinancialV2EvidenceIssuer::binding($i, $o)) {
            C::refuse('dynamic_v2_financial_binding_changed');
        }
    }

    public function __serialize(): array { C::refuse('dynamic_v2_financial_capability_serialization_forbidden'); }
    public function __unserialize(array $data): void { C::refuse('dynamic_v2_financial_capability_serialization_forbidden'); }
}
