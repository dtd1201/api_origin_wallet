<?php

namespace Tests\Concerns;

use App\Models\NiumVirtualAccount;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumVirtualAccountDiscoveryService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

trait CreatesNiumVirtualAccountDiscoveryFixtures
{
    use CreatesNiumVirtualAccountLedgerFixtures;

    protected function configureDiscovery(): void
    {
        $this->configureLedgerTarget();
        config([
            'services.nium.payment_ids_endpoint' => NiumVirtualAccountDiscoveryService::ENDPOINT,
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'synthetic-key'],
            'services.nium.webhook.static_header_name' => 'x-partner-key',
            'services.nium.webhook.static_header_value' => 'synthetic-partner-key',
            'nium_va_discovery.enabled' => false,
            'cache.default' => 'array',
        ]);
        Http::preventStrayRequests();
    }

    protected function discoveryAccount(): UserProviderAccount
    {
        $account = $this->ledgerAccount();
        $account->update(['provider_ids_verified_at' => now(), 'reconciliation_status' => 'reconciled']);

        return $account->fresh();
    }

    protected function item(array $overrides = []): array
    {
        return array_replace([
            'currencyCode' => 'USD', 'uniquePaymentId' => 'VA-SYNTHETIC-24396451',
            'uniquePayerType' => 'SYNTHETIC', 'uniquePayerId' => null,
            'bankName' => 'JPM_SG', 'fullBankName' => 'JPMorgan Chase Bank N.A., Singapore Branch',
            'accountName' => 'NIUM PTE LTD CMA', 'accountType' => 'GLOBAL', 'accountCategory' => null,
            'bankAddress' => "Synthetic bank address\nSingapore", 'routingCodeType1' => 'SWIFT',
            'routingCodeValue1' => 'TESTSGSGXXX', 'routingCodeType2' => null, 'routingCodeValue2' => null,
            'status' => 'Active', 'tags' => [], 'walletName' => 'Synthetic', 'network' => null,
        ], $overrides);
    }

    protected function fakeInventory(UserProviderAccount $account, array $items, ?callable $response = null): void
    {
        Http::swap(new HttpFactory(app('events')));
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($account, $items, $response) {
            $expected = 'https://nium.test/api/v2/client/'.config('services.nium.client_id')
                .'/customer/'.$account->external_customer_id.'/wallet/'.$account->external_account_id.'/paymentIds';
            $this->assertSame('GET', $request->method());
            $this->assertSame($expected, strtok($request->url(), '?'));
            $this->assertTrue($request->hasHeader('x-api-key', 'synthetic-key'));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $page = (int) ($query['page'] ?? -1);
            $this->assertSame(['status' => 'Active', 'page' => (string) $page, 'size' => '20',
                'order' => 'DESC', 'property' => 'createdAt'], $query);
            $this->assertGreaterThanOrEqual(0, $page);
            $body = ['content' => array_slice($items, $page * 20, 20),
                'totalPages' => (int) ceil(count($items) / 20), 'totalElements' => count($items)];

            return $response === null ? Http::response($body) : $response($page, $body);
        });
    }

    protected function discover(UserProviderAccount $account, bool $apply = true): array
    {
        return app(NiumVirtualAccountDiscoveryService::class)->sync($account, $apply);
    }

    protected function domainSnapshot(): array
    {
        $data = [];
        foreach (['nium_virtual_accounts', 'nium_virtual_account_details', 'nium_virtual_account_operations',
            'nium_va_requests', 'nium_va_dispatch_attempts', 'nium_va_assignment_scopes', 'balances', 'ledger_entries', 'nium_dynamic_reservations'] as $table) {
            $key = match ($table) {
                'nium_va_requests', 'nium_va_dispatch_attempts' => 'operation_id',
                'nium_va_assignment_scopes' => 'scope_key',
                default => 'id',
            };
            $data[$table] = DB::table($table)->orderBy($key)->get()->toJson();
        }

        return $data;
    }

    protected function rejectDiscovery(UserProviderAccount $account): void
    {
        $before = $this->domainSnapshot();
        try {
            $this->discover($account);
            $this->fail('Unsafe inventory must be rejected.');
        } catch (RuntimeException|\Illuminate\Http\Client\ConnectionException) {
            $this->assertSame($before, $this->domainSnapshot());
        }
    }

    protected function discoveryToken(User $user): string
    {
        $token = Str::random(80);
        $this->createVirtualAccountApiToken(['user_id' => $user->id, 'name' => 'discovery-test',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);

        return $token;
    }

    protected function inventoryRow(UserProviderAccount $account, array $overrides = []): NiumVirtualAccount
    {
        return NiumVirtualAccount::query()->create(array_replace([
            'user_provider_account_id' => $account->id, 'provider_payment_id' => $this->item()['uniquePaymentId'],
            'virtual_account_reference' => $this->item()['uniquePaymentId'], 'currency' => 'USD',
            'account_category' => 'SELF_FUNDING_ACCOUNT', 'account_type' => 'WIRES', 'status' => 'assigned', 'assigned_at' => now(),
        ], $overrides));
    }
}
