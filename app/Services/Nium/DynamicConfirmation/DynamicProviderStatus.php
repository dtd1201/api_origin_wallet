<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Provider spelling compatibility only; never a settlement capability. */
final class DynamicProviderStatus
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) return null;
        $status = strtoupper(trim($value));
        if ($status === 'RETURN') $status = 'RETURNED';
        return in_array($status, ['ACCEPTED', 'PENDING', 'PROCESSING', 'APPROVED', 'PAID', 'RETURNED',
            'REJECTED', 'DECLINED', 'FAILED', 'ERROR', 'BLOCKED', 'CANCELLED', 'REVERSAL'], true) ? $status : null;
    }
}
