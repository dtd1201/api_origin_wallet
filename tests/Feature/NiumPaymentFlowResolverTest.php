<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\{ApiRequestLog, Balance, Beneficiary, IntegrationProvider, User, UserProviderAccount};
use App\Services\Nium\{NiumBeneficiaryService, NiumDynamicPayoutQuoteService, NiumStandardUsdSwiftAdmission};
use App\Services\Nium\DynamicConfirmation\{DynamicAcquisitionBudget, DynamicEvidenceClock,
    DynamicEvidenceValidityPolicy, DynamicProductionAdmissionMode, DynamicRegisteredAccountEvidence};
use App\Services\Wallet\Concurrency\{OwnerFirst, OwnerLockContractViolation};
use Illuminate\Support\Facades\{Cache, Crypt, DB, Http};
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Bf36DisposablePostgres;
use Tests\Support\CreatesSharedWalletDynamicGraph;
use Tests\TestCase;

/** Real admission, registration and transport contracts; provider HTTP is always fake. */
final class NiumPaymentFlowResolverTest extends TestCase
{
    use Bf36DisposablePostgres, CreatesSharedWalletDynamicGraph;

    private IntegrationProvider $provider;
    private User $owner;
    private UserProviderAccount $account;
    private Balance $wallet;
    private ?\Closure $beneficiaryEvidenceResponse = null;
    private bool $financialFixtureEnabled = false;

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
            'nium_standard_usd_swift.population_enabled' => false, 'nium_standard_usd_swift.population_authorization' => null,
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
            OwnerFirst::outside();
            if (! $this->financialFixtureEnabled) $this->assertSame('GET', $request->method(), 'Resolution must never send a provider POST.');
            else $this->assertTrue($request->method() === 'GET' || ($request->method() === 'POST'
                && preg_match('~/(quotes|remittance|remittance/validate)$~', parse_url($request->url(), PHP_URL_PATH)) === 1));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            if ($this->beneficiaryEvidenceResponse !== null && ($response = ($this->beneficiaryEvidenceResponse)($request)) !== null) {
                return $response;
            }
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

