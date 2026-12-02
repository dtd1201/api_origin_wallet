<?php

declare(strict_types=1);

namespace Tests\Support;

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** KYC-only application, storage and environment; no repository dotenv/caches. */
trait CreatesKycOfflineApplication
{
    private static ?string $kycDirectory = null;

    protected function createKycOfflineApplication()
    {
        $root = self::$kycDirectory ?? sys_get_temp_dir().'/origin-kyc-tests-'.bin2hex(random_bytes(12));
        $values = KycOfflineEnvironment::values($root);
        if (self::$kycDirectory === null) {
            foreach (['', '/env', '/bootstrap', '/storage/framework/views', '/storage/framework/cache/data',
                '/storage/framework/sessions', '/storage/logs', '/storage/app/private', '/storage/app/public'] as $folder) {
                if (! mkdir($root.$folder, 0700, true)) {
                    throw new RuntimeException('KYC offline application could not create isolated temporary storage.');
                }
            }
            self::$kycDirectory = $root;
        }

        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        foreach ($values as $key => $value) {
            $repository->set($key, $value);
        }
        $property = new \ReflectionProperty(Env::class, 'repository');
        $property->setValue(null, $repository);

        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->instance('tests.kyc_offline', true);
        $app->useEnvironmentPath($root.'/env');
        $app->useStoragePath($root.'/storage');
        // No alternate named connection can inherit a repository/environment target.
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
            $config = $app['config'];
            $config->set('database.connections', ['pgsql' => $config->get('database.connections.pgsql')]);
        });
        $this->traitsUsedByTest = array_flip(class_uses_recursive(static::class));
        $app->booted(static fn () => Http::preventStrayRequests());
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
