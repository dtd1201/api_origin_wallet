<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{Balance, IntegrationProvider, LedgerEntry, NiumDynamicIntent, NiumDynamicReservation, UserProviderAccount};
use App\Services\Nium\DynamicConfirmation\DynamicReservationLedger;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\LedgerService;
use Brick\Math\BigDecimal;
use RuntimeException;

/** Authenticated wallet-transaction credits on the existing wallet journal, never wallet-total deltas. */
final class NiumFundingReconciliation
{
    public const KEY = 'nium_funding_cutover_v1';

    /** Set once under the wallet lock. Existing boundaries are never rewound. */
    public static function start(Balance $wallet, string $client, string $customer, string $accountId): array
    {
        OwnerFirst::current([$wallet->user_id]);
        $scope = ['owner_id' => (string) $wallet->user_id, 'provider_id' => (string) $wallet->provider_id,
            'account_id' => $accountId, 'balance_id' => (string) $wallet->id, 'client' => $client,
            'customer' => $customer, 'wallet' => $wallet->external_account_id, 'currency' => $wallet->currency];
        foreach ($scope as $value) if (! is_string($value) || $value === '') throw new RuntimeException('nium_funding_scope_missing');
        $raw = $wallet->raw_data ?? [];
        if (array_key_exists(self::KEY, $raw)) {
            $cutover = $raw[self::KEY];
            if (! is_array($cutover) || ! is_array($cutover['scope'] ?? null) || C::canonical($cutover['scope']) !== C::canonical($scope)
                || C::instant($cutover['after'] ?? null) > now()->toDateTimeImmutable()
                || C::instant($cutover['cursor'] ?? null) < C::instant($cutover['after'])) {
                throw new RuntimeException('nium_funding_cutover_binding_changed');
            }
            return $cutover;
        }
        $anchor = self::ownershipAnchor($wallet, $scope);
        $at = $anchor['after'] ?? now()->toISOString();
        $raw[self::KEY] = ['scope' => $scope, 'after' => $at, 'cursor' => $at,
            ...($anchor === null ? [] : ['ownership_anchor' => $anchor])];
        if (! $wallet->update(['raw_data' => $raw])) throw new RuntimeException('nium_funding_cutover_not_persisted');
        return $raw[self::KEY];
    }

    /** A pre-upgrade own HOLD permanently disabled provider-total mirroring for this pocket. */
    private static function ownershipAnchor(Balance $wallet, array $scope): ?array
    {
        $hold = LedgerEntry::query()->where('balance_id', $wallet->id)->where('source_type', 'nium_dynamic_reservation')
            ->orderBy('id')->first();
        if ($hold === null) return null; // First reservation: start() runs before its HOLD insert.
        // Read under the existing owner/wallet locks; do not introduce a reverse lock order.
        $reservation = NiumDynamicReservation::query()->where('hold_entry_id', $hold->id)->get();
        $r = $reservation->count() === 1 ? $reservation->first() : null;
        $intent = $r === null ? null : NiumDynamicIntent::query()->find($r->intent_id);
        if ($intent === null || $r === null || $hold->entry_type !== 'hold' || $hold->status !== 'posted'
            || $hold->source_id !== $r->id || $hold->reference !== 'dynamic:'.$r->id.':hold'
            || (string) $r->balance_id !== $scope['balance_id'] || $r->currency !== $scope['currency']
            || (string) $hold->user_id !== $scope['owner_id'] || (string) $hold->provider_id !== $scope['provider_id']
            || $hold->currency !== $scope['currency'] || (string) $intent->user_id !== $scope['owner_id']
            || (string) $intent->provider_id !== $scope['provider_id'] || (string) $intent->balance_id !== $scope['balance_id']
            || (string) $intent->provider_account_id !== $scope['account_id'] || $intent->customer !== $scope['customer']
            || $intent->source_wallet !== $scope['wallet'] || $intent->source_currency !== $scope['currency']
            || ($hold->raw_data['intent_id'] ?? null) !== $intent->id
            || ($hold->raw_data['terms_fingerprint'] ?? null) !== $intent->terms_fingerprint
            || ($hold->raw_data['terms_fingerprint'] ?? '') === ''
            || ($intent->confirmed_terms['financial_authority']['terms']['scope']['client']
                ?? $intent->confirmed_terms['context']['corridor']['client'] ?? null) !== $scope['client']
            || ! BigDecimal::of($r->amount)->isGreaterThan(0)
            || ! BigDecimal::of($r->amount)->isEqualTo($intent->total_debit)
            || ! BigDecimal::of($hold->amount)->isEqualTo(BigDecimal::of($r->amount)->negated())
            || $hold->balance_after === null || $hold->posted_at === null
            || $hold->posted_at->isFuture()) {
            throw new RuntimeException('nium_funding_ownership_anchor_unverified');
        }
        // LedgerEntry persists whole seconds. Exclude the entire opening second, including lost subsecond time.
        $boundary = $hold->posted_at->copy()->endOfSecond()->min(now());
        return ['after' => C::utc($boundary->toDateTimeImmutable()), 'hold_posted_at' => C::utc($hold->posted_at->toDateTimeImmutable()),
            'hold_entry_id' => (string) $hold->id,
            'reservation_id' => $r->id, 'intent_id' => $intent->id, 'terms_fingerprint' => $intent->terms_fingerprint];
    }

