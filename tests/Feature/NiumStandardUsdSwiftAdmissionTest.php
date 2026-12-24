<?php

namespace Tests\Feature;

use App\Models\{ApiRequestLog, Balance, Beneficiary, IntegrationProvider, LedgerEntry, Transfer, User, UserProviderAccount};
use App\Services\Integrations\ProviderTransferManager;
use App\Services\Nium\{NiumBeneficiaryService, NiumSgdAdmissionFence, NiumSgdLocalPayoutGate, NiumStandardFeeEvidence, NiumStandardUsdSwiftAdmission, NiumTransferPolicy, NiumTransferService};
use App\Services\Nium\DynamicConfirmation\DynamicPayoutWalletSnapshot;
use App\Services\Wallet\TransferApprovalService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Real evidence validators; all provider HTTP is fake. Financial locks require PostgreSQL. */
final class NiumStandardUsdSwiftAdmissionTest extends TestCase
{
    use DatabaseMigrations;

    private IntegrationProvider $provider;
    private NiumStandardUsdSwiftAdmission $admission;
    private bool $providerSupportsCorridor = true;
    private array $providerDestinations = ['BH'];
    private array $providerWallets = [];
    private array $providerWalletObservations = [];
    private array $acceptedRemittances = [];
    private int $remittanceAttempts = 0;

    public function runDatabaseMigrations(): void
    {
        // Table-only migrate:fresh leaves PostgreSQL trigger functions behind.
        // Override the trait lifecycle, including its incompatible rollback teardown:
        // the safety-ledger migrations deliberately prohibit down().
        $this->resetDisposablePostgresSchema();
        $this->beforeApplicationDestroyed(function (): void {
            $this->resetDisposablePostgresSchema();
            RefreshDatabaseState::$migrated = false;
        });
        // Register cleanup before migrating so partial setup also has a cleanup callback.
        $this->refreshTestDatabase();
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
            throw new RuntimeException('BF36 schema reset requires testing, explicit opt-in and the exact dedicated PostgreSQL database, role, socket and port.');
        }
        if ($connection->getPdo()->inTransaction()) {
            throw new RuntimeException('BF36 schema reset refuses an active PDO transaction.');
        }
        // Check the actual write session as well as config before any destructive SQL.
        $identity = $connection->selectOne("SELECT current_database() AS database_name, current_user AS role_name,
            session_user AS session_role, current_setting('port') AS server_port,
            current_setting('unix_socket_directories') AS socket_directories,
            current_schemas(false)::text AS schemas", [], false);
        if ($identity->database_name !== 'nium_bf36_test' || $identity->role_name !== 'bf36_test'
            || $identity->session_role !== 'bf36_test' || $identity->server_port !== '55483'
            || $identity->socket_directories !== $socket
            || ! in_array($identity->schemas, ['{public}', '{}'], true)) {
            throw new RuntimeException('BF36 connected PostgreSQL identity does not match the dedicated disposable target.');
        }
        // Atomic, whole-schema cleanup covers functions, triggers, views, types and sequences,
        // including remnants of a failed previous run. No production down() is invoked.
        $connection->transaction(function () use ($connection): void {
            $connection->unprepared('DROP SCHEMA IF EXISTS public CASCADE');
            $connection->unprepared('CREATE SCHEMA public AUTHORIZATION CURRENT_USER');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 18)->startOfDay());
        Http::preventStrayRequests();
        config()->set([
            'services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.client_id' => 'bf36-test-client',
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'bf36-fake-key'],
            'services.nium.wallet_balance_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}',
            'services.nium.transfer_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance',
            'services.nium.transfer_status_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance/{systemReferenceNumber}/audit',
            'services.nium.webhook.static_header_name' => 'x-partner-key',
            'services.nium.webhook.static_header_value' => 'bf36-fake-partner-key',
            'services.nium.supported_corridors' => [],
            'services.nium.regulatory_region' => null,
            'services.nium.payout_fx_enabled' => false,
            'nium_standard_usd_swift.enabled' => true,
            'nium_standard_usd_swift.authorization' => null,
            'nium_standard_usd_swift.population_enabled' => false,
            'nium_standard_usd_swift.population_authorization' => null,
            'nium_standard_usd_swift.corridor_valid_seconds' => 3600,
            'wallet.ledger.enabled' => true,
            'wallet.ledger.require_synced_balance' => true,
            'wallet.transfer_controls.require_admin_approval' => true,
            'wallet.transfer_controls.approval_threshold_amount' => 0,
        ]);
        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Nium', 'status' => 'active']);
        $this->admission = app(NiumStandardUsdSwiftAdmission::class);
        $this->fakeProvider();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_one_permanent_approval_admits_multiple_accounts_and_beneficiaries_with_exact_runtime_scopes(): void
    {
        [$first, $a] = $this->beneficiary();
        [$second, $b] = $this->beneficiary();
        [$third] = $this->beneficiary($a);
        $approval = $this->authorize($first);
        foreach ([$first, $second, $third] as $beneficiary) {
            $binding = $this->admission->local($beneficiary);
            $account = $beneficiary->user->providerAccounts()->latest('id')->firstOrFail();
            $this->assertSame($this->admission->scope($beneficiary, $account), $binding['scope']);
            $this->assertSame(hash('sha256', json_encode($approval, JSON_THROW_ON_ERROR)), $binding['approval_sha256']);
            $projection = $this->admission->projection($beneficiary);
            $this->assertTrue($projection['allowed']);
            $this->assertNull($projection['expires_at']);
        }
        $this->assertNotSame($a->id, $b->id);
        $this->assertNotSame($this->admission->local($first)['scope'], $this->admission->local($second)['scope']);
        Http::assertNothingSent();
    }

