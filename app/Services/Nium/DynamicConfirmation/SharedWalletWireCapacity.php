<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{Balance, User, UserProviderAccount};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\{Crypt, DB};
use RuntimeException;
use Throwable;
use WeakMap;

/** Cross-Standard/Dynamic exclusion for GET -> durable attempt -> POST -> acceptance.
 * Session lock only: no financial database transaction spans provider HTTP.
 */
final class SharedWalletWireCapacity
{
    private const NAMESPACE = 1313428803;
    private static array $active = [];
    private static ?WeakMap $registered = null;
    private bool $checking = false;

    public function run(Balance $wallet, ?string $exceptIntent, callable $work): mixed
    {
        OwnerFirst::outside();
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() !== 0
            || $connection->getPdo()->inTransaction() || $wallet->getConnection() !== $connection) {
            throw new RuntimeException('dynamic_wire_capacity_requires_postgresql_session');
        }
        $id = spl_object_id($connection);
        // PostgreSQL session locks are reentrant. Nested wire senders are forbidden.
        if (isset(self::$active[$id])) throw new RuntimeException('dynamic_wallet_has_unresolved_payout');
        $key = (int) hexdec(substr(hash('sha256', $connection->getDatabaseName().':'.$wallet->provider_id.':'.$wallet->external_account_id), 0, 7));
        if (! $connection->selectOne('SELECT pg_try_advisory_lock(?, ?) AS acquired', [self::NAMESPACE, $key], false)->acquired) {
            throw new RuntimeException('dynamic_wallet_has_unresolved_payout');
        }
        $pdo = $connection->getPdo();
        // Laravel exposes only setReconnector(). Preserve the existing fence
        // (for example webhook recovery) instead of replacing it permanently.
        $previousReconnector = (fn () => $this->reconnector)->call($connection);
        $previousReadMode = (fn () => $this->readOnWriteConnection)->call($connection);
        try {
            $connection->useWriteConnectionWhenReading();
            self::$registered ??= new WeakMap;
            if (! isset(self::$registered[$connection])) {
                self::$registered[$connection] = true;
                $connection->beforeExecuting(static function ($sql, $bindings, Connection $connection): void {
                    $claim = self::$active[spl_object_id($connection)] ?? null;
                    if ($claim !== null) $claim['guard']->assertSession($connection, $claim);
                });
            }
            $connection->setReconnector(static function (): never {
                throw new RuntimeException('dynamic_wire_capacity_session_lost');
            });
            self::$active[$id] = ['guard' => $this, 'pdo' => $pdo, 'key' => $key, 'wallet' => $wallet,
                'snapshot' => null, 'consumed' => false];
            self::assertWalletBinding($wallet, $wallet->fresh());
            DynamicPayoutGate::assertWalletClear((int) $wallet->provider_id, $wallet->external_account_id, $exceptIntent);
            // Every sender reads anew AFTER the preceding sender released its session lock.
            $snapshot = app(DynamicPayoutWalletSnapshot::class)->refresh(
                User::query()->findOrFail($wallet->user_id), $wallet->fresh(), $exceptIntent);
            self::$active[$id]['snapshot'] = $snapshot;
            return $work();
        } finally {
            try {
                // A GET started during POST may still contain pre-debit P. Fence its
                // publication and discard any observation published during the wire.
                if ((self::$active[$id]['consumed'] ?? false) && $connection->getRawPdo() === $pdo) {
                    OwnerFirst::users([$wallet->user_id], function () use ($wallet): void {
                        $current = Balance::query()->lockForUpdate()->findOrFail($wallet->id);
                        DynamicPayoutDispatcher::persist($current->forceFill([
                            'raw_data' => DynamicPayoutWalletSnapshot::invalidatedRaw($current->raw_data ?? [])]));
                    });
                }
            } finally {
                unset(self::$active[$id]);
                $connection->setReconnector($previousReconnector);
                $connection->useWriteConnectionWhenReading($previousReadMode);
                try {
                    $statement = $pdo->prepare('SELECT pg_advisory_unlock(?, ?)');
                    $statement->execute([self::NAMESPACE, $key]);
                } catch (Throwable) { $connection->disconnect(); }
            }
        }
    }

    /** Called under OwnerFirst with the bound wallet row locked, before durable start. */
    public static function consume(Balance $wallet, string $debit, string $sourceType, string $sourceId): void
    {
        OwnerFirst::current([$wallet->user_id]);
        $connection = DB::connection();
        $id = spl_object_id($connection);
        $claim = self::$active[$id] ?? null;
        if ($claim === null || $claim['consumed'] || $claim['snapshot'] === null
            || (string) $claim['wallet']->id !== (string) $wallet->id) {
            throw new RuntimeException('dynamic_wire_capacity_claim_missing');
        }
        $claim['guard']->assertSession($connection, $claim);
        self::assertWalletBinding($claim['wallet'], $wallet);
        $account = UserProviderAccount::query()->findOrFail($claim['snapshot']['account_id']);
        app(DynamicPayoutWalletSnapshot::class)->current(User::query()->findOrFail($wallet->user_id), $wallet, $account);
        $latest = $wallet->raw_data['dynamic_authenticated_availability'];
        try {
            $sealed = json_decode(Crypt::decryptString($wallet->raw_data['dynamic_authenticated_availability_sealed'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) { throw new RuntimeException('dynamic_wallet_snapshot_binding_changed'); }
        $canonical = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::canonical(...);
        if (! is_array($sealed) || $canonical($sealed) !== $canonical($latest)
            || $latest['requested_at'] < $claim['snapshot']['requested_at']) {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        foreach (['origin', 'client', 'customer', 'wallet', 'balance_id', 'account_id', 'owner', 'provider_id', 'currency', 'request_path'] as $field) {
            if ($latest[$field] !== $claim['snapshot'][$field]) throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        SharedWalletFundsPolicy::assertReserved($wallet, $debit, $sourceType, $sourceId);
        DynamicPayoutDispatcher::persist($wallet->forceFill([
            'raw_data' => DynamicPayoutWalletSnapshot::invalidatedRaw($wallet->raw_data ?? [])]));
        self::$active[$id]['consumed'] = true;
        self::$active[$id]['expires_at'] = $latest['expires_at'];
    }

    /** Final network callback: the durable start must belong to this live session. */
    public static function assertStarted(int $providerId, string $wallet): void
    {
        OwnerFirst::outside();
        $connection = DB::connection();
        $claim = self::$active[spl_object_id($connection)] ?? null;
        if ($claim === null || ! $claim['consumed'] || (int) $claim['wallet']->provider_id !== $providerId
            || $claim['wallet']->external_account_id !== $wallet) {
            throw new RuntimeException('dynamic_wire_capacity_claim_missing');
        }
        $claim['guard']->assertSession($connection, $claim);
        if (now()->greaterThanOrEqualTo($claim['expires_at'])) {
            throw new DynamicEvidenceFailure('stale_provider_snapshot', 'dynamic_wallet_authenticated_snapshot_unavailable');
        }
    }

    private function assertSession(Connection $connection, array $claim): void
    {
        if ($this->checking) return;
        $this->checking = true;
        try {
            if ($connection->getRawPdo() !== $claim['pdo'] || ! $connection->selectOne(
                "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()
                    AND classid = ? AND objid = ? AND objsubid = 2 AND granted) AS owned",
                [self::NAMESPACE, $claim['key']], false)->owned) {
                throw new RuntimeException('dynamic_wire_capacity_session_lost');
            }
        } finally { $this->checking = false; }
    }

    private static function assertWalletBinding(Balance $expected, Balance $current): void
    {
        foreach (['id', 'user_id', 'provider_id', 'external_account_id', 'currency'] as $field) {
            if ((string) $expected->$field !== (string) $current->$field) throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
    }
}
