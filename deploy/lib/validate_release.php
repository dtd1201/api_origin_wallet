<?php

declare(strict_types=1);

// A fresh process per release. Output contains fingerprints/booleans only and is
// consumed privately by the controller. Never call a scheduled command or filtersPass().
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_error_handler(static function (int $severity): bool {
    if ($severity & error_reporting()) {
        throw new RuntimeException('validation_warning');
    }
    return true;
});

function need(bool $condition): void
{
    if (! $condition) {
        throw new RuntimeException('validation_failed');
    }
}

function normalized(mixed $value, string $root): mixed
{
    if (is_array($value)) {
        if (! array_is_list($value)) {
            ksort($value);
        }
        return array_map(static fn ($v) => normalized($v, $root), $value);
    }
    if (is_string($value)) {
        return str_replace([$root.'/storage/', '/var/www/origin_wallet/storage/', $root.'/'],
            ['{shared_storage}/', '{shared_storage}/', '{release}/'], $value);
    }
    need(is_null($value) || is_scalar($value));
    return $value;
}

function fingerprint(mixed $value, string $root, bool $filesystemLinks = false): string
{
    if ($filesystemLinks && is_array($value) && array_key_exists('links', $value)) {
        need(is_array($value['links']));
        $links = [];
        foreach ($value['links'] as $key => $target) {
            // Only this configuration map has release-relative path keys.
            $link = is_string($key) && $root !== '' && str_starts_with($key, $root.'/')
                ? '{release}/'.substr($key, strlen($root) + 1) : $key;
            need(! array_key_exists($link, $links));
            $links[$link] = $target;
        }
        $value['links'] = $links;
    }
    return hash('sha256', json_encode(normalized($value, $root), JSON_THROW_ON_ERROR));
}

function reviewedConfiguration(array $config, string $root, array $paths, array $hashes, array $protected,
    ?array $effectiveConfig = null): array
{
    need($paths !== [] && count($paths) <= 32 && count(array_unique($paths)) === count($paths));
    sort($paths);
    $masked = $config;
    $effectiveMasked = $effectiveConfig ?? $config;
    $values = [];
    foreach ($paths as $path) {
        need(is_string($path) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)+$/D', $path) === 1);
        foreach ($paths as $other) need($path === $other || ! str_starts_with($path, $other.'.'));
        $parts = explode('.', $path);
        $leaf = array_pop($parts);
        $cursor = &$masked;
        $effective = &$effectiveMasked;
        foreach ($parts as $part) {
            // Only a leaf may be added; parent shape must already exist.
            need(array_key_exists($part, $cursor) && is_array($cursor[$part]));
            $cursor = &$cursor[$part];
            need(array_key_exists($part, $effective) && is_array($effective[$part]));
            $effective = &$effective[$part];
        }
        $present = array_key_exists($leaf, $cursor);
        $values[$path] = ['present' => $present,
            'sha256' => $present ? fingerprint($cursor[$leaf], $root) : null];
        // An application bootstrap must not silently substitute a different
        // effective value for the reviewed cache leaf.
        need($present === array_key_exists($leaf, $effective));
        if ($present) need(fingerprint($cursor[$leaf], $root) === fingerprint($effective[$leaf], $root));
        unset($cursor[$leaf], $effective[$leaf], $cursor, $effective);
    }
    foreach ($masked as $key => $value) {
        $hashes[$key] = fingerprint($value, $root, $key === 'filesystems');
    }
    foreach ($protected as $path => $unused) {
        if (! array_filter($paths, static fn ($p) => str_starts_with($p, $path.'.'))) continue;
        // Preserve original hashes for every unaffected protected path, including
        // effective post-bootstrap values. nium_* top-level hashes originally
        // come from the cache; other protected paths come from the live repository.
        $value = str_starts_with($path, 'nium_') && ! str_contains($path, '.') ? $masked : $effectiveMasked;
        foreach (explode('.', $path) as $part) {
            $value = is_array($value) && array_key_exists($part, $value) ? $value[$part] : null;
        }
        $protected[$path] = fingerprint($value, $root, $path === 'filesystems');
    }
    return ['paths' => $paths, 'values' => $values, 'config' => $hashes, 'protected' => $protected];
}

