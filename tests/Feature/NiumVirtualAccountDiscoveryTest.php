<?php

namespace Tests\Feature;

use App\Models\ApiRequestLog;
use App\Models\NiumVirtualAccount;
use App\Models\NiumVirtualAccountDetail;
use App\Models\NiumVirtualAccountOperation as Operation;
use App\Models\NiumVirtualAccountRequest;
use App\Models\User;
use App\Services\Nium\NiumVirtualAccountDiscoveryRetry;
use App\Services\Nium\NiumVirtualAccountDiscoveryService;
use App\Services\Nium\NiumVirtualAccountSafetyLedger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesNiumVirtualAccountDiscoveryFixtures;
use Tests\Support\Bf36DisposablePostgres;
use Tests\TestCase;

class NiumVirtualAccountDiscoveryTest extends TestCase
{
    use Bf36DisposablePostgres;
    use CreatesNiumVirtualAccountDiscoveryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDiscovery();
    }

    protected function tearDown(): void
    {
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        parent::tearDown();
    }

    public function test_production_shaped_external_inventory_preserves_facts_and_has_no_assignment_or_money_side_effects(): void
    {
        $account = $this->discoveryAccount();
        // Existing financial state makes the no-mutation assertion meaningful.
        $balance = \App\Models\Balance::query()->create(['user_id' => $account->user_id, 'provider_id' => $account->provider_id,
            'currency' => 'USD', 'as_of' => now(), 'ledger_balance' => '4219.42000000', 'reserved_balance' => '1000.00000000', 'available_balance' => '3219.42000000']);
        DB::table('ledger_entries')->insert(['balance_id' => $balance->id, 'user_id' => $account->user_id,
            'provider_id' => $account->provider_id, 'reference' => 'VA02A-FINANCIAL-SENTINEL', 'entry_type' => 'credit',
            'status' => 'posted', 'currency' => 'USD', 'amount' => '4219.42000000', 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->domainSnapshot();
        $this->fakeInventory($account, [$this->item()]);
        $result = $this->discover($account);
        $this->assertSame(1, $result['new_vas']);
        $va = NiumVirtualAccount::query()->with('detail')->sole();
        $this->assertSame(NiumVirtualAccountDiscoveryService::PROVENANCE, $va->provenance);
        $this->assertSame('active', $va->status);
        $this->assertNull($va->assigned_at);
        $this->assertNull($va->account_category);
        $this->assertSame('GLOBAL', $va->account_type);
        $this->assertSame($this->item()['uniquePaymentId'], $va->virtual_account_reference);
        $this->assertSame('NIUM PTE LTD CMA', $va->detail->account_name);
        $this->assertSame('JPM_SG', $va->detail->provider_bank_name);
        $this->assertSame($this->item()['fullBankName'], $va->detail->bank_name);
        $this->assertSame('GLOBAL', $va->detail->provider_account_type);
        $this->assertSame('TESTSGSGXXX', $va->detail->routing_code_value);
        $this->assertNull($va->detail->provider_account_category);
        $this->assertArrayNotHasKey('accountNumber', $va->discovery_item['fields']);
        $this->assertFalse($va->toArray()['funding_ready']);
        $this->assertNull($va->toArray()['funding_instructions']);
        $this->assertSame('TESTSGSGXXX', $va->toArray()['detail']['routing_code_value']);
        $this->assertSame('NIUM PTE LTD CMA', $va->toArray()['detail']['account_name']);
        $this->assertNull($va->toArray()['funding_rail']);
        $after = $this->domainSnapshot();
        unset($before['nium_virtual_accounts'], $before['nium_virtual_account_details'], $before['nium_va_assignment_scopes'],
            $after['nium_virtual_accounts'], $after['nium_virtual_account_details'], $after['nium_va_assignment_scopes']);
        $this->assertSame($before, $after);
        $this->assertSame(0, Operation::query()->count());
        $this->assertSame(0, NiumVirtualAccountRequest::query()->count());
        $log = ApiRequestLog::query()->where('operation', 'discover_virtual_accounts')->sole();
        $this->assertNotNull($log->niumExchangeEvidence);
        $this->assertSame([$log->id], $va->discovery_item['evidence_log_ids']);
        $this->assertStringNotContainsString('TESTSGSGXXX', json_encode($log->response_body));
        $this->assertStringNotContainsString('TESTSGSGXXX', $va->getRawOriginal('discovery_item'));
        Http::assertSentCount(1);
    }

    public function test_dry_run_is_default_and_apply_is_idempotent(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $before = $this->domainSnapshot();
        $this->assertSame(1, app(NiumVirtualAccountDiscoveryService::class)->sync($account)['new_vas']);
        $this->assertSame($before, $this->domainSnapshot());
        $this->discover($account);
        $detailBefore = NiumVirtualAccountDetail::query()->sole()->getAttributes();
        $result = $this->discover($account);
        $this->assertSame(0, $result['new_vas']);
        $this->assertSame(1, $result['existing_vas']);
        $this->assertSame(0, $result['updated_vas']);
        $this->assertSame(1, NiumVirtualAccount::query()->count());
        $this->assertSame($detailBefore, NiumVirtualAccountDetail::query()->sole()->getAttributes());
    }

    public function test_existing_origin_assignment_and_requested_rail_are_preserved_exactly(): void
    {
        $account = $this->discoveryAccount();
        $ledger = app(NiumVirtualAccountSafetyLedger::class);
        $identity = $this->ledgerIdentity($account, ['payload' => ['currency' => 'USD', 'accountCategory' => 'SELF_FUNDING_ACCOUNT', 'accountType' => 'WIRES', 'bankName' => 'JPM_SG']]);
        $request = $ledger->prepare($account, 'VA02A-existing-origin', $identity);
        $ledger->consumeDispatchAuthorization($request, 0);
        $evidence = $this->ledgerResponseEvidence($request, ['uniquePaymentId' => $this->item()['uniquePaymentId']]);
        $ledger->resolveFromPostEvidence($request, 1, $evidence, attachVirtualAccount: true);
        $before = $this->domainSnapshot();
        $this->fakeInventory($account, [$this->item()]);
        $result = $this->discover($account);
        $this->assertSame(1, $result['existing_vas']);
        $this->assertSame(1, $result['skipped_records']);
        $this->assertSame($before, $this->domainSnapshot());
        $this->assertSame('origin_assignment', NiumVirtualAccount::query()->sole()->provenance);
        $this->assertSame('WIRES', NiumVirtualAccount::query()->sole()->account_type);
    }

    public function test_multicurrency_complete_pages_import_all_without_currency_filters(): void
    {
        $account = $this->discoveryAccount();
        $items = [];
        for ($i = 0; $i < 23; $i++) $items[] = $this->item(['uniquePaymentId' => 'VA02A-PAGE-'.$i, 'currencyCode' => ['USD', 'EUR', 'JPY', 'SGD'][$i % 4]]);
        $this->fakeInventory($account, $items);
        $this->assertSame(23, $this->discover($account)['new_vas']);
        $this->assertSame(4, NiumVirtualAccount::query()->distinct()->count('currency'));
        Http::assertSentCount(2);
    }

    #[DataProvider('invalidListings')]
    public function test_incomplete_contradictory_or_malformed_inventory_never_partially_imports(string $case): void
    {
        $account = $this->discoveryAccount();
        $items = [$this->item()];
        if (in_array($case, ['changing_pages', 'changing_count', 'missing_second_page'], true)) {
            for ($i = 1; $i < 21; $i++) $items[] = $this->item(['uniquePaymentId' => 'VA02A-'.$i]);
        }
        $this->fakeInventory($account, $items, function ($page, $body) use ($case) {
            switch ($case) {
                case 'missing_count': unset($body['totalElements']); break;
                case 'incomplete': $body['totalElements'] = 2; break;
                case 'wrong_page_count': $body['totalPages'] = 3; break;
                case 'duplicate': $body['content'][] = $body['content'][0]; $body['totalElements'] = 2; break;
                case 'invalid_id': $body['content'][0]['uniquePaymentId'] = "BAD\nID"; break;
                case 'initialized_id': $body['content'][0]['uniquePaymentId'] = 'INITIALIZED'; break;
                case 'wrong_customer': $body['content'][0]['customerHashId'] = 'wrong-customer'; break;
                case 'wrong_wallet': $body['walletHashId'] = 'wrong-wallet'; break;
                case 'wrong_client': $body['content'][0]['clientHashId'] = 'wrong-client'; break;
                case 'null_identity': $body['customerHashId'] = null; break;
                case 'wrong_status': $body['content'][0]['status'] = 'Inactive'; break;
                case 'wrong_currency': $body['content'][0]['currency'] = 'EUR'; break;
                case 'bad_currency': $body['content'][0]['currencyCode'] = 'usd'; break;
                case 'routing_pair': $body['content'][0]['routingCodeType2'] = 'ABA'; break;
                case 'account_alias': $body['content'][0]['accountNumber'] = 'different'; break;
                case 'changing_pages': if ($page === 1) $body['totalPages'] = 1; break;
                case 'changing_count': if ($page === 1) $body['totalElements'] = 22; break;
                case 'missing_second_page': if ($page === 1) return Http::response([], 503); break;
                case 'wrong_page_number': $body['number'] = 1; break;
                case 'errors': $body['errors'] = []; break;
            }

            return Http::response($body);
        });
        $this->rejectDiscovery($account);
    }

    public static function invalidListings(): array
    {
        return array_map(fn ($case) => [$case], ['missing_count', 'incomplete', 'wrong_page_count', 'duplicate', 'invalid_id',
            'initialized_id', 'wrong_customer', 'wrong_wallet', 'wrong_client', 'null_identity', 'wrong_status', 'wrong_currency',
            'bad_currency', 'routing_pair', 'account_alias', 'changing_pages', 'changing_count', 'missing_second_page', 'wrong_page_number', 'errors']);
    }

    #[DataProvider('ineligibleAccounts')]
    public function test_unverified_or_conflicted_accounts_never_issue_provider_get(array $changes): void
    {
        $account = $this->discoveryAccount();
        $account->update($changes);
        $this->fakeInventory($account, [$this->item()]);
        $this->rejectDiscovery($account);
        Http::assertNothingSent();
    }

    public static function ineligibleAccounts(): array
    {
        return [[['provider_ids_verified_at' => null]], [['customer_id_verified_at' => null]], [['wallet_id_verified_at' => null]],
            [['security_conflict_at' => '2026-12-21 00:00:00']], [['status' => 'blocked']], [['provider_status' => 'pending']],
            [['reconciliation_status' => 'pending']], [['external_customer_id' => '../invalid']], [['external_account_id' => '']]];
    }

    public function test_changed_identity_between_get_and_persistence_is_rejected(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()], function ($page, $body) use ($account) {
            $account->update(['external_account_id' => 'changed-wallet']);

            return Http::response($body);
        });
        $this->rejectDiscovery($account);
    }

    public function test_cross_customer_collision_rejects_entire_listing(): void
    {
        $account = $this->discoveryAccount();
        $other = $this->discoveryAccount();
        $this->inventoryRow($other);
        $this->fakeInventory($account, [$this->item(['uniquePaymentId' => 'AA-NEW']), $this->item()]);
        $this->rejectDiscovery($account);
    }

    public function test_duplicate_local_wallet_ownership_is_rejected_before_http(): void
    {
        $account = $this->discoveryAccount();
        $other = $this->discoveryAccount();
        $other->update(['external_account_id' => $account->external_account_id]);
        $this->fakeInventory($account, [$this->item()]);
        $this->rejectDiscovery($account);
        Http::assertNothingSent();
    }

    public function test_origin_unknown_operation_is_not_resolved_from_inventory(): void
    {
        $account = $this->discoveryAccount();
        $operation = $this->legacyLedgerOperation($account, Operation::UNKNOWN);
        $this->fakeInventory($account, [$this->item()]);
        $this->rejectDiscovery($account);
        $this->assertSame(Operation::UNKNOWN, $operation->fresh()->status);
        $this->assertNull($operation->fresh()->nium_virtual_account_id);
    }

    public function test_empty_valid_listing_retains_existing_va_and_banking_details(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $before = $this->domainSnapshot();
        $this->fakeInventory($account, []);
        $this->assertSame(0, $this->discover($account)['discovered_vas']);
        $this->assertSame($before, $this->domainSnapshot());
    }

    public function test_null_does_not_erase_fields_and_conflicting_fields_require_review(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $this->fakeInventory($account, [$this->item(['accountName' => null, 'bankAddress' => null])]);
        $this->discover($account);
        $this->assertSame('NIUM PTE LTD CMA', NiumVirtualAccountDetail::query()->sole()->account_name);
        $this->fakeInventory($account, [$this->item(['accountName' => 'CONTRADICTORY HOLDER'])]);
        $this->rejectDiscovery($account);
    }

    public function test_sparse_details_can_be_enriched_without_creating_an_assignment_task(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item(['accountName' => null])]);
        $this->discover($account);
        $this->fakeInventory($account, [$this->item()]);
        $this->assertSame(1, $this->discover($account)['updated_vas']);
        $this->assertSame('NIUM PTE LTD CMA', NiumVirtualAccountDetail::query()->sole()->account_name);
        $this->assertSame(0, DB::table('nium_va_detail_enrichments')->count());
    }

    #[DataProvider('httpFailures')]
    public function test_http_failure_is_safe_and_never_retried(int $status): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [], fn () => Http::response([], $status));
        $this->rejectDiscovery($account);
        Http::assertSentCount(1);
    }

    public static function httpFailures(): array
    {
        return [[301], [401], [403], [500], [503]];
    }

    public function test_rate_limit_sets_durable_client_cooldown_without_va_mutations(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [], fn () => Http::response([], 429, ['Retry-After' => '120']));
        $before = $this->domainSnapshot();
        try {
            $this->discover($account);
            $this->fail('429 must fail.');
        } catch (NiumVirtualAccountDiscoveryRetry $retry) {
            $this->assertSame(120, $retry->retryAfterSeconds);
        }
        $this->assertSame($before, $this->domainSnapshot());
        $other = $this->discoveryAccount();
        $this->rejectDiscovery($other);
        Http::assertSentCount(1);
    }

    public function test_shared_enrichment_get_budget_is_applied_per_page_and_never_imports_a_partial_inventory(): void
    {
        $account = $this->discoveryAccount();
        config(['nium_va_enrichment.requests_per_minute' => 1]);
        $items = [];
        for ($i = 0; $i < 21; $i++) $items[] = $this->item(['uniquePaymentId' => 'VA02A-BUDGET-'.$i]);
        $this->fakeInventory($account, $items);
        $this->rejectDiscovery($account);
        Http::assertSentCount(1);
        $row = DB::table('nium_va_detail_rate_limits')->sole();
        $this->assertSame(1, (int) $row->requests);
        $this->assertSame(0, DB::table('nium_va_detail_enrichments')->count());
    }

    public function test_failed_authenticated_evidence_capture_cannot_import_inventory(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $dispatcher = \App\Models\NiumApiExchangeEvidence::getEventDispatcher();
        \App\Models\NiumApiExchangeEvidence::setEventDispatcher(clone $dispatcher);
        try {
            \App\Models\NiumApiExchangeEvidence::creating(fn () => throw new \RuntimeException('Synthetic evidence storage failure'));
            $this->rejectDiscovery($account);
            $this->assertSame(0, ApiRequestLog::query()->where('operation', 'discover_virtual_accounts')->count());
        } finally {
            \App\Models\NiumApiExchangeEvidence::setEventDispatcher($dispatcher);
        }
        Http::assertSentCount(1);
    }

    public function test_connection_failure_and_token_auth_never_persist_or_attempt_post(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [], fn () => throw new ConnectionException('Synthetic timeout'));
        $this->rejectDiscovery($account);
        $this->fakeInventory($account, [$this->item()]);
        config(['services.nium.auth.mode' => 'client_credentials']);
        $this->rejectDiscovery($account);
        Http::assertNothingSent();
    }

    public function test_existing_customer_read_api_exposes_authenticated_details_without_granting_financial_eligibility_or_http(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $this->fakeInventory($account, [], fn () => throw new \RuntimeException('List must not perform HTTP.'));
        $this->withToken($this->discoveryToken($account->user))->getJson($this->listUrl($account))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.provenance', NiumVirtualAccountDiscoveryService::PROVENANCE)
            ->assertJsonPath('data.0.account_type', 'GLOBAL')->assertJsonPath('data.0.account_category', null)
            ->assertJsonPath('data.0.funding_ready', false)->assertJsonPath('data.0.funding_instructions', null)
            ->assertJsonPath('data.0.detail.account_name', 'NIUM PTE LTD CMA')->assertJsonPath('data.0.detail.routing_code_value', 'TESTSGSGXXX')
            ->assertJsonPath('data.0.funding_rail', null)
            ->assertJsonMissingPath('data.0.discovery_scope')->assertJsonMissingPath('data.0.discovery_item');
        $account->update(['security_conflict_at' => now()]);
        $this->getJson($this->listUrl($account))->assertOk()->assertJsonCount(0, 'data');
        Http::assertNothingSent();
    }

    public function test_another_customer_cannot_read_discovered_inventory(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $this->withToken($this->discoveryToken(User::factory()->create(['kyc_status' => 'verified'])))
            ->getJson($this->listUrl($account))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_admin_read_projection_requires_existing_user_permission(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $admin = User::factory()->create(['kyc_status' => 'verified']);
        $admin->roles()->create(['role_code' => 'admin']);
        $this->withToken($this->discoveryToken($admin))->getJson('/api/admin/users/'.$account->user_id
            .'/provider-accounts/nium/virtual-accounts')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.funding_ready', false);
        $ordinary = User::factory()->create(['kyc_status' => 'verified']);
        config(['rbac.roles.va_read_denied' => []]);
        $ordinary->roles()->create(['role_code' => 'va_read_denied']);
        $this->withToken($this->discoveryToken($ordinary))->getJson('/api/admin/users/'.$account->user_id
            .'/provider-accounts/nium/virtual-accounts')->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_manual_command_defaults_to_dry_run_then_explicit_apply_prints_only_counters(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        foreach ([false, true] as $apply) {
            $output = new \Symfony\Component\Console\Output\BufferedOutput;
            $options = ['--provider-account-id' => (string) $account->id] + ($apply ? ['--apply' => true] : []);
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('nium:discover-virtual-accounts', $options, $output));
            $text = $output->fetch();
            $this->assertStringContainsString($apply ? 'APPLY' : 'DRY_RUN', $text);
            foreach ([$account->external_customer_id, $account->external_account_id, $this->item()['uniquePaymentId'], 'synthetic-key'] as $private) {
                $this->assertStringNotContainsString($private, $text);
            }
            $this->assertSame($apply ? 1 : 0, NiumVirtualAccount::query()->count());
        }
    }

    public function test_scheduled_command_gate_overlap_and_bounded_fair_processing(): void
    {
        $first = $this->discoveryAccount();
        $second = $this->discoveryAccount();
        $this->fakeInventory($first, [$this->item()]);
        $this->artisan('nium:discover-virtual-accounts', ['--scheduled' => true, '--apply' => true])->assertSuccessful();
        Http::assertNothingSent();
        config(['nium_va_discovery.enabled' => true, 'nium_va_discovery.account_limit' => 1]);
        $lock = Cache::lock('nium-va-discovery-worker', 30);
        $this->assertTrue($lock->get());
        $this->artisan('nium:discover-virtual-accounts', ['--scheduled' => true, '--apply' => true])->assertSuccessful();
        Http::assertNothingSent();
        $lock->release();
        $this->artisan('nium:discover-virtual-accounts', ['--scheduled' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(1, $first->niumVirtualAccounts()->count());
        $this->assertSame(0, $second->niumVirtualAccounts()->count());
        $this->fakeInventory($second, [$this->item(['uniquePaymentId' => 'VA02A-SECOND'])]);
        $this->artisan('nium:discover-virtual-accounts', ['--scheduled' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(1, $second->niumVirtualAccounts()->count());
        $source = file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString("if ((bool) config('nium_va_discovery.enabled', false))", $source);
        $this->assertMatchesRegularExpression('/nium:discover-virtual-accounts --scheduled --apply.*?everyTenMinutes\(\).*?onOneServer\(\).*?withoutOverlapping\(30\)/s', $source);
    }

    public function test_scheduled_failure_is_isolated_and_does_not_prevent_the_next_account_import(): void
    {
        $first = $this->discoveryAccount();
        $second = $this->discoveryAccount();
        config(['nium_va_discovery.enabled' => true]);
        $seen = [];
        Http::fake(function (Request $request) use ($first, $second, &$seen) {
            $this->assertSame('GET', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            foreach ([$first, $second] as $account) {
                $url = 'https://nium.test/api/v2/client/'.config('services.nium.client_id').'/customer/'
                    .$account->external_customer_id.'/wallet/'.$account->external_account_id.'/paymentIds';
                if (strtok($request->url(), '?') !== $url) continue;
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $this->assertSame(['status' => 'Active', 'page' => '0', 'size' => '20', 'order' => 'DESC', 'property' => 'createdAt'], $query);
                $seen[] = $account->id;

                return $account->id === $first->id ? Http::response([], 503)
                    : Http::response(['content' => [$this->item()], 'totalPages' => 1, 'totalElements' => 1]);
            }
            $this->fail('Unexpected provider endpoint or scope.');
        });
        $this->artisan('nium:discover-virtual-accounts', ['--scheduled' => true, '--apply' => true])->assertFailed();
        $this->assertSame([$first->id, $second->id], $seen);
        $this->assertSame(0, $first->niumVirtualAccounts()->count());
        $this->assertSame(1, $second->niumVirtualAccounts()->count());
        Http::assertSentCount(2);
    }

    public function test_currency_and_category_contradictions_preserve_existing_origin_inventory(): void
    {
        $account = $this->discoveryAccount();
        $this->inventoryRow($account);
        $this->fakeInventory($account, [$this->item(['currencyCode' => 'EUR'])]);
        $this->rejectDiscovery($account);
        $this->fakeInventory($account, [$this->item(['accountCategory' => 'COLLECTION_ACCOUNT'])]);
        $this->rejectDiscovery($account);
    }

    public function test_identity_or_environment_switch_after_import_is_rejected_even_when_listing_is_empty(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $this->fakeInventory($account, []);
        config(['services.nium.client_id' => 'another-client']);
        $this->rejectDiscovery($account);
        Http::assertNothingSent();
    }

    private function listUrl($account): string
    {
        return '/api/user/users/'.$account->user_id.'/provider-accounts/nium/virtual-accounts';
    }
}
