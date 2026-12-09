<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

/** Distinct lifecycle vocabulary, not a caller-selectable permission. */
enum FinancialLifecycleState: string
{
    case Candidate = 'CANDIDATE_ONLY';
    case VerifiedTerms = 'VERIFIED_TERMS';
    case Consented = 'DURABLE_CONSENT';
    case Consumed = 'CONSUMED';
}
