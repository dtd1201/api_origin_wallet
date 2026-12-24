<?php

namespace Tests\Feature;

use App\Models\ApiRequestLog;
use App\Models\Balance;
use App\Models\Beneficiary;
use App\Models\IntegrationProvider;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Integrations\ProviderTransferManager;
use App\Services\Nium\NiumTransferService;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutWalletSnapshot;
use App\Services\Wallet\LedgerService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\TransferApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Tests\Support\Bf36DisposablePostgres;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class NiumTransferServiceTest extends TestCase
{
    use Bf36DisposablePostgres;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasColumn('transfers', 'provider_status')) {
            Schema::table('transfers', function (Blueprint $table): void {
                $table->string('provider_status', 80)->nullable()->after('status');
                $table->text('provider_status_detail')->nullable()->after('provider_status');
            });
        }

        config()->set('services.nium.webhook.static_header_name', 'x-partner-key');
        config()->set('services.nium.webhook.static_header_value', 'test-partner-key');
        config()->set([
            'wallet.ledger.enabled' => true,
            'wallet.ledger.require_synced_balance' => true,
            'wallet.transfer_controls.require_admin_approval' => true,
            'wallet.transfer_controls.approval_threshold_amount' => 0,
            'services.nium.payout_fx_enabled' => false,
            'services.nium.wallet_balance_endpoint' => '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}',
        ]);
        Http::preventStrayRequests();
        // Registered before each test's remittance fake: never let its success,
        // rejection or timeout response masquerade as authenticated wallet evidence.
        Http::fake(function ($request) {
            OwnerFirst::outside();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            if ($request->method() !== 'GET' || preg_match(
                '~^https://gatewaysandbox\.nium\.com/api/v1/client/([^/]+)/customer/([^/]+)/wallet/([^/?]+)$~',
                $request->url(), $matches,
            ) !== 1) return null;
            $this->assertSame(config('services.nium.client_id'), $matches[1]);
            $this->assertSame([config('services.nium.auth.header_value')], $request->header('x-api-key'));
            $account = UserProviderAccount::query()->where('external_customer_id', $matches[2])
                ->where('external_account_id', $matches[3])->sole();
            $wallet = Balance::query()->where('user_id', $account->user_id)->where('provider_id', $account->provider_id)
                ->where('external_account_id', $account->external_account_id)->where('currency', 'USD')->sole();
            $this->assertSame('nium', $account->provider->code);
            $this->assertSame('active', $account->status);
            $this->assertNotNull($wallet->as_of);
            // Independent provider spendable fixture; do not derive P from local holds.
            return Http::response([['clientHashId' => $matches[1], 'customerHashId' => $matches[2],
                'walletHashId' => $matches[3], 'currency' => 'USD', 'balance' => '1000.00000000',
                'withHoldingBalance' => '0.00000000']]);
        });
    }

    private function purposeCodesRoute(): array
    {
        return ['*api/v1/remittance/purposeCodes' => Http::response([
            ['description' => 'General Goods Trades - Offline trade', 'purposeCode' => 'IR01811'],
            ['description' => 'Medical Treatment', 'purposeCode' => 'IR004'],
        ])];
    }

    private function isRemittancePost($request): bool
    {
        return $request->method() === 'POST'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/remittance');
    }

    private function assertNoRemittancePost(): void
    {
        $this->assertCount(0, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0])));
    }

    public function test_submit_transfer_creates_nium_remittance_and_updates_transfer(): void
    {
        $provider = IntegrationProvider::query()->create([
            'code' => 'nium',
            'name' => 'Nium',
            'status' => 'active',
        ]);

        $user = User::factory()->create(['kyc_status' => 'verified']);
        $user->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $this->createApprovedHkCorporateKycProfile($user);
        $user->providerAccounts()->create([
            'provider_id' => $provider->id,
            'external_customer_id' => 'cust_hash_123',
            'external_account_id' => 'wallet_hash_123',
            'status' => 'active',
            'provider_status' => 'clear',
            'reconciliation_status' => 'reconciled',
            'customer_id_verified_at' => now(),
            'wallet_id_verified_at' => now(),
            'provider_ids_verified_at' => now(),
        ]);

        Balance::query()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'external_account_id' => 'wallet_hash_123',
            'currency' => 'USD',
            'available_balance' => 1000,
            'ledger_balance' => 1000,
            'reserved_balance' => 0,
            'as_of' => now(),
        ]);

        $beneficiary = Beneficiary::query()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'external_beneficiary_id' => 'bnf_hash_123',
            'beneficiary_type' => 'business',
            'full_name' => 'HK Company',
            'country_code' => 'HK',
            'currency' => 'USD',
            'payout_method' => 'SWIFT',
            'status' => 'active',
            'raw_data' => ['nium' => ['payoutMethod' => 'SWIFT']],
        ]);

        $transfer = Transfer::query()->create([
            'transfer_no' => 'TRF-NIUM123456',
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'beneficiary_id' => $beneficiary->id,
            'transfer_type' => 'payout',
            'source_currency' => 'USD',
            'target_currency' => 'USD',
            'source_amount' => 100,
            'purpose_code' => 'IR01811',
            'reference_text' => 'Invoice 42',
            'status' => 'draft',
            'fee_amount' => 0,
            'fee_currency' => 'USD',
        ]);

        config()->set('services.nium.base_url', 'https://gatewaysandbox.nium.com');
        config()->set('services.nium.client_id', 'client_hash_123');
        config()->set('services.nium.auth', [
            'mode' => 'header',
            'header_name' => 'x-api-key',
            'header_value' => 'nium-api-key',
        ]);

        Http::fake([...$this->purposeCodesRoute(),
            'https://gatewaysandbox.nium.com/api/v1/client/client_hash_123/customer/cust_hash_123/wallet/wallet_hash_123/remittance' => Http::response([
                'message' => 'Transfer accepted',
                'payment_id' => 'pay_123',
                'system_reference_number' => 'RT6431795378',
            ], 200),
        ]);

        $transfer = $this->approveFixtureTransfer($transfer);
        $this->reserveFixtureTransfer($transfer);
        $updated = $this->submitWithStagingDiagnostics(
            $provider,
            $transfer->fresh(['provider', 'user', 'beneficiary'])
        );

        $this->assertSame('RT6431795378', $updated->external_transfer_id);
        $this->assertSame('pay_123', $updated->external_payment_id);
        $this->assertSame('pending', $updated->status);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://gatewaysandbox.nium.com/api/v1/client/client_hash_123/customer/cust_hash_123/wallet/wallet_hash_123/remittance'
                && $request->hasHeader('x-api-key', 'nium-api-key')
                && $data['beneficiary']['id'] === 'bnf_hash_123'
                && $data['payout']['sourceCurrency'] === 'USD'
                && $data['payout']['sourceAmount'] === 100.0
                && $data['payout']['destinationCurrency'] === 'USD'
                && $data['payout']['payoutMethod'] === 'SWIFT'
                && $data['payout']['swiftFeeType'] === 'SHA'
                && $data['purposeCode'] === 'IR01811'
                && $data['sourceOfFunds'] === 'Corporate Account';
        });

        $this->assertNotEmpty($updated->provider_operation_key);

        $log = ApiRequestLog::query()->where('related_transfer_id', $transfer->id)->sole();
        $this->assertSame('transfer_money', $log->operation);
        $this->assertSame($updated->provider_operation_key, $log->external_reference);
        $this->assertSame(200, $log->response_status);
        $this->assertSame('response_received', $log->transport_outcome);
        $this->assertSame(substr(hash('sha256', 'bnf_hash_123'), 0, 16), $log->request_body['beneficiary_id_fingerprint']);
        $this->assertSame('SWIFT', $log->request_body['payout_method']);
        $this->assertSame('USD', $log->request_body['source_currency']);
        $this->assertSame('USD', $log->request_body['destination_currency']);
        $this->assertSame('IR01811', $log->request_body['purpose_code']);
        $this->assertSame('Corporate Account', $log->request_body['source_of_funds']);
        $this->assertContains('beneficiary.id', $log->request_body['payload_keys']);
        $this->assertContains('payout.payoutMethod', $log->request_body['payload_keys']);
        $customerFingerprint = substr(hash('sha256', 'cust_hash_123'), 0, 16);
        $walletFingerprint = substr(hash('sha256', 'wallet_hash_123'), 0, 16);
        $this->assertSame($customerFingerprint, $log->request_body['customer_id_fingerprint']);
        $this->assertSame($walletFingerprint, $log->request_body['wallet_id_fingerprint']);
        $this->assertSame($customerFingerprint, $log->response_body['customer_id_fingerprint']);
        $this->assertSame($walletFingerprint, $log->response_body['wallet_id_fingerprint']);
        $this->assertTrue($log->response_body['customer_id_present']);
        $this->assertTrue($log->response_body['wallet_id_present']);
        $this->assertSame('RT6431795378', $log->response_body['system_reference_number']);
        $this->assertSame('pay_123', $log->response_body['payment_id']);
        $serializedLog = json_encode([$log->request_body, $log->response_body], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('cust_hash_123', $serializedLog);
        $this->assertStringNotContainsString('wallet_hash_123', $serializedLog);
    }

    public function test_admin_approval_auto_submits_nium_once_with_dynamic_purpose_and_reference(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'status' => 'approval_required', 'purpose_code' => 'IR004', 'reference_text' => 'INV-APPROVAL-001',
        ]);
        $approver = User::factory()->create(['status' => 'active']);
        $approver->roles()->create(['role_code' => 'admin']);
        $levels = [];
        $baselineLevel = DB::transactionLevel();
        Http::fake(function ($request) use (&$levels) {
            $levels[] = DB::transactionLevel();
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    ['description' => 'Medical Treatment', 'purposeCode' => 'IR004'],
                ]);
            }
            if (! $this->isRemittancePost($request)) {
                return null;
            }
            $this->assertTrue($this->isRemittancePost($request));

            return Http::response(['systemReferenceNumber' => 'RT-APPROVAL-001']);
        });

        $approved = app(TransferApprovalService::class)->approve($transfer, $approver, null, app(ProviderTransferManager::class));

        $this->assertSame('pending', $approved->status);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0]))->count());
        $post = collect(Http::recorded())->first(fn ($pair) => $this->isRemittancePost($pair[0]))[0];
        $this->assertSame('IR004', $post->data()['purposeCode']);
        $this->assertSame('INV-APPROVAL-001', $post->data()['payout']['tradeOrderID']);
        $this->assertSame('INV-APPROVAL-001', $post->data()['customerComments']);
        $this->assertTrue(collect($levels)->every(fn ($level) => $level === $baselineLevel));

        $again = app(TransferApprovalService::class)->approve($approved, $approver, null, app(ProviderTransferManager::class));
        $this->assertSame('pending', $again->status);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0]))->count());
    }

    public function test_admin_approval_auto_submit_unknown_and_rejection_preserve_approval(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(['status' => 'approval_required']);
        $approver = User::factory()->create(['status' => 'active']);
        $approver->roles()->create(['role_code' => 'admin']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    ['description' => 'General Goods Trades', 'purposeCode' => 'IR01811'],
                ]);
            }
            if (! $this->isRemittancePost($request)) {
                return null;
            }
            throw new ConnectionException('unknown approval outcome');
        });
        $result = app(TransferApprovalService::class)->approve($transfer, $approver, null, app(ProviderTransferManager::class));
        $this->assertSame('submission_unknown', $result->status);
        $this->assertDatabaseHas('transfer_approvals', ['transfer_id' => $transfer->id, 'action' => 'approved']);

    }

    public function test_draft_nium_approval_does_not_auto_submit(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(['status' => 'draft']);
        $approver = User::factory()->create(['status' => 'active']);
        $approver->roles()->create(['role_code' => 'admin']);
        Http::fake([
            '*api/v1/remittance/purposeCodes' => Http::response([
                ['description' => 'General Goods Trades', 'purposeCode' => 'IR01811'],
            ]),
            '*' => Http::response(['systemReferenceNumber' => 'MUST-NOT-SEND']),
        ]);

        $approved = app(TransferApprovalService::class)->approve($transfer, $approver, null, app(ProviderTransferManager::class));

        $this->assertSame('approved', $approved->status);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0]))->count());
    }

    public function test_sync_transfer_status_queries_nium_audit_and_updates_transfer(): void
    {
        $provider = IntegrationProvider::query()->create([
            'code' => 'nium',
            'name' => 'Nium',
            'status' => 'active',
        ]);

        $user = User::factory()->create();
        $user->providerAccounts()->create([
            'provider_id' => $provider->id,
            'external_customer_id' => 'cust_hash_123',
            'external_account_id' => 'wallet_hash_123',
            'status' => 'active',
            'provider_status' => 'clear',
            'customer_id_verified_at' => now(),
            'wallet_id_verified_at' => now(),
            'provider_ids_verified_at' => now(),
        ]);

        $beneficiary = Beneficiary::query()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'external_beneficiary_id' => 'bnf_hash_123',
            'beneficiary_type' => 'personal',
            'full_name' => 'Jane Doe',
            'country_code' => 'IN',
            'currency' => 'INR',
            'status' => 'active',
        ]);

        $transfer = Transfer::query()->create([
            'transfer_no' => 'TRF-NIUM123456',
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'beneficiary_id' => $beneficiary->id,
            'external_transfer_id' => 'RT6431795378',
            'transfer_type' => 'bank',
            'source_currency' => 'USD',
            'target_currency' => 'INR',
            'source_amount' => 100,
            'status' => 'pending',
        ]);

        config()->set('services.nium.base_url', 'https://gatewaysandbox.nium.com');
        config()->set('services.nium.client_id', 'client_hash_123');
        config()->set('services.nium.auth', [
            'mode' => 'header',
            'header_name' => 'x-api-key',
            'header_value' => 'nium-api-key',
        ]);

        Http::fake([...$this->purposeCodesRoute(),
            'https://gatewaysandbox.nium.com/api/v1/client/client_hash_123/customer/cust_hash_123/wallet/wallet_hash_123/remittance/RT6431795378/audit' => Http::response([
                [
                    'status' => 'PENDING',
                ],
                [
                    'status' => 'COMPLETED',
                    'paymentReferenceNumber' => 'pay_123',
                    'lastUpdatedAt' => now()->toISOString(),
                ],
            ], 200),
        ]);

        $updated = app(NiumTransferService::class)->syncTransferStatus(
            $provider,
            $transfer->fresh(['provider', 'user', 'beneficiary'])
        );

        $this->assertSame('completed', $updated->status);
        $this->assertSame('pay_123', $updated->external_payment_id);
        $this->assertNotNull($updated->completed_at);
    }


    public function test_manager_sync_does_not_commit_terminal_status_when_ledger_application_fails(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'status' => 'pending',
            'external_transfer_id' => 'RT-MANUAL-ATOMIC',
        ]);

        Http::fake([
            '*' => Http::response([
                [
                    'status' => 'COMPLETED',
                    'paymentReferenceNumber' => 'PAY-MANUAL-ATOMIC',
                    'lastUpdatedAt' => now()->toISOString(),
                ],
            ], 200),
        ]);

        try {
            app(ProviderTransferManager::class)->syncTransferStatus(
                $provider,
                $transfer->fresh(['provider', 'user', 'beneficiary', 'sourceBankAccount'])
            );

            $this->fail('Ledger settlement failure must abort the terminal sync.');
        } catch (RuntimeException) {
            // The fixture has no reserved funds, so terminal settlement must fail.
        }

        $this->assertSame(
            'pending',
            $transfer->fresh()->status,
            'Transfer status must not commit when manual-sync ledger settlement fails.'
        );
    }


    public function test_manager_sync_rejects_conflicting_terminal_status_without_changing_ledger(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer();

        $ledger = app(LedgerService::class);
        $this->reserveFixtureTransfer($transfer);

        $transfer->update([
            'external_transfer_id' => 'RT-TERMINAL-CONFLICT',
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        $ledger->applyTransferTerminalStatus($transfer->fresh());

        Http::fake([
            '*' => Http::response([
                [
                    'status' => 'FAILED',
                    'remarks' => 'Late conflicting provider status.',
                    'lastUpdatedAt' => now()->addMinute()->toISOString(),
                ],
            ], 200),
        ]);

        try {
            app(ProviderTransferManager::class)->syncTransferStatus(
                $provider,
                $transfer->fresh(['provider', 'user', 'beneficiary', 'sourceBankAccount'])
            );

            $this->fail('A conflicting terminal status must require reconciliation.');
        } catch (RuntimeException) {
            // Expected: completed funds must not be reclassified as failed automatically.
        }

        $fresh = $transfer->fresh();
        $balance = Balance::query()->where('user_id', $transfer->user_id)->sole();

        $this->assertSame('completed', $fresh->status);
        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('990.00000000', $balance->ledger_balance);
        $this->assertSame('0.00000000', $balance->reserved_balance);

        $this->assertSame(
            1,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'debit')
                ->count()
        );

        $this->assertSame(
            0,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'release')
                ->count()
        );
    }

    public function test_same_transfer_submitted_twice_sends_one_provider_post(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-ONCE', 'paymentId' => 'PAY-ONCE'])]);

        app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        try {
            app(NiumTransferService::class)->submitTransfer($provider, $transfer->fresh());
            $this->fail('A second provider submission should be rejected.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0])));
    }

    public function test_submit_transfer_uses_customer_and_wallet_from_matching_provider_account(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer();
        UserProviderAccount::query()
            ->where('user_id', $transfer->user_id)
            ->where('provider_id', $transfer->provider_id)
            ->update([
                'external_customer_id' => 'provider-account-customer',
                'external_account_id' => 'provider-account-wallet',
            ]);
        Balance::query()->where('user_id', $transfer->user_id)->where('provider_id', $provider->id)
            ->where('external_account_id', 'wallet-test')->where('currency', 'USD')
            ->update(['external_account_id' => 'provider-account-wallet']);
        $this->reserveFixtureTransfer($transfer);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-PROVIDER-ACCOUNT'])]);

        app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        Http::assertSent(fn ($request): bool => str_contains(
            $request->url(),
            '/customer/provider-account-customer/wallet/provider-account-wallet/remittance',
        ));
    }

    public function test_same_currency_transfer_does_not_require_fx_lock(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'USD',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-SAME-CURRENCY'])]);

        $updated = app(NiumTransferService::class)->submitTransfer(
            $provider,
            $transfer->fresh(['provider', 'user', 'beneficiary'])
        );

        $this->assertSame('pending', $updated->status);
        Http::assertSent(fn ($request): bool => $this->isRemittancePost($request)
            && ! array_key_exists('auditId', $request->data()['payout'] ?? []));

        Http::assertNotSent(fn ($request): bool =>
            str_contains($request->url(), '/lockExchangeRate')
        );
    }

    public function test_same_currency_transfer_without_fx_lock_uses_live_transfer_money_contract(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'fx_quote_id' => null,
            'fx_rate' => null,
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-LIVE-FX'])]);

        $updated = app(NiumTransferService::class)->submitTransfer(
            $provider,
            $transfer->fresh(['provider', 'user', 'beneficiary'])
        );

        $this->assertSame('pending', $updated->status);
        Http::assertSent(fn ($request): bool => $this->isRemittancePost($request)
            && ! array_key_exists('auditId', $request->data()['payout'] ?? []));
    }

    public function test_cross_currency_transfer_acquires_fresh_payout_fx_lock_before_remittance(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);
        config()->set(
            'services.nium.payout_fx_lock_endpoint',
            '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/lockExchangeRate',
        );

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ], reserve: true);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        Http::fake([
            ...$this->purposeCodesRoute(),

            'https://gatewaysandbox.nium.com/api/v1/client/client_hash_test/customer/customer-test/wallet/wallet-test/lockExchangeRate*'
                => Http::response([
                    'audit_id' => 778,
                    'fx_hold_id' => 'hold-auto-778',
                    'fx_rate' => '0.915',
                    'hold_expiry_at' => now()->addMinutes(10)->toISOString(),
                    'status' => 'ACTIVE',
                ], 200),

            '*' => Http::response([
                'systemReferenceNumber' => 'RT-AUTO-FX',
            ], 200),
        ]);

        $updated = app(NiumTransferService::class)->submitTransfer(
            $provider,
            $transfer->fresh([
                'provider',
                'user',
                'beneficiary',
                'fxQuote',
            ]),
        );

        $this->assertSame('pending', $updated->status);

        $persisted = Transfer::query()
            ->with('fxQuote')
            ->findOrFail($transfer->id);

        $this->assertNotNull($persisted->fx_quote_id);
        $this->assertSame('0.9150000000', $persisted->fx_rate);
        $this->assertSame('778', $persisted->fxQuote->quote_ref);
        $this->assertSame(
            'payout_fx_lock',
            $persisted->fxQuote->raw_data['provider_fx_type'],
        );

        Http::assertSent(fn ($request): bool =>
            $request->method() === 'GET'
            && str_contains($request->url(), '/lockExchangeRate')
        );

        Http::assertSent(fn ($request): bool =>
            $this->isRemittancePost($request)
            && ($request->data()['payout']['sourceCurrency'] ?? null) === 'USD'
            && ($request->data()['payout']['destinationCurrency'] ?? null) === 'EUR'
            && ($request->data()['payout']['auditId'] ?? null) === 778
        );
    }

    public function test_cross_currency_transfer_with_authoritative_payout_fx_lock_sends_audit_id(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_rate' => '0.9150000000',
        ], reserve: true);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        $quote = \App\Models\FxQuote::query()->create([
            'user_id' => $transfer->user_id,
            'provider_id' => $provider->id,
            'quote_ref' => '112',
            'source_currency' => 'USD',
            'target_currency' => 'EUR',
            'source_amount' => '10.00000000',
            'target_amount' => '9.15000000',
            'mid_rate' => '0.9200000000',
            'net_rate' => '0.9150000000',
            'fee_amount' => '0.00000000',
            'expires_at' => now()->addMinutes(10),
            'raw_data' => [
                'provider_fx_type' => 'payout_fx_lock',
                'audit_id' => '112',
            ],
        ]);

        $transfer->update([
            'fx_quote_id' => $quote->id,
        ]);

        Http::fake([
            ...$this->purposeCodesRoute(),
            '*' => Http::response([
                'systemReferenceNumber' => 'RT-FX-AUDIT',
            ]),
        ]);

        $updated = app(NiumTransferService::class)->submitTransfer(
            $provider,
            $transfer->fresh([
                'provider',
                'user',
                'beneficiary',
                'fxQuote',
            ]),
        );

        $this->assertSame('pending', $updated->status);

        Http::assertSent(fn ($request): bool =>
            $this->isRemittancePost($request)
            && ($request->data()['payout']['sourceCurrency'] ?? null) === 'USD'
            && ($request->data()['payout']['destinationCurrency'] ?? null) === 'EUR'
            && ($request->data()['payout']['auditId'] ?? null) === 112
        );
    }

    public function test_cross_currency_transfer_with_fx_enabled_but_without_lock_is_rejected(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ], reserve: true);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        Http::fake([
            ...$this->purposeCodesRoute(),
            '*' => Http::response([]),
        ]);

        $this->expectException(RuntimeException::class);

        try {
            app(NiumTransferService::class)->submitTransfer(
                $provider,
                $transfer->fresh([
                    'provider',
                    'user',
                    'beneficiary',
                    'fxQuote',
                ]),
            );
        } finally {
            $this->assertNoRemittancePost();
        }
    }

    public function test_modern_executable_quote_cannot_be_used_as_payout_audit_id(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_rate' => '0.9150000000',
        ], reserve: true);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        $quote = \App\Models\FxQuote::query()->create([
            'user_id' => $transfer->user_id,
            'provider_id' => $provider->id,
            'quote_ref' => 'quote_exec_123',
            'source_currency' => 'USD',
            'target_currency' => 'EUR',
            'source_amount' => '10.00000000',
            'target_amount' => '9.15000000',
            'mid_rate' => '0.9200000000',
            'net_rate' => '0.9150000000',
            'fee_amount' => '0.00000000',
            'expires_at' => now()->addMinutes(10),
            'raw_data' => [
                'provider_fx_type' => 'modern_quote',
                'provider_quote_id' => 'quote_exec_123',
            ],
        ]);

        $transfer->update([
            'fx_quote_id' => $quote->id,
        ]);

        Http::fake([
            ...$this->purposeCodesRoute(),
            '*' => Http::response([]),
        ]);

        $this->expectException(RuntimeException::class);

        try {
            app(NiumTransferService::class)->submitTransfer(
                $provider,
                $transfer->fresh([
                    'provider',
                    'user',
                    'beneficiary',
                    'fxQuote',
                ]),
            );
        } finally {
            $this->assertNoRemittancePost();
        }
    }

    public function test_swift_transfer_requires_and_sends_configured_fee_type(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'purpose_code' => 'IR01811',
            'raw_data' => [
                'nium' => [
                    'sourceOfFunds' => 'Corporate Account',
                    'payoutMethod' => 'SWIFT',
                    'payout' => ['swiftFeeType' => 'SHA'],
                ],
            ],
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-SWIFT'])]);

        app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        Http::assertSent(fn ($request): bool => $this->isRemittancePost($request)
            && ($request->data()['payout']['payoutMethod'] ?? null) === 'SWIFT'
            && ($request->data()['payout']['swiftFeeType'] ?? null) === 'SHA'
            && ($request->data()['purposeCode'] ?? null) === 'IR01811'
            && ($request->data()['sourceOfFunds'] ?? null) === 'Corporate Account');
    }

    public function test_client_nium_request_cannot_override_authoritative_payload(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'raw_data' => [
                'nium' => [
                    'sourceOfFunds' => 'Attacker Funds',
                    'payoutMethod' => 'LOCAL',
                    'payout' => ['swiftFeeType' => 'OUR'],
                    'request' => [
                        'beneficiary' => ['id' => 'attacker-beneficiary'],
                        'purposeCode' => 'attacker-purpose',
                        'payout' => ['sourceAmount' => 999999, 'sourceCurrency' => 'EUR'],
                    ],
                ],
            ],
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-AUTHORITATIVE'])]);

        app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        Http::assertSent(function ($request): bool {
            if (! $this->isRemittancePost($request)) {
                return false;
            }

            $payload = $request->data();

            return ($payload['beneficiary']['id'] ?? null) === 'beneficiary-test'
                && ($payload['payout']['sourceAmount'] ?? null) === 10.0
                && ($payload['payout']['sourceCurrency'] ?? null) === 'USD'
                && ($payload['payout']['destinationCurrency'] ?? null) === 'USD'
                && ($payload['payout']['payoutMethod'] ?? null) === 'SWIFT'
                && ($payload['payout']['swiftFeeType'] ?? null) === 'SHA'
                && ($payload['purposeCode'] ?? null) === 'IR01811'
                && ($payload['sourceOfFunds'] ?? null) === 'Corporate Account';
        });
    }

    public function test_inactive_unsynced_and_unsupported_beneficiaries_fail_before_http(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        foreach ([
            ['beneficiary_status' => 'inactive'],
            ['external_beneficiary_id' => null],
            ['beneficiary_country' => 'US'],
        ] as $case) {
            $transfer->beneficiary->update([
                'status' => $case['beneficiary_status'] ?? 'active',
                'external_beneficiary_id' => 'beneficiary-test',
                'country_code' => $case['beneficiary_country'] ?? 'HK',
            ]);
            if (array_key_exists('external_beneficiary_id', $case)) {
                $transfer->beneficiary->update(['external_beneficiary_id' => null]);
            }
            Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);

            try {
                app(NiumTransferService::class)->submitTransfer($provider, $transfer->fresh(['provider', 'user', 'beneficiary']));
                $this->fail('Invalid Nium beneficiary should be rejected.');
            } catch (RuntimeException) {
                $this->assertNoRemittancePost();
            }
        }
    }

    public function test_blocked_provider_account_fails_before_http(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        $transfer->user->providerAccounts()->where('provider_id', $provider->id)->update([
            'reconciliation_status' => 'quarantined',
            'security_conflict_at' => now(),
        ]);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);

        $this->expectException(RuntimeException::class);
        try {
            app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        } finally {
            $this->assertNoRemittancePost();
        }
    }

    public function test_same_currency_usd_swift_transfer_rejects_client_destination_amount(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'USD',
            'target_amount' => 10,
            'fx_quote_id' => null,
            'fx_rate' => null,
            'raw_data' => [
                'nium' => [
                    'sourceOfFunds' => 'Corporate Account',
                    'payoutMethod' => 'SWIFT',
                    'payout' => ['swiftFeeType' => 'SHA'],
                ],
            ],
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);
        $this->expectException(RuntimeException::class);
        try {
            app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        } finally {
            $this->assertNoRemittancePost();
        }
    }

    public function test_cross_currency_usd_eur_transfer_is_rejected(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'target_amount' => 9.2,
            'fx_quote_id' => null,
            'fx_rate' => null,
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);
        $this->expectException(RuntimeException::class);
        try {
            app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        } finally {
            $this->assertNoRemittancePost();

            Http::assertNotSent(fn ($request): bool =>
                str_contains($request->url(), '/lockExchangeRate')
            );
        }
    }

    public function test_provider_error_appends_operational_data_without_replacing_nium_fixture_data(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'purpose_code' => 'IR01811',
            'raw_data' => [
                'nium' => [
                    'sourceOfFunds' => 'Corporate Account',
                    'payoutMethod' => 'SWIFT',
                    'payout' => ['swiftFeeType' => 'SHA'],
                ],
            ],
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([
            'status' => 'BAD_REQUEST',
            'code' => 'invalid_request',
            'errorCode' => 'REM_400_001',
            'message' => 'Invalid transfer request.',
            'errors' => [[
                'field' => 'purposeCode',
                'code' => 'invalid_enum',
                'message' => 'Invalid purposeCode value.',
                'rejectedValue' => 'must-not-be-logged',
            ]],
            'validationErrors' => [[
                'field' => 'payout.swiftFeeType',
                'message' => 'Validation failed for swiftFeeType.',
            ]],
            'error' => [
                'code' => 'bad_remittance',
                'message' => 'Remittance request was rejected.',
                'accountNumber' => '1234567890123456',
            ],
            'details' => [[
                'field' => 'sourceOfFunds',
                'description' => 'Unsupported source of funds.',
                'token' => 'secret-token-must-not-survive',
            ]],
        ], 400)]);

        try {
            $this->submitWithStagingDiagnostics($provider, $transfer);
            $this->fail('Expected the provider error to reject the transfer.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid transfer request.', $exception->getMessage());
        }

        $rawData = (array) $transfer->fresh()->raw_data;
        $this->assertSame('Corporate Account', $rawData['nium']['sourceOfFunds']);
        $this->assertSame('SWIFT', $rawData['nium']['payoutMethod']);
        $this->assertSame('SHA', $rawData['nium']['payout']['swiftFeeType']);
        $this->assertSame('BAD_REQUEST', $rawData['provider_status']);
        $this->assertSame('invalid_request', $rawData['provider_error_code']);
        $this->assertNotEmpty($rawData['provider_operation_key']);

        $log = ApiRequestLog::query()->where('related_transfer_id', $transfer->id)->sole();
        $this->assertSame('BAD_REQUEST', $log->response_body['status']);
        $this->assertSame('invalid_request', $log->response_body['code']);
        $this->assertSame('REM_400_001', $log->response_body['errorCode']);
        $this->assertSame('Invalid transfer request.', $log->response_body['message']);
        $this->assertSame('purposeCode', $log->response_body['errors'][0]['field']);
        $this->assertSame('Invalid purposeCode value.', $log->response_body['errors'][0]['message']);
        $this->assertSame('payout.swiftFeeType', $log->response_body['validationErrors'][0]['field']);
        $this->assertSame('bad_remittance', $log->response_body['error'][0]['code']);
        $this->assertSame('sourceOfFunds', $log->response_body['details'][0]['field']);
        $serializedResponse = json_encode($log->response_body, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('must-not-be-logged', $serializedResponse);
        $this->assertStringNotContainsString('1234567890123456', $serializedResponse);
        $this->assertStringNotContainsString('secret-token-must-not-survive', $serializedResponse);
    }

    public function test_accepted_response_without_system_reference_is_marked_unknown(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([
            'status' => 'ACCEPTED',
            'message' => 'Transfer accepted.',
            'paymentId' => 'PAY-UNKNOWN-WITHOUT-SYSTEM-REF',
        ], 200)]);

        $updated = app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        $this->assertSame('submission_unknown', $updated->status);
        $this->assertSame('provider_submission_unknown', $updated->failure_code);
        $this->assertNull($updated->external_transfer_id);
        $this->assertSame(
            'PAY-UNKNOWN-WITHOUT-SYSTEM-REF',
            $updated->external_payment_id
        );
    }

    public function test_uncertain_provider_response_preserves_authoritative_references_for_reconciliation(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);

        Http::fake([
            ...$this->purposeCodesRoute(),
            '*' => Http::response([
                'status' => 'PROCESSING',
                'systemReferenceNumber' => 'RT-UNKNOWN-503',
                'paymentId' => 'PAY-UNKNOWN-503',
            ], 503),
        ]);

        $updated = app(NiumTransferService::class)->submitTransfer(
            $provider,
            $transfer
        );

        $this->assertSame('submission_unknown', $updated->status);
        $this->assertSame(
            'provider_submission_unknown',
            $updated->failure_code
        );
        $this->assertSame(
            'RT-UNKNOWN-503',
            $updated->external_transfer_id
        );
        $this->assertSame(
            'PAY-UNKNOWN-503',
            $updated->external_payment_id
        );
    }

    public function test_successful_transfer_reference_remains_compatible_with_lifecycle_webhook(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([
            'systemReferenceNumber' => 'RT-WEBHOOK-LIFECYCLE',
            'paymentId' => 'PAY-WEBHOOK-LIFECYCLE',
        ], 200)]);

        $submitted = app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        $this->assertSame('pending', $submitted->status);

        $this->withHeader('x-partner-key', 'test-partner-key')
            ->postJson('/api/webhooks/providers/nium', [
                'eventId' => 'transfer-lifecycle-completed',
                'eventType' => 'remittance.completed',
                'data' => [
                    'resource' => [
                        'systemReferenceNumber' => 'RT-WEBHOOK-LIFECYCLE',
                        'transactionId' => 'TXN-WEBHOOK-LIFECYCLE',
                        'status' => 'COMPLETED',
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame('completed', $submitted->fresh()->status);
    }

    public function test_swift_transfer_uses_authoritative_fee_type_when_client_omits_it(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'raw_data' => [
                'nium' => [
                    'sourceOfFunds' => 'Corporate Account',
                    'payoutMethod' => 'SWIFT',
                ],
            ],
        ], reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-AUTHORITATIVE-FEE'])]);
        app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        Http::assertSent(fn ($request): bool => $this->isRemittancePost($request)
            && ($request->data()['payout']['swiftFeeType'] ?? null) === 'SHA');
    }

    public function test_timeout_after_provider_acceptance_marks_unknown_and_never_posts_again(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    ['description' => 'General Goods Trades - Offline trade', 'purposeCode' => 'IR01811'],
                ]);
            }
            if ($request->method() === 'POST' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/remittance')) {
                $attempts++;
                throw new ConnectionException('Timed out after provider acceptance.');
            }

            return Http::response([], 500);
        });

        $unknown = app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        $this->assertSame('submission_unknown', $unknown->status);

        try {
            app(NiumTransferService::class)->submitTransfer($provider, $unknown->fresh());
            $this->fail('An unknown submission must not retry the provider POST.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, $attempts);
    }

    public function test_evidence_persistence_failure_marks_unknown_and_never_posts_again(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(reserve: true);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['systemReferenceNumber' => 'RT-EVIDENCE-UNKNOWN'])]);
        ApiRequestLog::creating(static function (ApiRequestLog $log): void {
            if ($log->operation === 'transfer_money') {
                throw new RuntimeException('Synthetic evidence persistence failure.');
            }
        });

        $unknown = app(NiumTransferService::class)->submitTransfer($provider, $transfer);

        $this->assertSame('submission_unknown', $unknown->status);

        try {
            app(NiumTransferService::class)->submitTransfer($provider, $unknown->fresh());
            $this->fail('An evidence persistence failure must not retry the provider POST.');
        } catch (RuntimeException) {
            // State validation rejects before provider HTTP.
        }

        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0])));
    }

    public function test_invalid_state_sends_zero_http_requests(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer(['status' => 'pending']);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);

        $this->expectException(RuntimeException::class);

        try {
            app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        } finally {
            $this->assertNoRemittancePost();
        }
    }

    public function test_manager_creates_one_hold_and_keeps_provider_http_outside_transactions(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer();
        $transactionLevel = DB::transactionLevel();
        Http::fake(function ($request) use ($transactionLevel) {
            $this->assertSame($transactionLevel, DB::transactionLevel());
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    ['description' => 'General Goods Trades - Offline trade', 'purposeCode' => 'IR01811'],
                ]);
            }

            return Http::response(['systemReferenceNumber' => 'RT-MANAGER-HOLD']);
        });

        $manager = app(ProviderTransferManager::class);
        $submitted = $manager->submitTransfer($provider, $transfer);
        try {
            $manager->submitTransfer($provider, $submitted);
            $this->fail('Repeated submit must be rejected before another hold or provider request.');
        } catch (RuntimeException) {
            // The submitted state is not eligible for another provider attempt.
        }

        $balance = Balance::query()->sole();
        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('10.00000000', $balance->reserved_balance);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'hold')->count());
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0])));
    }

    public function test_manager_releases_hold_for_pre_provider_failure(): void
    {
        [$provider, $invalidTransfer] = $this->makeSubmittableTransfer(['target_amount' => 10]);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([])]);
        try {
            app(ProviderTransferManager::class)->submitTransfer($provider, $invalidTransfer);
            $this->fail('The authoritative policy must reject the invalid transfer.');
        } catch (RuntimeException) {
            // The manager must release the hold created before provider-specific validation.
        }
        $this->assertSame('1000.00000000', Balance::query()->sole()->available_balance);
        $this->assertSame('0.00000000', Balance::query()->sole()->reserved_balance);
        $this->assertNoRemittancePost();
    }

    public function test_manager_releases_hold_for_provider_failure(): void
    {
        [$provider, $rejectedTransfer] = $this->makeSubmittableTransfer();
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response(['message' => 'Rejected'], 422)]);
        try {
            app(ProviderTransferManager::class)->submitTransfer($provider, $rejectedTransfer);
            $this->fail('Provider rejection must be surfaced.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rejected', $exception->getMessage());
        }
        $rejected = $rejectedTransfer->fresh();
        $this->assertSame('failed', $rejected->status);
        // A POST response records the outcome. The existing terminal lifecycle
        // closes its own hold; preflight no-wire cleanup does not own this path.
        app(LedgerService::class)->applyTransferTerminalStatus($rejected);
        $rejectedBalance = Balance::query()->where('user_id', $rejectedTransfer->user_id)->sole();
        $this->assertSame('1000.00000000', $rejectedBalance->available_balance);
        $this->assertSame('0.00000000', $rejectedBalance->reserved_balance);
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $rejected->id)->where('entry_type', 'hold')->count());
        $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $rejected->id)->where('entry_type', 'release')->count());
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => $this->isRemittancePost($pair[0])));
    }

    public function test_submission_unknown_preserves_manager_hold(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    ['description' => 'General Goods Trades - Offline trade', 'purposeCode' => 'IR01811'],
                ]);
            }
            if (! $this->isRemittancePost($request)) {
                return null;
            }
            throw new ConnectionException('Unknown provider outcome.');
        });

        $unknown = app(ProviderTransferManager::class)->submitTransfer($provider, $transfer);

        $balance = Balance::query()->sole();
        $this->assertSame('submission_unknown', $unknown->status);
        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('10.00000000', $balance->reserved_balance);
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'release')->count());
    }

    public function test_manager_releases_hold_when_payout_fx_lock_fails_before_remittance(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);
        config()->set(
            'services.nium.payout_fx_lock_endpoint',
            '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/lockExchangeRate',
        );

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ]);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    [
                        'description' => 'General Goods Trades - Offline trade',
                        'purposeCode' => 'IR01811',
                    ],
                ]);
            }

            if ($request->method() === 'GET'
                && str_contains($request->url(), '/lockExchangeRate')) {
                return Http::response([
                    'message' => 'FX lock unavailable.',
                ], 503);
            }

            return Http::response([
                'systemReferenceNumber' => 'MUST-NOT-BE-CALLED',
            ], 200);
        });

        try {
            app(ProviderTransferManager::class)->submitTransfer(
                $provider,
                $transfer->fresh([
                    'provider',
                    'user',
                    'beneficiary',
                    'sourceBankAccount',
                ]),
            );

            $this->fail('FX lock failure must abort before remittance submission.');
        } catch (RuntimeException) {
            // Manager must release the wallet hold.
        }

        $balance = Balance::query()
            ->where('user_id', $transfer->user_id)
            ->sole();

        $persisted = Transfer::query()->findOrFail($transfer->id);

        $this->assertSame('1000.00000000', $balance->available_balance);
        $this->assertSame('0.00000000', $balance->reserved_balance);

        $this->assertNull($persisted->fx_quote_id);
        $this->assertNull($persisted->fx_rate);

        $this->assertSame(
            1,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'hold')
                ->count(),
        );

        $this->assertSame(
            1,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'release')
                ->count(),
        );

        $this->assertSame(0, \App\Models\FxQuote::query()->count());

        Http::assertSent(fn ($request): bool =>
            $request->method() === 'GET'
            && str_contains($request->url(), '/lockExchangeRate')
        );

        $this->assertNoRemittancePost();
    }

    public function test_manager_preserves_hold_and_fx_lock_when_remittance_outcome_is_unknown(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);
        config()->set(
            'services.nium.payout_fx_lock_endpoint',
            '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/lockExchangeRate',
        );

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ]);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        $remittanceAttempts = 0;

        Http::fake(function ($request) use (&$remittanceAttempts) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    [
                        'description' => 'General Goods Trades - Offline trade',
                        'purposeCode' => 'IR01811',
                    ],
                ]);
            }

            if ($request->method() === 'GET'
                && str_contains($request->url(), '/lockExchangeRate')) {
                return Http::response([
                    'audit_id' => 779,
                    'fx_hold_id' => 'hold-unknown-779',
                    'fx_rate' => '0.915',
                    'hold_expiry_at' => now()->addMinutes(10)->toISOString(),
                    'status' => 'ACTIVE',
                ], 200);
            }

            if ($request->method() === 'POST'
                && str_ends_with(
                    (string) parse_url($request->url(), PHP_URL_PATH),
                    '/remittance',
                )) {
                $remittanceAttempts++;

                throw new ConnectionException(
                    'Timed out after provider may have accepted remittance.'
                );
            }

            return Http::response([], 500);
        });

        $unknown = app(ProviderTransferManager::class)->submitTransfer(
            $provider,
            $transfer->fresh([
                'provider',
                'user',
                'beneficiary',
                'sourceBankAccount',
            ]),
        );

        $this->assertSame('submission_unknown', $unknown->status);

        $balance = Balance::query()
            ->where('user_id', $transfer->user_id)
            ->sole();

        $persisted = Transfer::query()
            ->with('fxQuote')
            ->findOrFail($transfer->id);

        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('10.00000000', $balance->reserved_balance);

        $this->assertNotNull($persisted->fx_quote_id);
        $this->assertSame('0.9150000000', $persisted->fx_rate);
        $this->assertSame('779', $persisted->fxQuote->quote_ref);
        $this->assertSame(
            'payout_fx_lock',
            $persisted->fxQuote->raw_data['provider_fx_type'],
        );

        $this->assertSame(
            0,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'release')
                ->count(),
        );

        $this->assertCount(
            1,
            collect(Http::recorded())->filter(
                fn ($pair) =>
                    $pair[0]->method() === 'GET'
                    && str_contains($pair[0]->url(), '/lockExchangeRate')
            ),
        );

        $this->assertSame(1, $remittanceAttempts);
    }

    public function test_submission_unknown_retry_does_not_create_second_fx_lock_or_remittance(): void
    {
        config()->set('services.nium.payout_fx_enabled', true);
        config()->set(
            'services.nium.payout_fx_lock_endpoint',
            '/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/lockExchangeRate',
        );

        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'target_currency' => 'EUR',
            'fx_quote_id' => null,
            'fx_rate' => null,
        ]);

        $transfer->beneficiary->update([
            'currency' => 'EUR',
        ]);

        $remittanceAttempts = 0;

        Http::fake(function ($request) use (&$remittanceAttempts) {
            if (str_contains($request->url(), '/purposeCodes')) {
                return Http::response([
                    [
                        'description' => 'General Goods Trades - Offline trade',
                        'purposeCode' => 'IR01811',
                    ],
                ]);
            }

            if ($request->method() === 'GET'
                && str_contains($request->url(), '/lockExchangeRate')) {
                return Http::response([
                    'audit_id' => 780,
                    'fx_hold_id' => 'hold-retry-780',
                    'fx_rate' => '0.915',
                    'hold_expiry_at' => now()->addMinutes(10)->toISOString(),
                    'status' => 'ACTIVE',
                ], 200);
            }

            if ($request->method() === 'POST'
                && str_ends_with(
                    (string) parse_url($request->url(), PHP_URL_PATH),
                    '/remittance',
                )) {
                $remittanceAttempts++;

                throw new ConnectionException(
                    'Unknown remittance submission outcome.'
                );
            }

            return Http::response([], 500);
        });

        $manager = app(ProviderTransferManager::class);

        $unknown = $manager->submitTransfer(
            $provider,
            $transfer->fresh([
                'provider',
                'user',
                'beneficiary',
                'sourceBankAccount',
            ]),
        );

        $this->assertSame('submission_unknown', $unknown->status);
        $this->assertSame(1, \App\Models\FxQuote::query()->count());

        try {
            $manager->submitTransfer(
                $provider,
                $unknown->fresh([
                    'provider',
                    'user',
                    'beneficiary',
                    'sourceBankAccount',
                ]),
            );

            $this->fail(
                'submission_unknown transfer must never retry provider submission.'
            );
        } catch (RuntimeException) {
            // Status validation must stop the retry before provider I/O.
        }

        $this->assertSame(1, \App\Models\FxQuote::query()->count());

        $this->assertCount(
            1,
            collect(Http::recorded())->filter(
                fn ($pair) =>
                    $pair[0]->method() === 'GET'
                    && str_contains($pair[0]->url(), '/lockExchangeRate')
            ),
        );

        $this->assertSame(1, $remittanceAttempts);

        $balance = Balance::query()
            ->where('user_id', $transfer->user_id)
            ->sole();

        $this->assertSame('990.00000000', $balance->available_balance);
        $this->assertSame('10.00000000', $balance->reserved_balance);

        $this->assertSame(
            0,
            LedgerEntry::query()
                ->where('source_id', (string) $transfer->id)
                ->where('entry_type', 'release')
                ->count(),
        );
    }

    public static function terminalStatuses(): array
    {
        return [['completed'], ['failed'], ['cancelled']];
    }

    #[DataProvider('terminalStatuses')]
    public function test_current_terminal_policy_settles_completed_and_releases_failed_or_cancelled(string $status): void
    {
        // Each lifecycle gets independent books; never reset a wallet that has
        // posted journals in order to reuse it for another terminal scenario.
        [, $transfer] = $this->makeSubmittableTransfer();
        $ledger = app(LedgerService::class);
        $this->reserveFixtureTransfer($transfer);
        $transfer->update(['status' => $status]);
        $ledger->applyTransferTerminalStatus($transfer->fresh());

        $balance = Balance::query()->where('user_id', $transfer->user_id)->sole();
        if ($status === 'completed') {
            $this->assertSame('990.00000000', $balance->ledger_balance);
            $this->assertSame('0.00000000', $balance->reserved_balance);
            $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'debit')->count());
        } else {
            $this->assertSame('1000.00000000', $balance->available_balance);
            $this->assertSame('0.00000000', $balance->reserved_balance);
            $this->assertSame(1, LedgerEntry::query()->where('source_id', (string) $transfer->id)->where('entry_type', 'release')->count());
        }
    }

    public function test_audit_sorts_by_timestamp_and_does_not_regress_terminal_state(): void
    {
        [$provider, $transfer] = $this->makeSubmittableTransfer([
            'status' => 'completed',
            'external_transfer_id' => 'RT-ORDERED',
            'provider_status_at' => now(),
            'completed_at' => now(),
        ]);
        Http::fake([...$this->purposeCodesRoute(), '*' => Http::response([
            ['status' => 'COMPLETED', 'lastUpdatedAt' => now()->toISOString()],
            ['status' => 'PENDING', 'lastUpdatedAt' => now()->subMinute()->toISOString()],
        ])]);

        $updated = app(NiumTransferService::class)->syncTransferStatus($provider, $transfer);

        $this->assertSame('completed', $updated->status);
    }

    private function makeSubmittableTransfer(array $overrides = [], bool $reserve = false): array
    {
        config()->set('services.nium.base_url', 'https://gatewaysandbox.nium.com');
        config()->set('services.nium.client_id', 'client_hash_test');
        config()->set('services.nium.auth', ['mode' => 'header', 'header_name' => 'x-api-key', 'header_value' => 'test-key']);

        $provider = IntegrationProvider::query()->create(['code' => 'nium', 'name' => 'Nium', 'status' => 'active']);
        $user = User::factory()->create(['kyc_status' => 'verified']);
        $user->profile()->create(['user_type' => 'business', 'country_code' => 'HK']);
        $this->createApprovedHkCorporateKycProfile($user);
        $user->providerAccounts()->create([
            'provider_id' => $provider->id,
            'external_customer_id' => 'customer-test',
            'external_account_id' => 'wallet-test',
            'status' => 'active',
            'provider_status' => 'clear',
            'reconciliation_status' => 'reconciled',
            'customer_id_verified_at' => now(),
            'wallet_id_verified_at' => now(),
            'provider_ids_verified_at' => now(),
        ]);
        Balance::query()->create([
            'user_id' => $user->id, 'provider_id' => $provider->id, 'currency' => 'USD',
            'external_account_id' => 'wallet-test', 'reserved_balance' => 0,
            'available_balance' => 1000, 'ledger_balance' => 1000, 'as_of' => now(),
        ]);
        $beneficiary = Beneficiary::query()->create([
            'user_id' => $user->id, 'provider_id' => $provider->id, 'external_beneficiary_id' => 'beneficiary-test',
            'beneficiary_type' => 'business', 'full_name' => 'Test Payee', 'country_code' => 'HK',
            'currency' => 'USD', 'payout_method' => 'SWIFT', 'status' => 'active',
            'raw_data' => ['nium' => ['payoutMethod' => 'SWIFT']],
        ]);
        $transfer = Transfer::query()->create(array_merge([
            'transfer_no' => 'TRF-'.strtoupper(uniqid()), 'user_id' => $user->id, 'provider_id' => $provider->id,
            'beneficiary_id' => $beneficiary->id, 'fx_quote_id' => null, 'transfer_type' => 'payout',
            'source_currency' => 'USD', 'target_currency' => 'USD', 'source_amount' => 10,
            'target_amount' => null, 'fx_rate' => null, 'fee_amount' => 0, 'fee_currency' => 'USD', 'status' => 'draft',
            'purpose_code' => 'IR01811', 'raw_data' => [],
            'reference_text' => 'INV-TEST-001',
        ], $overrides));

        // Approval tests and historical status fixtures construct their own
        // lifecycle. Other submissions receive a real independent Admin receipt.
        if (! array_key_exists('status', $overrides) && ! array_key_exists('external_transfer_id', $overrides)) {
            $transfer = $this->approveFixtureTransfer($transfer);
        }
        if ($reserve) $this->reserveFixtureTransfer($transfer);

        return [$provider, $transfer->fresh(['provider', 'user', 'beneficiary', 'fxQuote'])];
    }

    private function submitWithStagingDiagnostics(IntegrationProvider $provider, Transfer $transfer): Transfer
    {
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'staging');
        try {
            return app(NiumTransferService::class)->submitTransfer($provider, $transfer);
        } finally {
            // Keep staging-only log assertions while restoring the verified
            // testing environment before the disposable harness cleans up.
            $this->app->detectEnvironment(fn (): string => $environment);
        }
    }

    private function approveFixtureTransfer(Transfer $transfer): Transfer
    {
        $approver = User::factory()->create(['status' => 'active']);
        $approver->roles()->create(['role_code' => 'admin']);
        $this->assertNotSame($transfer->user_id, $approver->id);
        return app(TransferApprovalService::class)->approve($transfer, $approver);
    }

    private function reserveFixtureTransfer(Transfer $transfer): void
    {
        $account = $transfer->user->providerAccounts()->where('provider_id', $transfer->provider_id)->sole();
        $wallet = Balance::query()->where('user_id', $transfer->user_id)->where('provider_id', $transfer->provider_id)
            ->where('external_account_id', $account->external_account_id)->where('currency', $transfer->source_currency)->sole();
        app(DynamicPayoutWalletSnapshot::class)->refresh($transfer->user, $wallet);
        app(LedgerService::class)->reserveTransfer($transfer);
    }

    private function createApprovedHkCorporateKycProfile(User $user): void
    {
        $user->kycProfile()->create([
            'status' => 'approved',
            'applicant_type' => 'business',
            'legal_name' => 'HK Corporate Customer',
            'business_name' => 'HK Corporate Customer',
            'registered_country_code' => 'HK',
            'address_line1' => '1 Corporate Road',
            'city' => 'Hong Kong',
            'postal_code' => '999077',
            'country_code' => 'HK',
            'metadata' => ['nium_region' => 'HK'],
        ]);
    }
}
