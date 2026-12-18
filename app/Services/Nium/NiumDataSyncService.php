<?php

namespace App\Services\Nium;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\Balance;
use App\Models\IntegrationProvider;
use App\Models\User;
use App\Services\Integrations\Contracts\DataSyncProvider;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use RuntimeException;

class NiumDataSyncService implements DataSyncProvider
{
    public function __construct(
        private readonly NiumService $niumService,
        private readonly NiumCustomerOnboardingService $customerOnboardingService,
    ) {}

    public function syncAccounts(IntegrationProvider $provider, User $user): array
    {
        OwnerFirst::outside();
        $providerAccount = $this->customerOnboardingService->syncUser($provider, $user);

        return [
            'synced_accounts' => 1,
            'provider_account_status' => $providerAccount->status,
            'provider_status' => $providerAccount->provider_status,
            'provider_sub_status' => $providerAccount->provider_sub_status,
        ];
    }

    public function syncBalances(IntegrationProvider $provider, User $user): array
    {
        OwnerFirst::outside();
        $endpoint = (string) config('services.nium.wallet_balance_endpoint', '');

        if ($endpoint === '') {
            throw new RuntimeException('NIUM_WALLET_BALANCE_ENDPOINT is not configured.');
        }

        $requestedCustomer = $this->niumService->customerId($user);
        $requestedWallet = $this->niumService->walletId($user);
        $response = $this->niumService->get(
            path: $this->niumService->path($endpoint, [
                'client' => $this->niumService->clientId(),
                'customer' => $requestedCustomer,
                'wallet' => $requestedWallet,
            ]),
            user: $user,
        );


        $data = $this->successfulJson($response, 'Nium balance sync failed.');
        $items = $this->balanceItems($data);
        usort($items, fn ($left, $right) => strcmp(
            strtoupper((string) $this->value($left, ['currency', 'currencyCode', 'currency_code', 'curSymbol'])),
            strtoupper((string) $this->value($right, ['currency', 'currencyCode', 'currency_code', 'curSymbol'])),
        ));
        $count = OwnerFirst::users([$user->id], function () use ($items, $provider, $user, $requestedCustomer, $requestedWallet): int {
            $count = 0;
            // Same owner-first order as Dynamic confirmation/cancellation/settlement.
            // Also serializes first-wallet insertion, where no Balance row exists.
            User::query()->lockForUpdate()->findOrFail($user->id);
            $account = $user->providerAccounts()->where('provider_id', $provider->id)->lockForUpdate()->firstOrFail();
            if ($account->external_customer_id !== $requestedCustomer || $account->external_account_id !== $requestedWallet) {
                throw new RuntimeException('Nium balance sync account binding changed.');
            }
            // Pre-acquire the provider FK lock before any Balance rows, including first inserts.
            IntegrationProvider::query()->whereKey($provider->id)->lock('for key share')->firstOrFail();
            foreach ($items as $item) {
                $currency = strtoupper((string) $this->value($item, [
                    'currency',
                    'currencyCode',
                    'currency_code',
                    'curSymbol',
                ]));

                if ($currency === '') {
                    continue;
                }

                $externalAccountId = (string) (
                    $this->value($item, ['walletHashId', 'wallet_hash_id', 'walletId', 'wallet_id'])
                    ?: $requestedWallet
                );
                if ($externalAccountId !== $requestedWallet) {
                    throw new RuntimeException('Nium balance sync wallet scope mismatch.');
                }
                $available = $this->numericValue($item, [
                    'availableBalance',
                    'available_balance',
                    'available',
                    'availableAmount',
                    'balance',
                    'amount',
                ]);
                $providerLedger = $this->numericValue($item, [
                    'ledgerBalance',
                    'ledger_balance',
                    'currentBalance',
                    'current_balance',
                    'balance',
                    'amount',
                ], $available);
                $providerReserved = $this->numericValue($item, [
                    'reservedBalance',
                    'reserved_balance',
                    'withHoldingBalance',
                    'with_holding_balance',
                    'holdBalance',
                    'hold_balance',
                    'blockedBalance',
                    'blocked_balance',
                ]);

                $existing = Balance::query()
                    ->where('provider_id', $provider->id)
                    ->where('external_account_id', $externalAccountId)
                    ->where('currency', $currency)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null && (string) $existing->user_id !== (string) $user->id) {
                    throw new RuntimeException('Nium balance sync wallet ownership conflict.');
                }

                // reserved_balance is owned by Origin's transfer ledger.
                // Provider-side reserved/blocked amounts are informational only.
                $localReserved = $existing?->reserved_balance ?? 0;
                $preserveBooks = $existing !== null && NiumBalanceOwnership::preservesBooks($existing);
                $localAvailable = $preserveBooks ? $existing->available_balance
                    : ($available ?? ($existing?->available_balance ?? 0));
                $localLedger = $preserveBooks ? $existing->ledger_balance : bcadd((string) $localAvailable, '0', 8);

                $rawData = array_merge(
                    (array) ($existing?->raw_data ?? []),
                    array_filter([
                        'wallet_id' => $externalAccountId,
                        'currency' => $currency,
                        'provider_status' => $this->value($item, ['status']),
                        'provider_available_balance' => $available,
                        'provider_ledger_balance' => $providerLedger,
                        'provider_reserved_balance' => $providerReserved,
                        'provider_balance_observed_at' => now()->toISOString(),
                    ], static fn ($value) => $value !== null && $value !== '')
                );
                // Observation time is not a provider-supplied accounting timestamp.
                $rawData['provider_balance_as_of'] = $this->value($item, ['asOf', 'as_of', 'updatedAt', 'updated_at']);
                // This generic parser is not the scoped exact Dynamic observation.
                $rawData = \App\Services\Nium\DynamicConfirmation\DynamicPayoutWalletSnapshot::invalidatedRaw($rawData);

                Balance::query()->updateOrCreate(
                    [
                        'provider_id' => $provider->id,
                        'external_account_id' => $externalAccountId,
                        'currency' => $currency,
                    ],
                    [
                        'user_id' => $user->id,
                        'available_balance' => $localAvailable,
                        'ledger_balance' => $localLedger,
                        'reserved_balance' => $localReserved,
                        // Existing legacy callers use as_of for refresh freshness.
                        // The raw fields distinguish observation from provider time.
                        'as_of' => $this->value($item, ['asOf', 'as_of', 'updatedAt', 'updated_at']) ?? now(),
                        'raw_data' => $rawData,
                    ],
                );

                $count++;
            }
            return $count;
        });

