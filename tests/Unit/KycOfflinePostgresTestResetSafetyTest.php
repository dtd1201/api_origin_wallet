<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Auto02bPostgresTestReset;
use Tests\Support\KycOfflinePostgresTestReset;

final class KycOfflinePostgresTestResetSafetyTest extends TestCase
{
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV' => 'testing', 'KYC_OFFLINE_POSTGRES' => '1', 'D32_OFFLINE_POSTGRES' => '0'] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public static function unsafeTargets(): array
    {
        return [
            'production environment' => [['testing' => false]],
            'not running tests' => [['unit_tests' => false]],
            'wrong driver' => [['driver' => 'sqlite']],
            'D32 database' => [['database' => Auto02bPostgresTestReset::DATABASE]],
            'application database' => [['database' => 'origin_wallet']],
            'auth database' => [['database' => 'origin_wallet_auth_e2e_test']],
            'other database' => [['database' => 'some_other_test']],
            'similar database' => [['database' => 'origin_wallet_kyc_test_copy']],
            'configured database mismatch' => [['configured_database' => Auto02bPostgresTestReset::DATABASE]],
            'original configuration missing' => [['raw_config' => null]],
            'original configuration points to D32' => [['raw_database' => Auto02bPostgresTestReset::DATABASE]],
            'non-loopback host' => [['host' => 'db.example.invalid']],
            'missing host' => [['host' => null]],
            'ambiguous localhost alias' => [['host' => 'localhost']],
            'host list' => [['host' => ['127.0.0.1', 'db.example.invalid']]],
            'wrong port' => [['port' => '5433']],
            'missing port' => [['port' => null]],
            'wrong user' => [['username' => 'other_user']],
            'missing password' => [['password' => null]],
            'empty password' => [['password' => '']],
            'connection URL' => [['url' => 'pgsql://synthetic.invalid/origin_wallet']],
            'read override' => [['read' => ['database' => Auto02bPostgresTestReset::DATABASE]]],
            'write override' => [['write' => ['database' => Auto02bPostgresTestReset::DATABASE]]],
            'Laravel transaction' => [['transaction_level' => 1]],
            'missing PDO' => [['missing_pdo' => true]],
            'PDO transaction' => [['pdo_transaction' => true]],
            'PDO driver mismatch' => [['pdo_driver' => 'sqlite']],
            'actual D32 database' => [['server_database' => Auto02bPostgresTestReset::DATABASE]],
            'actual application database' => [['server_database' => 'origin_wallet']],
            'actual other database' => [['server_database' => 'some_other_test']],
            'actual schema mismatch' => [['schema' => 'private']],
            'missing actual schema' => [['schema' => null]],
            'read-only write connection' => [['read_only' => 'on']],
        ];
    }

