<?php

namespace App\Console\Commands;

use App\Models\UserProviderAccount;
use App\Services\Nium\NiumVirtualAccountDiscoveryRetry;
use App\Services\Nium\NiumVirtualAccountDiscoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DiscoverNiumVirtualAccounts extends Command
{
    protected $signature = 'nium:discover-virtual-accounts
        {--provider-account-id= : Local provider account ID (required for manual runs)}
        {--apply : Persist the completely validated inventory}
        {--scheduled : Bounded automatic run, requiring the configuration gate}';

    protected $description = 'Discover external Nium VAs through authenticated GET only; default dry-run';

    public function handle(NiumVirtualAccountDiscoveryService $service): int
    {
        $scheduled = (bool) $this->option('scheduled');
        if ($scheduled && ! config('nium_va_discovery.enabled', false)) {
            $this->info('VA discovery is disabled.');

            return self::SUCCESS;
        }
        $id = $this->option('provider-account-id');
        if ((! $scheduled && (! is_string($id) || ! ctype_digit($id) || (int) $id < 1))
            || ($scheduled && ($id !== null || ! $this->option('apply')))) {
            $this->error('Use --provider-account-id=<local ID> [--apply], or --scheduled --apply.');

            return self::INVALID;
        }
        // Central persistent cache required for multi-server overlap control; ownership is also DB protected.
        $lock = Cache::lock('nium-va-discovery-worker', 1800);
        if (! $lock->get()) {
            $this->info('VA discovery is already running.');

            return self::SUCCESS;
        }
        try {
            $query = UserProviderAccount::query()->whereHas('provider', fn ($q) => $q->whereRaw('LOWER(code) = ?', ['nium'])->where('status', 'active'));
            if ($scheduled) {
                $query->where('status', 'active')->whereRaw('LOWER(provider_status) = ?', ['clear'])
                    ->where('reconciliation_status', 'reconciled')->whereNull('security_conflict_at')
                    ->whereNotNull('provider_ids_verified_at')->whereNotNull('customer_id_verified_at')->whereNotNull('wallet_id_verified_at')
                    ->leftJoin('nium_va_discovery_runs as discovery_run', 'discovery_run.user_provider_account_id', '=', 'user_provider_accounts.id')
                    ->select('user_provider_accounts.*')->orderByRaw('discovery_run.attempted_at IS NOT NULL')
                    ->orderBy('discovery_run.attempted_at')->orderBy('user_provider_accounts.id')
                    ->limit(max(1, min(200, (int) config('nium_va_discovery.account_limit', 20))));
            } else {
                $query->whereKey((int) $id);
            }
            $totals = array_fill_keys(['eligible_accounts', 'discovered_vas', 'new_vas', 'existing_vas',
                'updated_vas', 'conflicts', 'skipped_records', 'failed_accounts'], 0);
            $accounts = $query->get();
            if ($accounts->isEmpty() && ! $scheduled) $totals['failed_accounts']++;
            $started = microtime(true);
            foreach ($accounts as $account) {
                // Bound each run's wall time as well as account/page counts. No timeout interrupts persistence.
                if ($scheduled && microtime(true) - $started > 600) break;
                try {
                    if ($scheduled) {
                        DB::table('nium_va_discovery_runs')->updateOrInsert(['user_provider_account_id' => $account->id], ['attempted_at' => now()]);
                    }
                    if ($service->verifiedReadScope($account) !== null) $totals['eligible_accounts']++;
                    $result = $service->sync($account, (bool) $this->option('apply'));
                    foreach ($result as $key => $count) {
                        if ($key !== 'eligible_accounts') $totals[$key] += $count;
                    }
                } catch (NiumVirtualAccountDiscoveryRetry) {
                    $totals['failed_accounts']++;
                    // Durable origin/client cooldown prevents subsequent accounts issuing GETs.
                } catch (Throwable $exception) {
                    $totals['failed_accounts']++;
                    if ($exception->getCode() === NiumVirtualAccountDiscoveryService::CONFLICT) $totals['conflicts']++;
                    // Provider bodies/exception messages may contain identifiers. Print counters only.
                }
            }
            $this->info(($this->option('apply') ? 'APPLY ' : 'DRY_RUN ').json_encode($totals, JSON_THROW_ON_ERROR));

            return $totals['failed_accounts'] > 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
