<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\{Beneficiary, IntegrationProvider, User};
use App\Services\Nium\{NiumSgdLocalPayoutGate, NiumStandardUsdSwiftAdmission, NiumTransferPolicy};
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{Cache, DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Synthetic fixtures only. All HTTP is fake; financial dispatch is never invoked. */
final class NiumDynamicBeneficiaryOptionsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;
    private IntegrationProvider $provider;
    private array $customerRows;
    private bool $clientSupported = true;
    private bool $schemaAvailable = true;
    private string $clientBeneficiaryType = 'INDIVIDUAL';
    private string $clientCustomerCountry = 'HK';
    private bool $expireDuringSchema = false;
    private bool $inconsistentClientPaging = false;
    private ?\Closure $customerResponse = null;

    public function runDatabaseMigrations(): void
    {
        // Real transport persists evidence under OwnerFirst, even for a fake GET.
        // Reuse BF36's dedicated disposable PostgreSQL target without a test transaction.
        // Reset the whole schema: table-only cleanup leaves trigger functions behind,
        // and the append-only safety migrations deliberately prohibit down().
        $this->resetDisposablePostgresSchema();
        $this->beforeApplicationDestroyed(function (): void {
            $this->resetDisposablePostgresSchema();
        });
        $this->artisan('migrate:fresh', ['--database' => 'pgsql'])->assertExitCode(0);
    }

    private function resetDisposablePostgresSchema(): void
    {
        $connection = DB::connection();
        $socket = '/tmp/nium-bf36-pg.operator';
        if (! $this->app->environment('testing') || getenv('NIUM_BF36_PG_TESTS') !== '1'
            || $connection->getDriverName() !== 'pgsql'
            || $connection->getConfig('database') !== 'nium_bf36_test'
            || $connection->getConfig('username') !== 'bf36_test'
            || $connection->getConfig('host') !== $socket
            || (string) $connection->getConfig('port') !== '55483'
            || filled($connection->getConfig('url'))
            || $connection->getConfig('search_path') !== 'public'
            || $connection->getTablePrefix() !== ''
            || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('BF37.03 requires testing, explicit opt-in and the dedicated BF36 PostgreSQL database, role, socket and port.');
        }
        if ($connection->getPdo()->inTransaction()) {
            throw new RuntimeException('BF37.03 schema reset refuses an active PDO transaction.');
        }
        // Verify the actual write session before destructive SQL, as in the BF36 fixture.
        $identity = $connection->selectOne("SELECT current_database() AS database_name, current_user AS role_name,
            session_user AS session_role, current_setting('port') AS server_port,
            current_setting('unix_socket_directories') AS socket_directories,
            current_schemas(false)::text AS schemas", [], false);
        if ($identity->database_name !== 'nium_bf36_test' || $identity->role_name !== 'bf36_test'
            || $identity->session_role !== 'bf36_test' || $identity->server_port !== '55483'
            || $identity->socket_directories !== $socket
            || ! in_array($identity->schemas, ['{public}', '{}'], true)) {
            throw new RuntimeException('BF37.03 connected PostgreSQL identity does not match the dedicated disposable target.');
        }
        $connection->transaction(function () use ($connection): void {
            $connection->unprepared('DROP SCHEMA IF EXISTS public CASCADE');
            $connection->unprepared('CREATE SCHEMA public AUTHORIZATION CURRENT_USER');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set([
            'cache.default' => 'array',
            'services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.timeout' => 30,
            'services.nium.client_id' => 'bf37-synthetic-client',
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'bf37-fake-key'],
            'services.nium.webhook' => ['static_header_name' => 'x-partner-key', 'static_header_value' => 'bf37-fake-partner'],
            'services.nium.supported_corridors' => [],
            'services.nium.supported_corridors_cache_seconds' => 3600,
            'services.nium.beneficiary_requirements_cache_seconds' => 3600,
            'services.nium.health_endpoint' => '/api/v1/client/{clientHashId}',
            'services.nium.customer_create_endpoint' => '/api/v1/client/{clientHashId}/customer',
            'services.nium.customer_list_endpoint' => '/api/v1/client/{clientHashId}/customers',
            'services.nium.customer_get_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}',
            'services.nium.supported_corridors_endpoint' => '/api/v3/client/{clientHashId}/supportedCorridors',
            'services.nium.beneficiary_validation_schema_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/currency/{currencyCode}/validationSchemas',
            'services.nium.beneficiary_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/beneficiaries',
            'services.nium.regulatory_region' => null,
            'nium_dynamic_quotes.quote_contract_enabled' => false,
            'nium_dynamic_quotes.confirmation_contract_enabled' => false,
            'nium_dynamic_confirmation.enabled' => false,
            'nium_dynamic_confirmation.automatic_dispatch_enabled' => false,
            'nium_standard_usd_swift.enabled' => false,
            'services.nium.sgd_local_zero_fee.enabled' => false,
        ]);
        Cache::flush();
        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Synthetic Nium', 'status' => 'active']);
        $this->owner = $this->customer('one');
        $this->customerRows = [$this->row()];
        $this->withoutMiddleware(AuthenticateApiToken::class);
        $this->actingAs($this->owner);
        $this->fakeProvider();
    }

    private function customer(string $suffix): User
    {
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $user->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $user->kycProfile()->create(['status' => 'approved', 'applicant_type' => 'business',
            'legal_name' => 'Fixture HK Business',
            'registered_country_code' => 'HK', 'country_code' => 'HK',
            'address_line1' => '1 Fixture Road', 'city' => 'Hong Kong',
            'metadata' => ['nium_region' => 'HK']]);
        $user->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'bf37-customer-'.$suffix, 'external_account_id' => 'bf37-wallet-'.$suffix,
            'status' => 'active', 'provider_status' => 'clear', 'rfi_status' => 'not_required',
            'reconciliation_status' => 'reconciled', 'customer_id_verified_at' => now(),
            'wallet_id_verified_at' => now(), 'provider_ids_verified_at' => now()]);
        return $user;
    }

    private function row(array $changes = []): array
    {
        return [...['destination_country' => ['SG'], 'destination_currency' => 'SGD',
            'payout_method' => 'LOCAL', 'routing_code_type' => 'SWIFT'], ...$changes];
    }

    private function url(array $selection = [], ?User $user = null): string
    {
        return '/api/user/users/'.($user ?? $this->owner)->id.'/beneficiaries/dynamic-options'.
            ($selection === [] ? '' : '?'.http_build_query($selection));
    }

    private function selection(array $changes = []): array
    {
        return [...['destination_country' => 'SG', 'destination_currency' => 'SGD',
            'payout_method' => 'LOCAL', 'beneficiary_type' => 'individual', 'country_code' => 'SG'], ...$changes];
    }

    private function fakeProvider(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                // Laravel appends fake callbacks; a second fake would leave this
                // successful response first. Override the body in this one callback.
                if ($this->customerResponse !== null) return ($this->customerResponse)();
                return Http::response(['data' => $this->customerRows]);
            }
            if (str_contains($request->url(), '/api/v3/') && str_contains($request->url(), '/supportedCorridors')) {
                // A global scan is a test failure: all client reads must select one exact tuple.
                foreach (['destinationCountry', 'destinationCurrency', 'payoutMethod', 'beneficiaryAccountType', 'customerType'] as $field) {
                    $this->assertNotEmpty($request[$field]);
                }
                $row = ['destinationCountry' => $request['destinationCountry'], 'destinationCurrency' => $request['destinationCurrency'],
                    'payoutMethod' => $request['payoutMethod'], 'beneficiaryAccountType' => $this->clientBeneficiaryType,
                    'customerType' => 'CORPORATE', 'customerCountry' => $this->clientCustomerCountry, 'routingCodeType' => ['SWIFT']];
                $rows = $this->clientSupported ? [$row] : [];
                return Http::response(['content' => $rows, 'totalPages' => $this->inconsistentClientPaging ? 0 : ($rows === [] ? 0 : 1),
                    'totalElements' => count($rows), 'number' => 0]);
            }
            if (str_contains($request->url(), '/validationSchemas')) {
                if ($this->expireDuringSchema) $this->travel(181)->seconds();
                return $this->schemaAvailable ? Http::response(['fields' => [
                    ['fieldName' => 'beneficiaryName', 'required' => true, 'type' => 'string'],
                    ['fieldName' => 'beneficiaryAccountNumber', 'required' => true, 'type' => 'string'],
                ]]) : Http::response([], 503);
            }
            throw new RuntimeException('Unexpected provider operation in BF37.03 test.');
        });
    }

    public function test_candidate_lists_need_only_customer_endpoint_and_do_not_create_beneficiaries(): void
    {
        $this->customerRows = [$this->row(['destination_country' => ['SG', 'HK']]),
            $this->row(['destination_currency' => 'USD']), $this->row(['payout_method' => 'SWIFT'])];
        $this->getJson($this->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('countries', ['HK', 'SG'])
            ->assertJsonPath('registration_eligible', false)->assertJsonPath('payment_authorized', false);
        $this->getJson($this->url(['destination_country' => 'SG']))->assertOk()->assertJsonPath('currencies', ['SGD', 'USD']);
        $this->getJson($this->url(['destination_country' => 'SG', 'destination_currency' => 'SGD']))
            ->assertOk()->assertJsonPath('payout_methods', ['LOCAL', 'SWIFT']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_exact_selection_reuses_registration_requirements_and_existing_endpoint_contract(): void
    {
        $response = $this->getJson($this->url($this->selection()))->assertOk()
            ->assertJsonPath('status', 'READY_FOR_REGISTRATION')->assertJsonPath('registration_eligible', true)
            ->assertJsonPath('routing_code_types', ['SWIFT'])->assertJsonPath('dimensions.payoutMethod', 'LOCAL')
            ->assertJsonPath('payment.flow', 'CROSS_CURRENCY')->assertJsonPath('confirmable', false)
            ->assertJsonPath('registration.raw_data.nium.payoutMethod', 'LOCAL');
        $this->assertStringNotContainsString('bf37-customer-one', $response->getContent());
        $this->assertStringNotContainsString('bf37-wallet-one', $response->getContent());
        $existing = $this->getJson('/api/user/users/'.$this->owner->id.'/beneficiaries/requirements?'.http_build_query([
            'provider_id' => $this->provider->id, 'country_code' => 'SG', 'bank_country_code' => 'SG',
            'currency' => 'SGD', 'payout_method' => 'LOCAL', 'beneficiary_type' => 'individual',
        ]))->assertOk();
        $this->assertSame($response->json('fields'), $existing->json('fields'));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_customer_tuple_without_client_support_is_rejected(): void
    {
        $this->clientSupported = false;
        $this->getJson($this->url($this->selection()))->assertStatus(422)->assertJsonPath('code', 'beneficiary_corridor_unsupported');
    }

    public static function splitCountryOptions(): array
    {
        return [['HK', 'SG', 'SGD', 'LOCAL'], ['HK', 'DE', 'EUR', 'LOCAL'],
            ['HK', 'NZ', 'NZD', 'SWIFT'], ['DE', 'AU', 'AUD', 'LOCAL']];
    }

    #[DataProvider('splitCountryOptions')]
    public function test_authenticated_split_country_options_keep_residence_separate_from_bank_destination(
        string $residence, string $bank, string $currency, string $rail,
    ): void {
        $this->customerRows = [$this->row(['destination_country' => [$bank],
            'destination_currency' => $currency, 'payout_method' => $rail])];
        $this->getJson($this->url($this->selection(['country_code' => $residence,
            'destination_country' => $bank, 'destination_currency' => $currency, 'payout_method' => $rail])))
            ->assertOk()->assertJsonPath('registration_eligible', true)
            ->assertJsonPath('payment.dynamic_readiness', 'FINANCIAL_VALIDATION_REQUIRED')
            ->assertJsonPath('payment_authorized', false)->assertJsonPath('confirmable', false)
            ->assertJsonPath('registration.country_code', $residence)
            ->assertJsonPath('registration.bank_country_code', $bank);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v3/')
            && $request['destinationCountry'] === $bank && $request['destinationCurrency'] === $currency);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/validationSchemas')
            && $request['destinationCountry'] === $bank);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_exact_client_discovery_does_not_relax_pagination_completeness(): void
    {
        $this->inconsistentClientPaging = true;
        $this->getJson($this->url($this->selection()))->assertStatus(502)->assertJsonPath('code', 'dynamic_client_evidence_unavailable');
    }

    public function test_routing_variants_survive_discovery_but_schema_uses_exact_client_intersection(): void
    {
        $this->customerRows[] = $this->row(['routing_code_type' => 'BANK_CODE']);
        $this->getJson($this->url($this->selection()))->assertOk()->assertJsonCount(2, 'tuples.0.routing_variants')
            ->assertJsonPath('routing_code_types', ['SWIFT']);
    }

    public function test_client_beneficiary_type_must_match(): void
    {
        $this->clientBeneficiaryType = 'CORPORATE';
        $this->getJson($this->url($this->selection()))->assertStatus(422)->assertJsonPath('code', 'beneficiary_corridor_unsupported');
    }

    public function test_unavailable_schema_never_returns_registration_readiness(): void
    {
        $this->schemaAvailable = false;
        $this->getJson($this->url($this->selection()))->assertStatus(502)->assertJsonPath('code', 'beneficiary_schema_unavailable');
    }

    public function test_client_customer_country_must_match_authenticated_kyc_context(): void
    {
        $this->clientCustomerCountry = 'SG';
        $this->getJson($this->url($this->selection()))->assertStatus(422)->assertJsonPath('code', 'beneficiary_corridor_unsupported');
    }

    public function test_expiry_during_schema_acquisition_is_not_renewed_by_a_later_schema(): void
    {
        $this->expireDuringSchema = true;
        $this->getJson($this->url($this->selection()))->assertStatus(502)->assertJsonPath('code', 'dynamic_capability_evidence_expired');
        $this->travelBack();
    }

    public function test_provider_unavailable_is_distinct_from_malformed_response(): void
    {
        $this->customerResponse = fn () => Http::response(['message' => 'PRIVATE_UPSTREAM_DETAIL'], 403);
        $this->getJson($this->url())->assertStatus(502)->assertJsonPath('code', 'dynamic_provider_unavailable')
            ->assertDontSee('PRIVATE_UPSTREAM_DETAIL');
    }

    public function test_malformed_record_poisons_response_instead_of_silently_dropping_it(): void
    {
        $this->customerRows[] = $this->row(['destination_country' => ['SG', null]]);
        $this->getJson($this->url())->assertStatus(502)->assertJsonPath('code', 'dynamic_provider_response_malformed');
    }

    #[DataProvider('malformedBodies')]
    public function test_json_shape_and_duplicate_keys_fail_closed(string $body): void
    {
        $this->customerResponse = fn () => Http::response($body, 200, ['Content-Type' => 'application/json']);
        $this->getJson($this->url())->assertStatus(502)->assertJsonPath('code', 'dynamic_provider_response_malformed');
    }

    public static function malformedBodies(): array
    {
        return [['{"data":{}}'], ['{"data":[],"data":[]}'], ['{"data":[[]]}'], ['not-json']];
    }

    public function test_empty_response_and_unsupported_routing_are_not_provider_outages(): void
    {
        $this->customerRows = [];
        $this->getJson($this->url())->assertOk()->assertJsonPath('status', 'ENTITLEMENT_UNAVAILABLE')->assertJsonPath('countries', []);
        Cache::flush();
        $this->customerRows = [$this->row(['routing_code_type' => 'PROXY'])];
        $this->getJson($this->url())->assertOk()->assertJsonPath('countries', [])
            ->assertJsonPath('tuples.0.status', 'UNSUPPORTED_SCHEMA_OR_ROUTING');
    }

    public function test_cross_customer_route_and_account_access_are_rejected_before_http(): void
    {
        $other = $this->customer('two');
        $this->getJson($this->url([], $other))->assertForbidden();
        $this->getJson($this->url(['provider_account_id' => $other->providerAccounts()->firstOrFail()->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_customer_cache_isolation_and_original_expiry_are_preserved(): void
    {
        $this->getJson($this->url())->assertOk()->assertJsonPath('countries', ['SG']);
        $other = $this->customer('two');
        $this->customerRows = [$this->row(['destination_country' => ['GB'], 'destination_currency' => 'GBP'])];
        $this->actingAs($other)->getJson($this->url([], $other))->assertOk()->assertJsonPath('countries', ['GB']);
        $this->actingAs($this->owner)->getJson($this->url())->assertOk()->assertJsonPath('countries', ['SG']);
        Http::assertSentCount(2);
        $this->travel(181)->seconds();
        $this->customerResponse = fn () => Http::response([], 403);
        $this->getJson($this->url())->assertStatus(502)->assertJsonPath('code', 'dynamic_provider_unavailable');
        $this->travelBack();
    }

    public function test_changed_wallet_binding_cannot_reuse_the_old_customer_cache(): void
    {
        $this->getJson($this->url())->assertOk()->assertJsonPath('countries', ['SG']);
        $this->owner->providerAccounts()->firstOrFail()->update(['external_account_id' => 'bf37-synthetic-new-wallet']);
        $this->customerRows = [$this->row(['destination_country' => ['GB'], 'destination_currency' => 'GBP'])];
        $this->getJson($this->url())->assertOk()->assertJsonPath('countries', ['GB']);
        Http::assertSentCount(2);
    }

    public function test_provider_reads_are_refused_inside_any_database_transaction(): void
    {
        DB::beginTransaction();
        try {
            $this->getJson($this->url())->assertStatus(422);
            Http::assertNothingSent();
        } finally {
            DB::rollBack();
        }
    }

    public function test_selection_dependencies_are_validated_before_provider_reads(): void
    {
        $this->getJson($this->url(['beneficiary_type' => 'individual']))->assertUnprocessable();
        Http::assertNothingSent();
    }

    #[DataProvider('existingFlows')]
    public function test_options_do_not_change_existing_standard_admission_or_sgd_behavior(string $country, string $currency, string $method, string $type): void
    {
        $before = [config('nium_standard_usd_swift'), config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')];
        $this->customerRows = [$this->row(['destination_country' => [$country], 'destination_currency' => $currency, 'payout_method' => $method])];
        $this->clientBeneficiaryType = $type === 'business' ? 'CORPORATE' : 'INDIVIDUAL';
        $this->getJson($this->url($this->selection(['country_code' => $country === 'BH' ? 'HK' : $country,
            'destination_country' => $country, 'destination_currency' => $currency, 'payout_method' => $method,
            'beneficiary_type' => $type])))->assertOk()->assertJsonPath('payment_authorized', false)->assertJsonPath('confirmable', false);
        $this->assertSame($before, [config('nium_standard_usd_swift'), config('services.nium.sgd_local_zero_fee'), config('nium_dynamic_confirmation')]);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('transfers', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('beneficiaries', 0);
        // Standard candidate eligibility is country-independent and does not grant payment authority.
        $candidate = new Beneficiary(['country_code' => 'HK', 'bank_country_code' => $country, 'currency' => $currency,
            'payout_method' => $method, 'beneficiary_type' => $type]);
        $this->assertSame($currency === 'USD' && $method === 'SWIFT' && $type === 'business', app(NiumStandardUsdSwiftAdmission::class)->candidate($candidate));
        $this->assertSame('USD', NiumTransferPolicy::SOURCE_CURRENCY);
        app(NiumTransferPolicy::class)->assertHkBusinessCustomer($this->owner);
        if ($country === 'SG' && $currency === 'SGD') {
            $sg = new Beneficiary(['user_id' => $this->owner->id, 'provider_id' => $this->provider->id,
                'country_code' => 'SG', 'bank_country_code' => 'SG', 'currency' => 'SGD', 'payout_method' => 'LOCAL',
                'beneficiary_type' => 'individual', 'status' => 'active', 'external_beneficiary_id' => 'synthetic-existing',
                'account_number' => '123456789', 'swift_bic' => 'TESTSGSGXXX']);
            app(NiumSgdLocalPayoutGate::class)->assertLocalCandidate($this->owner, $this->provider, $sg, 'SGD');
        }
    }

    public static function existingFlows(): array
    {
        return [['HK', 'USD', 'SWIFT', 'business'], ['BH', 'USD', 'SWIFT', 'business'], ['SG', 'USD', 'SWIFT', 'business'], ['SG', 'SGD', 'LOCAL', 'individual']];
    }
}
