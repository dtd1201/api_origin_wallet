<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

/** Real committed roots; the same disposable PostgreSQL allowlist as the financial race harness. */
trait OwnerFirstPostgresDatabase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $resetter = KycOfflinePostgresTestReset::isSelected($this->app)
            ? KycOfflinePostgresTestReset::class : Auto02bPostgresTestReset::class;
        $resetter::assertSafe($this->app, DB::connection());
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
        $this->beforeApplicationDestroyed(function () use ($resetter): void {
            $resetter::reset($this->app, DB::connection());
        });
    }
}
