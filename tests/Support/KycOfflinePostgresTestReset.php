<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDO;
use RuntimeException;

/** KYC-only destructive boundary; never delegates to the D32 reset guard. */
final class KycOfflinePostgresTestReset
{
    public const DATABASE = 'origin_wallet_kyc_test';

    public static function isSelected(Application $app): bool
    {
        // Retain selection if the activation flag is removed after app creation:
        // assertActivated() must reject it rather than falling back to D32.
        return getenv('KYC_OFFLINE_POSTGRES') === '1' || $app->bound('tests.kyc_offline');
    }

    public static function assertSafe(Application $app, Connection $connection): void
    {
        KycOfflineEnvironment::assertActivated();
        // Reject configuration before opening any PDO connection.
        if (! $app->environment('testing') || ! $app->runningUnitTests()
            || $connection->getDriverName() !== 'pgsql'
            || $connection->getDatabaseName() !== self::DATABASE
            || $connection->getConfig('database') !== self::DATABASE
            || $connection->getConfig('host') !== '127.0.0.1'
            || ! in_array($connection->getConfig('port'), [5432, '5432'], true)
            || $connection->getConfig('username') !== 'dtd1201'
            || ! is_string($connection->getConfig('password')) || $connection->getConfig('password') === ''
            || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('KYC schema reset requires testing, exact loopback PostgreSQL KYC configuration and no active transaction.');
        }

        // Laravel strips URL and read/write options when constructing a Connection.
        // Inspect the original named configuration as well as its resolved target.
        $config = $app['config']->get('database.connections.'.$connection->getName());
        if (! is_array($config) || ($config['driver'] ?? null) !== 'pgsql'
            || ($config['database'] ?? null) !== self::DATABASE || ($config['host'] ?? null) !== '127.0.0.1'
            || ! in_array($config['port'] ?? null, [5432, '5432'], true)
            || ($config['username'] ?? null) !== 'dtd1201'
            || ! is_string($config['password'] ?? null) || $config['password'] === ''
            || ($config['url'] ?? null) !== ''
            || ($config['read'] ?? null) !== null || ($config['write'] ?? null) !== null) {
            throw new RuntimeException('KYC schema reset requires an explicit URL-free KYC configuration without read/write overrides.');
        }

        $connection->reconnectIfMissingConnection();
        $pdo = $connection->getPdo();
        if (! $pdo instanceof PDO || $pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new RuntimeException('KYC schema reset requires a PostgreSQL write PDO outside any transaction.');
        }

        $identity = $connection->selectOne(
            "SELECT current_database() AS database_name, current_schema() AS schema_name, current_setting('transaction_read_only') AS read_only",
            [], false,
        );
        if (! is_object($identity) || ($identity->database_name ?? null) !== self::DATABASE
            || ($identity->schema_name ?? null) !== 'public' || ($identity->read_only ?? null) !== 'off') {
            throw new RuntimeException('KYC schema reset refuses a mismatched database/schema identity or a read-only write connection.');
        }
    }

    public static function reset(Application $app, Connection $connection): void
    {
        self::assertSafe($app, $connection);

        $connection->transaction(static function () use ($connection): void {
            if (! $connection->statement('DROP SCHEMA "public" CASCADE')
                || ! $connection->statement('CREATE SCHEMA "public"')) {
                throw new RuntimeException('KYC schema reset DDL did not succeed.');
            }
        });

        RefreshDatabaseState::$migrated = false;
    }
}
