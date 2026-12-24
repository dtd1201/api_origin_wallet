<?php

declare(strict_types=1);

// Candidate only. Paths are additionally pinned in the subprocess environment.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
try {
    if ($argc !== 3) {
        throw new RuntimeException('arguments');
    }
    $root = realpath($argv[1]);
    $spec = json_decode(file_get_contents($argv[2]), true, 64, JSON_THROW_ON_ERROR);
    $staged = ($spec['schema'] ?? '') === 'sec06.build.v1';
    $cache = $root.'/bootstrap/cache';
    if ($staged) {
        if (! function_exists('posix_geteuid') || posix_geteuid() === 0
            || ($spec['bootstrap_reviewed'] ?? false) !== true) {
            throw new RuntimeException('nonroot_reviewed_build_required');
        }
        $workspace = $spec['workspace'];
        $cache = $workspace.'/cache';
        if (realpath($workspace) !== $workspace || realpath($cache) !== $cache
            || $argv[2] !== $workspace.'/inputs/spec.json'
            || fileowner($workspace) !== 0 || (fileperms($workspace) & 0022) !== 0
            || (fileperms($cache) & 0077) !== 0
            || readlink($root.'/.env') !== $workspace.'/inputs/.env') {
            throw new RuntimeException('staged_cache_scope');
        }
        foreach (['APP_CONFIG_CACHE' => 'config.php', 'APP_SERVICES_CACHE' => 'services.php',
                  'APP_PACKAGES_CACHE' => 'packages.php', 'APP_ROUTES_CACHE' => 'routes-v7.php',
                  'APP_EVENTS_CACHE' => 'events.php'] as $key => $name) {
            if (getenv($key) !== $cache.'/'.$name) {
                throw new RuntimeException('staged_cache_pin');
            }
        }
    }
    if ($root !== $argv[1] || ! is_link($root.'/.env') || is_link($root.'/bootstrap/cache')) {
        throw new RuntimeException('candidate_paths');
    }
    require $root.'/vendor/autoload.php';
    $values = Dotenv\Dotenv::parse(file_get_contents($root.'/.env'));
    $normalize = static fn ($value) => array_values(array_filter(array_map('trim', explode(',', (string) $value))));
    if ($normalize($values['TRUSTED_PROXIES'] ?? '') !== $normalize($spec['runtime_environment']['TRUSTED_PROXIES'] ?? '')) {
        throw new RuntimeException('trusted_proxy_revision_requires_review');
    }
    foreach ($values as $key => $value) {
        if (preg_match('/^APP_.*_CACHE$/', $key) || in_array($key, ['APP_BASE_PATH', 'LARAVEL_STORAGE_PATH'], true)) {
            throw new RuntimeException('dotenv_path_override_rejected');
        }
    }
    if (getenv('APP_CONFIG_CACHE') !== $cache.'/config.php') {
        throw new RuntimeException('cache_path_not_pinned');
    }
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    foreach (['package:discover', 'config:cache'] as $command) {
        $output = new Symfony\Component\Console\Output\NullOutput;
        if ($kernel->call($command, [], $output) !== 0) {
            throw new RuntimeException('candidate_build_failed');
        }
    }
    if (! $staged && ! chmod($cache.'/config.php', 0600)) {
        throw new RuntimeException('cache_permissions');
    }
    if ($staged) {
        $allowed = ['config.php', 'services.php', 'packages.php', 'routes-v7.php', 'events.php'];
        foreach (array_diff(scandir($cache), ['.', '..']) as $name) {
            $path = $cache.'/'.$name;
            $info = lstat($path);
            if (! in_array($name, $allowed, true) || is_link($path)
                || ($info['mode'] & 0170000) !== 0100000 || $info['nlink'] !== 1
                || ! chmod($path, 0600)) {
                throw new RuntimeException('staged_cache_inventory');
            }
        }
        // Execute generated PHP only here, as the confined nonroot identity.
        $check = static function ($value) use (&$check, $workspace): void {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $check($key);
                    $check($item);
                }
            } elseif (is_string($value) && str_contains($value, $workspace)) {
                throw new RuntimeException('temporary_cache_dependency');
            } elseif (! is_null($value) && ! is_scalar($value)) {
                throw new RuntimeException('cache_value_type');
            }
        };
        foreach (['config.php', 'services.php', 'packages.php'] as $name) {
            $check(require $cache.'/'.$name);
        }
    }
    exit(0);
} catch (Throwable) {
    fwrite(STDERR, "FAIL candidate_configuration_build\n");
    exit(1);
}
