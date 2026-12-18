<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

enum FinancialEvidenceStage: string
{
    case Observed = 'OBSERVED_PROVIDER_EVIDENCE';
    // A scoped applicability assertion is still not a verified payable price.
    case ApplicableFee = 'APPLICABLE_FEE_ASSERTION';
    case Settlement = 'HISTORICAL_SETTLEMENT_OBSERVATION';
}