    public function test_business_authorization_survives_days_while_new_transfer_evidence_is_fresh(): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $old = $this->sealedTransfer($beneficiary);
        $this->travel(8)->days();
        $fresh = $this->sealedTransfer($beneficiary->fresh());
        $this->admission->assertTransfer($fresh);
        $this->assertSame($approval, config('nium_standard_usd_swift.authorization'));
        $this->assertRejected(fn () => $this->admission->assertTransfer($old->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public function test_transfer_runtime_expiry_stays_capped_at_one_hour(): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        config()->set('nium_standard_usd_swift.corridor_valid_seconds', 999999);
        $transfer = $this->sealedTransfer($beneficiary);
        $this->travel(3599)->seconds();
        $this->admission->assertTransfer($transfer->fresh());
        $this->travel(1)->seconds();
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public static function invalidBeneficiaries(): array
    {
        return [
            'company country' => [['country_code' => 'SG']], 'bank country' => [['bank_country_code' => 'HK']],
            'currency' => [['currency' => 'SGD']], 'rail' => [['payout_method' => 'LOCAL']],
            'individual' => [['beneficiary_type' => 'individual']], 'inactive' => [['status' => 'pending']],
            'unregistered' => [['external_beneficiary_id' => null]],
        ];
    }

    #[DataProvider('invalidBeneficiaries')]
    public function test_unsupported_or_ineligible_beneficiaries_are_denied(array $changes): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        $beneficiary->update($changes);
        $this->assertRejected(fn () => $this->admission->local($beneficiary->fresh()));
        Http::assertNothingSent();
    }

    public static function invalidProfiles(): array
    {
        return [
            'unapproved' => [['status' => 'pending']],
            'individual' => [['applicant_type' => 'individual']],
            'not HK' => [['registered_country_code' => 'SG', 'country_code' => 'SG', 'metadata' => ['nium_region' => 'SG']]],
        ];
    }

    #[DataProvider('invalidProfiles')]
    public function test_projection_reuses_existing_customer_eligibility(array $changes): void
    {
        [$beneficiary, $account] = $this->beneficiary();
        $this->authorize($beneficiary);
        $account->user->kycProfile->update($changes);
        $this->assertFalse($this->admission->projection($beneficiary->fresh())['allowed']);
        Http::assertNothingSent();
    }

    public static function invalidApprovalFields(): array
    {
        return [
            'wrong version' => ['schema_version', 3], 'string version' => ['schema_version', '2'],
            'unknown mode' => ['mode', 'PERMANENT'], 'wrong population' => ['population', 'ANY'],
            'blank approver' => ['approved_by', ' '], 'blank approval reference' => ['reference', ''],
            'expiry supplied' => ['valid_until', null], 'relative start' => ['valid_from', 'yesterday'],
            'non UTC start' => ['valid_from', '2026-12-17T23:00:00+07:00'],
            'invalid date' => ['valid_from', '2026-02-30T00:00:00Z'],
            'future start' => ['valid_from', '2027-01-01T00:00:00Z'],
            'wrong debit policy' => ['wallet_debit_model', 'PRINCIPAL_PLUS_FEES'],
            'wrong provenance' => ['evidence_source', 'BUSINESS_OWNER'], 'invalid digest' => ['evidence_sha256', 'bad'],
            'missing evidence reference' => ['evidence_reference', ''],
            'provider policy claim' => ['fee_policy_basis', 'PROVIDER_CONFIRMED'],
            'customer applicability claim' => ['provider_fee_applicability', 'VERIFIED_ZERO_FEES'],
        ];
    }

    #[DataProvider('invalidApprovalFields')]
    public function test_malformed_permanent_approval_fails_closed(string $field, mixed $value): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $approval[$field] = $value;
        config()->set('nium_standard_usd_swift.authorization', $approval);
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
        Http::assertNothingSent();
    }

    public static function invalidBusinessScopes(): array
    {
        return [
            ['provider_id', '999'], ['origin', 'https://gateway.nium.com'], ['client', 'another-client'],
            ['customer_region', 'SG'], ['customer_type', 'INDIVIDUAL'], ['company_country', 'BH'],
            ['destination_country', 'HK'], ['beneficiary_type', 'INDIVIDUAL'], ['source_currency', 'SGD'],
            ['destination_currency', 'SGD'], ['payout_method', 'LOCAL'], ['owner', '1'],
        ];
    }

