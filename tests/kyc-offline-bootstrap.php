<?php

require_once __DIR__.'/../vendor/autoload.php';

\Tests\Support\KycOfflineEnvironment::assertActivated();
// Verified reuse: only enables the existing HTTP guard; does not enable D32.
require __DIR__.'/nium-transfer-offline-bootstrap.php';
