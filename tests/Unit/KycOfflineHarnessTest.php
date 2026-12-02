<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Auto02bPostgresTestReset;
use Tests\Support\KycOfflineEnvironment;
use Tests\Support\KycOfflinePostgresTestReset;
use Tests\TestCase as ApplicationTestCase;

final class KycOfflineHarnessTest extends TestCase
{
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV' => 'testing', 'KYC_OFFLINE_POSTGRES' => '1', 'D32_OFFLINE_POSTGRES' => '0',
            'KYC_DISPOSABLE_DB_PASSWORD' => 'synthetic-kyc-only',
            'D32_DISPOSABLE_DB_PASSWORD' => 'synthetic-d32-fallback', 'DB_PASSWORD' => 'synthetic-application-fallback'] as $name => $value) {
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

    public function test_configuration_has_only_the_explicit_kyc_target_and_password_source(): void
    {
        $values = KycOfflineEnvironment::values('/synthetic/kyc-root');

        $this->assertSame('testing', $values['APP_ENV']);
        $this->assertSame('1', $values['KYC_OFFLINE_POSTGRES']);
        $this->assertSame('0', $values['D32_OFFLINE_POSTGRES']);
        $this->assertSame('pgsql', $values['DB_CONNECTION']);
        $this->assertSame('127.0.0.1', $values['DB_HOST']);
        $this->assertSame('5432', $values['DB_PORT']);
        $this->assertSame('origin_wallet_kyc_test', $values['DB_DATABASE']);
        $this->assertSame('dtd1201', $values['DB_USERNAME']);
        $this->assertSame('', $values['DB_URL']);
        $this->assertSame('synthetic-kyc-only', $values['DB_PASSWORD']);
        foreach (['CACHE_STORE', 'SESSION_DRIVER', 'MAIL_MAILER'] as $key) {
            $this->assertSame('array', $values[$key]);
        }
        $this->assertSame('false', $values['NIUM_VA_PRODUCTION_ADMISSION_ENABLED']);
        foreach (['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'] as $kind) {
            $this->assertSame('/synthetic/kyc-root/bootstrap/'.strtolower($kind).'.php', $values['APP_'.$kind.'_CACHE']);
        }
        $this->assertSame('/synthetic/kyc-root/storage/framework/views', $values['VIEW_COMPILED_PATH']);
    }

    public static function unavailablePasswords(): array
    {
        return ['missing' => [null], 'empty' => ['']];
    }

    #[DataProvider('unavailablePasswords')]
    public function test_missing_kyc_password_never_falls_back_to_d32_or_application_credentials(?string $password): void
    {
        putenv($password === null ? 'KYC_DISPOSABLE_DB_PASSWORD' : 'KYC_DISPOSABLE_DB_PASSWORD='.$password);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires KYC_DISPOSABLE_DB_PASSWORD; no credential fallback');

        KycOfflineEnvironment::values('/synthetic/kyc-root');
    }

    public function test_kyc_application_selection_never_calls_the_d32_factory(): void
    {
        $this->assertSame('kyc', $this->selectionProbe()->createApplication());
    }

    public function test_non_kyc_application_selection_preserves_baseline_without_a_d32_factory(): void
    {
        putenv('KYC_OFFLINE_POSTGRES=0');
        putenv('D32_OFFLINE_POSTGRES=1');
        $kernel = $this->createMock(Kernel::class);
        $kernel->expects($this->once())->method('bootstrap');
        $app = $this->createMock(Application::class);
        $app->expects($this->once())->method('make')->with(Kernel::class)->willReturn($kernel);
        $app->method('bound')->with('tests.kyc_offline')->willReturn(false);
        $probe = $this->selectionProbe();
        $probe->baselineApplication = $app;

        // Exercise Laravel's unchanged parent factory without loading repository
        // dotenv, bootstrapping a real kernel or connecting to any database.
        $root = sys_get_temp_dir().'/origin-kyc-baseline-probe-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        mkdir($root.'/bootstrap', 0700);
        file_put_contents($root.'/bootstrap/app.php', '<?php return $this->baselineApplication;');
        $hadBasePath = array_key_exists('APP_BASE_PATH', $_ENV);
        $priorBasePath = $_ENV['APP_BASE_PATH'] ?? null;
        try {
            $_ENV['APP_BASE_PATH'] = $root;
            $this->assertSame($app, $probe->createApplication());
            $this->assertFalse(KycOfflinePostgresTestReset::isSelected($app));
            $this->assertNotContains('Tests\\Support\\CreatesD32OfflineApplication',
                array_keys(class_uses_recursive(ApplicationTestCase::class)));
        } finally {
            if ($hadBasePath) {
                $_ENV['APP_BASE_PATH'] = $priorBasePath;
            } else {
                unset($_ENV['APP_BASE_PATH']);
            }
            unlink($root.'/bootstrap/app.php');
            rmdir($root.'/bootstrap');
            rmdir($root);
        }
    }

    public function test_conflicting_flags_cannot_select_the_d32_factory(): void
    {
        putenv('D32_OFFLINE_POSTGRES=1');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no D32 activation');
        $this->selectionProbe()->createApplication();
    }

    public function test_application_refresh_cannot_fall_back_after_kyc_flag_removal(): void
    {
        $probe = $this->selectionProbe();
        $this->assertSame('kyc', $probe->createApplication());
        putenv('KYC_OFFLINE_POSTGRES');
        putenv('D32_OFFLINE_POSTGRES=1');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KYC offline PostgreSQL requires');
        $probe->createApplication();
    }

    public function test_kyc_application_marker_retains_reset_selection_if_flag_is_removed(): void
    {
        putenv('KYC_OFFLINE_POSTGRES');
        $app = $this->createMock(Application::class);
        $app->method('bound')->with('tests.kyc_offline')->willReturn(true);
        $this->assertTrue(KycOfflinePostgresTestReset::isSelected($app));
    }

    public static function migrationCommands(): array
    {
        return [
            'fresh' => ['migrate:fresh'], 'migrate' => ['migrate'], 'refresh' => ['migrate:refresh'],
            'rollback' => ['migrate:rollback'], 'reset' => ['migrate:reset'], 'wipe' => ['db:wipe'], 'seed' => ['db:seed'],
        ];
    }

    #[DataProvider('migrationCommands')]
    public function test_shared_artisan_path_rejects_d32_before_scheduling_a_command(string $command): void
    {
        $probe = $this->selectionProbe();
        $probe->bindApplication($this->unsafeD32Application());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KYC schema reset');
        $probe->artisan($command);
    }

    public function test_refresh_database_is_guarded_even_when_migrations_are_cached(): void
    {
        $probe = new class('unused_harness_probe') extends ApplicationTestCase
        {
            use RefreshDatabase;

            protected $connectionsToTransact = [null];

            public function runTraits(Application $app): void
            {
                $this->app = $app;
                $this->setUpTraits();
            }
        };
        $priorMigrated = RefreshDatabaseState::$migrated;
        try {
            RefreshDatabaseState::$migrated = true;
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('KYC schema reset');
            $probe->runTraits($this->unsafeD32Application());
        } finally {
            RefreshDatabaseState::$migrated = $priorMigrated;
        }
    }

    public function test_cached_database_truncation_is_guarded_before_direct_table_writes(): void
    {
        $probe = new class('unused_harness_probe') extends ApplicationTestCase
        {
            use DatabaseTruncation;

            public function runTraits(Application $app): void
            {
                $this->app = $app;
                $this->setUpTraits();
            }
        };
        $priorMigrated = RefreshDatabaseState::$migrated;
        try {
            RefreshDatabaseState::$migrated = true;
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('KYC schema reset');
            $probe->runTraits($this->unsafeD32Application());
        } finally {
            RefreshDatabaseState::$migrated = $priorMigrated;
        }
    }

    private function selectionProbe(): ApplicationTestCase
    {
        // Exercise shared routing without bootstrapping an application or opening PDO.
        return new class('unused_harness_probe') extends ApplicationTestCase
        {
            public ?Application $baselineApplication = null;

            protected function createKycOfflineApplication()
            {
                KycOfflineEnvironment::assertActivated();
                return 'kyc';
            }

            protected function createD32OfflineApplication()
            {
                throw new RuntimeException('The isolated KYC tests must never select a D32 factory.');
            }

            public function bindApplication(Application $app): void
            {
                $this->app = $app;
            }
        };
    }

    private function unsafeD32Application(): Application
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('getDatabaseName')->willReturn(Auto02bPostgresTestReset::DATABASE);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('reconnectIfMissingConnection');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('statement');
        $database = $this->createMock(DatabaseManager::class);
        $database->method('connection')->willReturn($connection);
        $app = $this->createMock(Application::class);
        $app->method('environment')->with('testing')->willReturn(true);
        $app->method('runningUnitTests')->willReturn(true);
        $app->method('offsetGet')->with('db')->willReturn($database);

        return $app;
    }
}