function boundedDatabase(array $configuration, array $schemaTables): string
{
    $c = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($configuration);
    need(($c['driver'] ?? null) === 'pgsql' && ! isset($c['read']) && ! isset($c['write']));
    need(($c['prefix'] ?? '') === '' && ($c['search_path'] ?? 'public') === 'public');
    $c['options'][PDO::ATTR_PERSISTENT] = false;
    $c['connect_timeout'] = 5;
    // libpq's environment is installed only inside this short-lived process.
    putenv('PGCONNECT_TIMEOUT=5');
    $c['application_name'] = 'sec04_release_readonly_validation';
    $pdo = (new Illuminate\Database\Connectors\PostgresConnector)->connect($c);
    try {
        $pdo->exec('BEGIN READ ONLY');
        $pdo->exec("SET LOCAL statement_timeout = '5s'");
        $pdo->exec("SET LOCAL lock_timeout = '1s'");
        need($pdo->query('SHOW transaction_read_only')->fetchColumn() === 'on');
        need((int) $pdo->query('SELECT 1')->fetchColumn() === 1);
        $schema = [];
        foreach ($schemaTables as $table) {
            need(is_string($table) && preg_match('/^[a-z_][a-z0-9_]*$/', $table) === 1);
            // Names are validated; no caller-supplied SQL or financial rows are read.
            $schema[$table] = $pdo->query('SELECT * FROM "'.$table.'" ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
        }
        $columns = $pdo->query("SELECT table_name, column_name, data_type, is_nullable, column_default
            FROM information_schema.columns WHERE table_schema='public'
            ORDER BY table_name, ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
        $constraints = $pdo->query("SELECT c.relname, x.conname, pg_get_constraintdef(x.oid) AS definition
            FROM pg_constraint x JOIN pg_class c ON c.oid=x.conrelid
            JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public'
            ORDER BY c.relname, x.conname")->fetchAll(PDO::FETCH_ASSOC);
        $triggers = $pdo->query("SELECT c.relname, t.tgname, pg_get_triggerdef(t.oid) AS definition
            FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid
            JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND NOT t.tgisinternal
            ORDER BY c.relname, t.tgname")->fetchAll(PDO::FETCH_ASSOC);
        $indexes = $pdo->query("SELECT tablename, indexname, indexdef FROM pg_indexes
            WHERE schemaname='public' ORDER BY tablename, indexname")->fetchAll(PDO::FETCH_ASSOC);
        $functions = $pdo->query("SELECT p.proname, pg_get_function_identity_arguments(p.oid) AS arguments,
            pg_get_functiondef(p.oid) AS definition FROM pg_proc p
            JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='public' AND p.prokind IN ('f','p')
            ORDER BY p.proname, arguments")->fetchAll(PDO::FETCH_ASSOC);
        return fingerprint([$schema, $columns, $constraints, $triggers, $indexes, $functions], '');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

try {
    need($argc === 3);
    $root = realpath($argv[1]);
    need($root !== false && $root === $argv[1]);
    $spec = json_decode(file_get_contents($argv[2]), true, 64, JSON_THROW_ON_ERROR);
    need(PHP_VERSION_ID >= 80200 && PHP_VERSION_ID < 80500);
    require $root.'/vendor/autoload.php';
    require $root.'/vendor/composer/platform_check.php';
    need(str_starts_with(Illuminate\Foundation\Application::VERSION, '12.'));
    need(! file_exists($root.'/.env') && ! is_link($root.'/.env'));
    need(is_file($root.'/bootstrap/cache/config.php'));
    $config = require $root.'/bootstrap/cache/config.php';
    need(is_array($config) && ($config['app']['env'] ?? null) === 'production');
    need(($config['app']['debug'] ?? true) === false && ! empty($config['app']['key']));
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    need($app->configurationIsCached() && $app->environment('production'));
    $app->make(Illuminate\Contracts\Http\Kernel::class);
    $app->boot();
    foreach ($spec['required_config'] as $path) {
        $value = $app['config']->get($path);
        need($value !== null && $value !== '' && $value !== []);
    }
    $hashes = [];
    foreach ($config as $key => $value) {
        $hashes[$key] = fingerprint($value, $root, $key === 'filesystems');
    }
    $protected = [];
    foreach (['app.key', 'app.previous_keys', 'app.cipher', 'database', 'queue', 'cache', 'filesystems',
              'wallet', 'sgd_admission', 'services.nium', 'services.kyc'] as $path) {
        $protected[$path] = fingerprint($app['config']->get($path), $root, $path === 'filesystems');
    }
    foreach ($config as $key => $value) {
        if (str_starts_with($key, 'nium_')) {
            $protected[$key] = fingerprint($value, $root);
        }
    }
    // Resolve effective proxy middleware configuration without routing an HTTP request.
    $proxy = new Illuminate\Http\Middleware\TrustProxies;
    $reflection = new ReflectionObject($proxy);
    $proxyValues = [];
    foreach (['proxies', 'headers', 'alwaysTrustProxies', 'alwaysTrustHeaders'] as $property) {
        $proxyValues[$property] = $reflection->getProperty($property)->getValue($proxy);
    }
    $proxyValues['fallback'] = $app['config']->get('trustedproxy');
    $schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
    $events = [];
    $conditions = [
        'bank-rates:sync' => (bool) config('services.bank_rate_sources.enabled', true),
        'nium:reconcile-transfers' => (bool) config('services.nium.transfer_reconciliation_enabled', false),
        'nium:reconcile-customers' => (bool) config('services.nium.customer_reconciliation_enabled', false),
        'nium:process-dynamic-payouts' => config('nium_dynamic_confirmation.automatic_dispatch_enabled', false) === true
            || config('nium_dynamic_payouts.reconciliation_enabled', false) === true,
        'kyc:dispatch-notifications' => true,
        'nium:discover-virtual-accounts --scheduled --apply' => (bool) config('nium_va_discovery.enabled', false),
        'nium:sync-wallet-data' => (bool) config('services.nium.wallet_data_sync_enabled', false),
    ];
    foreach ($schedule->events() as $event) {
        $command = trim(substr($event->command, strpos($event->command, 'artisan') + strlen('artisan')), " '\"");
        need(array_key_exists($command, $conditions) && ! isset($events[$command]));
        $callbacks = [];
        $eventReflection = new ReflectionObject($event);
        $filters = $eventReflection->getProperty('filters')->getValue($event);
        $rejects = $eventReflection->getProperty('rejects')->getValue($event);
        foreach (array_merge($filters, $rejects) as $callback) {
            need($callback instanceof Closure);
            $r = new ReflectionFunction($callback);
            $lines = file($r->getFileName());
            $callbacks[] = fingerprint([array_slice($lines, $r->getStartLine() - 1,
                $r->getEndLine() - $r->getStartLine() + 1), $r->getStaticVariables()], $root);
        }
        $events[$command] = [
            'frequency' => $event->expression, 'timezone' => $event->timezone ?: config('app.timezone'),
            'overlap' => $event->withoutOverlapping, 'expires_minutes' => $event->expiresAt,
            'one_server' => $event->onOneServer, 'mutex' => $event->mutexName(),
            'condition' => $conditions[$command], 'environments' => $event->environments,
            'maintenance' => $event->evenInMaintenanceMode,
            'conditions_source' => $callbacks,
        ];
    }
    ksort($events);
    need(array_keys($events) === $spec['scheduler_commands']);
    $routing = [];
    foreach ($spec['http_routes'] as $expected) {
        $request = Illuminate\Http\Request::create($expected['uri'], $expected['method']);
        $route = $app['router']->getRoutes()->match($request);
        $routing[] = [$expected, $route->uri(), $route->getActionName(), $route->gatherMiddleware()];
    }
    $database = $config['database']['connections'][$config['database']['default']] ?? [];
    echo json_encode([
        'config' => $hashes, 'protected' => $protected,
        'reviewed_config' => empty($spec['reviewed_config_paths']) ? null
            : reviewedConfiguration($config, $root, $spec['reviewed_config_paths'], $hashes, $protected,
                $app['config']->all()),
        'proxy' => fingerprint($proxyValues, $root),
        'schedule' => $events, 'routing' => fingerprint($routing, $root),
        'schema' => boundedDatabase($database, ['migrations']),
        'laravel' => Illuminate\Foundation\Application::VERSION,
        'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
        'queue_database' => ($config['queue']['default'] ?? null) === 'database'
            && ($config['queue']['connections']['database']['table'] ?? null) === 'jobs'
            && ($config['queue']['connections']['database']['retry_after'] ?? 0) > 60,
        'persistent_cache' => in_array($config['cache']['default'] ?? '', ['database', 'redis', 'file'], true),
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable) {
    fwrite(STDERR, "FAIL release_validation\n");
    exit(1);
}
