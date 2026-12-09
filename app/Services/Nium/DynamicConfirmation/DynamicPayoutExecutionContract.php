<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutConfirmation;
use App\Models\NiumDynamicIntent;
use RuntimeException;

/** Reader compatibility fence only. Passing this check never grants financial authority. */
final class DynamicPayoutExecutionContract
{
    public static function assertHistoricalReader(NiumDynamicIntent $intent): void
    {
        $terms = $intent->confirmed_terms;
        // These readers understand the immutable historical confirmation, including
        // its v4 pricing, only. They cannot interpret V2 or a relabelled V2 envelope.
        if ((int) ($intent->execution_contract_version ?? 1) !== 1 || ! is_array($terms) || ($terms['version'] ?? null) !== PayoutConfirmation::VERSION
            || array_intersect(array_keys($terms), ['terms', 'scope', 'authorization', 'state',
                'fee_authority', 'fx_requirement', 'currency_scales', 'evidence_references']) !== []) {
            throw new RuntimeException('dynamic_execution_financial_contract_unsupported');
        }
        // No expiry check here: an accepted historical operation must remain
        // recoverable after quote expiry. Admission still revalidates before wire.
    }
}
