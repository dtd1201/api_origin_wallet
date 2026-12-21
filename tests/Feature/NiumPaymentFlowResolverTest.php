<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\{ApiRequestLog, Balance, Beneficiary, IntegrationProvider, User, UserProviderAccount};
use App\Services\Nium\{NiumBeneficiaryService, NiumStandardUsdSwiftAdmission};
use App\Services\Nium\DynamicConfirmation\DynamicProductionAdmissionMode;
use Illuminate\Support\Facades\{Cache, DB, Http};
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Bf36DisposablePostgres;
use Tests\Support\CreatesSharedWalletDynamicGraph;
use Tests\TestCase;

/** Real admission, registration and transport contracts; synthetic provider GETs only. */
final class NiumPaymentFlowResolverTest extends TestCase
{
    use Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph;

    private IntegrationProvider $provider;
    private User $owner;
    private UserProviderAccount $account;
    private Balance $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set([
            'cache.default' => 'array', 'services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.client_id' => 'bf37-flow-client', 'services.nium.timeout' => 30,
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'bf37-flow-fake-key'],
            'services.nium.webhook' => ['static_header_name' => 'x-partner-key', 'static_header_value' => 'bf37-flow-fake-partner'],
            'services.nium.health_endpoint' => '/api/v1/client/{clientHashId}',
            'services.nium.customer_create_endpoint' => '/api/v1/client/{clientHashId}/customer',
            'services.nium.customer_list_endpoint' => '/api/v1/client/{clientHashId}/customers',
            'services.nium.customer_get_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}',
            'services.nium.beneficiary_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/beneficiaries',
            'services.nium.beneficiary_validation_schema_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/currency/{currencyCode}/validationSchemas',
            'services.nium.supported_corridors_endpoint' => '/api/v3/client/{clientHashId}/supportedCorridors',
            'services.nium.transfer_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance',
            'services.nium.supported_corridors' => [], 'services.nium.supported_corridors_cache_seconds' => 3600,
            'services.nium.beneficiary_requirements_cache_seconds' => 3600,
            'services.nium.regulatory_region' => null, 'services.nium.payout_fx_enabled' => true,
            'nium_dynamic_quotes.quote_contract_enabled' => true,
            'nium_dynamic_quotes.confirmation_contract_enabled' => true,
            'nium_dynamic_confirmation.enabled' => true, 'nium_dynamic_confirmation.automatic_dispatch_enabled' => true,
            'nium_dynamic_payouts.reconciliation_enabled' => true,
            'nium_dynamic_payouts.live_automatic_dispatch_authorized' => true,
            'nium_dynamic_payouts.production_admission_mode' => 'GENERAL',
            'nium_standard_usd_swift.enabled' => true, 'nium_standard_usd_swift.authorization' => null,
            'wallet.ledger.enabled' => true, 'wallet.transfer_controls.require_admin_approval' => true,
            'wallet.transfer_controls.approval_threshold_amount' => 0,
        ]);
        Cache::flush();
        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Synthetic Nium', 'status' => 'active']);
        $this->owner = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $this->owner->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $this->owner->kycProfile()->create(['status' => 'approved', 'applicant_type' => 'business',
            'legal_name' => 'Fixture HK Business', 'registered_country_code' => 'HK', 'country_code' => 'HK',
            'address_line1' => '1 Fixture Road', 'city' => 'Hong Kong', 'metadata' => ['nium_region' => 'HK']]);
        $this->account = $this->owner->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'bf37-flow-customer', 'external_account_id' => 'bf37-flow-wallet',
            'status' => 'active', 'provider_status' => 'clear', 'rfi_status' => 'not_required',
            'reconciliation_status' => 'reconciled', 'customer_id_verified_at' => now()->subMinute(),
            'wallet_id_verified_at' => now()->subMinute(), 'provider_ids_verified_at' => now()->subMinute()]);
        $this->wallet = $this->owner->balances()->create(['provider_id' => $this->provider->id,
            'external_account_id' => $this->account->external_account_id, 'currency' => 'USD',
            'available_balance' => '1000', 'ledger_balance' => '1000', 'reserved_balance' => '0', 'as_of' => now()]);
        $this->withoutMiddleware(AuthenticateApiToken::class)->actingAs($this->owner);
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method(), 'Resolution must never send a provider POST.');
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            if (str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                $rows = Beneficiary::query()->get()->map(fn ($b) => ['destination_country' => [$b->destinationCountry()],
                    'destination_currency' => $b->currency, 'payout_method' => $b->payout_method, 'routing_code_type' => 'SWIFT'])->all();
                return Http::response(['data' => $rows]);
            }
            if (str_contains($request->url(), '/api/v3/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['content' => [[
                    'destinationCountry' => $request['destinationCountry'], 'destinationCurrency' => $request['destinationCurrency'],
                    'payoutMethod' => $request['payoutMethod'], 'beneficiaryAccountType' => $request['beneficiaryAccountType'],
                    'customerType' => $request['customerType'], 'customerCountry' => 'HK', 'routingCodeType' => ['SWIFT'],
                ]], 'number' => 0, 'totalPages' => 1, 'totalElements' => 1]);
            }
            if (str_contains($request->url(), '/validationSchemas')) return Http::response(['fields' => [
                ['fieldName' => 'beneficiaryName', 'required' => true, 'type' => 'string'],
                ['fieldName' => 'beneficiaryAccountNumber', 'required' => true, 'type' => 'string'],
            ]]);
            throw new RuntimeException('Unexpected provider request in BF37.04 fixture.');
        });
    }

    private function payee(string $country = 'HK', string $currency = 'USD', string $rail = 'SWIFT', ?string $bankCountry = null): Beneficiary
    {
        $bankCountry ??= $country;
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => $currency === 'SGD' ? 'individual' : 'business',
            'full_name' => 'Fixture Payee', 'company_name' => 'Fixture Payee',
            'country_code' => $country, 'bank_country_code' => $bankCountry, 'currency' => $currency, 'payout_method' => $rail,
            'status' => 'active', 'account_number' => '1234567890', 'swift_bic' => 'ABCD'.$bankCountry.'22',
            'bank_name' => 'Fixture Bank', 'raw_data' => ['nium' => ['payoutMethod' => $rail]]]);
        $payee->update(['external_beneficiary_id' => 'bf37-flow-beneficiary-'.$payee->id]);
        $this->recordRegistration($payee);
        return $payee->fresh();
    }

    private function recordRegistration(Beneficiary $payee): void
    {
        // Same encrypted registration fixture contract as the BF36 regression suite.
        $request = app(NiumBeneficiaryService::class)->receivingAccountBinding($payee);
        $response = ['beneficiaryHashId' => $payee->external_beneficiary_id,
            'customerHashId' => $this->account->external_customer_id, 'clientHashId' => 'bf37-flow-client'];
        $url = rtrim(config('services.nium.base_url'), '/').'/api/v2/client/[REDACTED]/customer/[REDACTED]/beneficiaries';
        $log = ApiRequestLog::query()->create(['provider_id' => $this->provider->id, 'user_id' => $this->owner->id,
            'operation' => 'beneficiary_create', 'external_reference' => (string) $payee->id,
            'client_hash_id' => 'bf37-flow-client', 'request_method' => 'POST', 'request_url' => $url,
            'request_body' => ['payout_method' => $payee->payout_method],
            'response_body' => ['beneficiary_id' => $payee->external_beneficiary_id], 'response_status' => 200, 'is_success' => true]);
        $requestJson = json_encode($request, JSON_THROW_ON_ERROR);
        $responseJson = json_encode($response, JSON_THROW_ON_ERROR);
        $log->niumExchangeEvidence()->create(['request_method' => 'POST', 'request_url' => $url,
            'raw_request_body' => $requestJson, 'raw_response_body' => $responseJson,
            'request_body_sha256' => hash('sha256', $requestJson), 'response_body_sha256' => hash('sha256', $responseJson),
            'capture_version' => 1, 'response_received' => true]);
    }

    private function resolution(Beneficiary $payee, array $input = [], ?User $routeOwner = null): TestResponse
    {
        $before = $this->financialState();
        $response = $this->getJson('/api/user/users/'.($routeOwner ?? $this->owner)->id.'/nium/payment-flow?'.http_build_query([
            'beneficiary_id' => $payee->id, ...$input,
        ]));
        $this->assertSame($before, $this->financialState(), 'Resolver changed financial state.');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        return $response;
    }

    private function financialState(): array
    {
        $state = [];
        foreach (['transfers', 'nium_dynamic_intents', 'nium_dynamic_reservations', 'nium_dynamic_payout_outbox',
            'nium_dynamic_verified_authorities', 'nium_dynamic_verified_consents', 'ledger_entries',
            'nium_dynamic_live_grants', 'nium_dynamic_live_authorizations', 'nium_dynamic_general_consumptions',
            'nium_dynamic_payout_quotes', 'nium_dynamic_confirmation_attempts', 'transfer_approvals', 'fx_quotes'] as $table) {
            $state[$table] = DB::table($table)->get()->sortBy(fn ($row) => json_encode($row))->values()->toJson();
        }
        $state['balances'] = DB::table('balances')->orderBy('id')->get()->toJson();
        return $state;
    }

    public function test_hk_usd_swift_uses_existing_standard_endpoints_without_fx(): void
    {
        $this->resolution($this->payee())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('payment_flow', 'SAME_CURRENCY')->assertJsonPath('pipeline', 'STANDARD')
            ->assertJsonPath('next_action', 'CREATE_STANDARD_TRANSFER')->assertJsonPath('verified_quote_required', false)
            ->assertJsonPath('independent_admin_approval_required', true)->assertJsonPath('payment_authorized', false)
            ->assertJsonMissingPath('endpoints.quote');
        Http::assertNothingSent();
    }

    private function authorizeBh(Beneficiary $payee): void
    {
        config()->set('nium_standard_usd_swift.authorization', [
            'schema_version' => 2, 'mode' => 'PERMANENT_CORRIDOR', 'population' => 'ALL_ELIGIBLE',
            'scope' => app(NiumStandardUsdSwiftAdmission::class)->businessScope($payee), 'approved_by' => 'Fixture business owner',
            'reference' => 'fixture-business-approval', 'valid_from' => now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'wallet_debit_model' => 'PRINCIPAL_ONLY', 'evidence_source' => 'NIUM',
            'evidence_sha256' => hash('sha256', 'fixture evidence'), 'evidence_reference' => 'NIUM-1199310',
            'fee_policy_basis' => 'BUSINESS_OWNER_APPROVED', 'provider_fee_applicability' => 'CUSTOMER_SPECIFIC_ASSIGNMENT_UNVERIFIED',
        ]);
    }

    public function test_bh_usd_swift_reuses_existing_population_admission(): void
    {
        $payee = $this->payee('HK', 'USD', 'SWIFT', 'BH');
        $this->authorizeBh($payee);
        $this->resolution($payee)->assertOk()->assertJsonPath('destination_country', 'BH')
            ->assertJsonPath('pipeline', 'STANDARD')->assertJsonPath('readiness', 'CUSTOMER_SUBMIT_REQUIRED')
            ->assertJsonPath('independent_admin_approval_required', true)->assertJsonPath('payment_authorized', false);
    }

    public static function dynamicRails(): array { return [['LOCAL'], ['SWIFT']]; }

    public static function sharedWalletRecoveryCurrencies(): array
    { return [['JP', 'JPY'], ['DE', 'EUR'], ['AU', 'AUD']]; }

    #[DataProvider('sharedWalletRecoveryCurrencies')]
    public function test_recovered_terminal_payment_allows_existing_dynamic_resolution_with_standard_holds(string $country, string $currency): void
    {
        $this->wallet->update(['ledger_balance' => '110437', 'available_balance' => '110437',
            'raw_data' => ['provider_available_balance' => '200000']]);
        $this->mockRecoveryTransport();
        $settled = $this->dynamicGraph();
        $this->reconcileNow($settled);
        foreach (['51000', '55000', '1000'] as $amount) $this->standardHold($amount);
        \App\Services\Wallet\Concurrency\OwnerFirst::users([$this->owner->id], function () use ($settled) {
            \App\Services\Nium\DynamicConfirmation\DynamicPayoutDispatcher::persist(
                $settled->outbox()->firstOrFail()->forceFill(['exception_code' => 'dynamic_v2_accounting_write_rolled_back']));
        });
        $payee = $this->payee($country, $currency, 'LOCAL');
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_wallet_has_unresolved_payout']);
        $this->reconcileNow($settled);
        $this->assertNull($settled->outbox()->firstOrFail()->exception_code);
        // Return the selected corridor once; unrelated fixture beneficiaries must
        // not manufacture duplicate provider capability rows for this assertion.
        Http::fake(function ($request) use ($country, $currency) {
            $this->assertSame('GET', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            if (str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['data' => [['destination_country' => [$country], 'destination_currency' => $currency,
                    'payout_method' => 'LOCAL', 'routing_code_type' => 'SWIFT']]]);
            }
            if (str_contains($request->url(), '/api/v3/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['content' => [['destinationCountry' => $country, 'destinationCurrency' => $currency,
                    'payoutMethod' => 'LOCAL', 'beneficiaryAccountType' => $request['beneficiaryAccountType'], 'customerType' => $request['customerType'],
                    'customerCountry' => 'HK', 'routingCodeType' => ['SWIFT']]], 'number' => 0, 'totalPages' => 1, 'totalElements' => 1]);
            }
            if (str_contains($request->url(), '/validationSchemas')) return Http::response(['fields' => [
                ['fieldName' => 'beneficiaryName', 'required' => true, 'type' => 'string'],
                ['fieldName' => 'beneficiaryAccountNumber', 'required' => true, 'type' => 'string'],
            ]]);
            throw new RuntimeException('Unexpected provider request in shared-wallet resolution regression.');
        });
        $this->resolution($payee)->assertOk()->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')
            ->assertJsonPath('readiness', 'VERIFIED_QUOTE_REQUIRED')->assertJsonPath('payment_authorized', false)
            ->assertJsonPath('verified_quote_required', true);
        $this->assertSame('107000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame(1, DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $settled->id)->count());
    }

    #[DataProvider('dynamicRails')]
    public function test_non_usd_uses_verified_protocol_without_issuing_authority(string $rail): void
    {
        $this->resolution($this->payee('GB', 'GBP', $rail))->assertOk()->assertJsonPath('payment_flow', 'CROSS_CURRENCY')
            ->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')->assertJsonPath('readiness', 'VERIFIED_QUOTE_REQUIRED')
            ->assertJsonPath('verified_quote_required', true)->assertJsonPath('independent_admin_approval_required', false)
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('confirmable', false)
            ->assertJsonPath('financial_authority', 'NOT_EVALUATED')->assertJsonMissingPath('fees')
            ->assertJsonPath('endpoints.quote.url', '/api/user/users/'.$this->owner->id.'/nium/dynamic-payouts/financial-v2/verified/quotes')
            ->assertJsonPath('endpoints.confirmation_outcome.method', 'GET');
    }

    public function test_sgd_defaults_to_existing_standard_pipeline_and_keeps_its_hold(): void
    {
        $payee = $this->payee('SG', 'SGD', 'LOCAL');
        $before = [config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')];
        $this->resolution($payee)->assertOk()->assertJsonPath('pipeline', 'STANDARD_SGD_LOCAL')
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('verified_quote_required', false)
            ->assertJsonPath('independent_admin_approval_required', true)->assertJsonMissingPath('endpoints.confirm');
        $this->assertSame($before, [config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')]);
        Http::assertNothingSent();
    }

    public function test_sgd_dynamic_requires_explicit_selection(): void
    {
        $this->resolution($this->payee('SG', 'SGD', 'LOCAL'), ['pipeline' => 'DYNAMIC_VERIFIED'])->assertOk()
            ->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')->assertJsonPath('readiness', 'VERIFIED_QUOTE_REQUIRED')
            ->assertJsonMissingPath('endpoints.create')->assertJsonPath('payment_authorized', false);
    }

    public function test_saved_sgd_transfer_cannot_switch_to_dynamic(): void
    {
        $payee = $this->payee('SG', 'SGD', 'LOCAL');
        $transfer = $this->owner->transfers()->create(['provider_id' => $this->provider->id, 'beneficiary_id' => $payee->id,
            'transfer_no' => 'BF37-SAVED', 'transfer_type' => 'payout', 'source_currency' => 'USD', 'target_currency' => 'SGD',
            'source_amount' => '10', 'client_reference' => 'bf37-saved', 'status' => 'approval_required']);
        $this->resolution($payee, ['transfer_id' => $transfer->id, 'pipeline' => 'DYNAMIC_VERIFIED'])->assertOk()
            ->assertJsonPath('pipeline', 'STANDARD_SGD_LOCAL')->assertJsonPath('next_action', 'VIEW_TRANSFER')
            ->assertJsonMissingPath('endpoints.quote');
        $this->resolution($payee, ['client_reference' => 'bf37-saved', 'pipeline' => 'DYNAMIC_VERIFIED'])->assertOk()
            ->assertJsonPath('transfer_id', $transfer->id)->assertJsonMissingPath('endpoints.create');
    }

    public function test_unsupported_same_currency_remains_unavailable(): void
    {
        $this->resolution($this->payee('GB'))->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_payment_admission_unavailable'])->assertJsonPath('payment_authorized', false);
    }

    public function test_same_currency_never_enters_dynamic(): void
    {
        $this->resolution($this->payee(), ['pipeline' => 'DYNAMIC_VERIFIED'])->assertOk()
            ->assertJsonPath('reason_codes', ['same_currency_dynamic_unsupported'])->assertJsonMissingPath('endpoints.quote');
    }

    public function test_registration_flag_without_registered_beneficiary_grants_nothing(): void
    {
        $payee = $this->payee('GB', 'GBP', 'LOCAL');
        $payee->update(['external_beneficiary_id' => null, 'raw_data' => ['registration_eligible' => true, 'payment_authorized' => true]]);
        $this->resolution($payee)->assertOk()->assertJsonPath('next_action', 'REGISTER_BENEFICIARY')
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('execution_ready', false)->assertJsonMissingPath('endpoints.quote');
    }

    public static function inactiveStatuses(): array { return [['inactive'], ['pending']]; }

    #[DataProvider('inactiveStatuses')]
    public function test_inactive_or_unapproved_beneficiary_is_rejected(string $status): void
    {
        $payee = $this->payee();
        $payee->update(['status' => $status]);
        $this->resolution($payee)->assertOk()->assertJsonPath('reason_codes', ['beneficiary_inactive']);
        Http::assertNothingSent();
    }

    public function test_cross_owner_route_and_beneficiary_are_rejected(): void
    {
        $payee = $this->payee();
        $other = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $this->resolution($payee, [], $other)->assertForbidden();
        $payee->update(['user_id' => $other->id]);
        $this->resolution($payee)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_non_usd_source_is_rejected(): void
    {
        $this->resolution($this->payee(), ['source_currency' => 'EUR'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_wallet_binding_and_wallet_ownership_are_checked(): void
    {
        $payee = $this->payee('GB', 'GBP', 'LOCAL');
        $this->wallet->update(['external_account_id' => 'different-wallet']);
        $this->resolution($payee, ['balance_id' => $this->wallet->id])->assertOk()
            ->assertJsonPath('reason_codes', ['source_wallet_binding_unavailable']);
        $other = User::factory()->create();
        $this->wallet->update(['user_id' => $other->id]);
        $this->resolution($payee, ['balance_id' => $this->wallet->id])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_dynamic_split_country_is_unavailable(): void
    {
        $this->resolution($this->payee('HK', 'GBP', 'LOCAL', 'GB'))->assertOk()
            ->assertJsonPath('reason_codes', ['dynamic_split_country_unsupported'])->assertJsonMissingPath('endpoints.quote');
    }

    public function test_bh_registration_cannot_bypass_standard_business_authorization(): void
    {
        $this->resolution($this->payee('HK', 'USD', 'SWIFT', 'BH'))->assertOk()
            ->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('payment_authorized', false);
    }

    public function test_standard_route_does_not_claim_readiness_when_admin_approval_is_disabled(): void
    {
        config()->set('wallet.transfer_controls.require_admin_approval', false);
        $this->resolution($this->payee())->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_admin_approval_unavailable'])->assertJsonPath('payment_authorized', false);
    }

    public function test_missing_registration_evidence_blocks_dynamic_even_with_active_external_id(): void
    {
        $payee = $this->payee('GB', 'GBP', 'LOCAL');
        ApiRequestLog::query()->where('operation', 'beneficiary_create')->update(['is_success' => false]);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_quote_registration_evidence_unavailable']);
        Http::assertNothingSent();
    }

    public static function disabledControls(): array
    {
        return [['nium_dynamic_quotes.quote_contract_enabled'], ['nium_dynamic_quotes.confirmation_contract_enabled'],
            ['nium_dynamic_confirmation.enabled'], ['nium_dynamic_confirmation.automatic_dispatch_enabled'],
            ['nium_dynamic_payouts.reconciliation_enabled'], ['services.nium.payout_fx_enabled']];
    }

    #[DataProvider('disabledControls')]
    public function test_dynamic_controls_cannot_be_bypassed(string $control): void
    {
        config()->set($control, false);
        $this->resolution($this->payee('GB', 'GBP', 'LOCAL'))->assertOk()
            ->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('payment_authorized', false);
        Http::assertNothingSent();
    }

    public function test_editing_registered_account_invalidates_dynamic_readiness(): void
    {
        $payee = $this->payee('GB', 'GBP', 'LOCAL');
        $payee->update(['account_number' => '9999999999']);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_payload_changed']);
        Http::assertNothingSent();
    }

    public function test_no_provider_credentials_or_external_binding_ids_are_exposed(): void
    {
        $response = $this->resolution($this->payee('GB', 'GBP', 'LOCAL'))->assertOk();
        foreach (['bf37-flow-client', 'bf37-flow-customer', 'bf37-flow-wallet', 'bf37-flow-fake-key', 'bf37-flow-beneficiary-'] as $private) {
            $response->assertDontSee($private);
        }
    }

    public function test_production_general_policy_is_reused_without_creating_scoped_grants(): void
    {
        config()->set(['services.nium.base_url' => 'https://gateway.nium.com', 'cache.default' => 'database']);
        DynamicProductionAdmissionMode::change('GENERAL', 'bf37-offline-fixture');
        $this->resolution($this->payee('GB', 'GBP', 'LOCAL'))->assertOk()
            ->assertJsonPath('readiness', 'VERIFIED_QUOTE_REQUIRED')->assertJsonPath('payment_authorized', false);
        $this->assertDatabaseCount('nium_dynamic_live_grants', 0);
        $this->assertDatabaseCount('nium_dynamic_live_authorizations', 0);
    }

    public function test_controlled_mode_does_not_create_or_request_per_customer_authorization(): void
    {
        config()->set(['services.nium.base_url' => 'https://gateway.nium.com',
            'nium_dynamic_payouts.production_admission_mode' => 'CONTROLLED']);
        DynamicProductionAdmissionMode::change('CONTROLLED', 'bf37-offline-controlled-fixture');
        $this->resolution($this->payee('GB', 'GBP', 'LOCAL'))->assertOk()
            ->assertJsonPath('reason_codes', ['dynamic_general_admission_required'])->assertJsonMissingPath('endpoints.quote');
        Http::assertNothingSent();
    }
}
