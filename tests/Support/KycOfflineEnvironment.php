<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** Explicit inputs for the KYC-only harness; never inherit repository credentials. */
final class KycOfflineEnvironment
{
    public static function assertActivated(): void
    {
        if (getenv('APP_ENV') !== 'testing' || getenv('KYC_OFFLINE_POSTGRES') !== '1'
            || getenv('D32_OFFLINE_POSTGRES') === '1') {
            throw new RuntimeException('KYC offline PostgreSQL requires APP_ENV=testing, KYC_OFFLINE_POSTGRES=1 and no D32 activation.');
        }
    }

    public static function values(string $root): array
    {
        self::assertActivated();
        $password = getenv('KYC_DISPOSABLE_DB_PASSWORD');
        if (! is_string($password) || $password === '') {
            throw new RuntimeException('KYC offline PostgreSQL requires KYC_DISPOSABLE_DB_PASSWORD; no credential fallback is allowed.');
        }

        $values = [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
            'KYC_OFFLINE_POSTGRES' => '1', 'D32_OFFLINE_POSTGRES' => '0',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => 'https://api.auth.example.test', 'BCRYPT_ROUNDS' => '4',
            'APP_MAINTENANCE_DRIVER' => 'file', 'BROADCAST_CONNECTION' => 'null',
            'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_DATABASE' => KycOfflinePostgresTestReset::DATABASE,
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '5432', 'DB_USERNAME' => 'dtd1201',
            'DB_PASSWORD' => $password,
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array', 'AUTH_EXPOSE_VERIFICATION_CODE' => 'false', 'LOG_CHANNEL' => 'null',
            'VIEW_COMPILED_PATH' => $root.'/storage/framework/views',
            'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
            'NIUM_VA_ALLOCATION_PAUSED' => 'true', 'NIUM_VA_PRODUCTION_ADMISSION_ENABLED' => 'false',
        ];
        foreach (['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'] as $kind) {
            $values['APP_'.$kind.'_CACHE'] = $root.'/bootstrap/'.strtolower($kind).'.php';
        }

        return $values;
    }
}
