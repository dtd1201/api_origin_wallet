<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityRequestV2;
use DateTimeImmutable;

/**
 * Trusted service port, NEVER an HTTP payload/configuration/observation adapter.
 * Implementations must resolve authenticated owned records themselves, verify
 * provenance and current revocation/holds, customer plan assignment, exhaustive
 * fees, precise execution semantics and their binding through the deadline.
 * IDs, hashes, VERIFIED labels and a successful Fee Details response alone are
 * insufficient. Do not wrap caller arrays in an implementation of this port.
 *
 * This is a local, transaction-safe retained-evidence read: no network calls,
 * refreshes or external side effects. During owner-locked admission, lock any
 * revocable retained evidence in that same transaction, using the shared lock
 * discipline, so its current validity cannot race consumption.
 * Acquire provider artifacts separately,
 * outside retryable owner transactions, before invoking this port.
 *
 * Returns the internal envelope consumed strictly by the issuer. Quote/context
 * projections must come from the same authenticated scope as its provenance.
 * There is deliberately no accepting Nium implementation until provider-specific
 * evidence admission is reviewed. Test implementations belong under tests/ only.
 */
interface DynamicFinancialAuthorityEvidenceSource
{
    public function loadAuthenticated(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): array;
}