    /** Enroll existing Dynamic books before I/O; return their live evidence floor for diagnostics. */
    public function prepare(UserProviderAccount $account, string $client): ?string
    {
        return OwnerFirst::account($account, function () use ($account, $client): ?string {
            $current = UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            $this->account($current, $account);
            IntegrationProvider::query()->whereKey($current->provider_id)->lock('for key share')->firstOrFail();
            $floor = null;
            foreach ($this->wallets($current) as $wallet) {
                $cutover = self::start($wallet, $client, $current->external_customer_id, (string) $current->id);
                if ($floor === null || C::instant($cutover['cursor']) < C::instant($floor)) $floor = $cutover['cursor'];
            }
            return $floor;
        });
    }

    /** One overlapping UTC date window per invocation; every completed cycle revisits cutover. */
    public function replayPlan(UserProviderAccount $account, string $client): ?array
    {
        return OwnerFirst::account($account, function () use ($account, $client): ?array {
            $current = UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            $this->account($current, $account);
            IntegrationProvider::query()->whereKey($current->provider_id)->lock('for key share')->firstOrFail();
            $day = null; $firstDay = null; $states = [];
            foreach ($this->wallets($current) as $wallet) {
                $cutover = self::start($wallet, $client, $current->external_customer_id, (string) $current->id);
                $first = C::instant($cutover['after'])->format('Y-m-d');
                $state = $cutover['replay'] ?? ['day' => $first, 'through' => now('UTC')->toDateString(), 'generation' => 0];
                foreach (['day', 'through'] as $key) {
                    if (! is_string($state[$key] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $state[$key]) !== 1
                        || (new \DateTimeImmutable($state[$key], new \DateTimeZone('UTC')))->format('Y-m-d') !== $state[$key]) {
                        throw new RuntimeException('nium_funding_replay_state_invalid');
                    }
                }
                if ($state['day'] < $first || $state['day'] > $state['through'] || $state['through'] > now('UTC')->toDateString()
                    || ! is_int($state['generation'] ?? null) || $state['generation'] < 0) {
                    throw new RuntimeException('nium_funding_replay_state_invalid');
                }
                if ($day === null || $state['day'] < $day) { $day = $state['day']; $firstDay = $first; $states = []; }
                if ($state['day'] === $day) {
                    $firstDay = min($firstDay, $first);
                    $states[(string) $wallet->id] = ['state' => $state,
                        'token' => C::hash(['scope' => $cutover['scope'], 'after' => $cutover['after'], 'replay' => $cutover['replay'] ?? null])];
                }
            }
            if ($day === null) return null;
            $at = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
            // Overlap both edges; no provider timestamp lateness or midnight-boundary guarantee is assumed.
            return ['day' => $day, 'startDate' => max($firstDay, $at->modify('-1 day')->format('Y-m-d')),
                'endDate' => min($at->modify('+1 day')->format('Y-m-d'), now('UTC')->toDateString()), 'wallets' => $states];
        });
    }