    private function payee(string $country = 'HK', string $currency = 'USD', string $rail = 'SWIFT', ?string $bankCountry = null,
        ?array $registrationEcho = null): Beneficiary
    {
        $bankCountry ??= $country;
        $payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => $currency === 'SGD' ? 'individual' : 'business',
            'full_name' => 'Fixture Payee', 'company_name' => 'Fixture Payee',
            'country_code' => $country, 'bank_country_code' => $bankCountry, 'currency' => $currency, 'payout_method' => $rail,
            'status' => 'active', 'account_number' => '1234567890', 'swift_bic' => 'ABCD'.$bankCountry.'22',
            'bank_name' => 'Fixture Bank', 'raw_data' => ['nium' => ['payoutMethod' => $rail]]]);
        $payee->update(['external_beneficiary_id' => 'bf37-flow-beneficiary-'.$payee->id]);
        $this->recordRegistration($payee, $registrationEcho);
        return $payee->fresh();
    }

    private function recordRegistration(Beneficiary $payee, ?array $registrationEcho = null): void
    {
        // Same encrypted registration fixture contract as the BF36 regression suite.
        $request = app(NiumBeneficiaryService::class)->receivingAccountBinding($payee);
        $response = ['beneficiaryHashId' => $payee->external_beneficiary_id,
            ...($registrationEcho ?? ['customerHashId' => $this->account->external_customer_id]), 'clientHashId' => 'bf37-flow-client'];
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
            'nium_dynamic_verified_authorities', 'nium_dynamic_verified_consents', 'nium_dynamic_verified_consumptions', 'ledger_entries',
            'nium_dynamic_v2_financial_receipts', 'nium_dynamic_v2_financial_movements',
            'nium_dynamic_live_grants', 'nium_dynamic_live_authorizations', 'nium_dynamic_general_consumptions',
            'nium_dynamic_payout_quotes', 'nium_dynamic_confirmation_attempts', 'transfer_approvals', 'fx_quotes'] as $table) {
            $state[$table] = DB::table($table)->get()->sortBy(fn ($row) => json_encode($row))->values()->toJson();
        }
        $state['balances'] = DB::table('balances')->orderBy('id')->get()->toJson();
        return $state;
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** Extend the existing GET fake without replacing its corridor/registration contracts. */
    private function fakeBeneficiaryDetails(Beneficiary $payee, ?\Closure $override = null): void
    {
        $registered = app(NiumBeneficiaryService::class)->receivingAccountBinding($payee);
        $detailsPath = '/api/v2/client/bf37-flow-client/customer/'.$this->account->external_customer_id
            .'/beneficiaries/'.$payee->external_beneficiary_id;
        $this->beneficiaryEvidenceResponse = function ($request) use ($payee, $registered, $detailsPath, $override) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $stage = str_ends_with($path, '/validationSchemas') ? 'schema' : ($path === $detailsPath ? 'details' : 'other');
            $body = match ($stage) {
                'schema' => ['type' => 'object', 'required' => ['beneficiaryName', 'beneficiaryAccountNumber'],
                    'properties' => ['beneficiaryName' => ['type' => 'string'], 'beneficiaryAccountNumber' => ['type' => 'string']]],
                'details' => [...$registered, 'beneficiaryHashId' => $payee->external_beneficiary_id,
                    'clientHashId' => 'bf37-flow-client', 'customerHashId' => $this->account->external_customer_id],
                default => [],
            };
            if ($override !== null && ($response = $override($stage, $body, $request)) !== null) return $response;
            return $stage === 'other' ? null : Http::response($body);
        };
    }

    /** Read only evidence actually issued by the service through fake authenticated HTTP. */
    private function beneficiaryCache(): array
    {
        $prefix = Cache::store('database')->getStore()->getPrefix();
        $rows = DB::table('cache')->where('key', 'like', $prefix.'nium:dynamic:beneficiary:v3:%')->get();
        $this->assertCount(1, $rows);
        $key = substr($rows[0]->key, strlen($prefix));
        $sealed = Cache::store('database')->get($key);
        return [$key, json_decode(Crypt::decryptString($sealed), true, 64, JSON_THROW_ON_ERROR), $sealed];
    }

    private function evidenceClock(): DynamicEvidenceClock
    {
        $clock = new class extends DynamicEvidenceClock {
            public int $milliseconds = 0;
            public function monotonicNs(): int { return $this->milliseconds * 1000000; }
            public function sleepMs(int $milliseconds): void { $this->milliseconds += $milliseconds; }
        };
        $this->app->instance(DynamicEvidenceClock::class, $clock);
        return $clock;
    }

    private function evidenceReads(string $operation): int
    { return ApiRequestLog::query()->where('operation', $operation)->count(); }

    private function assertVerifiedPreparation(TestResponse $response, string $rail): void
    {
        $response->assertOk()->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')
            ->assertJsonPath('readiness', 'VERIFIED_QUOTE_REQUIRED')->assertJsonPath('next_action', 'REQUEST_VERIFIED_QUOTE')
            ->assertJsonPath('verified_quote_required', true)->assertJsonPath('independent_admin_approval_required', false)
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('confirmable', false)
            ->assertJsonPath('execution_ready', false)->assertJsonPath('financial_authority', 'NOT_EVALUATED')
            ->assertJsonPath('contract_version_required', $rail === 'SWIFT' ? 'nium-dynamic-verified-payment-v3' : 'nium-dynamic-verified-payment-v2')
            ->assertJsonPath('endpoints.quote.method', 'POST')->assertJsonPath('endpoints.review.method', 'POST')
            ->assertJsonPath('endpoints.confirm.method', 'POST')->assertJsonPath('endpoints.confirmation_outcome.method', 'GET')
            ->assertJsonPath('endpoints.quote.url', '/api/user/users/'.$this->owner->id.'/nium/dynamic-payouts/financial-v2/verified/quotes')
            ->assertJsonMissingPath('fees')->assertJsonMissingPath('total_usd_debit');
    }

    public static function beneficiaryEvidenceCorridors(): array
    {
        $cases = [];
        foreach ([['HK', 'EUR', 'SWIFT'], ['HK', 'JPY', 'SWIFT'], ['HK', 'AUD', 'SWIFT'], ['GB', 'GBP', 'LOCAL']] as $corridor) {
            foreach (['empty', 'expired', 'cached'] as $cache) $cases[implode('-', $corridor).'-'.$cache] = [...$corridor, $cache];
        }
        return $cases;
    }

    #[DataProvider('beneficiaryEvidenceCorridors')]
    public function test_preparation_acquires_only_missing_or_expired_customer_scope_evidence(string $country, string $currency, string $rail, string $cache): void
    {
        $payee = $this->payee($country, $currency, $rail, registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $registrationIds = ApiRequestLog::query()->where('operation', 'beneficiary_create')->pluck('id');
        $original = DB::table('nium_api_exchange_evidence')->whereIn('api_request_log_id', $registrationIds)->get()->toJson();
        if ($cache !== 'empty') {
            $this->assertVerifiedPreparation($this->resolution($payee), $rail);
            [$key, , $sealed] = $this->beneficiaryCache();
            if ($cache === 'expired') {
                $this->travel(DynamicEvidenceValidityPolicy::seconds(\App\Services\Nium\DynamicConfirmation\DynamicEvidenceKind::Beneficiary) + 1)->seconds();
                // Retain the unchanged, genuinely issued expired record in this disposable cache.
                Cache::store('database')->put($key, $sealed, now()->addMinute());
            }
        }
        $schemaReads = $this->evidenceReads('dynamic_beneficiary_binding_schema');
        $detailsReads = $this->evidenceReads('dynamic_beneficiary_details');
        $this->assertVerifiedPreparation($this->resolution($payee), $rail);
        $extra = $cache === 'cached' ? 0 : 1;
        $this->assertSame($schemaReads + $extra, $this->evidenceReads('dynamic_beneficiary_binding_schema'));
        $this->assertSame($detailsReads + $extra, $this->evidenceReads('dynamic_beneficiary_details'));
        $this->assertSame($original, DB::table('nium_api_exchange_evidence')->whereIn('api_request_log_id', $registrationIds)->get()->toJson());
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/beneficiaries/'.$payee->external_beneficiary_id)
            && $request->method() === 'GET' && $request->hasHeader('x-api-key', 'bf37-flow-fake-key'));
    }

    public static function contradictoryCustomerEchoes(): array { return [['different-customer'], [null]]; }

    #[DataProvider('contradictoryCustomerEchoes')]
    public function test_preparation_never_overrides_an_explicit_registration_customer_echo(?string $echo): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: ['customerHashId' => $echo]);
        $this->fakeBeneficiaryDetails($payee);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_customer_scope_unavailable']);
        Http::assertNothingSent();
    }

    public static function wrongDetailsIdentities(): array
    { return [['beneficiaryHashId'], ['customerHashId'], ['clientHashId'], ['beneficiaryAccountNumber']]; }

    #[DataProvider('wrongDetailsIdentities')]
    public function test_acquired_details_must_match_the_exact_registered_identity(string $field): void
    {
        $payee = $this->payee('HK', 'JPY', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee, static fn ($stage, $body) => $stage === 'details'
            ? Http::response([...$body, $field => 'different-identity']) : null);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_customer_scope_unavailable']);
        $this->assertSame(1, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public static function invalidOriginalRegistration(): array
    { return [['receiving_payload'], ['request_hash'], ['response_hash'], ['beneficiary_identity'], ['missing_credential']]; }

    #[DataProvider('invalidOriginalRegistration')]
    public function test_acquisition_requires_intact_original_registration_and_credentials(string $case): void
    {
        $payee = $this->payee('HK', 'AUD', 'SWIFT', registrationEcho: $case === 'beneficiary_identity' ? ['beneficiaryHashId' => 'wrong-beneficiary'] : []);
        $this->fakeBeneficiaryDetails($payee);
        if ($case === 'receiving_payload') $payee->update(['account_number' => '9999999999']);
        if (in_array($case, ['request_hash', 'response_hash'], true)) {
            $exchange = ApiRequestLog::query()->where('operation', 'beneficiary_create')->sole()->niumExchangeEvidence;
            $exchange->update([$case === 'request_hash' ? 'request_body_sha256' : 'response_body_sha256' => str_repeat('0', 64)]);
        }
        if ($case === 'missing_credential') config()->set('services.nium.auth.header_value', '');
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('payment_authorized', false);
        Http::assertNothingSent();
    }

    public function test_a_changed_credential_cannot_reuse_previously_acquired_evidence(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        $before = $this->evidenceReads('dynamic_beneficiary_binding_schema');
        config()->set('services.nium.auth.header_value', 'wrong-fixture-key');
        $this->fakeBeneficiaryDetails($payee, static fn ($stage, $body, $request) => $stage === 'schema'
            && $request->hasHeader('x-api-key', 'wrong-fixture-key') ? Http::response([], 401) : null);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_customer_scope_unavailable']);
        $this->assertSame($before + 1, $this->evidenceReads('dynamic_beneficiary_binding_schema'));
    }

    public static function corruptedBeneficiaryEvidence(): array { return [['seal'], ['response_hash']]; }

    #[DataProvider('corruptedBeneficiaryEvidence')]
    public function test_corrupted_cached_evidence_is_rejected_without_refresh(string $case): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        [$key, $snapshot] = $this->beneficiaryCache();
        $snapshot['response_sha256'] = str_repeat('0', 64);
        Cache::store('database')->put($key, $case === 'seal' ? 'invalid-sealed-test-record'
            : Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), now()->addMinute());
        $requests = Http::recorded()->count();
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_customer_scope_unavailable']);
        $this->assertSame($requests, Http::recorded()->count());
    }

    public function test_schema_validation_must_pass_before_details_acquisition(): void
    {
        $payee = $this->payee('HK', 'JPY', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee, static fn ($stage, $body) => $stage === 'schema' ? Http::response([
            ...$body, 'properties' => [...$body['properties'], 'beneficiaryAccountNumber' => ['type' => 'string', 'pattern' => '^NEVER$']],
        ]) : null);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE');
        $this->assertSame(1, $this->evidenceReads('dynamic_beneficiary_binding_schema'));
        $this->assertSame(0, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public static function providerEvidenceFailures(): array
    { return [['schema', 403, 1], ['details', 403, 1], ['schema', 503, 3], ['details', 503, 3]]; }

    #[DataProvider('providerEvidenceFailures')]
    public function test_provider_failures_keep_existing_get_retry_limits_and_block_readiness(string $failedStage, int $status, int $attempts): void
    {
        $this->evidenceClock(); // Deterministic retry backoff, no real sleeping.
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee, static fn ($stage) => $stage === $failedStage ? Http::response([], $status) : null);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['dynamic_registered_account_customer_scope_unavailable']);
        $operation = $failedStage === 'schema' ? 'dynamic_beneficiary_binding_schema' : 'dynamic_beneficiary_details';
        $this->assertSame($attempts, $this->evidenceReads($operation));
        if ($failedStage === 'schema') $this->assertSame(0, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public function test_active_negative_cache_prevents_repeated_gets_until_its_existing_expiry(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $failed = true;
        $this->fakeBeneficiaryDetails($payee, static function ($stage) use (&$failed) {
            return $stage === 'details' && $failed ? Http::response([], 403) : null;
        });
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE');
        [, $negative] = $this->beneficiaryCache();
        $this->assertTrue($negative['error']);
        $requests = Http::recorded()->count();
        $failed = false;
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE');
        $this->assertSame($requests, Http::recorded()->count());
        $this->travel(DynamicEvidenceValidityPolicy::NEGATIVE_SECONDS + 1)->seconds();
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        $this->assertSame(2, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public function test_refresh_contention_waits_within_the_existing_lease_budget_without_gets(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        [$key] = $this->beneficiaryCache();
        Cache::store('database')->forget($key);
        $lease = Cache::store('database')->lock($key.':refresh', DynamicEvidenceValidityPolicy::REFRESH_LEASE_SECONDS);
        $this->assertTrue($lease->get());
        $clock = $this->evidenceClock();
        $requests = Http::recorded()->count();
        try {
            $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE');
            $this->assertSame($requests, Http::recorded()->count());
            $this->assertSame(DynamicEvidenceValidityPolicy::REFRESH_WAIT_MS, $clock->milliseconds);
            $this->assertNull(Cache::store('database')->get($key));
            $this->assertTrue($lease->isOwnedByCurrentProcess());
        } finally { $lease->release(); }
    }

    public function test_one_acquisition_deadline_covers_both_schema_and_details(): void
    {
        $clock = $this->evidenceClock();
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee, static function ($stage) use ($clock) {
            if ($stage === 'schema') $clock->milliseconds += DynamicEvidenceValidityPolicy::ACQUISITION_SECONDS * 1000;
            return null;
        });
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE');
        $this->assertSame(1, $this->evidenceReads('dynamic_beneficiary_binding_schema'));
        $this->assertSame(0, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public static function acquisitionScopeMutations(): array
    { return [['receiving'], ['customer'], ['credential'], ['late_receiving'], ['late_registration'], ['late_wallet'], ['late_owner'], ['late_admission']]; }

    #[DataProvider('acquisitionScopeMutations')]
    public function test_scope_changes_during_or_after_acquisition_cannot_return_readiness(string $case): void
    {
        if ($case === 'late_admission') {
            config()->set(['services.nium.base_url' => 'https://gateway.nium.com', 'cache.default' => 'database']);
            DynamicProductionAdmissionMode::change('GENERAL', 'bf37-evidence-mutation-fixture');
        }
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $expected = $this->financialState();
        $mutated = false;
        $this->fakeBeneficiaryDetails($payee, function ($stage, $body, $request) use ($case, $payee, &$expected, &$mutated) {
            $late = str_starts_with($case, 'late_');
            if (! $mutated && ($late ? $stage === 'other' && str_contains($request->url(), '/api/v3/') : $stage === 'schema')) {
                $mutated = true;
                OwnerFirst::users([$this->owner->id], function () use ($case, $payee) {
                    match ($case) {
                        'receiving', 'late_receiving' => $payee->update(['account_number' => '9999999999']),
                        'customer' => $this->account->update(['external_customer_id' => 'changed-customer']),
                        'late_wallet' => $this->wallet->update(['external_account_id' => 'changed-wallet']),
                        'late_owner' => $this->owner->update(['status' => 'blocked']),
                        'credential' => config()->set('services.nium.auth.header_value', 'changed-key'),
                        'late_registration' => ApiRequestLog::query()->where('operation', 'beneficiary_create')->sole()
                            ->niumExchangeEvidence->update(['response_body_sha256' => str_repeat('0', 64)]),
                        'late_admission' => null,
                    };
                });
                if ($case === 'late_admission') {
                    DynamicProductionAdmissionMode::change('CONTROLLED', 'bf37-evidence-mode-change-fixture');
                    config()->set('nium_dynamic_payouts.production_admission_mode', 'CONTROLLED');
                }
                // Attribute the deliberate concurrent fixture edit, never a resolver write.
                $expected = $this->financialState();
            }
            return null;
        });
        $this->getJson('/api/user/users/'.$this->owner->id.'/nium/payment-flow?beneficiary_id='.$payee->id)
            ->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('payment_authorized', false)
            ->assertJsonPath('confirmable', false)->assertJsonPath('execution_ready', false);
        $this->assertTrue($mutated, 'The fixture must reach the intended provider acquisition boundary.');
        $this->assertSame($expected, $this->financialState());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_default_admission_and_locked_registration_readers_do_not_refresh_missing_evidence(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $before = $this->financialState();
        foreach ([false, true] as $locked) {
            $read = function () use ($payee) {
                $binding = app(NiumDynamicPayoutQuoteService::class)->admissionLocalBinding($this->owner, $payee, $this->wallet);
                $result = app(DynamicRegisteredAccountEvidence::class)->inspect($payee, $this->account, $binding);
                $this->assertSame(['dynamic_registered_account_customer_scope_unavailable'], $result['reason_codes']);
            };
            if ($locked) OwnerFirst::users([$this->owner->id], $read); else $read();
        }
        Http::assertNothingSent();
        $this->assertSame($before, $this->financialState());
    }

    public function test_retained_validation_uses_original_evidence_without_refresh_even_when_shared_cache_is_missing(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        [$key, $snapshot] = $this->beneficiaryCache();
        $binding = app(NiumDynamicPayoutQuoteService::class)->admissionLocalBinding($this->owner, $payee, $this->wallet);
        Cache::store('database')->forget($key);
        $requests = Http::recorded()->count();
        OwnerFirst::users([$this->owner->id], function () use ($payee, $binding, $snapshot) {
            $valid = app(DynamicRegisteredAccountEvidence::class)->inspect($payee, $this->account, $binding, retainedDetails: $snapshot);
            $this->assertSame([], $valid['reason_codes']);
            $this->assertTrue($valid['customer_scope_confirmed']);
        });
        $this->travel(DynamicEvidenceValidityPolicy::ACQUISITION_SECONDS + 1)->seconds();
        OwnerFirst::users([$this->owner->id], function () use ($payee, $binding, $snapshot) {
            $expired = app(DynamicRegisteredAccountEvidence::class)->inspect($payee, $this->account, $binding, retainedDetails: $snapshot);
            $this->assertSame(['dynamic_registered_account_customer_scope_unavailable'], $expired['reason_codes']);
        });
        $this->assertSame($requests, Http::recorded()->count());
        $this->assertNull(Cache::store('database')->get($key));
    }

    public static function preparationTransactionKinds(): array { return [['owner'], ['transaction']]; }

    #[DataProvider('preparationTransactionKinds')]
    public function test_preparation_acquisition_is_refused_in_financial_transactions_before_any_get(string $kind): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $budget = DynamicAcquisitionBudget::start();
        $this->expectException(OwnerLockContractViolation::class);
        try {
            $acquire = function () use ($payee, $budget) {
                app(NiumDynamicPayoutQuoteService::class)->preparationLocalBinding($this->owner, $payee, $this->wallet, $budget);
            };
            if ($kind === 'owner') OwnerFirst::users([$this->owner->id], $acquire); else DB::transaction($acquire);
        } finally { Http::assertNothingSent(); }
    }

    public function test_an_explicit_valid_customer_echo_does_not_need_details_acquisition(): void
    {
        $payee = $this->payee('HK', 'EUR', 'SWIFT');
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        $this->assertSame(0, $this->evidenceReads('dynamic_beneficiary_binding_schema'));
        $this->assertSame(0, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public function test_production_general_resolver_acquires_missing_evidence_without_creating_authority(): void
    {
        config()->set(['services.nium.base_url' => 'https://gateway.nium.com', 'cache.default' => 'database']);
        DynamicProductionAdmissionMode::change('GENERAL', 'bf37-evidence-general-fixture');
        $payee = $this->payee('HK', 'EUR', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        $this->assertSame(1, $this->evidenceReads('dynamic_beneficiary_details'));
    }

    public function test_evidence_acquisition_remains_eligible_with_an_authenticated_terminal_payment_and_standard_holds(): void
    {
        $this->wallet->update(['ledger_balance' => '110437', 'available_balance' => '110437',
            'raw_data' => ['provider_available_balance' => '200000']]);
        $this->mockRecoveryTransport();
        $settled = $this->dynamicGraph();
        $this->reconcileNow($settled);
        foreach (['51000', '55000', '1000'] as $amount) $this->standardHold($amount);
        $this->assertNull($settled->outbox()->firstOrFail()->exception_code);
        $payee = $this->payee('HK', 'JPY', 'SWIFT', registrationEcho: []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), 'SWIFT');
        $this->assertSame('107000.00000000', $this->wallet->fresh()->reserved_balance);
        $this->assertSame(1, DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $settled->id)->count());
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

    private function authorizePopulation(Beneficiary $payee): void
    {
        $this->authorizeBh($payee);
        $approval = config('nium_standard_usd_swift.authorization');
        $approval['schema_version'] = 3;
        $approval['mode'] = 'PERMANENT_POPULATION';
        $approval['scope'] = app(NiumStandardUsdSwiftAdmission::class)->genericBusinessScope($payee);
        $approval['reference'] = 'SYNTHETIC-BF38-population';
        config()->set(['nium_standard_usd_swift.population_enabled' => true,
            'nium_standard_usd_swift.population_authorization' => $approval]);
    }

    public static function genericStandardTuples(): array
    { return [['HK', 'HK'], ['HK', 'BH'], ['HK', 'SG'], ['DE', 'NZ']]; }

    #[DataProvider('genericStandardTuples')]
    public function test_generic_standard_resolution_uses_actual_beneficiary_and_bank_countries(string $company, string $bank): void
    {
        $payee = $this->payee($company, 'USD', 'SWIFT', $bank);
        $this->authorizePopulation($payee);
        $this->resolution($payee)->assertOk()->assertJsonPath('destination_country', $bank)
            ->assertJsonPath('pipeline', 'STANDARD')->assertJsonPath('readiness', 'CUSTOMER_SUBMIT_REQUIRED')
            ->assertJsonPath('balance_id', $this->wallet->id)->assertJsonPath('provider_account_id', $this->account->id)
            ->assertJsonPath('independent_admin_approval_required', true)->assertJsonPath('payment_authorized', false)
            ->assertJsonMissingPath('endpoints.quote');
        $projection = app(NiumStandardUsdSwiftAdmission::class)->projection($payee);
        $this->assertTrue($projection['allowed']);
        $this->assertSame($company, $projection['company_country']);
        $this->assertSame($bank, $projection['destination_country']);
        $this->assertSame('PERMANENT_POPULATION', $projection['authorization_mode']);
    }

    public function test_sg_incident_is_unavailable_under_the_existing_exact_bh_permission_but_keeps_wallet_binding(): void
    {
        $payee = $this->payee('HK', 'USD', 'SWIFT', 'SG');
        $this->authorizeBh($payee);
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_payment_admission_unavailable'])
            ->assertJsonPath('balance_id', $this->wallet->id)->assertJsonPath('provider_account_id', $this->account->id);
        Http::assertNothingSent();
    }

    public static function incompatibleProviderCapabilities(): array { return [['missing'], ['contradictory']]; }

    #[DataProvider('incompatibleProviderCapabilities')]
    public function test_generic_standard_rejects_missing_or_contradictory_customer_support(string $case): void
    {
        $payee = $this->payee('HK', 'USD', 'SWIFT', 'SG');
        $this->authorizePopulation($payee);
        $this->beneficiaryEvidenceResponse = function ($request) use ($case) {
            if (str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['data' => $case === 'missing' ? [] : [[
                    'destination_country' => ['SG'], 'destination_currency' => 'USD', 'payout_method' => 'SWIFT',
                    'routing_code_type' => 'SWIFT', 'ignoreLookup' => true]]]);
            }
            return null;
        };
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_payment_admission_unavailable']);
    }

    public function test_generic_standard_rejects_conflicting_client_rows_without_row_order_precedence(): void
    {
        $payee = $this->payee('HK', 'USD', 'SWIFT', 'SG');
        $this->authorizePopulation($payee);
        $this->beneficiaryEvidenceResponse = static function ($request) {
            if (! str_contains($request->url(), '/api/v3/') || ! str_contains($request->url(), '/supportedCorridors')) return null;
            $row = ['destinationCountry' => 'SG', 'destinationCurrency' => 'USD', 'payoutMethod' => 'SWIFT',
                'beneficiaryAccountType' => 'CORPORATE', 'customerType' => 'CORPORATE', 'customerCountry' => 'HK', 'routingCodeType' => ['SWIFT']];
            return Http::response(['content' => [$row, [...$row, 'ignoreLookup' => true]], 'number' => 0, 'totalPages' => 1, 'totalElements' => 2]);
        };
        $this->resolution($payee)->assertOk()->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_payment_admission_unavailable']);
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

    public function test_sgd_auto_uses_existing_dynamic_admission_without_changing_controls(): void
    {
        $payee = $this->payee('SG', 'SGD', 'LOCAL');
        $before = [config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')];
        $this->assertVerifiedPreparation($this->resolution($payee), 'LOCAL');
        $this->assertSame($before, [config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')]);
    }

    public function test_sgd_explicit_dynamic_selection_remains_valid(): void
    {
        $this->assertVerifiedPreparation($this->resolution($this->payee('SG', 'SGD', 'LOCAL'), ['pipeline' => 'DYNAMIC_VERIFIED']), 'LOCAL');
    }

    public function test_fresh_sgd_explicit_standard_is_unavailable_without_overriding_the_selection(): void
    {
        $this->resolution($this->payee('SG', 'SGD', 'LOCAL'), ['pipeline' => 'STANDARD'])->assertOk()
            ->assertJsonPath('pipeline', 'UNSUPPORTED')->assertJsonPath('readiness', 'UNAVAILABLE')
            ->assertJsonPath('reason_codes', ['standard_currency_or_corridor_unsupported'])
            ->assertJsonPath('next_action', 'NONE')->assertJsonPath('payment_authorized', false)
            ->assertJsonPath('endpoints', []);
        Http::assertNothingSent();
    }

    public static function unavailableSgdEvidence(): array
    {
        return [['registration_missing'], ['registration_changed'], ['dispatch_disabled'], ['client_corridor_unsupported'],
            ['customer_corridor_unsupported']];
    }

    #[DataProvider('unavailableSgdEvidence')]
    public function test_sgd_auto_never_falls_back_to_legacy_when_dynamic_evidence_is_unavailable(string $case): void
    {
        $payee = $this->payee('SG', 'SGD', 'LOCAL');
        if ($case === 'registration_missing') ApiRequestLog::query()->where('operation', 'beneficiary_create')->update(['is_success' => false]);
        if ($case === 'registration_changed') $payee->update(['account_number' => '9999999999']);
        if ($case === 'dispatch_disabled') config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', false);
        if (in_array($case, ['client_corridor_unsupported', 'customer_corridor_unsupported'], true)) {
            $this->beneficiaryEvidenceResponse = static function ($request) use ($case) {
                if (! str_contains($request->url(), '/supportedCorridors')) return null;
                if ($case === 'client_corridor_unsupported' && str_contains($request->url(), '/api/v3/')) {
                    return Http::response(['content' => [], 'number' => 0, 'totalPages' => 0, 'totalElements' => 0]);
                }
                if ($case === 'customer_corridor_unsupported' && str_contains($request->url(), '/api/v1/')) {
                    return Http::response(['data' => []]);
                }
                return null;
            };
        }
        $this->resolution($payee)->assertOk()->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')
            ->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('next_action', 'NONE')
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('endpoints', []);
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
        foreach (['AUTO', 'STANDARD'] as $preference) {
            $this->resolution($payee, ['client_reference' => 'bf37-saved', 'pipeline' => $preference])->assertOk()
                ->assertJsonPath('pipeline', 'STANDARD_SGD_LOCAL')->assertJsonPath('readiness', 'EXISTING_TRANSFER')
                ->assertJsonPath('transfer_id', $transfer->id)->assertJsonPath('next_action', 'VIEW_TRANSFER')
                ->assertJsonMissingPath('endpoints.create')->assertJsonMissingPath('endpoints.quote');
        }
        Http::assertNothingSent();
    }

    public function test_sgd_dynamic_pending_and_committed_confirmation_recovery_precedes_fresh_selection(): void
    {
        $payee = $this->payee('SG', 'SGD', 'LOCAL');
        $this->fakeCountryFinancialEvidence($payee);
        $payments = app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class);
        $input = ['provider_account_id' => $this->account->id, 'balance_id' => $this->wallet->id,
            'beneficiary_id' => $payee->id, 'destination_country' => 'SG', 'destination_currency' => 'SGD',
            'payout_rail' => 'LOCAL', 'amount_mode' => 'SOURCE_AMOUNT', 'entered_amount' => '10'];
        $instruction = new \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction('SUPP', 'BUSINESS', 'Recovery fixture');
        $quote = $payments->quote($this->owner, $input, $instruction);
        $this->assertSame('VERIFIED', $quote['status']);
        $review = $payments->review($this->owner, [...$input, 'authority_id' => $quote['authority_id'],
            'authority_fingerprint' => $quote['authority_fingerprint']], $instruction);
        $this->assertSame('REVIEWED', $review['status']);
        $reference = 'bf3904-'.\Illuminate\Support\Str::uuid();
        $confirmation = [...$input, 'instruction' => ['purpose_code' => 'SUPP', 'source_of_funds' => 'BUSINESS', 'comment' => 'Recovery fixture'],
            'authority_id' => $review['authority_id'], 'authority_fingerprint' => $review['authority_fingerprint'],
            'review_fingerprint' => $review['review_fingerprint'], 'accepted' => true, 'client_reference' => $reference];
        $attempts = app(\App\Services\Nium\DynamicConfirmation\DynamicConfirmationAttemptService::class);
        $this->assertSame('PENDING', $attempts->begin($this->owner, $confirmation)['outcome']);
        $this->assertDatabaseCount('nium_dynamic_intents', 0);

        foreach ([false, true] as $committed) {
            if ($committed) {
                $execution = app(\App\Services\Nium\DynamicConfirmation\DynamicFinancialExecutionV2Service::class);
                $consent = $execution->consent($this->owner, $review['authority_id'], $review['authority_fingerprint'], $reference);
                config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', false);
                $execution->confirm($this->owner, $consent, $review['authority_fingerprint'], $reference);
                $this->assertSame('COMMITTED', $attempts->outcome($this->owner, $reference)['outcome']);
                $this->assertDatabaseCount('nium_dynamic_intents', 1);
            }
            $before = $this->financialState();
            $requests = Http::recorded()->count();
            foreach (['AUTO', 'STANDARD', 'DYNAMIC_VERIFIED'] as $preference) {
                $this->getJson('/api/user/users/'.$this->owner->id.'/nium/payment-flow?'.http_build_query([
                    'beneficiary_id' => $payee->id, 'client_reference' => $reference, 'pipeline' => $preference,
                ]))->assertOk()->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')
                    ->assertJsonPath('readiness', 'CONFIRMATION_OUTCOME_REQUIRED')
                    ->assertJsonPath('next_action', 'GET_CONFIRMATION_OUTCOME')
                    ->assertJsonPath('endpoints.confirmation_outcome.query.client_reference', $reference)
                    ->assertJsonMissingPath('endpoints.create')->assertJsonMissingPath('endpoints.quote');
            }
            $this->assertSame($before, $this->financialState());
            $this->assertSame($requests, Http::recorded()->count());
        }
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

    public static function countryMappings(): array
    {
        return [
            'same-local' => ['GB', 'GB', 'GBP', 'LOCAL'],
            'same-swift' => ['JP', 'JP', 'JPY', 'SWIFT'],
            'hk-sg-local' => ['HK', 'SG', 'SGD', 'LOCAL'],
            'hk-sg-swift' => ['HK', 'SG', 'SGD', 'SWIFT'],
            'hk-de-local' => ['HK', 'DE', 'EUR', 'LOCAL'],
            'hk-nz-swift' => ['HK', 'NZ', 'NZD', 'SWIFT'],
            'de-au-local' => ['DE', 'AU', 'AUD', 'LOCAL'],
        ];
    }

    #[DataProvider('countryMappings')]
    public function test_provider_fixture_countries_use_one_dynamic_preparation_contract(string $residence, string $bank, string $currency, string $rail): void
    {
        $payee = $this->payee($residence, $currency, $rail, $bank);
        $this->assertVerifiedPreparation($this->resolution($payee, ['pipeline' => 'DYNAMIC_VERIFIED']), $rail);
        $scope = app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class)->admissionScope($this->owner, [
            'beneficiary_id' => $payee->id, 'balance_id' => $this->wallet->id, 'provider_account_id' => $this->account->id,
            'destination_country' => $bank, 'destination_currency' => $currency, 'payout_rail' => $rail]);
        $binding = app(NiumDynamicPayoutQuoteService::class)->admissionLocalBinding($this->owner, $payee, $this->wallet);
        foreach ([$scope, $binding] as $bound) {
            $this->assertSame(2, $bound['country_binding_version']);
            $this->assertSame($residence, $bound['beneficiary_country']);
            $this->assertSame($bank, $bound['bank_country']);
            $this->assertSame($bank, $bound['destination_country']);
        }
        $registration = app(NiumBeneficiaryService::class)->receivingAccountBinding($payee);
        $this->assertSame($residence, $registration['beneficiaryCountryCode']);
        $this->assertSame($bank, $registration['destinationCountry']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v3/')
            && $request['destinationCountry'] === $bank && $request['destinationCurrency'] === $currency);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/validationSchemas')
            && $request['destinationCountry'] === $bank);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    #[DataProvider('dynamicRails')]
    public function test_split_country_details_fallback_queries_the_bank_schema(string $rail): void
    {
        $payee = $this->payee('HK', 'EUR', $rail, 'DE', []);
        $this->fakeBeneficiaryDetails($payee);
        $this->assertVerifiedPreparation($this->resolution($payee), $rail);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/validationSchemas') && $request['destinationCountry'] === 'DE');
        $this->assertSame(0, DB::table('nium_dynamic_verified_authorities')->count());
    }

    #[DataProvider('missingSplitCapabilities')]
    public function test_split_country_does_not_override_missing_client_or_customer_support(string $missing, string $reason): void
    {
        $this->beneficiaryEvidenceResponse = function ($request) use ($missing) {
            if ($missing === 'client' && str_contains($request->url(), '/api/v3/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['content' => [], 'number' => 0, 'totalPages' => 0, 'totalElements' => 0]);
            }
            if ($missing === 'customer' && str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['data' => []]);
            }
            return null;
        };
        $this->resolution($this->payee('HK', 'EUR', 'LOCAL', 'DE'))->assertOk()
            ->assertJsonPath('readiness', 'UNAVAILABLE')->assertJsonPath('reason_codes', [$reason])
            ->assertJsonMissingPath('endpoints.quote');
    }

    public static function missingSplitCapabilities(): array
    {
        return [['client', 'beneficiary_corridor_unsupported'], ['customer', 'beneficiary_corridor_unsupported']];
    }

    public function test_country_aware_candidate_snapshot_is_retained_and_replayed_without_profile_reinterpretation(): void
    {
        $payee = $this->payee('HK', 'EUR', 'LOCAL', 'DE');
        $scope = app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class)->admissionScope($this->owner, [
            'beneficiary_id' => $payee->id, 'balance_id' => $this->wallet->id, 'provider_account_id' => $this->account->id,
            'destination_country' => 'DE', 'destination_currency' => 'EUR', 'payout_rail' => 'LOCAL']);
        $snapshot = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialSnapshotV2::unknown($scope,
            \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutAmountMode::Source, '10', str_repeat('a', 64),
            ['USD' => 2, 'EUR' => 2], [], now()->toDateTimeImmutable());
        $store = app(\App\Services\Nium\DynamicConfirmation\DynamicFinancialSnapshotStore::class);
        $reference = 'country-candidate-'.\Illuminate\Support\Str::uuid();
        $saved = $store->retain($this->owner, $reference, $snapshot);
        $payee->update(['country_code' => 'US', 'bank_country_code' => 'CA']);
        $this->assertSame($saved->id, $store->retain($this->owner, $reference, $snapshot)->id);
        $this->assertSame($snapshot->fingerprint(), $store->read($this->owner, $saved->id)->financialSnapshot()->fingerprint());
        $this->assertSame(0, DB::table('nium_dynamic_intents')->count());
        Http::assertNothingSent();
    }

    public static function invalidDatabaseCountries(): array
    {
        return [['partial'], ['unknown_version'], ['string_version'], ['destination_mismatch']];
    }

    #[DataProvider('invalidDatabaseCountries')]
    public function test_database_candidate_validator_rejects_invalid_country_extensions(string $change): void
    {
        $payee = $this->payee('HK', 'EUR', 'LOCAL', 'DE');
        $scope = app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class)->admissionScope($this->owner, [
            'beneficiary_id' => $payee->id, 'balance_id' => $this->wallet->id, 'provider_account_id' => $this->account->id,
            'destination_country' => 'DE', 'destination_currency' => 'EUR', 'payout_rail' => 'LOCAL']);
        $snapshot = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialSnapshotV2::unknown($scope,
            \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutAmountMode::Source, '10', str_repeat('a', 64),
            ['USD' => 2, 'EUR' => 2], [], now()->toDateTimeImmutable())->snapshot();
        // Direct insertion deliberately bypasses the PHP parser to exercise the database boundary.
        if ($change === 'partial') unset($snapshot['terms']['scope']['bank_country']);
        elseif ($change === 'unknown_version') $snapshot['terms']['scope']['country_binding_version'] = 99;
        elseif ($change === 'string_version') $snapshot['terms']['scope']['country_binding_version'] = '2';
        else $snapshot['terms']['scope']['destination_country'] = 'HK';
        try {
            DB::transaction(function () use ($scope, $snapshot): void {
                DB::table('nium_dynamic_financial_snapshots')->insert(['id' => (string) \Illuminate\Support\Str::uuid(),
                    'user_id' => $this->owner->id, 'provider_id' => $this->provider->id, 'provider_account_id' => $this->account->id,
                    'balance_id' => $this->wallet->id, 'beneficiary_id' => $scope['beneficiary_id'],
                    'reference_sha256' => hash('sha256', (string) \Illuminate\Support\Str::uuid()),
                    'fingerprint' => \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::hash($snapshot),
                    'schema_version' => $snapshot['version'], 'state' => $snapshot['state'],
                    'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'financial_valid_until' => null, 'created_at' => now()]);
            });
            $this->fail('Database admitted an invalid country binding.');
        } catch (\Illuminate\Database\QueryException $failure) {
            $this->assertStringContainsString('Invalid Dynamic V2 country binding', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('nium_dynamic_financial_snapshots')->count());
        Http::assertNothingSent();
    }

    /** Exact authenticated fake endpoints through the real Nium evidence source, not a replacement authority. */
    private function fakeCountryFinancialEvidence(Beneficiary $payee, ?string $unsupported = null): void
    {
        $this->financialFixtureEnabled = true;
        config()->set(['services.nium.quote_endpoint' => '/api/v1/client/{clientHashId}/quotes',
            'services.nium.wallet_balance_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}']);
        $this->beneficiaryEvidenceResponse = function ($request) use ($payee, $unsupported) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($unsupported === 'client' && str_contains($path, '/api/v3/') && str_ends_with($path, '/supportedCorridors')) {
                return Http::response(['content' => [], 'number' => 0, 'totalPages' => 0, 'totalElements' => 0]);
            }
            if ($unsupported === 'customer' && str_contains($path, '/api/v1/') && str_ends_with($path, '/supportedCorridors')) {
                return Http::response(['data' => []]);
            }
            if (str_ends_with($path, '/fees')) {
                $this->assertSame('GET', $request->method());
                return Http::response('[{"default":true,"segment":"Synthetic","status":"Active","fees":[{"authCurrency":"USD","feeCurrency":null,"feeName":"FX_MARKUP","feeValue":0.5,"fixed":false,"slabFrom":0,"slabTo":1000000,"thresholdFeeValue":0,"status":"Active","transactionCurrency":"ANY"}]}]', 200, ['Content-Type' => 'application/json']);
            }
            if (str_ends_with($path, '/quotes')) {
                $this->assertSame('POST', $request->method());
                $this->assertSame($payee->currency, $request['destinationCurrencyCode']);
                $this->assertSame($this->account->external_customer_id, $request['customerHashId']);
                return Http::response(['id' => 'country-quote-'.$payee->id, 'quoteType' => 'payout',
                    'customerHashId' => $this->account->external_customer_id, 'sourceCurrencyCode' => 'USD',
                    'destinationCurrencyCode' => $payee->currency, 'conversionSchedule' => 'immediate',
                    'executionType' => 'at_conversion_time', 'quoteIntent' => 'EXECUTABLE', 'lockPeriod' => '5_mins',
                    'sourceAmount' => 10, 'destinationAmount' => 20, 'netExchangeRate' => 2,
                    'expiryTime' => now()->addMinutes(5)->toISOString()]);
            }
            if (str_ends_with($path, '/payout/schema')) {
                $this->assertSame('GET', $request->method());
                $this->assertSame($payee->destinationCountry(), $request['destinationCountry']);
                $this->assertSame($payee->payout_method, $request['payoutMethod']);
                return Http::response(['$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'object',
                    'properties' => ['payout.sourceCurrency' => ['type' => 'string', 'const' => 'USD'],
                        'payout.sourceAmount' => ['type' => 'number', 'minimum' => 1, 'maximum' => 10000, 'maximumDecimals' => 2],
                        'payout.destinationAmount' => ['type' => 'number', 'minimum' => 1, 'maximum' => 10000, 'maximumDecimals' => 2]],
                    'required' => ['payout.sourceCurrency', 'payout.sourceAmount']]);
            }
            if (str_ends_with($path, '/remittance/validate')) {
                $this->assertSame('POST', $request->method());
                $this->assertSame($payee->external_beneficiary_id, $request['beneficiary']['id']);
                return Http::response(['valid' => true, 'issues' => null]);
            }
            if (str_ends_with($path, '/wallet/'.$this->account->external_account_id)) {
                $this->assertSame('GET', $request->method());
                return Http::response([['currency' => 'USD', 'balance' => '1000', 'withHoldingBalance' => '0']]);
            }
            if (str_ends_with($path, '/remittance')) {
                $this->assertSame('POST', $request->method());
                $this->assertSame($payee->external_beneficiary_id, $request['beneficiary']['id']);
                return Http::response(['systemReferenceNumber' => 'COUNTRYRT'.$payee->id]);
            }
            if (str_ends_with($path, '/transactions')) {
                $this->assertSame('GET', $request->method());
                $intent = \App\Models\NiumDynamicIntent::query()->where('beneficiary_id', $payee->id)->sole();
                $outbox = $intent->outbox()->sole();
                return Http::response(['totalPages' => '1', 'totalElements' => '1', 'content' => [[
                    'clientHashId' => 'bf37-flow-client', 'customerHashId' => $intent->customer,
                    'walletHashId' => $intent->source_wallet, 'authCode' => 'COUNTRYAUTH'.$payee->id,
                    'systemReferenceNumber' => $outbox->provider_reference, 'externalId' => $outbox->operation_key,
                    'transactionType' => 'Remittance_Debit', 'labels' => ['beneficiaryId' => $payee->external_beneficiary_id],
                    'debit' => true, 'status' => 'PAID', 'settlementStatus' => 'Settled', 'billingCurrencyCode' => 'USD',
                    'billingAmount' => '10', 'transactionCurrencyCode' => $payee->currency, 'transactionAmount' => '20',
                ]]]);
            }
            return null;
        };
    }

    #[DataProvider('countryMappings')]
    public function test_real_country_evidence_quote_review_confirm_dispatch_and_recovery(string $residence, string $bank, string $currency, string $rail): void
    {
        $payee = $this->payee($residence, $currency, $rail, $bank);
        $this->fakeCountryFinancialEvidence($payee);
        $app = app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class);
        $input = ['provider_account_id' => $this->account->id, 'balance_id' => $this->wallet->id,
            'beneficiary_id' => $payee->id, 'destination_country' => $bank, 'destination_currency' => $currency,
            'payout_rail' => $rail, 'amount_mode' => 'SOURCE_AMOUNT', 'entered_amount' => '10'];
        $instruction = new \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction('SUPP', 'BUSINESS', 'Country binding fixture');
        $quote = $app->quote($this->owner, $input, $instruction);
        $this->assertSame('VERIFIED', $quote['status']);
        $this->assertSame($residence, $quote['beneficiary_country']);
        $this->assertSame($bank, $quote['bank_country']);
        $review = $app->review($this->owner, [...$input, 'authority_id' => $quote['authority_id'],
            'authority_fingerprint' => $quote['authority_fingerprint']], $instruction);
        $this->assertSame('REVIEWED', $review['status']);
        $execution = app(\App\Services\Nium\DynamicConfirmation\DynamicFinancialExecutionV2Service::class);
        $reference = 'country-'.\Illuminate\Support\Str::uuid();
        $consent = $execution->consent($this->owner, $review['authority_id'], $review['authority_fingerprint'], $reference);
        // Keep financial commit separate from the explicit fake dispatch below.
        config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', false);
        try { $intent = $execution->confirm($this->owner, $consent, $review['authority_fingerprint'], $reference); }
        finally { config()->set('nium_dynamic_confirmation.automatic_dispatch_enabled', true); }
        // Historical/internal confirmed intents can exist without an attempt row.
        $this->assertDatabaseCount('nium_dynamic_confirmation_attempts', 0);
        $beforeRecovery = $this->financialState();
        $requestsBeforeRecovery = Http::recorded()->count();
        $this->getJson('/api/user/users/'.$this->owner->id.'/nium/payment-flow?'.http_build_query([
            'beneficiary_id' => $payee->id, 'client_reference' => $reference, 'pipeline' => 'STANDARD',
        ]))->assertOk()->assertJsonPath('pipeline', 'DYNAMIC_VERIFIED')
            ->assertJsonPath('readiness', 'CONFIRMATION_OUTCOME_REQUIRED')
            ->assertJsonPath('next_action', 'GET_CONFIRMATION_OUTCOME')
            ->assertJsonMissingPath('endpoints.create')->assertJsonMissingPath('endpoints.quote');
        $this->assertSame($beforeRecovery, $this->financialState());
        $this->assertSame($requestsBeforeRecovery, Http::recorded()->count());
        $scope = \App\Services\Nium\DynamicConfirmation\DynamicFinancialExecutionV2Request::scope($intent);
        $this->assertSame($residence, $scope['beneficiary_country']);
        $this->assertSame($bank, $scope['destination_country']);
        app(\App\Services\Nium\DynamicConfirmation\DynamicPayoutDispatcher::class)->dispatch($intent->financial_outbox_id);
        $this->assertSame(1, $intent->outbox()->sole()->attempts);
        $this->assertSame('COUNTRYRT'.$payee->id, $intent->outbox()->sole()->provider_reference);
        // Recovery reads the retained scope even after the mutable profile changes.
        $payee->update(['country_code' => 'US', 'bank_country_code' => 'CA']);
        $this->travel(6)->minutes();
        $this->reconcileNow($intent);
        $this->assertSame('settled', $intent->outbox()->sole()->financial_state);
        $this->reconcileNow($intent);
        $this->assertSame(1, \App\Models\LedgerEntry::query()->where('source_id', $intent->financial_reservation_id)->where('entry_type', 'debit')->count());
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/remittance')));
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/payout/schema') && $request['destinationCountry'] === $bank);
    }

    #[DataProvider('missingSplitCapabilities')]
    public function test_direct_quote_cannot_bypass_unsupported_provider_capabilities(string $missing, string $unusedReason): void
    {
        $payee = $this->payee('HK', 'EUR', 'LOCAL', 'DE');
        $this->fakeCountryFinancialEvidence($payee, $missing);
        try {
            app(\App\Services\Nium\DynamicConfirmation\DynamicVerifiedPaymentApplication::class)->quote($this->owner, [
                'provider_account_id' => $this->account->id, 'balance_id' => $this->wallet->id, 'beneficiary_id' => $payee->id,
                'destination_country' => 'DE', 'destination_currency' => 'EUR', 'payout_rail' => 'LOCAL',
                'amount_mode' => 'SOURCE_AMOUNT', 'entered_amount' => '10'],
                new \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction('SUPP', 'BUSINESS', 'Country refusal fixture'));
            $this->fail('Unsupported capabilities issued authority.');
        } catch (RuntimeException $failure) {
            $this->assertSame($missing === 'client' ? 'dynamic_client_corridor_not_listed' : 'dynamic_customer_corridor_not_permitted', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('nium_dynamic_verified_authorities')->count());
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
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
