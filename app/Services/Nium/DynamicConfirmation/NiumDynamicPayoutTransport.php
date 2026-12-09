<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\IntegrationProvider;
use App\Models\NiumDynamicIntent;
use App\Models\NiumDynamicPayoutOutbox;
use App\Models\User;
use App\Services\Nium\NiumService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class NiumDynamicPayoutTransport implements DynamicPayoutTransport
{
    public function __construct(private readonly NiumService $nium) {}

    public function submit(NiumDynamicIntent $intent, NiumDynamicPayoutOutbox $outbox, DynamicPayoutWireClaim $claim): array
    {
        $this->assertScope($intent);
        DynamicPayoutEnvironment::configured()->assertContract('remittance');
        $response = $this->nium->postDynamicPayout($this->path($intent, 'remittance'), $outbox->request_json,
            User::query()->findOrFail($intent->user_id), $outbox->operation_key, $claim);
        $this->assertScope($intent);
        $body = ExactProviderJson::decode($response->body());
        $reference = $body['systemReferenceNumber'] ?? $body['system_reference_number'] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) !== 1) {
            $reference = null;
        }

        if ((int) $intent->execution_contract_version === 2) {
            $scope = DynamicFinancialExecutionV2Request::scope($intent);
            // Correlation comes from the authenticated exact request/response exchange, never HTTP status alone.
            $correlated = true;
            foreach (['clientHashId' => $scope['client'], 'customerHashId' => $scope['customer'],
                'walletHashId' => $scope['wallet'], 'externalId' => $outbox->operation_key] as $field => $expected) {
                if (array_key_exists($field, $body) && $body[$field] !== $expected) {
                    $correlated = false;
                }
            }
            return ['http_status' => $response->status(), 'provider_reference' => $reference,
                'operation_key' => $outbox->operation_key, 'request_sha256' => $outbox->request_sha256,
                'scope' => $scope, 'response_sha256' => hash('sha256', $response->body()),
                'correlation_valid' => $correlated,
                'reason' => $correlated ? null : 'dynamic_v2_provider_response_correlation_mismatch'];
        }
        return ['http_status' => $response->status(), 'provider_reference' => $reference];
    }

    public function transactions(NiumDynamicIntent $intent): array
    {
        $this->assertScope($intent);
        DynamicPayoutEnvironment::configured()->assertTransactionsReadContract();
        $rows = [];
        $hashes = [];
        $pages = null;
        $total = null;
        $max = max(1, min(100, (int) config('nium_dynamic_payouts.max_transaction_pages', 20)));
        // Read all wallet rows in the window: filtering solely on the RT number can omit fees.
        $endDate = now('UTC')->toDateString();
        for ($page = 0; $page < $max; $page++) {
            $this->assertScope($intent);
            $path = $this->path($intent, 'transactions');
            DynamicPayoutEnvironment::configured()->assertTransactionsReadEndpoint(
                $path, $this->nium->clientId(), $intent->customer, $intent->source_wallet);
            $response = $this->nium->getDynamicPayoutTransactions($path, [
                'startDate' => $intent->created_at->copy()->utc()->subDay()->toDateString(), 'endDate' => $endDate,
                'page' => $page, 'size' => 100,
            ], User::query()->findOrFail($intent->user_id), $intent->id);
            $this->assertScope($intent);
            if (! $response->successful()) {
                throw new RuntimeException('dynamic_transaction_lookup_unavailable');
            }
            $body = ExactProviderJson::decode($response->body());
            foreach (['totalPages', 'totalElements'] as $field) {
                if (! is_string($body[$field] ?? null) || preg_match('/^[0-9]{1,8}$/D', $body[$field]) !== 1) {
                    throw new RuntimeException('dynamic_transaction_pagination_unverified');
                }
            }
            $p = (int) $body['totalPages'];
            $n = (int) $body['totalElements'];
            if (($pages !== null && ($pages !== $p || $total !== $n)) || $p > $max
                || ($p === 0 && $n !== 0) || ($p > 0 && $n === 0)
                || $n < $p || $n > $p * 100
                || ! is_array($body['content'] ?? null) || ! array_is_list($body['content'])
                || count($body['content']) > 100 || ($p > 0 && $body['content'] === [])) {
                throw new RuntimeException('dynamic_transaction_snapshot_incomplete');
            }
            $pages = $p;
            $total = $n;
            foreach ($body['content'] as $row) {
                if (! is_array($row) || ! is_string($row['authCode'] ?? null)
                    || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['authCode']) !== 1 || isset($rows[$row['authCode']])) {
                    throw new RuntimeException('dynamic_transaction_identity_unverified');
                }
                $rows[$row['authCode']] = $row;
            }
            if (count($rows) > $total) {
                throw new RuntimeException('dynamic_transaction_snapshot_incomplete');
            }
            $hashes[] = hash('sha256', $response->body());
            if ($page + 1 >= $pages) {
                if (count($rows) !== $total) {
                    throw new RuntimeException('dynamic_transaction_snapshot_incomplete');
                }

                return [...((int) $intent->execution_contract_version === 2 ? ['complete' => true] : []),
                    'records' => array_values($rows), 'response_sha256' => $hashes,
                    'observed_at' => now('UTC')->toISOString()];
            }
        }
        throw new RuntimeException('dynamic_transaction_snapshot_incomplete');
    }

    private function assertScope(NiumDynamicIntent $intent): void
    {
        OwnerFirst::outside();
        if ((int) $intent->execution_contract_version === 2) {
            $s = DynamicFinancialExecutionV2Request::scope($intent);
            DynamicPayoutEnvironment::configured()->assertBinding($s['provider_origin'], $s['environment']);
            $account = \App\Models\UserProviderAccount::query()->findOrFail($intent->provider_account_id);
            $wallet = \App\Models\Balance::query()->findOrFail($intent->balance_id);
            $provider = IntegrationProvider::query()->findOrFail($intent->provider_id);
            if ($provider->code !== 'nium' || $provider->status !== 'active' || $s['client'] !== $this->nium->clientId()
                || (int) $account->user_id !== (int) $intent->user_id || (int) $wallet->user_id !== (int) $intent->user_id
                || (int) $account->provider_id !== (int) $intent->provider_id || (int) $wallet->provider_id !== (int) $intent->provider_id
                || $account->external_customer_id !== $s['customer'] || $wallet->external_account_id !== $s['wallet']
                || $account->external_account_id !== $s['wallet']) throw new RuntimeException('dynamic_provider_scope_unverified');
            return; // Recovery checks immutable scope, not expired quote/financial admission.
        }
        DynamicPayoutExecutionContract::assertHistoricalReader($intent);
        $c = $intent->confirmed_terms['context']['corridor'];
        $environment = DynamicPayoutEnvironment::configured();
        $provider = IntegrationProvider::query()->findOrFail($intent->provider_id);
        // Historical snapshots were issued only on the gateway origins. A shared
        // Production identity never permits replay against another origin.
        $origin = $intent->confirmed_terms['context']['provider_origin'] ?? match ($c['environment']) {
            'production' => 'https://gateway.nium.com',
            'sandbox' => 'https://gatewaysandbox.nium.com',
            default => throw new RuntimeException('dynamic_provider_scope_unverified'),
        };
        $environment->assertBinding($origin, $c['environment']);
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()
            || $provider->code !== 'nium' || $provider->status !== 'active'
            || $c['client'] !== $this->nium->clientId() || $c['provider'] !== 'nium'
            || $intent->source_wallet !== $c['fundingWallet'] || $intent->customer !== $c['customer']) {
            throw new RuntimeException('dynamic_provider_scope_unverified');
        }
    }

    private function path(NiumDynamicIntent $intent, string $suffix): string
    {
        return $this->nium->path('/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/'.$suffix,
            ['client' => $this->nium->clientId(), 'customer' => $intent->customer, 'wallet' => $intent->source_wallet]);
    }
}
