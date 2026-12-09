<?php

namespace App\Services\Auth;

use App\Exceptions\AuthenticationServiceUnavailable;
use App\Models\ApiToken;
use App\Models\AuthChallenge;
use App\Models\AuthSecurityEvent;
use App\Models\User;
use App\Models\UserAuthFactor;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDO;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Synchronous FPM/CLI only; never install this scope on Customer/TOTP routes.
 * Per-statement limits are not an aggregate request limit. The dedicated FPM
 * pool is responsible for terminating the whole Email MFA request.
 */
class AdminEmailMfaDatabaseScope
{
    private static ?self $active = null;
    private static ?object $dispatcher = null;
    private array $sessions = [];
    private ?RateLimiter $limiter = null;

    public static function current(): ?self
    {
        return self::$active;
    }

    public function run(callable $operation): array
    {
        if (self::$active !== null) {
            // Reentrant synchronous test/event calls share the existing scope;
            // they must not restore its sessions while the outer operation runs.
            return $operation();
        }
        $result = [];
        $failed = false;
        $httpFailure = null;
        $restored = false;
        self::$active = $this;
        try {
            if (self::$dispatcher !== Event::getFacadeRoot()) {
                // Reconnect dispatches after transferring the fresh PDO. Apply
                // limits before Laravel can retry any out-of-transaction SQL.
                Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
                    self::$active?->protect($event->connection);
                });
                self::$dispatcher = Event::getFacadeRoot();
            }
            // These models have no explicit connections. Reject unexpected
            // model connections instead of silently leaving queries unbounded.
            $default = DB::connection();
            foreach ([new User, new UserAuthFactor, new AuthChallenge, new ApiToken, new AuthSecurityEvent] as $model) {
                if ($model->getConnection() !== $default) {
                    throw new AuthenticationServiceUnavailable;
                }
            }
            $this->protect($default);
            $mutexRepository = Cache::store();
            $limiterRepository = Cache::store(config('cache.limiter') ?? config('cache.default'));
            foreach ([$mutexRepository, $limiterRepository] as $repository) {
                $store = $repository->getStore();
                if ($store instanceof DatabaseStore) {
                    $this->protect($store->getConnection());
                    $this->protect($store->getLockConnection() ?? $store->getConnection());
                } elseif (! ($store instanceof ArrayStore && app()->environment('testing') && app()->runningUnitTests())) {
                    throw new AuthenticationServiceUnavailable;
                }
            }
            $mutexStore = $mutexRepository->getStore();
            $limiterStore = $limiterRepository->getStore();
            if ($mutexStore instanceof DatabaseStore) {
                $lockConnection = $mutexStore->getLockConnection() ?? $mutexStore->getConnection();
                // Check+hit must run on the session holding the physical mutex.
                // Otherwise idle-session termination could release that mutex
                // while a different limiter session continues to mutate data.
                if (! ($limiterStore instanceof DatabaseStore)
                    || $mutexStore->getConnection() !== $lockConnection
                    || $limiterStore->getConnection() !== $lockConnection) {
                    throw new AuthenticationServiceUnavailable;
                }
            } elseif (! ($limiterStore instanceof ArrayStore)) {
                throw new AuthenticationServiceUnavailable;
            }
            // Same framework algorithm, configured limiter repository and keys;
            // do not reuse an opaque previously resolved facade cache instance.
            $this->limiter = new RateLimiter($limiterRepository);

