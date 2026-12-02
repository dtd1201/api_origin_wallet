<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

/** Application-only regressions: no database traits, queries or migrations. */
final class KycOfflineApplicationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('KYC_OFFLINE_POSTGRES') !== '1') {
            $this->markTestSkipped('The KYC application harness requires phpunit.kyc.xml.');
        }
        parent::setUp();
    }

    public function test_application_is_isolated_from_repository_configuration_and_storage(): void
    {
        $this->assertTrue($this->app->environment('testing'));
        $this->assertTrue($this->app->runningUnitTests());
        $this->assertTrue($this->app->bound('tests.kyc_offline'));
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame(['pgsql'], array_keys(config('database.connections')));
        $this->assertSame('origin_wallet_kyc_test', config('database.connections.pgsql.database'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('5432', config('database.connections.pgsql.port'));
        $this->assertSame('dtd1201', config('database.connections.pgsql.username'));
        $this->assertSame('', config('database.connections.pgsql.url'));
        $this->assertSame('public', config('database.connections.pgsql.search_path'));
        $this->assertTrue(is_string(config('database.connections.pgsql.password'))
            && config('database.connections.pgsql.password') !== '');
        $this->assertNull(Env::get('D32_DISPOSABLE_DB_PASSWORD'));
        $this->assertSame('0', Env::get('D32_OFFLINE_POSTGRES'));
        $root = dirname($this->app->environmentPath());
        $this->assertStringStartsWith(sys_get_temp_dir().'/origin-kyc-tests-', $root);
        $this->assertSame($root.'/storage', $this->app->storagePath());
        $this->assertSame($root.'/storage/framework/views', config('view.compiled'));
        $this->assertSame($root.'/bootstrap/config.php', $this->app->getCachedConfigPath());
        $this->assertSame($root.'/bootstrap/routes.php', $this->app->getCachedRoutesPath());
        $this->assertSame($root.'/bootstrap/events.php', $this->app->getCachedEventsPath());
        $this->assertSame($root.'/bootstrap/services.php', $this->app->getCachedServicesPath());
        $this->assertSame($root.'/bootstrap/packages.php', $this->app->getCachedPackagesPath());
        $this->assertFalse($this->app->configurationIsCached());
        foreach (['cache.default', 'session.driver', 'mail.default'] as $key) {
            $this->assertSame('array', config($key));
        }
        $this->assertFalse(config('services.nium.va_single_dispatch.production_admission_enabled'));
    }

    public function test_unfaked_http_is_blocked_before_the_terminal_transport(): void
    {
        $this->assertTrue(Http::preventingStrayRequests());
        $request = Http::withOptions([])->setHandler(static function (): never {
            throw new LogicException('Terminal HTTP transport must not run.');
        });
        $this->expectException(StrayRequestException::class);
        $request->get('https://unexpected.invalid/kyc-offline-test');
    }

    public function test_refresh_installs_http_guard_on_the_new_application(): void
    {
        $prior = Http::getFacadeRoot();
        $this->refreshApplication();

        $this->assertNotSame($prior, Http::getFacadeRoot());
        $this->assertSame($this->app, Http::getFacadeApplication());
        $this->assertSame($this->app->make(Factory::class), Http::getFacadeRoot());
        $this->assertTrue(Http::preventingStrayRequests());
    }
}
