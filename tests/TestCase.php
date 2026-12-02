<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\NiumTransferOfflineHttpGuard;
use Tests\Support\Auto02bPostgresTestReset;
use Tests\Support\KycOfflineEnvironment;
use Tests\Support\KycOfflinePostgresTestReset;

abstract class TestCase extends BaseTestCase
{
    use \Tests\Support\CreatesKycOfflineApplication;

    private bool $kycOfflineSelected = false;

    public function createApplication()
    {
        if (getenv('KYC_OFFLINE_POSTGRES') === '1' || $this->kycOfflineSelected) {
            $this->kycOfflineSelected = true;
            return $this->createKycOfflineApplication();
        }

        return parent::createApplication();
    }

    public function artisan($command, $parameters = [])
    {
        if (KycOfflinePostgresTestReset::isSelected($this->app)) {
            KycOfflineEnvironment::assertActivated();
            if ($command === 'migrate' || str_starts_with($command, 'migrate:')
                || in_array($command, ['db:wipe', 'db:seed'], true)) {
                $connection = $this->app['db']->connection($parameters['--database'] ?? null);
                if ($command === 'migrate:fresh') {
                    KycOfflinePostgresTestReset::reset($this->app, $connection);
                } else {
                    KycOfflinePostgresTestReset::assertSafe($this->app, $connection);
                }
            }

            return parent::artisan($command, $parameters);
        }

        // Laravel's RefreshDatabase, DatabaseMigrations and DatabaseTruncation
        // all call this exact path. Ordinary PostgreSQL table wipes leave functions.
        if ($command === 'migrate:fresh') {
            $connection = $this->app['db']->connection($parameters['--database'] ?? null);
            if ($connection->getDriverName() === 'pgsql') {
                Auto02bPostgresTestReset::reset($this->app, $connection);
            }
        }

        return parent::artisan($command, $parameters);
    }

    protected function setUpTraits()
    {
        if (KycOfflinePostgresTestReset::isSelected($this->app)) {
            KycOfflineEnvironment::assertActivated();
            $uses = $this->traitsUsedByTest ?? array_flip(class_uses_recursive(static::class));
            // RefreshDatabase can skip migrate:fresh via its process-local cache;
            // DatabaseTruncation can truncate directly on subsequent tests.
            foreach ([\Illuminate\Foundation\Testing\RefreshDatabase::class,
                \Illuminate\Foundation\Testing\DatabaseMigrations::class,
                \Illuminate\Foundation\Testing\DatabaseTruncation::class,
                \Illuminate\Foundation\Testing\DatabaseTransactions::class] as $trait) {
                if (isset($uses[$trait])) {
                    $connections = match ($trait) {
                        \Illuminate\Foundation\Testing\RefreshDatabase::class,
                        \Illuminate\Foundation\Testing\DatabaseTransactions::class => $this->connectionsToTransact(),
                        \Illuminate\Foundation\Testing\DatabaseTruncation::class => $this->connectionsToTruncate(),
                        default => [null],
                    };
                    foreach ($connections as $name) {
                        KycOfflinePostgresTestReset::assertSafe($this->app, $this->app['db']->connection($name));
                    }
                }
            }
        }

        return parent::setUpTraits();
    }

    protected function refreshApplication()
    {
        parent::refreshApplication();

        // Cover initial setup and later refreshes before traits/child setup run.
        if (NiumTransferOfflineHttpGuard::isEnabled()) {
            NiumTransferOfflineHttpGuard::install($this->app);
        }
    }
}
