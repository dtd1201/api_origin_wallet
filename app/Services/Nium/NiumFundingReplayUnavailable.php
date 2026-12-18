<?php

declare(strict_types=1);

namespace App\Services\Nium;

/** Historical acquisition failed verification; no batch is authorized for accounting. */
final class NiumFundingReplayUnavailable extends \RuntimeException
{
}
