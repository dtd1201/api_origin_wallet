<?php

declare(strict_types=1);

namespace App\Services\Nium\FeeEvidence;

/** A JSON number's original spelling; never converted to a PHP number. */
final readonly class V2JsonNumber
{
    public function __construct(public string $token) {}
}