        return ['synced_balances' => $count];
    }

    public function syncTransactions(IntegrationProvider $provider, User $user): array
    {
        OwnerFirst::outside();
        $endpoint = (string) config('services.nium.wallet_transactions_endpoint', '');

        if ($endpoint === '') {
            throw new RuntimeException('NIUM_WALLET_TRANSACTIONS_ENDPOINT is not configured.');
        }

        $account = $user->providerAccounts()->where('provider_id', $provider->id)->firstOrFail();
        $funding = new NiumFundingReconciliation;
        $client = $this->niumService->clientId();
        $funding->prepare($account, $client);
        $fundingReplay = $funding->replayPlan($account, $client);
        $startAt = $account->transactions_last_synced_at?->copy()->subDay()
            ?? now()->subDays((int) config('services.nium.transaction_sync_days', 30));
        // Historical funding has its own bounded cyclic scan; never widen this recent read-model query.
        $scanStartedAt = now()->toISOString();
        $responseHashes = [];
        $exactComplete = true;
        $pageSize = min(max((int) config('services.nium.transaction_sync_page_size', 100), 1), 200);
        $maxPages = min(max((int) config('services.nium.transaction_sync_max_pages', 20), 1), 100);
        $items = [];
        $transactionsComplete = false;

        for ($page = 0; $page < $maxPages; $page++) {
            $response = $this->niumService->get(
                path: $this->niumService->path($endpoint, [
                    'client' => $this->niumService->clientId(),
                    'customer' => $this->niumService->customerId($user),
                    'wallet' => $this->niumService->walletId($user),
                ]),
                query: [
                    'startDate' => $startAt->toDateString(),
                    'endDate' => now()->toDateString(),
                    'page' => $page,
                    'size' => $pageSize,
                    'order' => 'DESC',
                ],
                user: $user,
            );

            $data = $this->successfulJson($response, 'Nium transaction sync failed.');
            $responseHashes[] = hash('sha256', $response->body());
            $pageItems = $this->items($data, ['transactions', 'data.transactions', 'wallet.transactions', 'content', 'data']);
            try {
                $exact = \App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode('{"payload":'.$response->body().'}')['payload'];
                $exactItems = $this->items($exact, ['transactions', 'data.transactions', 'wallet.transactions', 'content', 'data']);
            } catch (\Throwable) {
                // Preserve unrelated ingestion. A recognized Dynamic row below must have exact bytes.
                $exactItems = [];
                $exactComplete = false;
            }
            if (count($exactItems) !== count($pageItems)) $exactComplete = false;
            foreach ($pageItems as $index => $item) $items[] = ['legacy' => $item, 'exact' => $exactItems[$index] ?? []];

            $totalPages = (int) (Arr::get($data, 'totalPages') ?? Arr::get($data, 'data.totalPages') ?? 0);
            if ($pageItems === [] || count($pageItems) < $pageSize || ($totalPages > 0 && $page + 1 >= $totalPages)) {
                $transactionsComplete = $totalPages > 0 ? $page + 1 >= $totalPages : count($pageItems) < $pageSize;
                break;
            }
        }
        $observedAt = now()->toISOString();
        // Bounded historical coverage alongside the unchanged recent read-model sync.
        // Fetch before the owner transaction. An unavailable history batch retains its window;
        // it must not block independent recent validation/ingestion or authorize partial credits.
        $fundingBatch = null;
        $fundingReplayFailure = null;
        if ($fundingReplay !== null) {
            try {
                $fundingBatch = $funding->replayBatch($account, $client, $this->niumService, $endpoint, $fundingReplay, $pageSize, $maxPages);
            } catch (NiumFundingReplayUnavailable $exception) {
                $fundingReplayFailure = $exception->getMessage();
            }
        }
        $count = OwnerFirst::users([$user->id], function () use ($items, $provider, $user, $account, $transactionsComplete,
            $funding, $client, $responseHashes, $scanStartedAt, $observedAt, $exactComplete, $fundingReplay, $fundingBatch): int {
            $count = 0;
            $dynamicMovementCounts = \App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::movementCounts(array_column($items, 'exact'));
            $currentAccount = $user->providerAccounts()->whereKey($account->id)->where('provider_id', $provider->id)->lockForUpdate()->firstOrFail();
            if ($currentAccount->external_customer_id !== $account->external_customer_id
                || $currentAccount->external_account_id !== $account->external_account_id) {
                throw new RuntimeException('Nium transaction sync account binding changed.');
            }
            foreach ($items as $pair) {
                $item = $pair['legacy'];
                $exactItem = $pair['exact'];
                $externalTransactionId = $this->value($item, [
                    // transactionId is shared by Nium transaction sync and
                    // remittance webhooks, so use it as the canonical identity
                    // whenever the provider supplies it.
                    'transactionId',
                    'transaction_id',
                    'transactionHashId',
                    'transaction_hash_id',
                    'systemReferenceNumber',
                    'system_reference_number',
                    'systemTraceAuditNumber',
                    'retrievalReferenceNumber',
                    'authCode',
                    'id',
                ]);

                if (! filled($externalTransactionId)) {
                    continue;
                }

                $transferReference = $this->value($item, [
                    'systemReferenceNumber',
                    'system_reference_number',
                    'systemTraceAuditNumber',
                    'retrievalReferenceNumber',
                    'authCode',
                    'paymentId',
                    'payment_id',
                    'clientReference',
                    'client_reference',
                ]);
                foreach (['customerHashId' => $account->external_customer_id, 'walletHashId' => $account->external_account_id] as $field => $expected) {
                    if (isset($item[$field]) && $item[$field] !== $expected) {
                        throw new RuntimeException('Nium transaction sync response scope conflict.');
                    }
                }
                $transfer = app(NiumTransactionWriter::class)->findTransfer($provider, (int) $user->id, [
                    $transferReference, ...array_values(array_intersect_key($item, array_flip([
                        'systemReferenceNumber', 'system_reference_number', 'systemTraceAuditNumber',
                        'retrievalReferenceNumber', 'authCode', 'paymentId', 'payment_id', 'clientReference', 'client_reference',
                    ]))),
                ]);
                $dynamic = null;
                // Recognition for mapping is not proof that authCode is an order alias.
                // Read association and financial order authority are separate policy decisions.
                $references = array_values(array_filter([$item['systemReferenceNumber'] ?? null, $item['authCode'] ?? null], 'is_string'));
                $observedExternalId = is_string($exactItem['externalId'] ?? null) ? $exactItem['externalId'] : null;
                // Gate only the UUID-column lookup; retain the exact provider value for conflict checks below.
                $lookupOperationKey = \Illuminate\Support\Str::isUuid($observedExternalId) ? $observedExternalId : null;
                $candidates = $transfer === null && ($references !== [] || $lookupOperationKey !== null)
                    ? \App\Models\NiumDynamicIntent::query()->where('execution_contract_version', 2)
                        ->where('user_id', $user->id)->where('provider_id', $provider->id)
                        ->where('provider_account_id', $account->id)->where('customer', $account->external_customer_id)
                        ->where('source_wallet', $account->external_account_id)
                        ->whereHas('outbox', fn ($q) => $q->where(function ($q) use ($references, $lookupOperationKey): void {
                            $q->whereIn('provider_reference', $references);
                            if ($lookupOperationKey !== null) $q->orWhere('operation_key', $lookupOperationKey);
                        }))->limit(2)->get()
                    : collect();
                if ($candidates->count() > 1) throw new RuntimeException('dynamic_transaction_mapping_ambiguous');
                if ($candidates->count() === 1 && in_array($item['transactionType'] ?? null, ['Remittance_Debit', 'Remittance_Debit_External'], true)) {
                    if (! $transactionsComplete) throw new RuntimeException('dynamic_transaction_mapping_batch_incomplete');
                    $intent = $candidates->sole();
                    $dynamic = (new NiumDynamicWalletMapping)->project($exactItem);
                    if ($dynamic['currency'] !== $intent->source_currency
                        || $dynamic['metadata']['destination']['currency'] !== $intent->destination_currency
                        || (isset($exactItem['clientHashId']) && $exactItem['clientHashId'] !== $this->niumService->clientId())) {
                        throw new RuntimeException('dynamic_transaction_mapping_scope_conflict');
                    }
                    $externalTransactionId = \App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::movementId($exactItem);
                    if ($externalTransactionId === null) throw new RuntimeException('dynamic_transaction_movement_identity_unverified');
                    if (($dynamicMovementCounts[$externalTransactionId] ?? 0) !== 1) {
                        throw new RuntimeException('dynamic_transaction_movement_identity_duplicate');
                    }
                    $binding = \App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::forIntent($intent, $intent->outbox);
                    $orderMovements = array_filter(array_column($items, 'exact'), fn (array $row) =>
                        \App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::remittanceCandidate($binding, $row));
                    if (count($orderMovements) !== 1) {
                        throw new RuntimeException('dynamic_transaction_mapping_ambiguous');
                    }
                    if (\App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::contradictory($binding, $exactItem)) {
                        throw new RuntimeException('dynamic_transaction_mapping_correlation_conflict');
                    }
                    $correlation = \App\Services\Nium\DynamicConfirmation\DynamicTransactionCorrelation::assess($binding, $exactItem,
                        $dynamicMovementCounts[$externalTransactionId]);
                    $reference = $intent->outbox->provider_reference;
                    $verified = $correlation['read_model_associated'];
                    $fee = NiumDynamicFeeObservation::project($exactItem, $dynamic['currency'], $verified ? $intent : null);
                    $dynamic['fee_amount'] = $fee['storage_amount'];
                    $dynamic['metadata']['fee_observation'] = $fee['metadata'];
                    if ($verified && \App\Models\Transaction::query()->where('user_id', $user->id)->where('provider_id', $provider->id)
                        ->where('raw_data->dynamic_wallet_mapping->verified_intent_id', $intent->id)
                        ->where('external_transaction_id', '!=', $externalTransactionId)
                        ->where(function ($q) use ($externalTransactionId): void {
                            $q->whereNull('raw_data->auth_code')->orWhere('raw_data->auth_code', '!=', $externalTransactionId);
                        })->exists()) {
                        throw new RuntimeException('dynamic_transaction_mapping_ambiguous');
                    }
                    $dynamic['metadata']['correlation'] = $correlation;
                    $dynamic['metadata'] += ['verified_intent_id' => $verified ? $intent->id : null,
                        'provider_reference' => $verified ? $reference : null, 'movement_id' => $externalTransactionId,
                        'operation_key' => $verified ? $binding['operation_key'] : null,
                        'request_sha256' => $verified ? $binding['outbound_request_sha256'] : null,
                        'outbound_external_id' => $verified ? $binding['outbound_external_id'] : null,
                        'observed_external_id' => $exactItem['externalId'] ?? null,
                        'receiving_account_id' => $verified ? $binding['scope']['receiving_account_id'] : null,
                        'client' => $exactItem['clientHashId'] ?? null,
                        'customer' => $account->external_customer_id, 'wallet' => $account->external_account_id];
                }
                $currency = strtoupper((string) ($this->value($item, ['currency', 'currencyCode']) ?: $transfer?->source_currency ?: 'USD'));
                $amount = $this->numericValue($item, ['amount', 'transactionAmount', 'sourceAmount', 'cardTransactionAmount', 'authAmount', 'billingAmount',], 0);

                app(NiumTransactionWriter::class)->save($provider, (int) $user->id, (string) $externalTransactionId,
                    [
                        'user_id' => $user->id,
                        'bank_account_id' => $transfer?->source_bank_account_id,
                        'transfer_id' => $transfer?->id,
                        'transaction_type' => $this->value($item, ['type', 'transactionType']),
                        'direction' => $dynamic['direction'] ?? $this->direction($item, $amount),
                        'currency' => $dynamic['currency'] ?? $currency,
                        'amount' => $dynamic['amount'] ?? abs((float) $amount),
                        'fee_amount' => $dynamic !== null ? $dynamic['fee_amount'] : 0,
                        '_nium_fee_observation' => $dynamic === null ? NiumStandardFeeEvidence::observe($exactItem, 'transaction_sync') : null,
                        'description' => $this->value($item, ['description', 'remarks', 'narration']),
                        'reference_text' => $this->value($item, ['reference', 'clientReference', 'customerComments']),
                        'status' => $dynamic['status'] ?? ($transfer !== null
                            ? $this->normalizeTransactionStatus($transfer->status)
                            : $this->normalizeTransactionStatus($this->value($item, ['status']))),
                        'booked_at' => $this->value($item, ['dateTime', 'createdAt', 'transactionDate']) ?? now(),
                        'value_date' => $this->value($item, ['valueDate', 'date']) ?? now(),
                        'raw_data' => array_filter([
                            'external_transaction_id' => (string) $externalTransactionId,
                            'provider_request_id' => $this->value($item, ['requestId', 'request_id']),
                            'provider_status' => $this->value($item, ['status']),
                            'settlement_status' => $this->value($item, ['settlementStatus']),
                            'compliance_status' => $this->value($item, ['complianceStatus']),
                            'transaction_id' => $this->value($item, [
                                'transactionId',
                                'transaction_id',
                            ]),
                            'transaction_hash_id' => $this->value($item, [
                                'transactionHashId',
                                'transaction_hash_id',
                            ]),
                            'auth_code' => $this->value($item, ['authCode']),
                            'wallet_hash_id' => $this->value($item, ['walletHashId']),
                            'customer_hash_id' => $this->value($item, ['customerHashId']),
                            'system_reference_number' => $this->value($item, [
                                'systemReferenceNumber',
                                'system_reference_number',
                            ]),
                            'dynamic_wallet_mapping' => $dynamic['metadata'] ?? null,
                            'rfi_details' => $item['rfiDetails'] ?? [],
                        ], static fn ($value) => $value !== null && $value !== ''),
                    ],
                );

                $count++;
            }
            $funding->reconcile($currentAccount, $client, array_column($items, 'exact'), $responseHashes,
                $scanStartedAt, $observedAt, $transactionsComplete && $exactComplete);
            if ($fundingBatch !== null) $funding->reconcile($currentAccount, $client, $fundingBatch['records'], $fundingBatch['hashes'],
                $fundingBatch['started'], $fundingBatch['observed'], true, $fundingReplay);
            $currentAccount->update(['transactions_last_synced_at' => now()]);
            return $count;
        }, 3);

        if ($fundingReplayFailure !== null) {
            $retry = ['status' => 'retry_pending', 'reason' => $fundingReplayFailure,
                'startDate' => $fundingReplay['startDate'], 'endDate' => $fundingReplay['endDate']];
            \Illuminate\Support\Facades\Log::warning('Nium historical funding replay deferred.',
                ['provider_account_id' => $account->id, ...$retry]);
            return ['synced_transactions' => $count, 'funding_replay' => $retry];
        }
        return ['synced_transactions' => $count];
    }

    private function successfulJson(Response $response, string $message): array
    {
        $data = $response->json() ?? ['raw' => $response->body()];

        if (! $response->successful()) {
            throw new RuntimeException((string) ($data['message'] ?? $data['error'] ?? $message));
        }

        return is_array($data) ? $data : [];
    }

    private function balanceItems(array $data): array
    {
        $items = $this->items($data, [
            'balances',
            'data.balances',
            'wallet.balances',
            'data.wallet.balances',
            'currencies',
            'data',
        ]);

        if ($items !== []) {
            return $items;
        }

        return $this->value($data, ['currency', 'currencyCode', 'curSymbol']) !== null ? [$data] : [];
    }

    private function items(array $data, array $paths): array
    {
        if (array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        foreach ($paths as $path) {
            $value = Arr::get($data, $path);

            if (is_array($value) && $value !== []) {
                if (array_is_list($value)) {
                    return array_values(array_filter($value, 'is_array'));
                }

                return collect($value)
                    ->map(function ($item, $key): array {
                        $item = is_array($item) ? $item : ['amount' => $item];

                        return is_string($key) ? ['currency' => $key, ...$item] : $item;
                    })
                    ->values()
                    ->all();
            }
        }

        return [];
    }

    private function value(array $item, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = Arr::get($item, $path);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function numericValue(array $item, array $paths, mixed $default = null): mixed
    {
        $value = $this->value($item, $paths);

        return is_numeric($value) ? $value : $default;
    }

    private function direction(array $item, mixed $amount): string
    {
        $direction = strtolower(trim((string) $this->value(
            $item,
            ['direction', 'debitCreditIndicator']
        )));

        if (in_array($direction, ['debit', 'outbound'], true)) {
            return 'debit';
        }

        if (in_array($direction, ['credit', 'inbound'], true)) {
            return 'credit';
        }

        $transactionType = strtolower((string) $this->value(
            $item,
            ['transactionType', 'type']
        ));

        if (str_contains($transactionType, 'debit')) {
            return 'debit';
        }

        if (str_contains($transactionType, 'credit')) {
            return 'credit';
        }

        return (float) $amount < 0 ? 'debit' : 'credit';
    }

    private function normalizeTransactionStatus(mixed $status): string
    {
        return match (strtolower((string) $status)) {
            'completed',
            'success',
            'paid',
            'posted',
            'approved',
            'settled'
                => 'completed',

            'failed',
            'rejected',
            'returned',
            'error',
            'declined'
                => 'failed',

            'cancelled',
            'canceled',
            'voided'
                => 'cancelled',

            default => 'pending',
        };
    }
}
