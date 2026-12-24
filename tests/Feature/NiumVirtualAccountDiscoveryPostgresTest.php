<?php

namespace Tests\Feature;

use App\Models\NiumVirtualAccount;
use App\Models\NiumVirtualAccountOperation as Operation;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumVirtualAccountSafetyLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\CreatesNiumVirtualAccountDiscoveryFixtures;
use Tests\Support\Bf36DisposablePostgres;
use Tests\TestCase;
use Throwable;

/** Independent write sessions on the explicitly opted-in disposable BF36 PostgreSQL cluster. */
final class NiumVirtualAccountDiscoveryPostgresTest extends TestCase
{
    use Bf36DisposablePostgres, CreatesNiumVirtualAccountDiscoveryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'Independent sessions require pcntl and posix.');
        $this->configureDiscovery();
    }

    public function test_legacy_origin_writes_keep_nullable_payment_ids_and_existing_banking_projection(): void
    {
        $account = $this->discoveryAccount();
        // Omit every VA02A column as the pre-discovery runtime does. No backfill or
        // fabricated discovery proof is required for existing Origin-managed rows.
        $va = NiumVirtualAccount::query()->create([
            'user_provider_account_id' => $account->id, 'currency' => 'USD',
            'account_category' => 'SELF_FUNDING_ACCOUNT', 'account_type' => 'WIRES', 'status' => 'pending',
        ])->fresh();
        $this->assertNull($va->provider_payment_id);
        $this->assertSame('origin_assignment', $va->provenance);
        $this->assertNull($va->discovery_scope);
        $this->assertNull($va->discovery_item);
        DB::transaction(function () use ($account, $va): void {
            UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            $va->update(['provider_payment_id' => 'VA02C-LEGACY', 'virtual_account_reference' => 'VA02C-LEGACY',
                'status' => 'assigned', 'assigned_at' => now()]);
        });
        $va->detail()->create(['account_name' => 'Legacy holder', 'bank_name' => 'Legacy bank',
            'routing_code_type' => 'SWIFT', 'routing_code_value' => 'TESTSGSGXXX', 'provider_account_type' => 'GLOBAL']);
        $before = $this->domainSnapshot();
        $this->withToken($this->discoveryToken($account->user))->getJson('/api/user/users/'.$account->user_id
            .'/provider-accounts/nium/virtual-accounts')->assertOk()
            ->assertJsonPath('data.0.account_type', 'WIRES')
            ->assertJsonPath('data.0.detail.provider_account_type', 'GLOBAL')
            ->assertJsonPath('data.0.detail.account_name', 'Legacy holder')
            ->assertJsonPath('data.0.detail.routing_code_value', 'TESTSGSGXXX')
            ->assertJsonMissingPath('data.0.funding_ready');
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertNothingSent();
    }

    public function test_database_trigger_holds_the_existing_application_payment_id_advisory_key(): void
    {
        $account = $this->discoveryAccount();
        $paymentId = 'VA02C-TRIGGER-LOCK';
        DB::transaction(function () use ($account, $paymentId): void {
            UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            $this->inventoryRow($account, ['provider_payment_id' => $paymentId, 'virtual_account_reference' => $paymentId]);
            // Observe the lock actually taken by the migration trigger before the
            // application primitive is called, rather than comparing two copied formulas.
            $locks = DB::select("SELECT ((classid::bigint << 32) | objid::bigint)::text AS lock_key
                FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'
                AND objsubid = 1 AND granted");
            $expected = (string) hexdec(substr(hash('sha256', 'nium-va-collision:'.$paymentId), 0, 15));
            $this->assertContains($expected, array_column($locks, 'lock_key'));
            app(NiumVirtualAccountSafetyLedger::class)->lockPaymentIdForWriter($paymentId);
        });
        Http::assertNothingSent();
    }

    public function test_concurrent_imports_of_same_inventory_create_exactly_one_va(): void
    {
        $account = $this->discoveryAccount();
        $results = $this->race(function () use ($account): string {
            $account = UserProviderAccount::query()->findOrFail($account->id);
            $this->fakeInventory($account, [$this->item()]);

            return (string) $this->discover($account)['new_vas'];
        });
        sort($results);
        $this->assertSame(['0', '1'], $results);
        $va = NiumVirtualAccount::query()->sole();
        $this->assertSame((int) $account->id, (int) $va->user_provider_account_id);
        $this->assertSame(1, $va->detail()->count());
        $this->assertSame(0, Operation::query()->count());
    }

    public function test_cross_customer_import_race_has_one_owner_and_no_reassignment(): void
    {
        $accounts = [$this->discoveryAccount()->id, $this->discoveryAccount()->id];
        $results = $this->race(function (int $worker) use ($accounts): string {
            $account = UserProviderAccount::query()->findOrFail($accounts[$worker]);
            $this->fakeInventory($account, [$this->item()]);
            try {
                $this->discover($account);

                return 'imported';
            } catch (RuntimeException $exception) {
                if (! str_contains($exception->getMessage(), 'ownership collision')) throw $exception;

                return 'conflict';
            }
        });
        sort($results);
        $this->assertSame(['conflict', 'imported'], $results);
        $va = NiumVirtualAccount::query()->sole();
        $this->assertContains($va->user_provider_account_id, $accounts);
        $this->assertSame((int) $va->user_provider_account_id, $va->discovery_scope['account_id']);
    }

    public function test_assignment_post_evidence_racing_discovery_remains_the_only_assignment_authority(): void
    {
        $account = $this->discoveryAccount();
        $ledger = app(NiumVirtualAccountSafetyLedger::class);
        $request = $ledger->prepare($account, 'VA02A-PG-origin', $this->ledgerIdentity($account));
        $ledger->consumeDispatchAuthorization($request, 0);
        $log = $this->ledgerResponseEvidence($request, ['uniquePaymentId' => $this->item()['uniquePaymentId']]);
        $results = $this->race(function (int $worker) use ($request, $log, $account): string {
            if ($worker === 0) {
                $result = app(NiumVirtualAccountSafetyLedger::class)->resolveFromPostEvidence($request, 1, $log, attachVirtualAccount: true);
                Http::assertNothingSent();

                return $result->operation_state;
            }
            $account = UserProviderAccount::query()->findOrFail($account->id);
            $this->fakeInventory($account, [$this->item()]);
            try {
                $this->discover($account);

                return 'preserved';
            } catch (RuntimeException $exception) {
                if (! str_contains($exception->getMessage(), 'Origin assignment')) throw $exception;

                return 'blocked';
            }
        });
        $this->assertSame('assigned', $results[0]);
        $this->assertContains($results[1], ['blocked', 'preserved']);
        $va = NiumVirtualAccount::query()->sole();
        $this->assertSame('origin_assignment', $va->provenance);
        $this->assertSame('LOCAL', $va->account_type);
        $this->assertSame(1, Operation::query()->count());
        $this->assertSame($va->id, $request->operation()->value('nium_virtual_account_id'));
        $this->assertNull($va->discovery_item);
    }

    public function test_database_guard_serializes_nonparticipating_writer_against_discovery(): void
    {
        $first = $this->discoveryAccount();
        $second = $this->discoveryAccount();
        $results = $this->race(function (int $worker) use ($first, $second): string {
            if ($worker === 0) {
                $account = UserProviderAccount::query()->findOrFail($first->id);
                $this->fakeInventory($account, [$this->item()]);
                try {
                    $this->discover($account);

                    return 'discovery';
                } catch (RuntimeException $exception) {
                    if (! str_contains($exception->getMessage(), 'ownership collision')) throw $exception;

                    return 'conflict';
                }
            }
            try {
                $this->inventoryRow($second);

                return 'raw';
            } catch (\Illuminate\Database\QueryException $exception) {
                if (! str_contains($exception->getMessage(), 'ownership collision')) throw $exception;

                return 'conflict';
            }
        });
        $this->assertContains($results, [['discovery', 'conflict'], ['conflict', 'raw']]);
        $this->assertSame(1, NiumVirtualAccount::query()->count());
    }

    public function test_database_guards_prevent_discovery_owner_currency_reference_and_provenance_changes(): void
    {
        $account = $this->discoveryAccount();
        $other = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $va = NiumVirtualAccount::query()->sole();
        $before = $va->getAttributes();
        foreach ([['user_provider_account_id' => $other->id], ['currency' => 'EUR'], ['provider_payment_id' => 'CHANGED'],
            ['discovery_scope' => 'CHANGED'], ['provenance' => 'origin_assignment']] as $update) {
            try {
                DB::table('nium_virtual_accounts')->where('id', $va->id)->update($update);
                $this->fail('Discovered identity cannot be reassigned.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertStringContainsString('Discovered VA ownership is immutable', $exception->getMessage());
            }
            $this->assertSame($before, $va->fresh()->getAttributes());
        }
    }

    private function race(callable $callback): array
    {
        DB::disconnect(); // A live PDO socket must never be inherited by independent workers.
        $workers = [];
        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $this->assertNotFalse($pair);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($pair[0]);
                    foreach ($workers as [, $socket]) fclose($socket);
                    stream_set_timeout($pair[1], 20);
                    try {
                        DB::purge();
                        DB::reconnect();
                        DB::statement("SET lock_timeout = '10s'");
                        DB::statement("SET statement_timeout = '15s'");
                        fwrite($pair[1], "ready\n");
                        if (fgets($pair[1]) !== "go\n") throw new RuntimeException('VA discovery start barrier failed.');
                        fwrite($pair[1], $callback($worker)."\n");
                        DB::disconnect();
                        exit(0);
                    } catch (Throwable $exception) {
                        fwrite($pair[1], 'error: '.get_class($exception).': '.$exception->getMessage()."\n");
                        DB::disconnect();
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($pair[1]);
                stream_set_timeout($pair[0], 20);
                $workers[] = [$pid, $pair[0]];
            }
            foreach ($workers as [, $socket]) $this->assertSame("ready\n", fgets($socket));
            foreach ($workers as [, $socket]) fwrite($socket, "go\n");
            $results = [];
            foreach ($workers as [$pid, $socket]) {
                $result = trim((string) fgets($socket));
                $deadline = microtime(true) + 20;
                do {
                    $finished = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($finished === 0) usleep(10000);
                } while ($finished === 0 && microtime(true) < $deadline);
                $this->assertSame($pid, $finished, 'VA discovery worker deadline exceeded.');
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status), $result);
                $results[] = $result;
            }

            return $results;
        } finally {
            foreach ($workers as [$pid, $socket]) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                }
                fclose($socket);
            }
            DB::purge();
            DB::reconnect();
        }
    }
}
