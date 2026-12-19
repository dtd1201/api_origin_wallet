<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Same exact disposable target and identity checks as the verified BF36/BF37.03 fixtures. */
trait Bf36DisposablePostgres
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        // Real transport persists evidence under OwnerFirst, even for a fake GET.
        // Reuse BF36's dedicated disposable PostgreSQL target without a test transaction.
        // Reset the whole schema: table-only cleanup leaves trigger functions behind,
        // and the append-only safety migrations deliberately prohibit down().
        $this->resetDisposablePostgresSchema();
        $this->beforeApplicationDestroyed(function (): void {
            $this->resetDisposablePostgresSchema();
        });
        $this->artisan('migrate:fresh', ['--database' => 'pgsql'])->assertExitCode(0);
    }

    private function resetDisposablePostgresSchema(): void
    {
        $connection = DB::connection();
        $socket = '/tmp/nium-bf36-pg.operator';
        if (! $this->app->environment('testing') || getenv('NIUM_BF36_PG_TESTS') !== '1'
            || $connection->getDriverName() !== 'pgsql'
            || $connection->getConfig('database') !== 'nium_bf36_test'
            || $connection->getConfig('username') !== 'bf36_test'
            || $connection->getConfig('host') !== $socket
            || (string) $connection->getConfig('port') !== '55483'
            || filled($connection->getConfig('url'))
            || $connection->getConfig('search_path') !== 'public'
            || $connection->getTablePrefix() !== ''
            || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('BF37.04 requires testing, explicit opt-in and the dedicated BF36 PostgreSQL database, role, socket and port.');
        }
        if ($connection->getPdo()->inTransaction()) {
            throw new RuntimeException('BF37.04 schema reset refuses an active PDO transaction.');
        }
        // Verify the actual write session before destructive SQL, as in the BF36 fixture.
        $identity = $connection->selectOne("SELECT current_database() AS database_name, current_user AS role_name,
            session_user AS session_role, current_setting('port') AS server_port,
            current_setting('unix_socket_directories') AS socket_directories,
            current_schemas(false)::text AS schemas", [], false);
        if ($identity->database_name !== 'nium_bf36_test' || $identity->role_name !== 'bf36_test'
            || $identity->session_role !== 'bf36_test' || $identity->server_port !== '55483'
            || $identity->socket_directories !== $socket
            || ! in_array($identity->schemas, ['{public}', '{}'], true)) {
            throw new RuntimeException('BF37.04 connected PostgreSQL identity does not match the dedicated disposable target.');
        }
        $connection->transaction(function () use ($connection): void {
            $connection->unprepared('DROP SCHEMA IF EXISTS public CASCADE');
            $connection->unprepared('CREATE SCHEMA public AUTHORIZATION CURRENT_USER');
        });
    }
}
