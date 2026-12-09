<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Local observations, never provider price locks or customer consent. */
enum DynamicEvidenceKind
{
    case Beneficiary;
    case Corridors;
    case Options;
    case Fees;
    case ReferenceQuote;
    case Instruction;
    case Wallet;
}
