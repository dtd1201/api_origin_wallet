<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Retained audit evidence only; this exception can never authorize financial posting. */
final class RejectedFinancialV2Evidence extends \RuntimeException
{
    public function __construct(private readonly array $document, \Throwable $cause)
    { parent::__construct($cause->getMessage(), 0, $cause); }

    public function snapshot(): array { return $this->document; }
}