    #[DataProvider('invalidBusinessScopes')]
    public function test_business_scope_cannot_expand_or_bind_one_customer(string $field, string $value): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $approval['scope'][$field] = $value;
        config()->set('nium_standard_usd_swift.authorization', $approval);
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
    }

    public function test_json_scope_key_order_is_irrelevant_but_authorization_fingerprint_remains_exact(): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $approval['scope'] = array_reverse($approval['scope'], true);
        config()->set('nium_standard_usd_swift.authorization', $approval);
        $this->admission->local($beneficiary);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public static function changedAccounts(): array
    {
        return [
            [['external_customer_id' => 'different-customer']], [['external_account_id' => 'different-wallet']],
            [['customer_id_verified_at' => '2026-12-17 23:30:00']],
            [['wallet_id_verified_at' => '2026-12-17 23:30:00']],
            [['provider_ids_verified_at' => '2026-12-17 23:30:00']],
            [['status' => 'blocked']], [['provider_status' => 'pending']],
            [['reconciliation_status' => 'pending']], [['security_conflict_at' => '2026-12-17 23:00:00']],
            [['customer_id_verified_at' => null]], [['wallet_id_verified_at' => null]],
            [['provider_ids_verified_at' => null]],
        ];
    }

    #[DataProvider('changedAccounts')]
    public function test_runtime_account_and_wallet_binding_cannot_change(array $changes): void
    {
        [$beneficiary, $account] = $this->beneficiary();
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $account->update($changes);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public function test_latest_account_replacement_invalidates_an_existing_seal(): void
    {
        [$beneficiary, $account] = $this->beneficiary();
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $account->update([
            'external_customer_id' => 'replacement-customer',
            'external_account_id' => 'replacement-wallet',
        ]);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public function test_legacy_approval_retains_exact_scope_fingerprint_and_expiry(): void
    {
        [$beneficiary, $account] = $this->beneficiary();
        $legacy = [
            'scope' => $this->admission->scope($beneficiary, $account), 'approved_by' => 'Fixture owner',
            'reference' => 'fixture-legacy-approval', 'evidence_sha256' => hash('sha256', 'fixture fee evidence'),
            'evidence_source' => 'NIUM', 'wallet_debit_model' => 'PRINCIPAL_ONLY',
            'valid_from' => now()->subHour()->toISOString(), 'valid_until' => now()->addDay()->toISOString(),
        ];
        config()->set('nium_standard_usd_swift.authorization', $legacy);
        $this->assertSame(hash('sha256', json_encode($legacy, JSON_THROW_ON_ERROR)), $this->admission->local($beneficiary)['approval_sha256']);
        $this->assertSame($legacy['valid_until'], $this->admission->projection($beneficiary)['expires_at']);
        [$other] = $this->beneficiary();
        $this->assertRejected(fn () => $this->admission->local($other));
        $this->travel(1)->days();
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
        unset($legacy['valid_until']);
        config()->set('nium_standard_usd_swift.authorization', $legacy);
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
    }

    public function test_missing_customer_echo_retains_verified_snapshot_and_180_second_lifetime(): void
    {
        [$beneficiary] = $this->beneficiary(echo: []);
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $saved = $this->saved($transfer);
        $details = $saved['binding']['customer_details'];
        $this->assertSame(now()->addSeconds(180)->toISOString(), $details['expires_at']);
        $this->assertSame('BH', $details['scope']['schema_query']['destinationCountry']);
        $this->assertSame($details['expires_at'], $this->admission->projection($beneficiary)['expires_at']);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/validationSchemas'));
        $requests = count(Http::recorded());
        Cache::store('database')->flush();
        $this->admission->assertTransfer($transfer->fresh());
        $this->assertCount($requests, Http::recorded());
        $this->travel(180)->seconds();
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
        $this->assertCount($requests, Http::recorded());
    }

    public function test_fresh_shared_snapshot_cannot_replace_an_expired_retained_snapshot(): void
    {
        [$beneficiary] = $this->beneficiary(echo: []);
        $this->authorize($beneficiary);
        $old = $this->sealedTransfer($beneficiary);
        $this->travel(180)->seconds();
        $new = $this->sealedTransfer($beneficiary->fresh());
        $this->admission->assertTransfer($new);
        $this->assertRejected(fn () => $this->admission->assertTransfer($old->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public function test_missing_echo_can_acquire_fresh_runtime_evidence_days_later_without_business_renewal(): void
    {
        [$beneficiary] = $this->beneficiary(echo: []);
        $approval = $this->authorize($beneficiary);
        $this->sealedTransfer($beneficiary);
        $this->travel(8)->days();
        $fresh = $this->sealedTransfer($beneficiary->fresh());
        $this->admission->assertTransfer($fresh);
        $this->assertSame($approval, config('nium_standard_usd_swift.authorization'));
        $this->assertSame(now()->addSeconds(180)->toISOString(), $this->saved($fresh)['binding']['customer_details']['expires_at']);
    }

    public static function invalidEchoes(): array
    {
        return [
            [['customerHashId' => null]], [['customerHashId' => 'wrong-customer']],
            [['clientHashId' => null]], [['clientHashId' => 'wrong-client']],
        ];
    }

    #[DataProvider('invalidEchoes')]
    public function test_explicit_null_or_contradictory_registration_echo_never_uses_fallback(array $echo): void
    {
        [$beneficiary] = $this->beneficiary(echo: $echo);
        $this->authorize($beneficiary);
        $this->assertRejected(fn () => $this->admission->prepare($beneficiary));
        Http::assertNothingSent();
    }

    public function test_registration_wrapper_cannot_hide_a_contradictory_customer_echo(): void
    {
        [$beneficiary] = $this->beneficiary(echo: []);
        $this->authorize($beneficiary);
        $log = ApiRequestLog::query()->where('operation', 'beneficiary_create')->sole();
        $body = json_encode(['customerHashId' => 'wrong-customer',
            'data' => ['beneficiaryHashId' => $beneficiary->external_beneficiary_id]], JSON_THROW_ON_ERROR);
        $log->niumExchangeEvidence->update(['raw_response_body' => $body, 'response_body_sha256' => hash('sha256', $body)]);
        $this->assertRejected(fn () => $this->admission->prepare($beneficiary));
        Http::assertNothingSent();
    }

    public function test_authorization_change_rejects_original_seal_without_rewriting_it(): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $raw = $transfer->raw_data;
        $approval['reference'] = 'different-approved-policy';
        config()->set('nium_standard_usd_swift.authorization', $approval);
        $this->admission->local($beneficiary);
        $requests = count(Http::recorded());
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
        $this->assertSame($raw, $transfer->fresh()->raw_data);
        $this->assertCount($requests, Http::recorded());
    }

    public function test_changed_receiving_account_or_instruction_is_not_authorized_by_the_permanent_policy(): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $transfer->update(['source_amount' => '11']);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
        $transfer->update(['source_amount' => '10']);
        $beneficiary->update(['account_number' => '9999999999']);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
    }

    public function test_missing_required_permanent_fields_cannot_fall_back_to_legacy_authorization(): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        foreach (array_keys($approval) as $key) {
            $invalid = $approval;
            unset($invalid[$key]);
            config()->set('nium_standard_usd_swift.authorization', $invalid);
            $this->assertRejected(fn () => $this->admission->local($beneficiary));
        }
    }

    public function test_provider_corridor_capability_cannot_be_replaced_by_business_approval_or_configured_rows(): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        config()->set('services.nium.supported_corridors', [$this->corridor()]);
        $this->providerSupportsCorridor = false;
        $this->assertRejected(fn () => $this->sealedTransfer($beneficiary),
            'The Nium beneficiary corridor, payout method, or account type is not supported.');
        $this->assertDatabaseCount('transfers', 0);
    }

    public function test_principal_only_policy_and_fee_observation_uncertainty_are_preserved(): void
    {
        [$beneficiary] = $this->beneficiary();
        $approval = $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $payload = app(NiumTransferPolicy::class)->providerPayload($transfer, [['code' => 'IR01811']]);
        $this->assertSame('0.00000000', $transfer->fee_amount);
        $this->assertSame('SHA', $payload['payout']['swiftFeeType']);
        $this->assertNull($transfer->fx_quote_id);
        $this->assertArrayNotHasKey('quoteId', $payload['payout']);
        $this->assertSame('CUSTOMER_SPECIFIC_ASSIGNMENT_UNVERIFIED', $approval['provider_fee_applicability']);
        $this->assertSame(['actual' => null, 'basis' => 'unavailable'], NiumStandardFeeEvidence::details($transfer));
        $context = NiumStandardFeeEvidence::context($transfer);
        $raw = NiumStandardFeeEvidence::merge($transfer->raw_data,
            NiumStandardFeeEvidence::observe(['fee' => '2', 'feeCurrency' => 'USD'], 'status_sync', true), $context);
        $raw = NiumStandardFeeEvidence::merge($raw,
            NiumStandardFeeEvidence::observe(['fee' => '3', 'feeCurrency' => 'USD'], 'status_sync', true), $context);
        $transfer->update(['raw_data' => $raw]);
        $this->assertSame(['actual' => null, 'basis' => 'conflicting_nium_fee_observations'], NiumStandardFeeEvidence::details($transfer));
        $this->assertFalse(NiumStandardFeeEvidence::publicRecord($transfer)['wallet_posting_verified']);
        $this->assertSame('0.00000000', $transfer->fresh()->fee_amount);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public static function unsafeControls(): array
    {
        return [
            ['wallet.ledger.enabled', false], ['wallet.transfer_controls.require_admin_approval', false],
            ['wallet.transfer_controls.approval_threshold_amount', '1'],
        ];
    }

    #[DataProvider('unsafeControls')]
    public function test_permanent_authorization_cannot_disable_financial_controls(string $key, mixed $value): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        config()->set($key, $value);
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
    }

    public function test_existing_hk_swift_does_not_require_the_new_corridor_approval(): void
    {
        [$beneficiary] = $this->beneficiary();
        $beneficiary->update(['bank_country_code' => 'HK']);
        config()->set('nium_standard_usd_swift.enabled', false);
        $normalized = app(NiumTransferPolicy::class)->normalizeCreate($this->instruction($beneficiary),
            $beneficiary->user, $this->provider, $beneficiary->fresh(), [['code' => 'IR01811']]);
        $this->assertArrayNotHasKey(NiumStandardUsdSwiftAdmission::KEY, $normalized['raw_data']);
        $this->assertSame('USD', $normalized['target_currency']);
        Http::assertNothingSent();
    }

    public function test_sgd_local_is_not_admitted_and_retains_its_existing_dispatch_fence(): void
    {
        [$beneficiary] = $this->beneficiary();
        $this->authorize($beneficiary);
        $beneficiary->update(['country_code' => 'SG', 'bank_country_code' => 'SG', 'currency' => 'SGD',
            'payout_method' => 'LOCAL', 'beneficiary_type' => 'individual', 'swift_bic' => 'DBSSSGSG']);
        app(NiumSgdLocalPayoutGate::class)->assertLocalCandidate($beneficiary->user, $this->provider, $beneficiary, 'SGD');
        $this->assertFalse($this->admission->candidate($beneficiary));
        $this->assertRejected(fn () => $this->admission->local($beneficiary));
        $this->assertSame('remittance', app(NiumSgdAdmissionFence::class)->wireKind('POST',
            '/api/v1/client/test/customer/test/wallet/test/remittance',
            ['payout' => ['sourceCurrency' => 'USD', 'destinationCurrency' => 'SGD', 'payoutMethod' => 'LOCAL']], null));
        Http::assertNothingSent();
    }

    public function test_emergency_disable_rejects_admission_approval_and_undispatched_execution(): void
    {
        $this->requirePostgres();
        [$beneficiary, $account] = $this->beneficiary();
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $seal = $transfer->raw_data[NiumStandardUsdSwiftAdmission::KEY];
        $requests = count(Http::recorded());
        config()->set('nium_standard_usd_swift.enabled', false);
        $this->assertFalse($this->admission->projection($beneficiary)['allowed']);
        $this->assertRejected(fn () => $this->admission->prepare($beneficiary));
        $this->assertRejected(fn () => app(TransferApprovalService::class)->approve($transfer, $this->admin()),
            'standard_usd_swift_instruction_changed_or_expired');
        $this->assertSame('approval_required', $transfer->fresh()->status);
        $this->assertSame(0, $transfer->approvals()->count());
        $this->assertCount($requests, Http::recorded(), 'Disabled admission/approval must refuse before provider I/O.');
        $transfer->approvals()->create(['approver_user_id' => $this->admin()->id, 'action' => 'approved']);
        $transfer->update(['status' => 'approved']);
        $this->assertRejected(fn () => app(NiumTransferService::class)->submitTransfer($this->provider, $transfer),
            'standard_usd_swift_instruction_changed_or_expired');
        $this->assertSame([['url' => $this->walletUrl($account), 'spendable' => '1000.00000000']], $this->providerWalletObservations);
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertNull($transfer->fresh()->provider_operation_key);
        $this->assertSame($seal, $transfer->fresh()->raw_data[NiumStandardUsdSwiftAdmission::KEY]);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertSame('1000.00000000', Balance::query()->where('user_id', $account->user_id)->sole()->available_balance);
        $this->assertSame('1000.00000000', $this->providerWallets[$this->walletUrl($account)]['spendable']);
        $this->assertNoRemittance();
    }

    public function test_disable_between_claim_and_wire_rejects_the_final_dispatch_callback(): void
    {
        $this->requirePostgres();
        [$beneficiary, $account] = $this->beneficiary();
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $seal = $transfer->raw_data[NiumStandardUsdSwiftAdmission::KEY];
        $claims = 0;
        // Updated is after the submitting claim but before NiumService sends the POST.
        Transfer::updated(function (Transfer $current) use (&$claims): void {
            if ($current->wasChanged('status') && $current->status === 'submitting') {
                ++$claims;
                config()->set('nium_standard_usd_swift.enabled', false);
            }
        });
        try {
            $this->assertRejected(fn () => app(TransferApprovalService::class)->approve($transfer,
                $this->admin(), null, app(ProviderTransferManager::class)),
                'standard_usd_swift_instruction_changed_or_expired');
        } finally {
            Transfer::flushEventListeners();
        }
        $this->assertSame(1, $claims, 'The disable must occur after exactly one durable submission claim.');
        $this->assertSame('payout_terms_expired_or_changed', $transfer->fresh()->failure_code);
        $this->assertSame('failed', $transfer->fresh()->status);
        $operationKey = $transfer->fresh()->provider_operation_key;
        $this->assertNotEmpty($operationKey);
        $this->assertSame($seal, $transfer->fresh()->raw_data[NiumStandardUsdSwiftAdmission::KEY]);
        $this->assertSame(array_fill(0, 2, ['url' => $this->walletUrl($account), 'spendable' => '1000.00000000']), $this->providerWalletObservations);
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'hold')->count());
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'release')->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
        $balance = Balance::query()->where('user_id', $account->user_id)->sole();
        $this->assertSame('0.00000000', $balance->reserved_balance);
        $this->assertSame('1000.00000000', $balance->available_balance);
        $this->assertSame('1000.00000000', $balance->ledger_balance);
        $this->assertSame('1000.00000000', $this->providerWallets[$this->walletUrl($account)]['spendable']);
        $requests = count(Http::recorded());
        app(TransferApprovalService::class)->approve($transfer->fresh(), $this->admin(), null, app(ProviderTransferManager::class));
        $this->assertCount($requests, Http::recorded(), 'Approving the failed result must not create another dispatch.');
        $this->assertSame(1, $transfer->approvals()->count());
        $this->assertSame($operationKey, $transfer->fresh()->provider_operation_key);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertNoRemittance();
    }

    public static function lifecycleAuthorizations(): array
    { return [['BH', false], ['HK', true], ['SG', true], ['DE', true]]; }

    #[DataProvider('lifecycleAuthorizations')]
    public function test_customer_submit_admin_approve_dispatch_and_reconcile_preserve_principal_hold(string $bankCountry, bool $generic): void
    {
        $this->requirePostgres();
        $this->providerDestinations = [$bankCountry];
        [$beneficiary, $account] = $this->beneficiary(bankCountry: $bankCountry);
        if ($generic) $this->authorizePopulation($beneficiary);
        else $this->authorize($beneficiary);
        // Supply an authenticated test user; ownership/profile middleware and payout validation remain active.
        $this->withoutMiddleware(\App\Http\Middleware\AuthenticateApiToken::class)->actingAs($account->user);
        $response = $this->postJson('/api/user/users/'.$account->user_id.'/transfers', $this->instruction($beneficiary))
            ->assertCreated()->assertJsonPath('status', 'approval_required');
        $transfer = Transfer::query()->findOrFail($response->json('id'));
        $seal = $transfer->raw_data[NiumStandardUsdSwiftAdmission::KEY];
        $this->assertNoRemittance();
        $this->assertRejected(fn () => app(ProviderTransferManager::class)->submitTransfer($this->provider, $transfer),
            'Admin approval is required before submitting this transfer.');
        $pending = app(TransferApprovalService::class)->approve($transfer, $this->admin(), null, app(ProviderTransferManager::class));
        $this->assertSame('pending', $pending->status);
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'hold')->count());
        $balance = Balance::query()->where('user_id', $account->user_id)->sole();
        $this->assertSame('10.00000000', $balance->reserved_balance);
        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('1000.00000000', $balance->ledger_balance);
        $this->assertSame(array_fill(0, 2, ['url' => $this->walletUrl($account), 'spendable' => '1000.00000000']), $this->providerWalletObservations);
        $this->assertSame('990.00000000', $this->providerWallets[$this->walletUrl($account)]['spendable']);
        $requests = count(Http::recorded());
        app(TransferApprovalService::class)->approve($pending, $this->admin(), null, app(ProviderTransferManager::class));
        $this->assertCount($requests, Http::recorded());
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/remittance')));
        $this->assertSame(1, $this->remittanceAttempts);
        $this->assertCount(1, $this->acceptedRemittances);
        $this->assertSame(1, $transfer->approvals()->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'debit')->count());
        $snapshot = app(DynamicPayoutWalletSnapshot::class)->refresh($account->user, $balance->fresh());
        $this->assertSame('990.00000000', $snapshot['available'], 'A post-acceptance GET must reflect the single accepted debit.');
        config()->set('nium_standard_usd_swift.enabled', false);
        $this->travel(2)->days();
        $completed = app(ProviderTransferManager::class)->syncTransferStatus($this->provider, $pending->fresh());
        $this->assertSame('completed', $completed->status);
        $this->assertSame('0.00000000', $balance->fresh()->reserved_balance);
        $this->assertSame('990.00000000', $balance->fresh()->ledger_balance);
        app(ProviderTransferManager::class)->syncTransferStatus($this->provider, $completed->fresh());
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'hold')->count());
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'debit')->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'release')->count());
        $this->assertSame('990.00000000', $balance->fresh()->available_balance);
        $this->assertSame('990.00000000', $this->providerWallets[$this->walletUrl($account)]['spendable']);
        $this->assertSame($seal, $transfer->fresh()->raw_data[NiumStandardUsdSwiftAdmission::KEY]);
        $this->assertSame(1, $this->remittanceAttempts);
    }

    public function test_missing_echo_retained_validation_under_financial_locks_has_no_http(): void
    {
        $this->requirePostgres();
        [$beneficiary] = $this->beneficiary(echo: []);
        $this->authorize($beneficiary);
        $transfer = $this->sealedTransfer($beneficiary);
        $requests = count(Http::recorded());
        OwnerFirst::transfer($transfer, fn () => $this->admission->assertTransfer($transfer->fresh()));
        $this->assertCount($requests, Http::recorded());
    }

    private function requirePostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') throw new RuntimeException('BF36 financial-lock tests require real PostgreSQL.');
    }

    private function assertRejected(callable $work, string $reason = 'standard_usd_swift_admission_unavailable'): void
    {
        try {
            $work();
        } catch (RuntimeException $exception) {
            $this->assertSame($reason, $exception->getMessage());
            return;
        }
        $this->fail('Expected refusal: '.$reason);
    }

    private function authorize(Beneficiary $beneficiary): array
    {
        $approval = [
            'schema_version' => 2, 'mode' => 'PERMANENT_CORRIDOR', 'population' => 'ALL_ELIGIBLE',
            'scope' => $this->admission->businessScope($beneficiary), 'approved_by' => 'Fixture business owner',
            'reference' => 'fixture-permanent-business-approval', 'valid_from' => now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'wallet_debit_model' => 'PRINCIPAL_ONLY', 'evidence_source' => 'NIUM',
            'evidence_sha256' => hash('sha256', 'fixture reviewed Nium evidence'), 'evidence_reference' => 'NIUM-1199310',
            'fee_policy_basis' => 'BUSINESS_OWNER_APPROVED', 'provider_fee_applicability' => 'CUSTOMER_SPECIFIC_ASSIGNMENT_UNVERIFIED',
        ];
        config()->set('nium_standard_usd_swift.authorization', $approval);
        return $approval;
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->roles()->create(['role_code' => 'admin']);
        return $admin;
    }

    private function authorizePopulation(Beneficiary $beneficiary): array
    {
        $approval = $this->authorize($beneficiary);
        $approval['schema_version'] = 3;
        $approval['mode'] = 'PERMANENT_POPULATION';
        $approval['scope'] = $this->admission->genericBusinessScope($beneficiary);
        $approval['reference'] = 'SYNTHETIC-generic-population-approval';
        config()->set(['nium_standard_usd_swift.population_enabled' => true,
            'nium_standard_usd_swift.population_authorization' => $approval]);
        return $approval;
    }

    public static function providerSupportedDestinations(): array
    {
        // Synthetic data, never a claim of live Nium support.
        return [['HK'], ['BH'], ['SG'], ['DE'], ['NZ']];
    }

    #[DataProvider('providerSupportedDestinations')]
    public function test_generic_standard_lifecycle_binds_provider_supported_destination_data(string $country): void
    {
        $this->providerDestinations = [$country];
        [$payee] = $this->beneficiary(bankCountry: $country);
        $this->authorizePopulation($payee);
        $transfer = $this->sealedTransfer($payee);
        $binding = $this->admission->assertTransfer($transfer);
        $this->assertSame(NiumStandardUsdSwiftAdmission::CONTRACT, $binding['contract_version']);
        $this->assertSame('HK', $binding['scope']['company_country']);
        $this->assertSame($country, $binding['scope']['destination_country']);
        $this->assertSame($country, $binding['bank_country']);
        $this->assertSame(['regulatory_region' => 'HK', 'country' => 'HK', 'type' => 'BUSINESS'], $binding['sender']);
        $this->assertSame('USD', app(NiumTransferPolicy::class)->providerPayload($transfer, [['code' => 'IR01811']])['payout']['sourceCurrency']);
        $requests = count(Http::recorded());
        OwnerFirst::transfer($transfer, fn () => $this->admission->assertTransfer($transfer->fresh()));
        app(TransferApprovalService::class)->approve($transfer, $this->admin());
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertCount($requests, Http::recorded(), 'Approval and retained validation must not acquire evidence.');
        $this->assertNoRemittance();
    }

    public function test_exact_bh_permission_cannot_authorize_the_sg_incident_tuple(): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $this->authorize($payee);
        $this->assertRejected(fn () => $this->admission->prepare($payee));
        config()->set('nium_standard_usd_swift.population_enabled', true);
        $this->assertRejected(fn () => $this->admission->prepare($payee));
        Http::assertNothingSent();
    }

    public static function changedCountryFacts(): array { return [['country_code', 'DE'], ['bank_country_code', 'DE']]; }

    #[DataProvider('changedCountryFacts')]
    public function test_either_country_change_invalidates_new_standard_instruction(string $field, string $country): void
    {
        $this->providerDestinations = ['SG'];
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $this->authorizePopulation($payee);
        $transfer = $this->sealedTransfer($payee);
        $requests = count(Http::recorded());
        $payee->update([$field => $country]);
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
        $this->assertCount($requests, Http::recorded());
    }

    public function test_historical_bh_seal_keeps_its_reader_after_generic_activation(): void
    {
        [$payee] = $this->beneficiary();
        $this->authorize($payee);
        $transfer = $this->sealedTransfer($payee);
        $saved = $transfer->raw_data;
        $this->authorizePopulation($payee);
        $this->admission->assertTransfer($transfer->fresh());
        $this->assertSame($saved, $transfer->fresh()->raw_data);
        $this->assertArrayNotHasKey('contract_version', $this->saved($transfer)['binding']);
    }

    public function test_generic_activation_preserves_an_existing_unsealed_hk_instruction(): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'HK');
        // The pre-activation HK workflow did not seal the additional BH contract.
        $transfer = $this->sealedTransfer($payee);
        $this->assertArrayNotHasKey(NiumStandardUsdSwiftAdmission::KEY, $transfer->raw_data);
        $this->authorizePopulation($payee);
        app(NiumTransferPolicy::class)->assertTransfer($transfer, [['code' => 'IR01811']]);
        Http::assertNothingSent();
    }

    public function test_generic_admin_creation_cannot_fabricate_an_unsealed_instruction(): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'HK');
        $this->authorizePopulation($payee);
        $request = \Illuminate\Http\Request::create('/api/admin/transfers', 'POST', [
            ...$this->instruction($payee), 'transfer_no' => 'SYNTHETIC-BF38-ADMIN']);
        try {
            app(\App\Http\Controllers\Api\Admin\TransferController::class)->store($request);
            $this->fail('Generic Standard must use the customer sealed-admission boundary.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
        }
        $this->assertDatabaseCount('transfers', 0);
        Http::assertNothingSent();
    }

    public function test_generic_permanent_permission_keeps_runtime_evidence_expiry(): void
    {
        $this->providerDestinations = ['SG'];
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $approval = $this->authorizePopulation($payee);
        $transfer = $this->sealedTransfer($payee);
        $this->assertArrayNotHasKey('valid_until', $approval);
        $this->assertTrue($this->admission->projection($payee)['allowed']);
        $this->travel(61)->minutes();
        $this->assertRejected(fn () => $this->admission->assertTransfer($transfer->fresh()), 'standard_usd_swift_instruction_changed_or_expired');
        $this->assertSame($approval, config('nium_standard_usd_swift.population_authorization'));
    }

    #[DataProvider('invalidProfiles')]
    public function test_generic_permission_does_not_expand_sender_population(array $changes): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $this->authorizePopulation($payee);
        $payee->user->kycProfile->update($changes);
        $this->assertRejected(fn () => $this->admission->prepare($payee->fresh()));
        Http::assertNothingSent();
    }

    public function test_generic_permission_rejects_unapproved_beneficiary_type_and_missing_fee_policy(): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $approval = $this->authorizePopulation($payee);
        $payee->update(['beneficiary_type' => 'individual']);
        $this->assertRejected(fn () => $this->admission->prepare($payee->fresh()));
        $payee->update(['beneficiary_type' => 'business']);
        foreach (['fee_policy_basis', 'evidence_sha256', 'provider_fee_applicability'] as $field) {
            $invalid = $approval;
            unset($invalid[$field]);
            config()->set('nium_standard_usd_swift.population_authorization', $invalid);
            $this->assertRejected(fn () => $this->admission->prepare($payee->fresh()));
        }
        $approval['provider_fee_applicability'] = 'ASSUMED_ZERO_FEES';
        config()->set('nium_standard_usd_swift.population_authorization', $approval);
        $this->assertRejected(fn () => $this->admission->prepare($payee->fresh()));
        Http::assertNothingSent();
    }

    public function test_generic_business_permission_cannot_replace_provider_support(): void
    {
        [$payee] = $this->beneficiary(bankCountry: 'SG');
        $this->authorizePopulation($payee);
        // Fake provider supplies BH only. No configured rows may grant SG.
        config()->set('services.nium.supported_corridors', [$this->corridor('SG')]);
        $this->assertRejected(fn () => $this->admission->prepare($payee));
        $this->assertDatabaseCount('transfers', 0);
        $this->assertNoRemittance();
    }

    public function test_generic_authenticated_details_fallback_retains_actual_bank_country_under_locks(): void
    {
        $this->providerDestinations = ['SG'];
        [$payee] = $this->beneficiary(echo: [], bankCountry: 'SG');
        $this->authorizePopulation($payee);
        $transfer = $this->sealedTransfer($payee);
        $binding = $this->saved($transfer)['binding'];
        $this->assertSame('SG', $binding['customer_details']['scope']['schema_query']['destinationCountry']);
        $requests = count(Http::recorded());
        OwnerFirst::transfer($transfer, fn () => $this->admission->assertTransfer($transfer->fresh()));
        $this->assertCount($requests, Http::recorded());
    }

    public function test_independent_admin_is_enforced_for_direct_service_calls_and_submission_receipts(): void
    {
        [$payee] = $this->beneficiary();
        $this->authorize($payee);
        $transfer = $this->sealedTransfer($payee);
        $owner = $payee->user;
        $owner->roles()->create(['role_code' => 'admin']);
        $this->assertRejected(fn () => app(TransferApprovalService::class)->approve($transfer, $owner),
            'An active independent Admin with transfer approval permission is required.');
        foreach ([User::factory()->create(['status' => 'active']), $this->admin()->forceFill(['status' => 'inactive'])] as $actor) {
            $actor->save();
            $this->assertRejected(fn () => app(TransferApprovalService::class)->approve($transfer, $actor),
                'An active independent Admin with transfer approval permission is required.');
        }
        $this->assertSame(0, $transfer->approvals()->count());
        $transfer->approvals()->create(['approver_user_id' => $owner->id, 'action' => 'approved']);
        $this->assertRejected(fn () => app(TransferApprovalService::class)->ensureApprovedForSubmission($transfer),
            'Admin approval is required before submitting this transfer.');
        app(TransferApprovalService::class)->approve($transfer, $this->admin());
        app(TransferApprovalService::class)->ensureApprovedForSubmission($transfer->fresh());
        $this->assertNoRemittance();
    }

    private function beneficiary(?UserProviderAccount $account = null, ?array $echo = null, string $country = 'HK', string $bankCountry = 'BH'): array
    {
        if ($account === null) {
            $user = User::factory()->create(['kyc_status' => 'verified', 'status' => 'active']);
            $user->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
            $user->kycProfile()->create(['status' => 'approved', 'applicant_type' => 'business',
                'legal_name' => 'Fixture HK Business', 'registered_country_code' => 'HK', 'country_code' => 'HK',
                'address_line1' => '1 Fixture Road', 'city' => 'Hong Kong',
                'metadata' => ['nium_region' => 'HK']]);
            $account = $user->providerAccounts()->create([
                'provider_id' => $this->provider->id, 'external_customer_id' => 'fixture-customer-'.$user->id,
                'external_account_id' => 'fixture-wallet-'.$user->id, 'status' => 'active', 'provider_status' => 'clear',
                'reconciliation_status' => 'reconciled', 'customer_id_verified_at' => now()->subMinute(),
                'wallet_id_verified_at' => now()->subMinute(), 'provider_ids_verified_at' => now()->subMinute(),
            ]);
            $balance = Balance::query()->create(['user_id' => $user->id, 'provider_id' => $this->provider->id,
                'external_account_id' => $account->external_account_id, 'currency' => 'USD',
                'available_balance' => '1000', 'ledger_balance' => '1000', 'reserved_balance' => '0', 'as_of' => now()]);
            // Provider spendable is independent of local holds. Only an accepted
            // fake remittance reduces it; settlement must not subtract it again.
            $this->providerWallets[$this->walletUrl($account)] = [
                'owner' => $user->id, 'balance_id' => $balance->id,
                'customer' => $account->external_customer_id, 'wallet' => $account->external_account_id,
                'spendable' => '1000.00000000',
            ];
        }
        $beneficiary = $account->user->beneficiaries()->create([
            'provider_id' => $this->provider->id, 'beneficiary_type' => 'business', 'company_name' => 'Fixture Corporate Payee',
            'full_name' => 'Fixture Corporate Payee',
            'country_code' => $country, 'bank_country_code' => $bankCountry, 'currency' => 'USD', 'payout_method' => 'SWIFT',
            'status' => 'active', 'account_number' => '1234567890', 'swift_bic' => 'ABCD'.$bankCountry.'22',
            'raw_data' => ['nium' => ['payoutMethod' => 'SWIFT']],
        ]);
        $beneficiary->update(['external_beneficiary_id' => 'fixture-beneficiary-'.$beneficiary->id]);
        $request = app(NiumBeneficiaryService::class)->receivingAccountBinding($beneficiary);
        $response = ['beneficiaryHashId' => $beneficiary->external_beneficiary_id,
            ...($echo ?? ['customerHashId' => $account->external_customer_id, 'clientHashId' => 'bf36-test-client'])];
        $url = 'https://gatewaysandbox.nium.com/api/v2/client/[REDACTED]/customer/[REDACTED]/beneficiaries';
        $log = ApiRequestLog::query()->create(['provider_id' => $this->provider->id, 'user_id' => $account->user_id,
            'operation' => 'beneficiary_create', 'external_reference' => (string) $beneficiary->id,
            'client_hash_id' => 'bf36-test-client', 'request_method' => 'POST', 'request_url' => $url,
            'request_body' => ['payout_method' => 'SWIFT'], 'response_body' => ['beneficiary_id' => $beneficiary->external_beneficiary_id],
            'response_status' => 200, 'is_success' => true]);
        $log->created_at = now();
        $log->save();
        $requestJson = json_encode($request, JSON_THROW_ON_ERROR);
        $responseJson = json_encode($response, JSON_THROW_ON_ERROR);
        $log->niumExchangeEvidence()->create(['request_method' => 'POST', 'request_url' => $url,
            'raw_request_body' => $requestJson, 'raw_response_body' => $responseJson,
            'request_body_sha256' => hash('sha256', $requestJson), 'response_body_sha256' => hash('sha256', $responseJson),
            'capture_version' => 1, 'response_received' => true]);
        return [$beneficiary->fresh(), $account];
    }

    private function instruction(Beneficiary $beneficiary): array
    {
        return ['user_id' => $beneficiary->user_id, 'provider_id' => $beneficiary->provider_id,
            'beneficiary_id' => $beneficiary->id, 'transfer_type' => 'payout', 'source_currency' => 'USD',
            'target_currency' => 'USD', 'source_amount' => '10', 'purpose_code' => 'IR01811',
            'reference_text' => 'Fixture invoice', 'client_reference' => 'fixture-payment-'.Transfer::query()->count()];
    }

    private function sealedTransfer(Beneficiary $beneficiary): Transfer
    {
        $values = app(NiumTransferPolicy::class)->normalizeCreate($this->instruction($beneficiary),
            $beneficiary->user, $this->provider, $beneficiary, [['code' => 'IR01811']]);
        return Transfer::query()->create([...$values, 'transfer_no' => 'BF36-'.Transfer::query()->count(), 'status' => 'approval_required']);
    }

    private function saved(Transfer $transfer): array
    {
        return json_decode(Crypt::decryptString($transfer->raw_data[NiumStandardUsdSwiftAdmission::KEY]), true, 64, JSON_THROW_ON_ERROR);
    }

    private function corridor(string $country = 'BH'): array
    {
        return ['destinationCountry' => $country, 'destinationCurrency' => 'USD', 'payoutMethod' => 'SWIFT',
            'beneficiaryAccountType' => 'CORPORATE', 'customerType' => 'CORPORATE', 'customerCountry' => 'HK', 'routingCodeType' => ['SWIFT']];
    }

    private function walletUrl(UserProviderAccount $account): string
    {
        return 'https://gatewaysandbox.nium.com/api/v1/client/bf36-test-client/customer/'
            .rawurlencode($account->external_customer_id).'/wallet/'.rawurlencode($account->external_account_id);
    }

    private function fakeProvider(): void
    {
        Http::fake(function ($request) {
            OwnerFirst::outside();
            $this->assertSame(0, DB::transactionLevel(), 'Provider I/O must remain outside financial transactions.');
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/remittance')) ++$this->remittanceAttempts;
            foreach ($this->providerWallets as $url => $wallet) {
                if ($request->method() === 'GET' && $request->url() === $url) {
                    $this->assertSame(['bf36-fake-key'], $request->header('x-api-key'));
                    $this->providerWalletObservations[] = ['url' => $url, 'spendable' => $wallet['spendable']];
                    // Supported root-array wallet schema; monetary values remain exact strings.
                    return Http::response([['clientHashId' => 'bf36-test-client', 'customerHashId' => $wallet['customer'],
                        'walletHashId' => $wallet['wallet'], 'currency' => 'USD',
                        'balance' => $wallet['spendable'], 'withHoldingBalance' => '0.00000000']]);
                }
                if ($request->method() === 'POST' && $request->url() === $url.'/remittance') {
                    $this->assertTrue(config('nium_standard_usd_swift.enabled'), 'Disabled Standard execution must never reach provider transport.');
                    $this->assertSame(['bf36-fake-key'], $request->header('x-api-key'));
                    $this->assertSame('SHA', $request['payout']['swiftFeeType']);
                    $this->assertSame('USD', $request['payout']['sourceCurrency']);
                    $this->assertSame('USD', $request['payout']['destinationCurrency']);
                    $this->assertSame('SWIFT', $request['payout']['payoutMethod']);
                    $transfer = Transfer::query()->where('provider_id', $this->provider->id)->where('user_id', $wallet['owner'])
                        ->where('raw_data->wallet->balance_id', (string) $wallet['balance_id'])->where('status', 'submitting')->sole();
                    $this->assertNotEmpty($transfer->provider_operation_key);
                    $this->assertArrayNotHasKey($transfer->provider_operation_key, $this->acceptedRemittances, 'A committed submission must not be replayed.');
                    $debit = BigDecimal::of($transfer->source_amount)->toScale(8);
                    $exact = NiumStandardFeeEvidence::exact($request->body());
                    $this->assertTrue($debit->isEqualTo($exact['payout']['sourceAmount']));
                    $remaining = BigDecimal::of($wallet['spendable'])->minus($debit);
                    $this->assertFalse($remaining->isNegative(), 'Fake provider cannot accept an unfunded debit.');
                    $reference = 'bf36-fixture-remittance-'.(count($this->acceptedRemittances) + 1);
                    $this->acceptedRemittances[$transfer->provider_operation_key] = ['wallet_url' => $url, 'reference' => $reference];
                    $this->providerWallets[$url]['spendable'] = (string) $remaining->toScale(8);
                    return Http::response(['systemReferenceNumber' => $reference]);
                }
                foreach ($this->acceptedRemittances as $accepted) {
                    if ($accepted['wallet_url'] === $url && $request->method() === 'GET'
                        && $request->url() === $url.'/remittance/'.rawurlencode($accepted['reference']).'/audit') {
                        return Http::response([['status' => 'COMPLETED', 'dateTime' => now()->toISOString()]]);
                    }
                }
            }
            if (str_contains($request->url(), '/purposeCodes')) return Http::response([['purposeCode' => 'IR01811', 'description' => 'Goods']]);
            if (str_contains($request->url(), '/api/v1/') && str_contains($request->url(), '/supportedCorridors')) {
                $this->assertSame(['bf36-fake-key'], $request->header('x-api-key'));
                return Http::response(['data' => $this->providerSupportsCorridor ? array_map(static fn ($country) => [
                    'destination_country' => [$country], 'destination_currency' => 'USD',
                    'payout_method' => 'SWIFT', 'routing_code_type' => 'SWIFT'], $this->providerDestinations) : []]);
            }
            if (str_contains($request->url(), '/supportedCorridors')) {
                $this->assertSame(['bf36-fake-key'], $request->header('x-api-key'));
                $rows = $this->providerSupportsCorridor && in_array($request['destinationCountry'], $this->providerDestinations, true)
                    ? [$this->corridor($request['destinationCountry'])] : [];
                return Http::response(['content' => $rows, 'number' => 0, 'totalPages' => 1, 'totalElements' => count($rows)]);
            }
            if (str_contains($request->url(), '/validationSchemas')) {
                $this->assertContains($request['destinationCountry'], $this->providerDestinations);
                return Http::response(['type' => 'object', 'properties' => [
                    'beneficiaryName' => ['type' => 'string'], 'beneficiaryAccountNumber' => ['type' => 'string'],
                    'routingCodeType1' => ['type' => 'string', 'const' => 'SWIFT'], 'routingCodeValue1' => ['type' => 'string'],
                ], 'required' => ['beneficiaryName', 'beneficiaryAccountNumber', 'routingCodeType1', 'routingCodeValue1']]);
            }
            if ($request->method() === 'GET' && preg_match('~/beneficiaries/([^/?]+)$~', $request->url(), $match)) {
                $beneficiary = Beneficiary::query()->where('external_beneficiary_id', $match[1])->firstOrFail();
                return Http::response([...app(NiumBeneficiaryService::class)->receivingAccountBinding($beneficiary),
                    'beneficiaryHashId' => $beneficiary->external_beneficiary_id]);
            }
            throw new RuntimeException('Unexpected fake provider request: '.$request->method().' '.$request->url());
        });
    }

    private function assertNoRemittance(): void
    {
        $this->assertSame(0, $this->remittanceAttempts, 'No remittance may reach the HTTP fake, including rejected attempts.');
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/remittance'));
    }
}