    /** Restart at page zero, never persist an offset into a changing provider list. */
    public function replayBatch(UserProviderAccount $account, string $client, NiumService $nium,
        string $endpoint, array $plan, int $size, int $maxPages): array
    {
        OwnerFirst::outside();
        $rows = []; $hashes = []; $pages = null; $total = null;
        $started = now()->toISOString();
        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $response = $nium->get(path: $nium->path($endpoint, ['client' => $client,
                    'customer' => $account->external_customer_id, 'wallet' => $account->external_account_id]),
                    query: ['startDate' => $plan['startDate'], 'endDate' => $plan['endDate'],
                        'page' => $page, 'size' => $size, 'order' => 'DESC'], user: $account->user);
            } catch (\Illuminate\Http\Client\ConnectionException $exception) {
                throw new NiumFundingReplayUnavailable('nium_funding_replay_unavailable', previous: $exception);
            }
            if (! $response->successful()) throw new NiumFundingReplayUnavailable('nium_funding_replay_unavailable');
            try {
                $body = ExactProviderJson::decode($response->body());
            } catch (\JsonException|RuntimeException $exception) {
                throw new NiumFundingReplayUnavailable('nium_funding_replay_response_unverified', previous: $exception);
            }
            foreach (['totalPages', 'totalElements'] as $key) {
                if (! is_string($body[$key] ?? null) || preg_match('/^[0-9]{1,8}$/D', $body[$key]) !== 1) {
                    throw new NiumFundingReplayUnavailable('nium_funding_replay_pagination_unverified');
                }
            }
            $p = (int) $body['totalPages']; $n = (int) $body['totalElements'];
            if (($pages !== null && ($pages !== $p || $total !== $n)) || $p > $maxPages
                || ($p === 0 && $n !== 0) || ($p > 1 && $n === 0) || $n > $p * $size
                || ! is_array($body['content'] ?? null) || ! array_is_list($body['content'])
                || count($body['content']) > $size || ($n > 0 && $body['content'] === [])) {
                throw new NiumFundingReplayUnavailable('nium_funding_replay_incomplete');
            }
            $pages = $p; $total = $n;
            foreach ($body['content'] as $row) {
                if (! is_array($row) || ! is_string($row['authCode'] ?? null)
                    || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['authCode']) !== 1 || isset($rows[$row['authCode']])) {
                    throw new NiumFundingReplayUnavailable('nium_funding_replay_identity_unverified');
                }
                foreach (['clientHashId' => $client, 'customerHashId' => $account->external_customer_id,
                    'walletHashId' => $account->external_account_id] as $key => $expected) {
                    if (($row[$key] ?? null) !== $expected) throw new NiumFundingReplayUnavailable('nium_funding_replay_scope_unverified');
                }
                $rows[$row['authCode']] = $row;
            }
            $hashes[] = hash('sha256', $response->body());
            if ($page + 1 >= $pages) {
                if (count($rows) !== $total) throw new NiumFundingReplayUnavailable('nium_funding_replay_incomplete');
                return ['records' => array_values($rows), 'hashes' => $hashes, 'started' => $started, 'observed' => now()->toISOString()];
            }
        }
        throw new NiumFundingReplayUnavailable('nium_funding_replay_incomplete');
    }

    /** Caller has rechecked/locked the account in the existing ingestion owner transaction. */
    public function reconcile(UserProviderAccount $account, string $client, array $records, array $hashes,
        string $scanStartedAt, string $observedAt, bool $complete, ?array $replay = null): void
    {
        OwnerFirst::current([$account->user_id]);
        if (! $complete) return; // Neither incomplete pagination nor missing evidence advances the financial cursor.
        foreach ($hashes as $hash) C::digest($hash);
        if ($hashes === [] || C::instant($scanStartedAt) > C::instant($observedAt)) throw new RuntimeException('nium_funding_provenance_missing');
        $counts = [];
        foreach ($records as $row) {
            if (is_array($row) && is_string($row['authCode'] ?? null)) $counts[$row['authCode']] = ($counts[$row['authCode']] ?? 0) + 1;
        }
        foreach ($this->wallets($account) as $wallet) {
            $cutover = self::start($wallet, $client, $account->external_customer_id, (string) $account->id);
            if ($replay !== null && (! isset($replay['wallets'][(string) $wallet->id])
                || $replay['wallets'][(string) $wallet->id]['token'] !== C::hash(['scope' => $cutover['scope'],
                    'after' => $cutover['after'], 'replay' => $cutover['replay'] ?? null]))) continue; // Stale concurrent plan.
            $pending = false;
            $floor = $scanStartedAt;
            foreach ($records as $row) {
                if (! is_array($row) || ($row['transactionType'] ?? null) !== 'Wallet_Credit_Mode_Offline') continue;
                try {
                    foreach (['clientHashId' => $client, 'customerHashId' => $account->external_customer_id,
                        'walletHashId' => $account->external_account_id] as $field => $expected) {
                        if (($row[$field] ?? null) !== $expected) throw new RuntimeException('nium_funding_scope_unverified');
                    }
                    $time = $this->time($row);
                    if ($time['latest'] <= C::instant($cutover['after'])) continue; // May be in the opening mirror.
                    if ($time['earliest'] <= C::instant($cutover['after']) || $time['earliest'] > C::instant($observedAt)) {
                        throw new RuntimeException('nium_funding_time_unverified');
                    }
                    if ($replay !== null && is_string($row['authCurrencyCode'] ?? null)
                        && $row['authCurrencyCode'] !== $wallet->currency) continue; // Another currency pocket.
                    if (($row['authCurrencyCode'] ?? null) !== $wallet->currency) {
                        // A different currency pocket is handled separately, never converted or defaulted to USD.
                        throw new RuntimeException('nium_funding_currency_unverified');
                    }
                    foreach (['currency', 'transactionCurrencyCode'] as $field) {
                        if (array_key_exists($field, $row) && $row[$field] !== $wallet->currency) throw new RuntimeException('nium_funding_currency_conflict');
                    }
                    $id = $row['authCode'] ?? null;
                    if (! is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id) !== 1 || ($counts[$id] ?? 0) !== 1
                        || ($row['debit'] ?? null) !== false || ($row['settlementStatus'] ?? null) !== 'Settled'
                        || (isset($row['status']) && (! is_string($row['status']) || ! in_array(strtoupper($row['status']), ['APPROVED', 'COMPLETED'], true)))
                        || (isset($row['labels']) && ! is_array($row['labels']))
                        || ($row['originalAuthorizationCode'] ?? null) !== null
                        || ($row['labels']['originalAuthorizationCode'] ?? null) !== null) {
                        throw new RuntimeException('nium_funding_credit_unverified');
                    }
                    $amount = $this->creditAmount($row, $wallet->currency);
                    $movement = [...$cutover['scope'], 'id' => $id, 'amount' => $amount, ...$time['identity']];
                } catch (RuntimeException) {
                    $pending = true;
                    // Keep the replay floor until a later authenticated response supplies sufficient evidence.
                    $pendingAt = is_string($row['dateTime'] ?? null) ? $row['dateTime'] : $cutover['after'];
                    try { if (C::instant($pendingAt) < C::instant($floor)) $floor = $pendingAt; }
                    catch (RuntimeException) { $floor = $cutover['after']; }
                    continue;
                }
                // Posting/replay conflicts must roll back ingestion; never hide a failed accounting write.
                app(LedgerService::class)->creditNiumFunding($wallet, $movement,
                    ['response_sha256' => $hashes, 'observed_at' => $observedAt, 'cutover_after' => $cutover['after']]);
            }
            $raw = $wallet->fresh()->raw_data;
            if ($replay !== null) {
                $state = $replay['wallets'][(string) $wallet->id]['state'];
                if ($pending) {
                    // Explicit retained-window diagnostic, never successful progress past missing evidence.
                    $raw[self::KEY]['replay'] = [...$state, 'generation' => $state['generation'] + 1,
                        'blocked' => 'nium_funding_replay_evidence_pending', 'observed_at' => $observedAt];
                    if (! $wallet->update(['raw_data' => $raw])) throw new RuntimeException('nium_funding_replay_not_persisted');
                    continue;
                }
                $next = (new \DateTimeImmutable($state['day'], new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                $raw[self::KEY]['replay'] = ['day' => $next > $state['through']
                    ? C::instant($cutover['after'])->format('Y-m-d') : $next,
                    'through' => $next > $state['through'] ? now('UTC')->toDateString() : $state['through'],
                    'generation' => $state['generation'] + 1];
                if (! $wallet->update(['raw_data' => $raw])) throw new RuntimeException('nium_funding_replay_not_persisted');
                continue; // Historical cycling never overwrites the independent live replay cursor.
            }
            // A request started before a concurrent first HOLD cannot move its cursor backwards.
            $raw[self::KEY]['cursor'] = C::instant($floor) < C::instant($cutover['after']) ? $cutover['after'] : $floor;
            if (! $wallet->update(['raw_data' => $raw])) throw new RuntimeException('nium_funding_cursor_not_persisted');
        }
    }

    /** Only the settled offline-credit dialect: billing is the credited wallet amount. */
    private function creditAmount(array $row, string $currency): string
    {
        $billing = ($row['billingAmount'] ?? null) !== null || ($row['billingCurrencyCode'] ?? null) !== null;
        $amount = $this->amount($billing ? ($row['billingAmount'] ?? null) : ($row['settlementAuthAmount'] ?? null));
        if ($billing && ($row['billingCurrencyCode'] ?? null) !== $currency) throw new RuntimeException('nium_funding_amount_conflict');
        foreach (['authAmount', 'effectiveAuthAmount', 'cardTransactionAmount'] as $key) {
            if (($row[$key] ?? null) !== null && $this->amount($row[$key]) !== $amount) throw new RuntimeException('nium_funding_amount_conflict');
        }
        foreach (['settlementAuthAmount', 'settlementBillingAmount', 'settlementTransactionAmount', 'settlementAmount'] as $key) {
            if (($row[$key] ?? null) === null) continue;
            $value = $row[$key];
            // The retained offline-credit response supplies zero settlement fields, not a second zero credit.
            if ($billing && is_string($value) && strlen($value) <= 64 && preg_match('/^0(?:\.0+)?$/D', $value) === 1) continue;
            if ($this->amount($value) !== $amount) throw new RuntimeException('nium_funding_amount_conflict');
            if ($key === 'settlementAmount' && ($row['settlementCurrency'] ?? null) !== $currency) {
                throw new RuntimeException('nium_funding_amount_conflict');
            }
        }
        if (($row['settlementCurrency'] ?? null) !== null && ($row['settlementCurrency'] !== $currency
            || ($row['settlementAmount'] ?? null) === null)) {
            throw new RuntimeException('nium_funding_amount_conflict');
        }
        return $amount;
    }

    /** Keep existing ISO identities unchanged; never assign an undocumented timezone to createdAt. */
    private function time(array $row): array
    {
        if (($row['dateTime'] ?? null) !== null) {
            $at = C::instant($row['dateTime']);
            return ['earliest' => $at, 'latest' => $at, 'identity' => ['dateTime' => C::utc($at)]];
        }
        $value = $row['createdAt'] ?? null;
        if (! is_string($value)) throw new RuntimeException('nium_funding_time_unverified');
        if (str_ends_with($value, 'Z')) {
            $at = C::instant($value);
            return ['earliest' => $at, 'latest' => $at, 'identity' => ['createdAt' => $value]];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            throw new RuntimeException('nium_funding_time_unverified');
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if ($at === false || $at->format('Y-m-d H:i:s') !== $value) throw new RuntimeException('nium_funding_time_unverified');
        // A wall-clock value represents an interval across civil timezone offsets (bounded by +/-14h).
        // The entire interval must follow ownership; overlap stays pending instead of assuming UTC.
        return ['earliest' => $at->modify('-14 hours'), 'latest' => $at->modify('+14 hours'),
            'identity' => ['createdAt' => $value]];
    }

    private function amount(mixed $value): string
    {
        if (! is_string($value) || strlen($value) > 64 || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1
            || BigDecimal::of($value)->isLessThanOrEqualTo(0)) throw new RuntimeException('nium_funding_amount_unverified');
        return DynamicReservationLedger::storage($value, true);
    }

    private function account(UserProviderAccount $current, UserProviderAccount $expected): void
    {
        if ((string) $current->user_id !== (string) $expected->user_id || (string) $current->provider_id !== (string) $expected->provider_id
            || $current->external_customer_id !== $expected->external_customer_id || $current->external_account_id !== $expected->external_account_id) {
            throw new RuntimeException('nium_funding_account_binding_changed');
        }
    }

    private function wallets(UserProviderAccount $account): array
    {
        $wallets = Balance::query()->where('provider_id', $account->provider_id)->where('external_account_id', $account->external_account_id)
            ->orderBy('id')->lockForUpdate()->get();
        $owned = [];
        foreach ($wallets as $wallet) {
            if ((string) $wallet->user_id !== (string) $account->user_id) throw new RuntimeException('nium_funding_wallet_owner_conflict');
            if (NiumBalanceOwnership::hasDynamicBooks($wallet)) $owned[] = $wallet;
        }
        return $owned;
    }
}