            $result = $operation();
        } catch (Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                $httpFailure = $exception;
            } else {
                $failed = true;
            }
            unset($exception);
        } finally {
            try {
                $restored = $this->restore();
            } catch (Throwable) {
                $restored = false;
            } finally {
                self::$active = null;
                $this->limiter = null;
                $this->sessions = [];
            }
        }
        // No exception is propagating here. Throwing from finally could attach
        // the operation failure implicitly as previous, even without chaining.
        if ($failed || ! $restored) {
            throw new AuthenticationServiceUnavailable;
        }
        if ($httpFailure !== null) {
            throw $httpFailure;
        }

        return $result;
    }

    private function protect(Connection $connection): void
    {
        if ($connection->transactionLevel() !== 0) {
            throw new AuthenticationServiceUnavailable;
        }
        if ($connection->getDriverName() === 'sqlite' && app()->environment('testing') && app()->runningUnitTests()) {
            return; // Existing isolated in-memory regression fixtures only.
        }
        // Current production topology is PostgreSQL without read/write splitting.
        // Unknown multiplexing/persistent connections need a separate review.
        if ($connection->getDriverName() !== 'pgsql' || $connection->getConfig('read') !== null
            || $connection->getConfig('write') !== null || $connection->getConfig('options.'.PDO::ATTR_PERSISTENT)) {
            throw new AuthenticationServiceUnavailable;
        }
        $pdo = $connection->getPdo();
        if ($pdo->inTransaction()) {
            throw new AuthenticationServiceUnavailable;
        }
        $id = spl_object_id($pdo);
        if (isset($this->sessions[$id])) return;
        $saved = $pdo->query("SELECT current_setting('lock_timeout') AS lock_timeout,
            current_setting('statement_timeout') AS statement_timeout,
            current_setting('idle_in_transaction_session_timeout') AS idle_timeout")->fetch(PDO::FETCH_ASSOC);
        $this->sessions[$id] = ['pdo' => $pdo, 'connection' => $connection, 'settings' => $saved];
        $this->settings($pdo, ['lock_timeout' => '1000ms', 'statement_timeout' => '2500ms', 'idle_timeout' => '5000ms']);
    }

    private function settings(PDO $pdo, array $settings): void
    {
        $query = $pdo->prepare("SELECT set_config('lock_timeout', ?, false),
            set_config('statement_timeout', ?, false), set_config('idle_in_transaction_session_timeout', ?, false)");
        $query->execute([$settings['lock_timeout'], $settings['statement_timeout'], $settings['idle_timeout']]);
    }

    private function restore(): bool
    {
        $ok = true;
        while ($this->sessions !== []) {
            $session = array_pop($this->sessions);
            try {
                $current = $session['connection']->getRawPdo() === $session['pdo'];
                // Account for stale Laravel nesting even if PDO reports no
                // transaction after server termination. Never use a replacement
                // PDO to roll back or clean up an older session.
                if ($session['pdo']->inTransaction()
                    || ($current && $session['connection']->transactionLevel() !== 0)) {
                    $ok = false;
                    try {
                        if ($current && $session['connection']->transactionLevel() !== 0) {
                            $session['connection']->rollBack(0);
                        } elseif ($session['pdo']->inTransaction()) {
                            $session['pdo']->rollBack();
                        }
                    } finally {
                        $this->discard($session);
                    }
                } else {
                    $this->settings($session['pdo'], $session['settings']);
                }
            } catch (Throwable) {
                $ok = false;
                try {
                    $this->discard($session);
                } catch (Throwable) {
                    // Continue restoring the remaining sessions. The outer
                    // scope still clears its state and refuses success.
                }
            }
        }
        $this->sessions = [];

        return $ok;
    }

    private function discard(array $session): void
    {
        $connection = $session['connection'];
        if ($connection->getRawPdo() === $session['pdo']) {
            // disconnect()/setPdo(null) resets Laravel's nesting counter even
            // if rollback did not recognize the server's termination text.
            $connection->disconnect();
        } elseif ($connection->transactionLevel() !== 0) {
            return; // A replacement transaction belongs to its own entry.
        }
        // Reconnect resets the counter but not pending transaction records.
        // At depth zero remove abandoned records without detaching a healthy
        // replacement PDO or running stale after-commit callbacks later.
        if (app()->bound('db.transactions')) {
            $manager = app('db.transactions');
            $name = $connection->getName();
            if ($manager->getPendingTransactions()->contains(fn ($record) => $record->connection === $name)
                || $manager->getCommittedTransactions()->contains(fn ($record) => $record->connection === $name)) {
                $manager->rollback($name, 0);
            }
        }
    }

    public function limit(string $key, int $limit): void
    {
        $store = Cache::store()->getStore();
        $lock = Cache::lock($key.':mutex', 5);
        $lock->block(2, function () use ($store, $lock, $key, $limit): void {
            $check = function () use ($key, $limit): void {
                if ($this->limiter->tooManyAttempts($key, max(1, $limit))) {
                    abort(429, 'Too many authentication attempts.', ['Retry-After' => (string) $this->limiter->availableIn($key)]);
                }
                $this->limiter->hit($key, 60);
            };
            if ($store instanceof ArrayStore && app()->environment('testing') && app()->runningUnitTests()) {
                $check();

                return;
            }
            if (! ($store instanceof DatabaseStore)) throw new AuthenticationServiceUnavailable;
            $connection = $store->getLockConnection() ?? $store->getConnection();
            // Acquisition happens outside this transaction: PostgreSQL duplicate
            // INSERT handling in DatabaseLock must not poison this transaction.
            $connection->transaction(function () use ($store, $connection, $lock, $key, $check): void {
                $name = config('cache.default');
                $table = config('cache.stores.'.$name.'.lock_table') ?? 'cache_locks';
                $row = $connection->table($table)->where('key', $store->getPrefix().$key.':mutex')->lockForUpdate()->first();
                if ($row === null || ! hash_equals($row->owner, $lock->owner()) || $row->expiration <= now()->getTimestamp()) {
                    throw new AuthenticationServiceUnavailable;
                }
                // The physical mutex row remains locked through check+hit.
                // Lease expiry or a pruner cannot let another owner execute
                // until this transaction ends, even across multiple statements.
                $check();
            }, 1);
        });
    }
}