    #[DataProvider('unsafeTargets')]
    public function test_unsafe_target_is_rejected_before_any_ddl(array $changes): void
    {
        [$app, $connection] = $this->target($changes);
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('statement');
        $connection->expects($this->never())->method('unprepared');
        if (array_intersect(array_keys($changes), ['missing_pdo', 'pdo_transaction', 'pdo_driver', 'server_database', 'schema', 'read_only']) === []) {
            $connection->expects($this->never())->method('getPdo');
            $connection->expects($this->never())->method('reconnectIfMissingConnection');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KYC schema reset');
        KycOfflinePostgresTestReset::reset($app, $connection);
    }

    public static function invalidActivation(): array
    {
        return [
            'conflicting flags' => ['D32_OFFLINE_POSTGRES', '1'],
            'disabled KYC flag' => ['KYC_OFFLINE_POSTGRES', '0'],
            'missing KYC flag' => ['KYC_OFFLINE_POSTGRES', null],
            'wrong process environment' => ['APP_ENV', 'production'],
        ];
    }

    #[DataProvider('invalidActivation')]
    public function test_activation_is_checked_before_any_connection(string $name, ?string $value): void
    {
        putenv($value === null ? $name : $name.'='.$value);
        [$app, $connection] = $this->target();
        $connection->expects($this->never())->method('getDriverName');
        $connection->expects($this->never())->method('reconnectIfMissingConnection');
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('statement');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KYC offline PostgreSQL requires');
        KycOfflinePostgresTestReset::reset($app, $connection);
    }

    public function test_real_identity_and_writability_are_checked_on_the_write_connection(): void
    {
        [$app, $connection] = $this->target();
        $connection->expects($this->once())->method('selectOne')->with(
            "SELECT current_database() AS database_name, current_schema() AS schema_name, current_setting('transaction_read_only') AS read_only",
            [], false,
        )->willReturn($this->identity());
        $connection->expects($this->never())->method('statement');

        KycOfflinePostgresTestReset::assertSafe($app, $connection);
    }

    public function test_valid_reset_uses_only_literal_public_schema_ddl_and_invalidates_migration_cache(): void
    {
        [$app, $connection] = $this->target();
        $statements = [];
        $connection->expects($this->once())->method('selectOne')->willReturn($this->identity());
        $connection->expects($this->once())->method('transaction')->willReturnCallback(static fn (callable $callback) => $callback());
        $connection->expects($this->exactly(2))->method('statement')->willReturnCallback(
            static function (string $sql) use (&$statements): bool {
                $statements[] = $sql;
                return true;
            },
        );
        $priorMigrated = RefreshDatabaseState::$migrated;
        try {
            RefreshDatabaseState::$migrated = true;
            KycOfflinePostgresTestReset::reset($app, $connection);
            $this->assertFalse(RefreshDatabaseState::$migrated);
            $this->assertSame(['DROP SCHEMA "public" CASCADE', 'CREATE SCHEMA "public"'], $statements);
        } finally {
            RefreshDatabaseState::$migrated = $priorMigrated;
        }
    }

    public function test_existing_d32_guard_still_accepts_its_own_database_without_kyc_activation(): void
    {
        putenv('KYC_OFFLINE_POSTGRES=0');
        putenv('D32_OFFLINE_POSTGRES=1');
        [$app, $connection] = $this->target([
            'database' => Auto02bPostgresTestReset::DATABASE,
            'configured_database' => Auto02bPostgresTestReset::DATABASE,
            'server_database' => Auto02bPostgresTestReset::DATABASE,
        ]);
        $connection->expects($this->once())->method('selectOne')->with(
            'SELECT current_database() AS database_name, current_schema() AS schema_name', [], false,
        )->willReturn((object) ['database_name' => Auto02bPostgresTestReset::DATABASE, 'schema_name' => 'public']);
        $connection->expects($this->never())->method('statement');

        Auto02bPostgresTestReset::assertSafe($app, $connection);
    }

    private function identity(): object
    {
        return (object) ['database_name' => KycOfflinePostgresTestReset::DATABASE, 'schema_name' => 'public', 'read_only' => 'off'];
    }

    private function target(array $changes = []): array
    {
        $options = array_replace([
            'testing' => true, 'unit_tests' => true, 'driver' => 'pgsql',
            'database' => KycOfflinePostgresTestReset::DATABASE, 'configured_database' => KycOfflinePostgresTestReset::DATABASE,
            'host' => '127.0.0.1', 'port' => '5432', 'username' => 'dtd1201', 'password' => 'synthetic-only',
            'url' => '', 'read' => null, 'write' => null, 'transaction_level' => 0,
            'missing_pdo' => false, 'pdo_transaction' => false, 'pdo_driver' => 'pgsql',
            'server_database' => KycOfflinePostgresTestReset::DATABASE, 'schema' => 'public', 'read_only' => 'off',
        ], $changes);
        $app = $this->createMock(Application::class);
        $app->method('environment')->with('testing')->willReturn($options['testing']);
        $app->method('runningUnitTests')->willReturn($options['unit_tests']);
        $rawConfig = [
            'driver' => $options['driver'], 'database' => $options['raw_database'] ?? $options['configured_database'], 'host' => $options['host'],
            'port' => $options['port'], 'username' => $options['username'], 'password' => $options['password'],
            'url' => $options['url'], 'read' => $options['read'], 'write' => $options['write'],
        ];
        if (array_key_exists('raw_config', $changes)) {
            $rawConfig = $changes['raw_config'];
        }
        $app->method('offsetGet')->with('config')->willReturn(new Repository(['database' => ['connections' => ['pgsql' => $rawConfig]]]));
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverName')->willReturn($options['driver']);
        $connection->method('getName')->willReturn('pgsql');
        $connection->method('getDatabaseName')->willReturn($options['database']);
        $connection->method('getConfig')->willReturnMap([
            ['database', $options['configured_database']], ['host', $options['host']], ['port', $options['port']],
            ['username', $options['username']], ['password', $options['password']],
        ]);
        $connection->method('transactionLevel')->willReturn($options['transaction_level']);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn($options['pdo_transaction']);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($options['pdo_driver']);
        $connection->method('getPdo')->willReturn($options['missing_pdo'] ? null : $pdo);
        $connection->method('selectOne')->willReturn((object) [
            'database_name' => $options['server_database'], 'schema_name' => $options['schema'], 'read_only' => $options['read_only'],
        ]);

        return [$app, $connection];
    }
}
