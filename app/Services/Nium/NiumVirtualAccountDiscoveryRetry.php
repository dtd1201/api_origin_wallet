<?php

namespace App\Services\Nium;

use RuntimeException;

final class NiumVirtualAccountDiscoveryRetry extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Nium VA discovery is rate limited.');
    }
}
