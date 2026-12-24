<?php

namespace App\Services\Nium;

use App\Models\ApiRequestLog;
use App\Models\NiumVirtualAccount;
use App\Models\NiumVirtualAccountDetail;
use App\Models\NiumVirtualAccountOperation as Operation;
use App\Models\NiumVirtualAccountRequest;
use App\Models\UserProviderAccount;
use App\Services\Integrations\ProviderHttpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Independent authenticated inventory, with no assignment or financial authority. */
final class NiumVirtualAccountDiscoveryService
{
    public const PROVENANCE = 'authenticated_provider_discovery';
    public const CONFLICT = 409;
    public const ENDPOINT = '/api/v2/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/paymentIds';

    public function __construct(private readonly NiumService $nium) {}

    /** Local-only projection guard; never performs provider HTTP. */
    public function verifiedReadScope(UserProviderAccount $account): ?array
    {
        try {
            return $this->scope($account);
        } catch (\Throwable) {
            return null;
        }
    }

    public function sync(UserProviderAccount $account, bool $apply = false): array
    {
        $this->outside();
        $account = $account->fresh(['provider', 'user']);
        $scope = $this->scope($account);
        [$items, $logs] = $this->retrieve($account, $scope);

        // All HTTP and all page validation have finished before acquiring financial/account locks.
        return DB::transaction(function () use ($account, $scope, $items, $logs, $apply): array {
            $locked = UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($this->scope($locked) !== $scope) {
                throw new RuntimeException('VA discovery identity changed during retrieval.');
            }
            $counts = ['eligible_accounts' => 1, 'discovered_vas' => count($items), 'new_vas' => 0,
                'existing_vas' => 0, 'updated_vas' => 0, 'conflicts' => 0, 'skipped_records' => 0, 'failed_accounts' => 0];
            $scopeKeys = [];
            foreach ($items as $item) {
                // The established wallet/currency coordination key, with no assignment payload/request.
                $scopeKeys[] = hash('sha256', json_encode([
                    'nium:'.hash('sha256', $scope['origin']), $scope['client'], $scope['wallet'], $item['currencyCode'],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            }
            sort($scopeKeys, SORT_STRING);
            foreach (array_unique($scopeKeys) as $key) {
                // Dry-run takes existing locks but never creates domain/coordination rows.
                if ($apply) DB::table('nium_va_assignment_scopes')->insertOrIgnore([
                    'scope_key' => $key, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $coordination = DB::table('nium_va_assignment_scopes')->where('scope_key', $key)->lockForUpdate()->first();
                if ($coordination?->active_operation_id !== null) {
                    throw new RuntimeException('VA discovery cannot resolve an active Origin assignment scope.', self::CONFLICT);
                }
            }
            // Deterministic shared advisory-lock order for multiple Payment IDs.
            ksort($items, SORT_STRING);
            foreach ($items as $id => $item) {
                $id = (string) $id;
                app(NiumVirtualAccountSafetyLedger::class)->lockPaymentIdForWriter($id);
                $matches = NiumVirtualAccount::query()->where('provider_payment_id', $id)->lockForUpdate()->get();
                if ($matches->count() > 1 || ($matches->isNotEmpty()
                    && (int) $matches[0]->user_provider_account_id !== (int) $locked->id)) {
                    throw new RuntimeException('VA discovery Payment ID ownership collision.', self::CONFLICT);
                }
                $va = $matches->first();
                // Never adopt/resolve an ambiguous Origin operation, including legacy rows.
                $unresolved = Operation::query()->where('user_provider_account_id', $locked->id)
                    ->where('currency', $item['currencyCode'])
                    ->whereNotIn('status', [Operation::ASSIGNED, Operation::FAILED, Operation::PREFLIGHT_FAILED])->exists();
                $claimedPayment = Operation::query()->where('provider_payment_id', $id)
                    ->where(function ($q) use ($va): void {
                        if ($va === null) {
                            $q->whereRaw('1 = 1');
                        } else {
                            $q->whereNull('nium_virtual_account_id')->orWhere('nium_virtual_account_id', '<>', $va->id);
                        }
                    })->exists();
                if ($unresolved || $claimedPayment) {
                    throw new RuntimeException('VA discovery conflicts with an unresolved Origin assignment.', self::CONFLICT);
                }
                $facts = app(NiumVirtualAccountFacts::class)->parse($item);
                if ($va !== null) {
                    $counts['existing_vas']++;
                    if ($va->currency !== $item['currencyCode'] || ! in_array($va->status, ['assigned', 'active'], true)
                        || ($va->virtual_account_reference !== null && $va->virtual_account_reference !== $id)
                        || ($va->provenance === self::PROVENANCE && $va->discovery_scope !== $scope)) {
                        throw new RuntimeException('VA discovery contradicts stored identity.', self::CONFLICT);
                    }
                    if ($va->account_category !== null && isset($item['accountCategory'])
                        && $va->account_category !== $item['accountCategory']) {
                        throw new RuntimeException('VA discovery contradicts stored category.', self::CONFLICT);
                    }
                    $detail = $va->detail()->lockForUpdate()->first();
                    $this->assertFacts($detail, $facts);
                    // Origin's requested rail/category and assignment evidence remain entirely untouched.
                    if ($va->provenance !== self::PROVENANCE) {
                        $counts['skipped_records']++;
                        continue;
                    }
                    foreach (['account_type' => 'accountType', 'account_category' => 'accountCategory'] as $column => $field) {
                        if ($va->$column !== null && isset($item[$field]) && $va->$column !== $item[$field]) {
                            throw new RuntimeException('VA discovery contradicts stored provider semantics.', self::CONFLICT);
                        }
                    }
                    $changed = $va->discovery_digest !== hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
                    foreach ($facts as $column => $value) {
                        if ($detail?->getRawOriginal($column) !== $value) $changed = true;
                    }
                    if ($changed) $counts['updated_vas']++;
                } else {
                    $counts['new_vas']++;
                    $detail = null;
                }
                if (! $apply) continue;
                if ($va === null) {
                    $va = new NiumVirtualAccount([
                        'user_provider_account_id' => $locked->id, 'provider_payment_id' => $id,
                        // Established Origin mapping: reference is Payment ID, never a fabricated accountNumber.
                        'virtual_account_reference' => $id, 'currency' => $item['currencyCode'],
                        'account_category' => $item['accountCategory'] ?? null, 'account_type' => $item['accountType'] ?? null,
                        'status' => 'active',
                    ]);
                    $va->provenance = self::PROVENANCE;
                    $va->discovery_scope = $scope;
                    $va->discovered_at = now();
                }
                foreach (['account_type' => 'accountType', 'account_category' => 'accountCategory'] as $column => $field) {
                    if ($va->$column === null && isset($item[$field])) $va->$column = $item[$field];
                }
                // Store observed optional facts separately; null never erases verified details.
                $va->discovery_item = ['fields' => $item, 'evidence_log_ids' => $logs];
                $va->discovery_digest = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
                $va->last_discovered_at = now();
                $va->save();
                $detail ??= new NiumVirtualAccountDetail(['nium_virtual_account_id' => $va->id]);
                $detail->fill($facts);
                if ($detail->isDirty()) {
                    $detail->enrichment_version = (int) $detail->enrichment_version + 1;
                    $detail->save();
                }
            }

            return $counts;
        }, 1);
    }

    private function retrieve(UserProviderAccount $account, array $scope): array
    {
        $this->nium->assertConfigured();
        $url = $scope['origin'].'/api/v2/client/'.rawurlencode($scope['client'])
            .'/customer/'.rawurlencode($scope['customer']).'/wallet/'.rawurlencode($scope['wallet']).'/paymentIds';
        $items = $logs = [];
        $pages = $total = null;
        for ($page = 0; $page < ($pages ?? 1); $page++) {
            $delay = app(NiumVirtualAccountDetailEnrichmentService::class)->reserveReadBudget($scope['origin'], $scope['client']);
            if ($delay > 0) throw new NiumVirtualAccountDiscoveryRetry($delay);
            $reference = 'va-discovery-'.Str::uuid();
            $query = ['status' => 'Active', 'page' => $page, 'size' => 20, 'order' => 'DESC', 'property' => 'createdAt'];
            $client = new ProviderHttpClient(
                provider: $account->provider, serviceConfigKey: 'nium',
                headers: ['x-request-id' => (string) Str::uuid()],
                operationalContext: ['operation' => 'discover_virtual_accounts', 'external_reference' => $reference,
                    'client_hash_id' => $scope['client']],
                readOnlyVirtualAccountReconciliation: true,
                beforeDispatch: function (Request $request) use ($account, $scope, $url, $query): void {
                    $this->outside();
                    if ($this->scope($account->fresh()) !== $scope || $request->method() !== 'GET'
                        || strtok($request->url(), '?') !== $url) {
                        throw new RuntimeException('VA discovery target changed before dispatch.');
                    }
                    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $actual);
                    if ($actual != array_map('strval', $query)) {
                        throw new RuntimeException('VA discovery query changed before dispatch.');
                    }
                },
            );
            $response = $client->get($url, $query, $account->user);
            if ($response->status() === 429) {
                $header = (string) $response->header('Retry-After');
                $seconds = ctype_digit($header) ? (int) min(2147483647, (float) $header)
                    : max(60, (strtotime($header) ?: time()) - time());
                $seconds = max(60, $seconds);
                $key = $this->rateScope($scope);
                // Shared operational cooldown, including dry-run; VA domain is unchanged.
                app(NiumVirtualAccountDetailEnrichmentService::class)->blockReadBudget($key, $seconds);
                throw new NiumVirtualAccountDiscoveryRetry($seconds);
            }
            if ($response->status() !== 200) throw new RuntimeException('VA discovery provider HTTP failure.');
            $log = ApiRequestLog::query()->where('operation', 'discover_virtual_accounts')
                ->where('external_reference', $reference)->where('provider_id', $account->provider_id)
                ->where('user_id', $account->user_id)->first();
            $evidence = $log?->niumExchangeEvidence;
            if ((int) $log?->response_status !== 200 || $evidence === null || ! $evidence->response_received
                || $evidence->request_method !== 'GET'
                || ! hash_equals((string) $evidence->response_body_sha256, hash('sha256', $response->body()))) {
                throw new RuntimeException('VA discovery authenticated exchange evidence is missing.');
            }
            $logs[] = (int) $log->id;
            $data = $response->json();
            if (! is_array($data) || array_is_list($data) || array_key_exists('errors', $data)
                || array_intersect(['data', 'paymentIds', 'page'], array_keys($data)) !== []
                || ! is_array($data['content'] ?? null) || ! array_is_list($data['content'])
                || ! is_int($data['totalPages'] ?? null) || ! is_int($data['totalElements'] ?? null)) {
                throw new RuntimeException('Malformed VA discovery listing.');
            }
            $this->assertTarget($data, $scope);
            $reported = $data['totalPages'];
            $elements = $data['totalElements'];
            if ($reported < 0 || $reported > max(1, min(20, (int) config('nium_va_discovery.max_pages', 20)))
                || $elements < 0 || ($elements === 0 ? ! in_array($reported, [0, 1], true) : $reported !== (int) ceil($elements / 20))
                || ($pages !== null && $pages !== max(1, $reported)) || ($total !== null && $total !== $elements)
                || count($data['content']) !== min(20, max(0, $elements - $page * 20))) {
                throw new RuntimeException('Incomplete or changing VA discovery pagination.');
            }
            foreach (['number' => $page, 'size' => 20, 'numberOfElements' => count($data['content']),
                'first' => $page === 0, 'last' => $page === max(1, $reported) - 1, 'empty' => $data['content'] === []] as $field => $expected) {
                if (array_key_exists($field, $data) && $data[$field] !== $expected) {
                    throw new RuntimeException('Contradictory VA discovery page metadata.');
                }
            }
            $pages = max(1, $reported);
            $total = $elements;
            foreach ($data['content'] as $item) {
                if (! is_array($item) || array_is_list($item) || array_key_exists('errors', $item)
                    || ! NiumPaymentIdValidator::isValid($item['uniquePaymentId'] ?? null)
                    || ! is_string($item['currencyCode'] ?? null) || preg_match('/^[A-Z]{3}$/D', $item['currencyCode']) !== 1
                    || ($item['status'] ?? null) !== 'Active') {
                    throw new RuntimeException('Malformed VA discovery item.');
                }
                $id = $item['uniquePaymentId'];
                if (isset($items[$id])) throw new RuntimeException('Duplicate VA discovery Payment ID.');
                $this->assertTarget($item, $scope);
                foreach (['paymentId', 'virtualAccountNumber', 'accountNumber'] as $alias) {
                    if (isset($item[$alias]) && $item[$alias] !== $id) {
                        throw new RuntimeException('Contradictory VA discovery account reference.');
                    }
                }
                if (isset($item['currency']) && $item['currency'] !== $item['currencyCode']) {
                    throw new RuntimeException('Contradictory VA discovery currency.');
                }
                foreach (['accountType', 'accountCategory'] as $field) {
                    if (isset($item[$field]) && (! is_string($item[$field]) || strlen($item[$field]) > 50
                        || trim($item[$field]) === '' || preg_match('/[\x00-\x1f\x7f]/', $item[$field]))) {
                        throw new RuntimeException('Malformed VA discovery semantics.');
                    }
                }
                app(NiumVirtualAccountFacts::class)->parse($item);
                $items[$id] = $item;
            }
        }
        if (count($items) !== $total) throw new RuntimeException('Incomplete VA discovery listing.');

        return [$items, $logs];
    }

    private function scope(UserProviderAccount $account): array
    {
        $provider = $account->provider()->first();
        if ($provider === null || strtolower((string) $provider->code) !== 'nium' || $provider->status !== 'active'
            || $account->status !== 'active' || strtolower((string) $account->provider_status) !== 'clear'
            || filled($account->provider_sub_status) || $account->reconciliation_status !== 'reconciled'
            || $account->security_conflict_at !== null || $account->customer_id_verified_at === null
            || $account->wallet_id_verified_at === null || $account->provider_ids_verified_at === null
            || $account->user()->doesntExist() || config('services.nium.payment_ids_endpoint') !== self::ENDPOINT) {
            throw new RuntimeException('VA discovery requires an eligible verified Nium account.');
        }
        $base = (string) config('services.nium.base_url');
        $origin = NiumVirtualAccountRequestIdentity::origin($base);
        if (! in_array(parse_url($base, PHP_URL_PATH), [null, '', '/'], true)) {
            throw new RuntimeException('VA discovery requires the configured provider origin.');
        }
        $ids = ['client' => $this->nium->clientId(), 'customer' => $account->external_customer_id, 'wallet' => $account->external_account_id];
        foreach ($ids as $value) {
            if (! is_string($value) || preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $value) !== 1
                || (Str::isUuid($value) && strtolower($value) !== $value)) {
                throw new RuntimeException('VA discovery requires canonical verified identifiers.');
            }
        }
        if (UserProviderAccount::query()->where('provider_id', $account->provider_id)->whereKeyNot($account->id)
            ->where('external_account_id', $ids['wallet'])->exists()) {
            throw new RuntimeException('VA discovery wallet ownership is ambiguous.', self::CONFLICT);
        }

        $scope = ['account_id' => (int) $account->id, 'provider_id' => (int) $account->provider_id,
            'user_id' => (int) $account->user_id, 'origin' => $origin] + $ids
            + ['customer_verified_at' => $account->customer_id_verified_at->toISOString(),
                'wallet_verified_at' => $account->wallet_id_verified_at->toISOString(),
                'ids_verified_at' => $account->provider_ids_verified_at->toISOString()];
        foreach (NiumVirtualAccount::query()->where('user_provider_account_id', $account->id)
            ->where('provenance', self::PROVENANCE)->get() as $existing) {
            if ($existing->discovery_scope !== $scope) {
                throw new RuntimeException('VA discovery stored environment or identity binding changed.', self::CONFLICT);
            }
        }
        // A previously frozen Origin target is also binding evidence, never a listing match.
        foreach (Operation::query()->where('user_provider_account_id', $account->id)->get() as $operation) {
            $request = NiumVirtualAccountRequest::query()->find($operation->id);
            if ($request !== null) {
                $request->identity()->assertCurrentTarget($account);
            } elseif ($operation->legacy_target_snapshot !== null) {
                NiumVirtualAccountRequestIdentity::fromSnapshot($operation->legacy_target_snapshot)->assertCurrentTarget($account);
            }
        }

        return $scope;
    }

    private function assertTarget(array $data, array $scope): void
    {
        foreach (['clientHashId' => 'client', 'clientId' => 'client', 'customerHashId' => 'customer',
            'customerId' => 'customer', 'walletHashId' => 'wallet', 'walletId' => 'wallet'] as $field => $key) {
            if (array_key_exists($field, $data) && $data[$field] !== $scope[$key]) {
                throw new RuntimeException('VA discovery response identity contradiction.', self::CONFLICT);
            }
        }
    }

    private function assertFacts(?NiumVirtualAccountDetail $detail, array $facts): void
    {
        foreach ($facts as $column => $value) {
            $existing = $detail?->getRawOriginal($column);
            if ($existing !== null && trim((string) $existing) !== '' && $existing !== $value) {
                throw new RuntimeException('VA discovery banking facts conflict; manual review required.', self::CONFLICT);
            }
        }
    }

    private function rateScope(array $scope): string
    {
        return hash('sha256', $scope['origin'].'|'.$scope['client']);
    }

    private function outside(): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('VA discovery requires HTTP outside database transactions.');
        }
    }
}
