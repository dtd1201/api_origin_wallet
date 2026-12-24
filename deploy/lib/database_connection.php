<?php

declare(strict_types=1);

// Private machine pipe only; never invoke directly on an operator terminal.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
try {
    if ($argc !== 2 || ! str_starts_with(readlink('/proc/self/fd/1'), '/memfd:sec04-output')) {
        throw new RuntimeException('private_pipe_required');
    }
    $root = realpath($argv[1]);
    if ($root !== $argv[1]) {
        throw new RuntimeException('release_path');
    }
    require $root.'/vendor/autoload.php';
    $config = require $root.'/bootstrap/cache/config.php';
    $connection = $config['database']['connections'][$config['database']['default']] ?? [];
    $c = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($connection);
    if (($c['driver'] ?? '') !== 'pgsql' || isset($c['read']) || isset($c['write'])) {
        throw new RuntimeException('dedicated_postgres_required');
    }
    $fields = [];
    foreach (['host', 'port', 'database', 'username', 'password', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey'] as $key) {
        if (isset($c[$key]) && $c[$key] !== '') {
            if (! is_scalar($c[$key])) {
                throw new RuntimeException('scalar_required');
            }
            $fields[match ($key) { 'database' => 'dbname', 'username' => 'user', default => $key }] = $c[$key];
        }
    }
    echo json_encode($fields, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDERR, "FAIL database_backup_connection\n");
    exit(1);
}
