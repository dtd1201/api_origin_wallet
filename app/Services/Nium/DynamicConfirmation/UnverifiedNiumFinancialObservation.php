<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Audit observation without a posting capability or a contradictory verified receipt. */
final class UnverifiedNiumFinancialObservation extends \RuntimeException
{
    public function __construct(private readonly array $projection)
    { parent::__construct($projection['reason_codes'][0]); }

    public function snapshot(): array { return $this->projection; }
}
