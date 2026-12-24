<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\NiumVirtualAccount;
use App\Models\NiumVirtualAccountDetail;
use App\Models\User;
use App\Services\Nium\NiumVirtualAccountDiscoveryService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesNiumVirtualAccountDiscoveryFixtures;
use Tests\Support\Bf36DisposablePostgres;
use Tests\TestCase;

class NiumVirtualAccountBankDetailsProjectionTest extends TestCase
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

    public function test_authenticated_external_bank_details_are_readable_without_financial_authorization_or_state_changes(): void
    {
        $account = $this->discoveryAccount();
        $item = $this->item(['routingCodeType2' => 'ABA (Wire)', 'routingCodeValue2' => '000000002']);
        $this->fakeInventory($account, [$item]);
        $this->discover($account);
        $balance = Balance::query()->create([
            'user_id' => $account->user_id, 'provider_id' => $account->provider_id, 'currency' => 'USD',
            'as_of' => now(), 'ledger_balance' => '4219.42000000', 'reserved_balance' => '1000.00000000',
            'available_balance' => '3219.42000000',
        ]);
        DB::table('ledger_entries')->insert([
            'balance_id' => $balance->id, 'user_id' => $account->user_id, 'provider_id' => $account->provider_id,
            'reference' => 'VA02C-READ-SENTINEL', 'entry_type' => 'credit', 'status' => 'posted',
            'currency' => 'USD', 'amount' => '4219.42000000', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = $this->domainSnapshot();
        $this->withToken($this->discoveryToken($account->user));
        $response = $this->getJson($this->url($account));
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.provenance', NiumVirtualAccountDiscoveryService::PROVENANCE)
            ->assertJsonPath('data.0.provider_payment_id', $item['uniquePaymentId'])
            ->assertJsonPath('data.0.virtual_account_reference', $item['uniquePaymentId'])
            ->assertJsonPath('data.0.currency', 'USD')
            ->assertJsonPath('data.0.account_category', null)
            ->assertJsonPath('data.0.account_type', 'GLOBAL')
            ->assertJsonPath('data.0.detail.account_name', 'NIUM PTE LTD CMA')
            ->assertJsonPath('data.0.detail.bank_name', $item['fullBankName'])
            ->assertJsonPath('data.0.detail.provider_bank_name', 'JPM_SG')
            ->assertJsonPath('data.0.detail.bank_address', $item['bankAddress'])
            ->assertJsonPath('data.0.detail.routing_code_type', 'SWIFT')
            ->assertJsonPath('data.0.detail.routing_code_value', 'TESTSGSGXXX')
            ->assertJsonPath('data.0.detail.routing_code_type_2', 'ABA (Wire)')
            ->assertJsonPath('data.0.detail.routing_code_value_2', '000000002')
            ->assertJsonPath('data.0.detail.provider_account_category', null)
            ->assertJsonPath('data.0.detail.provider_account_type', 'GLOBAL')
            ->assertJsonPath('data.0.funding_ready', false)
            ->assertJsonPath('data.0.funding_rail', null)
            ->assertJsonPath('data.0.funding_instructions', null)
            ->assertJsonPath('data.0.funding_unavailable_reason', 'discovery_funding_semantics_unverified')
            ->assertJsonPath('data.0.assigned_at', null)
            ->assertJsonPath('data.0.enrichment.status', null)
            ->assertJsonMissingPath('data.0.accountNumber')
            ->assertJsonMissingPath('data.0.account_number')
            ->assertJsonMissingPath('data.0.discovery_scope')
            ->assertJsonMissingPath('data.0.discovery_item')
            ->assertJsonMissingPath('data.0.discovery_digest')
            ->assertJsonMissingPath('data.0.detail.enrichment_version');
        foreach (['synthetic-key', $account->external_customer_id, $account->external_account_id, 'raw_response_body', 'SELF_FUNDING_ACCOUNT'] as $privateOrInvented) {
            $this->assertStringNotContainsString($privateOrInvented, $response->getContent());
        }
        $this->getJson($this->url($account))->assertOk();
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1); // Import GET only; both API reads remain local.
    }

    #[DataProvider('missingBankFacts')]
    public function test_missing_bank_facts_do_not_hide_other_authenticated_fields(array $missing): void
    {
        $account = $this->discoveryAccount();
        $item = $this->item();
        foreach ($missing as $field) unset($item[$field]);
        $this->fakeInventory($account, [$item]);
        $this->discover($account);
        $before = $this->domainSnapshot();
        $response = $this->withToken($this->discoveryToken($account->user))->getJson($this->url($account));
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.virtual_account_reference', $item['uniquePaymentId'])
            ->assertJsonPath('data.0.account_type', 'GLOBAL')
            ->assertJsonPath('data.0.account_category', null)
            ->assertJsonPath('data.0.detail.account_name', $item['accountName'] ?? null)
            ->assertJsonPath('data.0.detail.bank_name', $item['fullBankName'] ?? $item['bankName'] ?? null)
            ->assertJsonPath('data.0.detail.bank_address', $item['bankAddress'] ?? null)
            ->assertJsonPath('data.0.detail.routing_code_type', $item['routingCodeType1'] ?? null)
            ->assertJsonPath('data.0.detail.routing_code_value', $item['routingCodeValue1'] ?? null)
            ->assertJsonPath('data.0.detail.routing_code_type_2', null)
            ->assertJsonPath('data.0.detail.routing_code_value_2', null)
            ->assertJsonPath('data.0.funding_ready', false)
            ->assertJsonPath('data.0.funding_rail', null);
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1);
    }

    public static function missingBankFacts(): array
    {
        return [
            'account name only' => [['accountName']],
            'bank address only' => [['bankAddress']],
            'bank names only' => [['bankName', 'fullBankName']],
            'display bank name with established identifier fallback' => [['fullBankName']],
            'routing pairs only' => [['routingCodeType1', 'routingCodeValue1', 'routingCodeType2', 'routingCodeValue2']],
            'all banking facts' => [['accountName', 'bankAddress', 'bankName', 'fullBankName',
                'routingCodeType1', 'routingCodeValue1', 'routingCodeType2', 'routingCodeValue2']],
        ];
    }

    public function test_incomplete_new_routing_observation_preserves_readable_verified_banking_details(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $before = $this->domainSnapshot();
        $this->fakeInventory($account, [$this->item(['routingCodeType2' => 'ABA (Wire)', 'routingCodeValue2' => null])]);
        $this->rejectDiscovery($account);
        $this->withToken($this->discoveryToken($account->user))->getJson($this->url($account))->assertOk()
            ->assertJsonPath('data.0.detail.account_name', 'NIUM PTE LTD CMA')
            ->assertJsonPath('data.0.detail.routing_code_value', 'TESTSGSGXXX')
            ->assertJsonPath('data.0.detail.routing_code_type_2', null)
            ->assertJsonPath('data.0.detail.routing_code_value_2', null);
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1); // This fake phase contains the rejected observation only.
    }

    #[DataProvider('revokedBindings')]
    public function test_revoked_or_changed_binding_hides_the_entire_external_record(string $field, mixed $value): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        if (str_starts_with($field, 'config:')) {
            config([substr($field, 7) => $value]);
        } else {
            $account->update([$field => $value]);
        }
        $before = $this->domainSnapshot();
        $response = $this->withToken($this->discoveryToken($account->user))->getJson($this->url($account));
        $response->assertOk()->assertExactJson(['data' => []]);
        foreach (['NIUM PTE LTD CMA', 'TESTSGSGXXX', $this->item()['bankAddress'], $this->item()['uniquePaymentId']] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1);
    }

    public static function revokedBindings(): array
    {
        return [
            ['provider_ids_verified_at', null], ['customer_id_verified_at', null], ['wallet_id_verified_at', null],
            ['security_conflict_at', '2026-12-21 01:00:00'], ['status', 'blocked'], ['provider_status', 'pending'],
            ['reconciliation_status', 'pending'], ['external_customer_id', 'changed-customer'],
            ['external_account_id', 'changed-wallet'], ['config:services.nium.client_id', 'changed-client'],
            ['config:services.nium.base_url', 'https://changed.nium.test'],
        ];
    }

    public function test_another_customer_cannot_read_authenticated_external_banking_fields(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $before = $this->domainSnapshot();
        $other = User::factory()->create(['kyc_status' => 'verified']);
        $response = $this->withToken($this->discoveryToken($other))->getJson($this->url($account));
        $response->assertForbidden();
        foreach (['NIUM PTE LTD CMA', 'TESTSGSGXXX', $this->item()['uniquePaymentId']] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1);
    }

    public function test_origin_assigned_detail_projection_and_requested_rail_are_unchanged(): void
    {
        $account = $this->discoveryAccount();
        $va = $this->inventoryRow($account);
        NiumVirtualAccountDetail::query()->create([
            'nium_virtual_account_id' => $va->id, 'account_name' => 'Origin assigned holder',
            'bank_name' => 'Origin assigned bank', 'bank_address' => 'Origin assigned address',
            'routing_code_type' => 'SWIFT', 'routing_code_value' => 'ORIGINXX',
            'routing_code_type_2' => 'ABA (Wire)', 'routing_code_value_2' => '000000001',
            'provider_account_type' => 'GLOBAL', 'provider_account_category' => 'SELF_FUNDING_ACCOUNT',
        ]);
        $before = $this->domainSnapshot();
        $response = $this->withToken($this->discoveryToken($account->user))->getJson($this->url($account));
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'assigned')
            ->assertJsonPath('data.0.provenance', 'origin_assignment')
            ->assertJsonPath('data.0.account_type', 'WIRES')
            ->assertJsonPath('data.0.account_category', 'SELF_FUNDING_ACCOUNT')
            ->assertJsonPath('data.0.detail.account_name', 'Origin assigned holder')
            ->assertJsonPath('data.0.detail.bank_name', 'Origin assigned bank')
            ->assertJsonPath('data.0.detail.bank_address', 'Origin assigned address')
            ->assertJsonPath('data.0.detail.routing_code_value', 'ORIGINXX')
            ->assertJsonPath('data.0.detail.routing_code_value_2', '000000001')
            ->assertJsonPath('data.0.detail.provider_account_type', 'GLOBAL')
            ->assertJsonMissingPath('data.0.funding_ready')
            ->assertJsonMissingPath('data.0.funding_rail')
            ->assertJsonMissingPath('data.0.funding_instructions');
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertNothingSent();
    }

    public function test_admin_api_exposes_the_same_authenticated_fields_but_does_not_grant_financial_eligibility(): void
    {
        $account = $this->discoveryAccount();
        $this->fakeInventory($account, [$this->item()]);
        $this->discover($account);
        $admin = User::factory()->create(['kyc_status' => 'verified']);
        $admin->roles()->create(['role_code' => 'admin']);
        $before = $this->domainSnapshot();
        $url = '/api/admin/users/'.$account->user_id.'/provider-accounts/nium/virtual-accounts';
        $this->withToken($this->discoveryToken($admin))->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.detail.account_name', 'NIUM PTE LTD CMA')
            ->assertJsonPath('data.0.detail.routing_code_value', 'TESTSGSGXXX')
            ->assertJsonPath('data.0.funding_ready', false)->assertJsonPath('data.0.funding_rail', null);
        $account->update(['security_conflict_at' => now()]);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => []]);
        $this->assertSame($before, $this->domainSnapshot());
        Http::assertSentCount(1);
    }

    private function url($account): string
    {
        return '/api/user/users/'.$account->user_id.'/provider-accounts/nium/virtual-accounts';
    }
}
