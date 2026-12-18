<?php

namespace App\Services\Nium;

use RuntimeException;

final class NiumCustomerLookupUnconfirmedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Customer lookup is unconfirmed. The existing external reference is preserved; Customer Creation is blocked until an authoritative lookup completes.');
    }
}
