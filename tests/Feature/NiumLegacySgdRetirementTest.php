<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\{Balance, Beneficiary, FxQuote, IntegrationProvider, Transfer, User, UserProviderAccount};
use App\Services\Nium\{NiumPayoutFinancialControls, NiumPayoutFxLockService, NiumPayoutQuoteContract,
    NiumRemittanceDispatchHeldException, NiumService, NiumSgdAdmissionFence, NiumSgdLocalCugScope,
    NiumSgdLocalPayoutWorkflow, NiumSgdLocalZeroFeePolicy, NiumStandardTransferAdapter};
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\TransferApprovalService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Http};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Bf36DisposablePostgres;
use Tests\TestCase;
use Throwable;

/** Real legacy boundaries and synthetic historical rows; no live provider access. */
final class NiumLegacySgdRetirementTest extends TestCase
{
    use Bf36DisposablePostgres;

    private const RETIRED = 'New legacy SGD LOCAL payments are unavailable. Use the Dynamic payment workflow.';

    private IntegrationProvider $provider;
    private User $owner;
    private UserProviderAccount $account;
    private Beneficiary $payee;
    private Balance $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config()->set([
            'cache.default' => 'array', 'services.nium.base_url' => 'https://gatewaysandbox.nium.com',
            'services.nium.client_id' => 'bf3904-client', 'services.nium.timeout' => 30,
            'services.nium.auth' => ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'bf3904-fake-key'],
            'services.nium.webhook' => ['static_header_name' => 'x-partner-key', 'static_header_value' => 'bf3904-fake-partner'],
            'services.nium.health_endpoint' => '/api/v1/client/{clientHashId}',
            'services.nium.customer_create_endpoint' => '/api/v1/client/{clientHashId}/customer',
            'services.nium.customer_list_endpoint' => '/api/v1/client/{clientHashId}/customers',
            'services.nium.customer_get_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}',
            'services.nium.beneficiary_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/beneficiaries',
            'services.nium.beneficiary_validation_schema_endpoint' => '/api/v2/client/{clientHashId}/customer/{customerHashId}/currency/{currencyCode}/validationSchemas',
            'services.nium.supported_corridors_endpoint' => '/api/v3/client/{clientHashId}/supportedCorridors',
            'services.nium.purpose_codes_endpoint' => '/api/v1/remittance/purposeCodes',
            'services.nium.quote_endpoint' => '/api/v1/client/{clientHashId}/quotes',
            'services.nium.transfer_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance',
            'services.nium.supported_corridors' => [], 'services.nium.regulatory_region' => null,
            'services.nium.payout_fx_enabled' => true, 'wallet.ledger.enabled' => true,
            'wallet.transfer_controls.require_admin_approval' => true, 'wallet.transfer_controls.approval_threshold_amount' => 0,
        ]);
        Cache::flush();
        // Open only this test's disposable fence, so it cannot mask retirement.
        $directory = sys_get_temp_dir().'/bf3904-sgd-'.Str::uuid();
        $this->assertTrue(mkdir($directory, 0700));
        $this->beforeApplicationDestroyed(static function () use ($directory): void {
            foreach (['state', 'drain.lock'] as $file) if (is_file($directory.'/'.$file)) unlink($directory.'/'.$file);
            rmdir($directory);
        });
        file_put_contents($directory.'/drain.lock', '');
        file_put_contents($directory.'/state', "OPEN v1\n");
        config()->set('sgd_admission.directory', $directory);

        $this->provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Synthetic Nium', 'status' => 'active']);
        $this->owner = User::factory()->create(['status' => 'active', 'kyc_status' => 'verified']);
        $this->owner->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $this->owner->kycProfile()->create(['status' => 'approved', 'applicant_type' => 'business',
            'legal_name' => 'Fixture HK Business', 'registered_country_code' => 'HK', 'country_code' => 'HK',
            'address_line1' => '1 Fixture Road', 'city' => 'Hong Kong', 'metadata' => ['nium_region' => 'HK']]);
        $this->account = $this->owner->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'bf3904-customer', 'external_account_id' => 'bf3904-wallet',
            'status' => 'active', 'provider_status' => 'clear', 'rfi_status' => 'not_required',
            'reconciliation_status' => 'reconciled', 'customer_id_verified_at' => now()->subMinute(),
            'wallet_id_verified_at' => now()->subMinute(), 'provider_ids_verified_at' => now()->subMinute()]);
        $this->wallet = $this->owner->balances()->create(['provider_id' => $this->provider->id,
            'external_account_id' => $this->account->external_account_id, 'currency' => 'USD',
            'available_balance' => '1000', 'ledger_balance' => '1000', 'reserved_balance' => '0', 'as_of' => now()]);
        $this->payee = $this->owner->beneficiaries()->create(['provider_id' => $this->provider->id,
            'beneficiary_type' => 'individual', 'full_name' => 'Fixture Payee', 'country_code' => 'SG',
            'bank_country_code' => 'SG', 'currency' => 'SGD', 'payout_method' => 'LOCAL', 'status' => 'active',
            'external_beneficiary_id' => 'bf3904-beneficiary', 'account_number' => '1234567890',
            'swift_bic' => 'ABCDSG22', 'bank_name' => 'Fixture Bank', 'raw_data' => ['nium' => ['payoutMethod' => 'LOCAL']]]);
        $context = app(NiumPayoutFxLockService::class)->context($this->provider, $this->owner);
        config()->set('services.nium.sgd_local_zero_fee', [
            'enabled' => true, 'terms' => NiumSgdLocalZeroFeePolicy::TERMS, 'provider_context' => $context,
            'version' => 'bf3904-fixture-v1', 'confirmation_reference' => 'bf3904-synthetic-confirmation',
            'confirmed_by' => 'fixture-business-owner', 'confirmed_at' => now()->subHour()->toISOString(),
            'effective_from' => now()->subMinute()->toISOString(), 'expires_at' => now()->addHour()->toISOString(),
        ]);
        Http::fake(function ($request) {
            OwnerFirst::outside();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $this->assertSame('GET', $request->method(), 'Legacy review must not acquire another quote or dispatch.');
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/purposeCodes')) {
                return Http::response([['purposeCode' => 'SUPP', 'description' => 'Supplier payment']]);
            }
            if (str_contains($request->url(), '/supportedCorridors')) {
                return Http::response(['content' => [[
                    'destinationCountry' => 'SG', 'destinationCurrency' => 'SGD', 'payoutMethod' => 'LOCAL',
                    'beneficiaryAccountType' => 'INDIVIDUAL', 'customerType' => 'CORPORATE', 'routingCodeType' => ['SWIFT'],
                ]]]);
            }
            if (str_contains($request->url(), '/validationSchemas')) return Http::response(['fields' => [
                ['fieldName' => 'beneficiaryName', 'required' => true, 'type' => 'string'],
                ['fieldName' => 'beneficiaryAccountNumber', 'required' => true, 'type' => 'string'],
            ]]);
            throw new RuntimeException('Unexpected request in the legacy retirement fixture.');
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function input(array $changes = []): array
    {
        return [...[
            'provider_id' => $this->provider->id, 'beneficiary_id' => $this->payee->id,
            'source_currency' => 'USD', 'target_currency' => 'SGD', 'source_amount' => '10',
            'purpose_code' => 'SUPP', 'reference_text' => 'Synthetic historical payment',
            'client_reference' => 'bf3904-saved-instruction', 'preparation_id' => (string) Str::uuid(),
            'expected_fee_amount' => '0', 'expected_fee_currency' => 'USD',
        ], ...$changes];
    }

    /** Seed retained historical material directly; never use the retired creation path. */
    private function savedInstruction(): Transfer
    {
        $input = $this->input();
        $context = app(NiumPayoutFxLockService::class)->context($this->provider, $this->owner);
        $transfer = $this->owner->transfers()->create([
            'provider_id' => $this->provider->id, 'beneficiary_id' => $this->payee->id,
            'transfer_no' => 'BF3904-'.Str::upper(Str::random(12)), 'client_reference' => $input['client_reference'],
            'transfer_type' => 'payout', 'source_currency' => 'USD', 'target_currency' => 'SGD',
            'source_amount' => '10', 'fee_amount' => '0', 'fee_currency' => 'USD',
            'purpose_code' => 'SUPP', 'reference_text' => $input['reference_text'], 'status' => 'draft',
        ]);
        $contract = NiumPayoutQuoteContract::parse(['id' => 'bf3904-retained-quote', 'sourceAmount' => '10',
            'netExchangeRate' => '1.35', 'destinationAmount' => '13.5', 'expiryTime' => now()->addMinutes(10)->toISOString()], 'USD', 'SGD', '10');
        $request = (string) Str::uuid();
        $quote = FxQuote::query()->create(['user_id' => $this->owner->id, 'provider_id' => $this->provider->id,
            'quote_ref' => $contract['quote_id'], 'source_currency' => 'USD', 'target_currency' => 'SGD',
            'source_amount' => '10', 'target_amount' => '13.5', 'net_rate' => '1.35', 'fee_amount' => '0',
            'expires_at' => $contract['expires_at'], 'raw_data' => [
                'provider_fx_type' => 'modern_quote', 'provider_quote_id' => $contract['quote_id'],
                'quote_type' => 'payout', 'quote_intent' => 'EXECUTABLE', 'execution_type' => 'at_conversion_time',
                'conversion_schedule' => 'immediate', 'payout_quote_contract' => $contract, 'provider_context' => $context,
                'workflow_transfer_id' => $transfer->id, 'lock_request_uuid' => $request, 'provider_fee_status' => 'unavailable',
            ]]);
        $transfer->update(['fx_quote_id' => $quote->id, 'fx_rate' => '1.35', 'raw_data' => ['sgd_local_workflow' => [
            'version' => 1, 'release' => NiumSgdLocalCugScope::RELEASE, 'state' => 'locked',
            'maker_user_id' => $this->owner->id, 'lock_request_id' => $request, 'lock_requested_at' => now()->subMinute()->toISOString(),
            'intent' => ['maker_user_id' => $this->owner->id, 'provider_id' => $this->provider->id,
                'beneficiary_id' => $this->payee->id, 'external_beneficiary_id' => $this->payee->external_beneficiary_id,
                'provider_context' => $context, 'source_currency' => 'USD', 'target_currency' => 'SGD',
                'source_amount' => '10', 'purpose_code' => 'SUPP', 'expected_fee_amount' => '0', 'expected_fee_currency' => 'USD'],
            'expected_fee' => ['amount' => '0', 'currency' => 'USD', 'basis' => 'user_expectation'],
            'provider_fee_status' => 'unavailable', 'business_policy' => app(NiumPayoutFinancialControls::class)->businessPolicy($transfer),
        ]]]);
        return $transfer->fresh();
    }

    private function financialState(): array
    {
        $state = [];
        foreach (['transfers', 'fx_quotes', 'balances', 'ledger_entries', 'transfer_approvals',
            'nium_dynamic_reservations', 'nium_dynamic_intents', 'nium_dynamic_payout_outbox'] as $table) {
            $state[$table] = DB::table($table)->get()->sortBy(fn ($row) => json_encode($row))->values()->toJson();
        }
        return $state;
    }

    private function rejectedWithoutEffects(callable $call, string $class, ?string $message = null): Throwable
    {
        $before = $this->financialState();
        $requests = Http::recorded()->count();
        $failure = null;
        try { $call(); } catch (Throwable $caught) { $failure = $caught; }
        $this->assertInstanceOf($class, $failure);
        if ($message !== null) $this->assertSame($message, $failure->getMessage());
        $this->assertSame($before, $this->financialState());
        $this->assertSame($requests, Http::recorded()->count());
        if ($requests === 0) Http::assertNothingSent();
        return $failure;
    }

    private function initiate(string $boundary, array $input): mixed
    {
        if ($boundary === 'adapter') return app(NiumStandardTransferAdapter::class)->review($this->owner, $input);
        $workflow = app(NiumSgdLocalPayoutWorkflow::class);
        if ($boundary === 'workflow_review') return $workflow->prepareReview($this->owner, $input);
        return $workflow->prepare($this->owner, $input, refreshFunding: $boundary === 'prepare_with_refresh');
    }

    public static function initiationBoundaries(): array
    { return [['adapter'], ['prepare'], ['prepare_with_refresh'], ['workflow_review']]; }

    #[DataProvider('initiationBoundaries')]
    public function test_fresh_legacy_initiation_is_rejected_without_provider_or_financial_effects(string $boundary): void
    {
        // A stale balance must not cause provider refresh before fresh initiation is rejected.
        $this->wallet->update(['as_of' => now()->subHour()]);
        $failure = $this->rejectedWithoutEffects(fn () => $this->initiate($boundary, $this->input()),
            ValidationException::class, self::RETIRED);
        $this->assertSame(['payout' => [self::RETIRED]], $failure->errors());
        $this->assertDatabaseCount('transfers', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('nium_dynamic_reservations', 0);
        $this->assertDatabaseCount('nium_dynamic_payout_outbox', 0);
    }

    #[DataProvider('initiationBoundaries')]
    public function test_another_owners_reference_is_indistinguishable_from_a_fresh_reference(string $boundary): void
    {
        $saved = $this->savedInstruction();
        $other = User::factory()->create(['status' => 'active']);
        $saved->update(['user_id' => $other->id]);
        $this->rejectedWithoutEffects(fn () => $this->initiate($boundary, $this->input()), ValidationException::class, self::RETIRED);
        $this->assertDatabaseCount('transfers', 1);
    }

    public static function savedSelectors(): array { return [['adapter'], ['workflow_review']]; }

    #[DataProvider('savedSelectors')]
    public function test_an_unowned_selected_transfer_retains_not_found_semantics(string $boundary): void
    {
        $saved = $this->savedInstruction();
        $saved->update(['user_id' => User::factory()->create()->id]);
        $this->rejectedWithoutEffects(fn () => $this->initiate($boundary, $this->input(['transfer_id' => $saved->id])), ModelNotFoundException::class);
    }

    #[DataProvider('initiationBoundaries')]
    public function test_mismatched_owned_instruction_cannot_create_a_new_payment(string $boundary): void
    {
        $this->savedInstruction();
        $failure = $this->rejectedWithoutEffects(fn () => $this->initiate($boundary, $this->input(['source_amount' => '11'])),
            $boundary === 'adapter' ? HttpException::class : ValidationException::class);
        if ($boundary === 'adapter') $this->assertSame(409, $failure->getStatusCode());
        $this->assertDatabaseCount('transfers', 1);
    }

    public function test_matching_saved_preparation_and_review_retain_identity_and_terms(): void
    {
        $saved = $this->savedInstruction();
        $before = $this->financialState();
        $workflow = app(NiumSgdLocalPayoutWorkflow::class);
        $this->assertSame($saved->id, $workflow->prepare($this->owner, $this->input(), refreshFunding: true)->id);
        $this->assertSame($saved->id, $workflow->prepareReview($this->owner, $this->input())->id);
        $review = app(NiumStandardTransferAdapter::class)->review($this->owner, $this->input(['transfer_id' => $saved->id]));
        $this->assertSame($saved->id, $review['id']);
        $this->assertSame('10', $review['terms']['total_wallet_debit']);
        $this->assertSame($before, $this->financialState());
        $this->assertDatabaseCount('transfers', 1);
        $this->assertDatabaseCount('fx_quotes', 1);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public static function savedReviewGuards(): array
    { return [['cancelled'], ['operation_key'], ['external_transfer'], ['external_payment'], ['financial_terms']]; }

    #[DataProvider('savedReviewGuards')]
    public function test_saved_adapter_review_keeps_status_operation_and_financial_guards(string $guard): void
    {
        $saved = $this->savedInstruction();
        match ($guard) {
            'cancelled' => $saved->update(['status' => 'cancelled']),
            'operation_key' => $saved->update(['provider_operation_key' => (string) Str::uuid()]),
            'external_transfer' => $saved->update(['external_transfer_id' => 'SYNTHETIC-TRANSFER']),
            'external_payment' => $saved->update(['external_payment_id' => 'SYNTHETIC-PAYMENT']),
            'financial_terms' => config()->set('services.nium.sgd_local_zero_fee.enabled', false),
        };
        $failure = $this->rejectedWithoutEffects(fn () => app(NiumStandardTransferAdapter::class)->review($this->owner, $this->input()),
            $guard === 'financial_terms' ? RuntimeException::class : HttpException::class);
        if ($guard === 'financial_terms') $this->assertSame(NiumPayoutFinancialControls::BLOCK_REASON, $failure->getMessage());
        else $this->assertSame(409, $failure->getStatusCode());
    }

    public function test_saved_uncertain_fx_request_is_not_retried(): void
    {
        $saved = $this->savedInstruction();
        $raw = $saved->raw_data;
        $raw['sgd_local_workflow']['state'] = 'lock_unknown';
        $saved->update(['fx_quote_id' => null, 'fx_rate' => null, 'raw_data' => $raw]);
        $before = $this->financialState();
        try {
            app(NiumStandardTransferAdapter::class)->review($this->owner, $this->input());
            $this->fail('An uncertain saved FX request was retried.');
        } catch (ValidationException $failure) {
            $this->assertSame('The FX request is pending or uncertain. Refresh or reconcile its status before continuing.', $failure->getMessage());
        }
        $this->assertSame($before, $this->financialState());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' || str_contains($request->url(), '/lockExchangeRate'));
        $this->assertDatabaseCount('fx_quotes', 1);
    }

    public function test_recorded_acceptance_replays_without_new_terms_or_financial_mutation(): void
    {
        $saved = $this->savedInstruction();
        $adapter = app(NiumStandardTransferAdapter::class);
        $review = $adapter->review($this->owner, $this->input());
        $submit = $this->input(['review_token' => $review['review_token']]);
        [$accepted, $replayed] = $adapter->submit($this->owner, $submit);
        $this->assertFalse($replayed);
        $this->assertSame($saved->id, $accepted->id);
        $this->assertSame('approval_required', $accepted->status);
        $this->assertTrue($accepted->raw_data['sgd_local_workflow']['customer_authorization']['payment_terms_accepted']);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertNull($accepted->provider_operation_key);

        // Initial Submit retains PHP insertion order; compare JSONB snapshots
        // loaded from persistence on both sides of the replay boundary.
        $acceptedRaw = $accepted->fresh()->raw_data;

        // Replay uses the exact receipt, even if fresh financial admission is closed.
        config()->set('services.nium.sgd_local_zero_fee.enabled', false);
        $before = $this->financialState();
        $requests = Http::recorded()->count();
        foreach ([1, 2] as $retry) {
            [$same, $replayed] = $adapter->submit($this->owner, $submit);
            $this->assertTrue($replayed);
            $this->assertSame($saved->id, $same->id);
            $this->assertSame($acceptedRaw, $same->raw_data);
            $this->assertSame($acceptedRaw, $same->fresh()->raw_data);
        }
        $this->assertSame($before, $this->financialState());
        $this->assertSame($requests, Http::recorded()->count());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $token = json_decode(Crypt::decryptString($review['review_token']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($saved->id, $token['transfer_id']);
    }

    public static function acceptanceConflicts(): array
    { return [['request_amount', 409], ['token_instruction', 409], ['token_owner', 403]]; }

    #[DataProvider('acceptanceConflicts')]
    public function test_acceptance_replay_still_requires_exact_request_receipt_and_owner(string $conflict, int $status): void
    {
        $this->savedInstruction();
        $adapter = app(NiumStandardTransferAdapter::class);
        $review = $adapter->review($this->owner, $this->input());
        $submit = $this->input(['review_token' => $review['review_token']]);
        [$accepted, $replayed] = $adapter->submit($this->owner, $submit);
        $this->assertFalse($replayed);
        $this->assertSame('approval_required', $accepted->status);
        if ($conflict === 'request_amount') {
            $submit['source_amount'] = '11';
        } else {
            $token = json_decode(Crypt::decryptString($review['review_token']), true, 512, JSON_THROW_ON_ERROR);
            if ($conflict === 'token_instruction') $token['instruction']['reference_text'] = 'Conflicting receipt';
            else $token['user_id'] = User::factory()->create()->id;
            $submit['review_token'] = Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR));
        }
        $failure = $this->rejectedWithoutEffects(fn () => $adapter->submit($this->owner, $submit), HttpException::class);
        $this->assertSame($status, $failure->getStatusCode());
    }

    public function test_legacy_dispatch_is_still_held_at_approval_and_transport_boundaries(): void
    {
        $saved = $this->savedInstruction();
        $this->rejectedWithoutEffects(fn () => app(TransferApprovalService::class)->ensureApprovedForSubmission($saved),
            RuntimeException::class, NiumSgdAdmissionFence::DISPATCH_HOLD);
        $this->rejectedWithoutEffects(fn () => app(NiumService::class)->post(
            '/api/v1/client/bf3904-client/customer/bf3904-customer/wallet/bf3904-wallet/remittance',
            ['payout' => ['sourceCurrency' => 'USD', 'destinationCurrency' => 'SGD', 'payoutMethod' => 'LOCAL']],
            $this->owner, relatedTransferId: $saved->id,
        ), NiumRemittanceDispatchHeldException::class, NiumSgdAdmissionFence::DISPATCH_HOLD);
    }
}
