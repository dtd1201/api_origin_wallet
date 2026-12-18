<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Internal diagnostic category; customer refusal vocabulary is unchanged. */
final class DynamicEvidenceFailure extends \RuntimeException
{
    public function __construct(public readonly string $category, string $refusal = 'dynamic_confirmation_evidence_expired')
    {
        DynamicFinancialEvidenceDiagnostics::assertCategory($category);
        parent::__construct($refusal);
    }
}
