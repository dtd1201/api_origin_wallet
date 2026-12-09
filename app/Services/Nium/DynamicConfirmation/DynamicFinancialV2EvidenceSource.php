<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};

/**
 * Trusted, internal provenance adapter. NOT a payload parser for controllers or webhooks.
 * Acquire authenticated artifacts outside owner transactions. Attest complete debit semantics,
 * stable financial identities, exact raw numeric tokens and credit-to-original relationships.
 * Returned vocabulary is an internal normalized receipt, never a claimed NIUM response schema.
 */
interface DynamicFinancialV2EvidenceSource
{
    public function attest(NiumDynamicIntent $intent, NiumDynamicPayoutOutbox $outbox, array $batch): array;
}
