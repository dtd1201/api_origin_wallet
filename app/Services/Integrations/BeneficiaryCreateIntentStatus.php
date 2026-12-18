<?php

namespace App\Services\Integrations;

use RuntimeException;

/** Owned operation status only; never authorizes another provider attempt. */
final class BeneficiaryCreateIntentStatus extends RuntimeException
{
    public function __construct(
        public readonly string $operationId,
        public readonly string $state,
        public readonly bool $payloadConflict = false,
        public readonly bool $canReplace = false,
    ) {
        parent::__construct($payloadConflict
            ? 'This creation intent is already bound to different beneficiary details or customer scope.'
            : 'This creation intent already has a stored operation. No further provider request was sent.');
    }
}
