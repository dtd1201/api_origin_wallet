<?php

namespace Tests\Feature;

use App\Models\{IntegrationProvider, KycProfile, User, UserProviderAccount, WebhookEvent};
use App\Services\Nium\{NiumCustomerOnboardingService, NiumHkSubmitKycService, NiumProviderAccountStateService, NiumWebhookService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Http, Log, Queue};
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\OwnerFirstPostgresDatabase;
use Tests\TestCase;

final class NiumKycPhaseOneReconciliationTest extends TestCase
{
    use OwnerFirstPostgresDatabase;

    private UserProviderAccount $account;
    private IntegrationProvider $provider;
    private array $payload;
    private string $attemptKey;

    private function normalizeMetadataKeyOrder(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->normalizeMetadataKeyOrder($item);
            }
        }

        return $value;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();
        config(['services.nium.client_id' => 'synthetic-client',
            'services.nium.webhook.static_header_name' => 'x-partner-key',
            'services.nium.webhook.static_header_value' => 'synthetic-webhook-key']);
        $this->provider = IntegrationProvider::query()->firstOrCreate(['code' => 'nium'], ['name' => 'Nium', 'status' => 'active']);
        $user = User::factory()->create();
        $profile = KycProfile::query()->create(['user_id' => $user->id, 'status' => 'approved',
            'applicant_type' => 'business', 'legal_name' => 'Synthetic HK Company', 'country_code' => 'HK',
            'address_line1' => '1 Synthetic Road', 'city' => 'Hong Kong',
            'metadata' => ['nium_region' => 'HK', 'nium_kyc_type' => 'full']]);
        $person = $profile->relatedPersons()->create(['relationship_type' => 'applicant', 'status' => 'approved',
            'legal_name' => 'Synthetic Applicant', 'ownership_percentage' => 100, 'residence_country_code' => 'HK']);
        $this->account = $user->providerAccounts()->create(['provider_id' => $this->provider->id,
            'external_customer_id' => 'synthetic-customer-'.$user->id, 'customer_id_verified_at' => now(),
            'reconciliation_status' => 'reconciled', 'status' => 'pending', 'provider_status' => 'pending',
            'provider_sub_status' => 'awaiting_kyc']);
        $this->payload = ['template' => 'CUSTOMER_ENTITY_KYC_STATUS', 'clientHashId' => 'synthetic-client',
            'customerHashId' => $this->account->external_customer_id, 'entityType' => 'applicant',
            'externalId' => 'origin-wallet-applicant-'.$person->id, 'referenceId' => 'synthetic-shared-reference',
            'kycMode' => 'biometric_kyc', 'kycStatus' => 'retry'];
        $this->attemptKey = 'entity_'.str_repeat('a', 24);
        $this->account->update(['metadata' => ['nium_submit_kyc_attempts' => [$this->attemptKey => $this->attempt()],
            'nium_sandbox_simulation_submit_kyc_attempt' => ['state' => 'accepted', 'updated_at' => now()->toISOString()]]]);
        $this->observeCurrent('retry');
    }

    public function test_unique_accepted_attempt_updates_without_rewriting_submission_evidence_and_is_idempotent(): void
    {
        $event = $this->receipt();
        $before = $this->account->fresh()->metadata;
        $service = app(NiumHkSubmitKycService::class);
        $service->reconcileEntityWebhook($event, $this->account);
        $after = $this->account->fresh()->metadata;
        $attempt = $after['nium_submit_kyc_attempts'][$this->attemptKey];
        $this->assertSame('retry', $attempt['entity_kyc_status']);
        unset($attempt['entity_kyc_status'], $attempt['entity_status_updated_at']);
        $this->assertSame($before['nium_submit_kyc_attempts'][$this->attemptKey], $attempt);
        $this->assertSame($before['nium_sandbox_simulation_submit_kyc_attempt'], $after['nium_sandbox_simulation_submit_kyc_attempt']);
        $service->reconcileEntityWebhook($event, $this->account);
        $this->assertSame($after, $this->account->fresh()->metadata);
        Http::assertNothingSent();
    }

    public function test_shared_reference_incident_preserves_both_attempts_and_projects_current_retry(): void
    {
        $metadata = $this->account->fresh()->metadata;
        $metadata['nium_submit_kyc_attempts']['manual_'.str_repeat('b', 24)] = [
            ...$metadata['nium_submit_kyc_attempts'][$this->attemptKey], 'submit_kyc_log_id' => 202, 'submit_kyc_log_at' => '2026-10-02T00:00:00Z',
        ];
        $this->account->update(['metadata' => $metadata]);
        Log::spy();
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt(), $this->account);
        $after = $this->account->fresh()->metadata;
        $this->assertSame($metadata['nium_submit_kyc_attempts'], $after['nium_submit_kyc_attempts']);
        $this->assertSame('retry', collect($after['nium_entity_kyc_states'])->sole()['kyc_status']);
        Log::shouldHaveReceived('notice')->with('Nium entity KYC attempt attribution unresolved.', \Mockery::on(
            fn ($context) => $context['candidate_count'] === 2 && $context['reason'] === 'ambiguous_attempt_identity'
                && ! isset($context['payload'], $context['biometric_url']),
        ));
    }

    public function test_ambiguous_webhook_still_projects_authenticated_current_retry_without_touching_history(): void
    {
        $this->observeCurrent('initiated');
        $metadata = $this->account->fresh()->metadata;
        $metadata['nium_submit_kyc_attempts']['manual_'.str_repeat('e', 24)] = [
            ...$metadata['nium_submit_kyc_attempts'][$this->attemptKey], 'submit_kyc_log_id' => 202, 'submit_kyc_log_at' => '2026-10-02T00:00:00Z',
        ];
        $this->account->update(['metadata' => $metadata]);
        $this->mock(NiumCustomerOnboardingService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveCustomer')->once()->andReturnUsing(fn () => $this->observeCurrent('retry'));
        });
        app(NiumWebhookService::class)->handleWebhook($this->provider, $this->request($this->payload));
        $after = $this->account->fresh()->metadata;
        $this->assertSame($metadata['nium_submit_kyc_attempts'], $after['nium_submit_kyc_attempts']);
        $state = collect($after['nium_entity_kyc_states'])->sole();
        $this->assertSame('retry', $state['kyc_status']);
        $this->assertSame('nium_v5_customer_get_response', $state['source']);
    }

    public function test_unknown_concurrent_attempt_with_missing_provider_reference_blocks_attribution(): void
    {
        $metadata = $this->account->fresh()->metadata;
        $unknown = [...$this->attempt(), 'state' => 'unknown'];
        unset($unknown['provider_reference_id']);
        $metadata['nium_submit_kyc_attempts']['manual_'.str_repeat('d', 24)] = $unknown;
        $this->account->update(['metadata' => $metadata]);
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt(), $this->account);
        $this->assertSame(
            $this->normalizeMetadataKeyOrder($metadata),
            $this->normalizeMetadataKeyOrder($this->account->fresh()->metadata),
        );
    }

    #[DataProvider('unattributableAttempts')]
    public function test_incompatible_or_unaccepted_attempts_are_preserved(array $changes): void
    {
        $metadata = $this->account->fresh()->metadata;
        $metadata['nium_submit_kyc_attempts'][$this->attemptKey] = [...$this->attempt(), ...$changes];
        $this->account->update(['metadata' => $metadata]);
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt(), $this->account);
        $this->assertSame(
            $this->normalizeMetadataKeyOrder($metadata),
            $this->normalizeMetadataKeyOrder($this->account->fresh()->metadata),
        );
    }

    public static function unattributableAttempts(): array
    {
        return ['manual attempt' => [['kyc_mode' => 'manual_kyc']], 'rejected' => [['state' => 'rejected']],
            'unknown' => [['state' => 'unknown']], 'submitting' => [['state' => 'submitting']],
            'different reference' => [['provider_reference_id' => 'original-reference']],
            'different entity' => [['external_id' => 'origin-wallet-applicant-other']],
            'stakeholder' => [['entity_type' => 'individual_stakeholder']]];
    }

    public function test_manual_notification_does_not_update_a_biometric_attempt(): void
    {
        $this->payload['kycMode'] = 'manual_kyc';
        $this->observeCurrent('retry', 'manual_kyc');
        $before = $this->account->fresh()->metadata;
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt(), $this->account);
        $this->assertSame($before, $this->account->fresh()->metadata);
    }

    public function test_delayed_notification_does_not_regress_verified_state_or_attribute_history(): void
    {
        $this->observeCurrent('verified');
        $before = $this->account->fresh()->metadata;
        app(NiumProviderAccountStateService::class)->recordVerifiedNotificationDetails(
            $this->account, $this->payload, 'nium_webhook_notification:customer_entity_kyc_status',
        );
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt(), $this->account);
        $after = $this->account->fresh()->metadata;
        $this->assertSame($before['nium_entity_kyc_states'], $after['nium_entity_kyc_states']);
        $this->assertSame($before['nium_submit_kyc_attempts'], $after['nium_submit_kyc_attempts']);
    }

    #[DataProvider('identityConflicts')]
    public function test_identity_conflicts_do_not_mutate_kyc_metadata(array $changes): void
    {
        $before = $this->account->fresh()->metadata;
        try {
            app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->receipt($changes), $this->account);
            $this->fail('Conflicting entity identity was accepted.');
        } catch (RuntimeException) {
            $this->assertSame($before, $this->account->fresh()->metadata);
        }
    }

    public static function identityConflicts(): array
    {
        return ['customer' => [['customerHashId' => 'other-customer']],
            'missing customer' => [['customerHashId' => null]],
            'person' => [['externalId' => 'origin-wallet-applicant-999999999']],
            'role' => [['entityType' => 'individual_stakeholder']]];
    }

    public function test_synthetic_or_unverified_receipt_is_rejected_without_mutation(): void
    {
        $before = $this->account->fresh()->metadata;
        try {
            app(NiumHkSubmitKycService::class)->reconcileEntityWebhook(new WebhookEvent(['payload' => $this->payload]));
            $this->fail('Synthetic receipt was accepted.');
        } catch (RuntimeException) {
            $this->assertSame($before, $this->account->fresh()->metadata);
        }
    }

    public function test_in_flight_retrieval_cannot_erase_a_concurrent_submit_attempt(): void
    {
        $stale = NiumProviderAccountStateService::kycMetadataSnapshot($this->account->fresh());
        $metadata = $this->account->fresh()->metadata;
        $metadata['nium_submit_kyc_attempts']['manual_'.str_repeat('c', 24)] = ['state' => 'unknown', 'kyc_mode' => 'biometric_kyc'];
        $this->account->update(['metadata' => $metadata]);
        $before = $this->account->fresh()->getAttributes();
        try {
            app(NiumProviderAccountStateService::class)->applyAuthenticatedState($this->account, [
                'customerHashId' => $this->account->external_customer_id, 'status' => 'clear',
                'applicant' => [...$this->payload, 'kycStatus' => 'initiated'],
            ], 'nium_v5_customer_get_response', expectedKycMetadata: $stale);
            $this->fail('Stale retrieval overwrote KYC state.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('changed during customer retrieval', $exception->getMessage());
            $this->assertSame($before, $this->account->fresh()->getAttributes());
        }
    }

    public function test_overlapping_get_is_fenced_even_when_status_and_clock_are_unchanged(): void
    {
        $this->freezeTime();
        $this->observeCurrent('retry');
        $snapshot = NiumProviderAccountStateService::kycMetadataSnapshot($this->account->fresh());
        $this->observeCurrent('retry');
        $before = $this->account->fresh()->metadata;
        try {
            app(NiumProviderAccountStateService::class)->applyAuthenticatedState($this->account, [
                'customerHashId' => $this->account->external_customer_id,
                'applicant' => [...$this->payload, 'kycStatus' => 'initiated'],
            ], 'nium_v5_customer_get_response', expectedKycMetadata: $snapshot);
            $this->fail('Overlapping retrieval was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('changed during customer retrieval', $exception->getMessage());
            $this->assertSame($before, $this->account->fresh()->metadata);
        }
    }

    public function test_retrieval_preserves_unrelated_metadata_written_while_in_flight(): void
    {
        $snapshot = NiumProviderAccountStateService::kycMetadataSnapshot($this->account->fresh());
        $metadata = $this->account->fresh()->metadata;
        $metadata['nium_sandbox_simulation_submit_kyc_attempt']['state'] = 'response_review';
        $this->account->update(['metadata' => $metadata]);
        $updated = app(NiumProviderAccountStateService::class)->applyAuthenticatedState($this->account, [
            'customerHashId' => $this->account->external_customer_id, 'applicant' => $this->payload,
        ], 'nium_v5_customer_get_response', expectedKycMetadata: $snapshot);
        $this->assertSame($metadata['nium_sandbox_simulation_submit_kyc_attempt'],
            $updated->metadata['nium_sandbox_simulation_submit_kyc_attempt']);
        $this->assertSame($metadata['nium_submit_kyc_attempts'], $updated->metadata['nium_submit_kyc_attempts']);
    }

    public function test_webhook_authentication_and_entity_ownership_precede_customer_retrieval_and_mutation(): void
    {
        $this->mock(NiumCustomerOnboardingService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('retrieveCustomer'));
        $before = $this->account->fresh()->metadata;
        foreach ([['x-partner-key' => 'wrong'], ['clientHashId' => 'wrong'], ['externalId' => 'origin-wallet-applicant-999999999']] as $changes) {
            $payload = [...$this->payload, ...array_diff_key($changes, ['x-partner-key' => true])];
            try {
                app(NiumWebhookService::class)->handleWebhook($this->provider, $this->request($payload, $changes['x-partner-key'] ?? 'synthetic-webhook-key'));
                $this->fail('Unverified webhook was accepted.');
            } catch (\Throwable $exception) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $exception);
                $this->assertSame($before, $this->account->fresh()->metadata);
            }
        }
    }

    public function test_authenticated_webhook_fetches_current_retry_before_attribution_and_deduplicates_receipt(): void
    {
        $this->mock(NiumCustomerOnboardingService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveCustomer')->once()->andReturnUsing(function (): UserProviderAccount {
                return $this->observeCurrent('retry');
            });
        });
        $request = $this->request($this->payload);
        $request->headers->set('x-request-id', 'synthetic-stable-delivery');
        $service = app(NiumWebhookService::class);
        $service->handleWebhook($this->provider, $request);
        $after = $this->account->fresh()->metadata;
        $service->handleWebhook($this->provider, $request);
        $this->assertSame($after, $this->account->fresh()->metadata);
        $this->assertSame('retry', $after['nium_submit_kyc_attempts'][$this->attemptKey]['entity_kyc_status']);
        $this->assertSame(1, WebhookEvent::query()->where('event_id', 'synthetic-stable-delivery')->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function observeCurrent(string $status, string $mode = 'biometric_kyc'): UserProviderAccount
    {
        return app(NiumProviderAccountStateService::class)->applyAuthenticatedState($this->account, [
            'customerHashId' => $this->account->external_customer_id, 'status' => 'pending', 'subStatus' => 'awaiting_kyc',
            'applicant' => ['externalId' => $this->payload['externalId'], 'referenceId' => $this->payload['referenceId'],
                'kycMode' => $mode, 'kycStatus' => $status],
        ], 'nium_v5_customer_get_response');
    }

    private function attempt(): array
    {
        return ['state' => 'accepted', 'entity_type' => 'applicant', 'external_id' => $this->payload['externalId'],
            'provider_reference_id' => $this->payload['referenceId'], 'kyc_mode' => 'biometric_kyc',
            'submit_kyc_log_id' => 101, 'submit_kyc_log_at' => '2026-10-01T00:00:00Z', 'updated_at' => '2026-10-01T00:00:00Z'];
    }

    private function receipt(array $changes = []): WebhookEvent
    {
        return WebhookEvent::query()->create(['provider_id' => $this->provider->id, 'event_id' => fake()->uuid(),
            'event_type' => 'CUSTOMER_ENTITY_KYC_STATUS', 'external_resource_id' => $this->account->external_customer_id,
            'payload' => [...$this->payload, ...$changes], 'processing_status' => 'processed', 'processed_at' => now()]);
    }

    private function request(array $payload, string $key = 'synthetic-webhook-key'): Request
    {
        $request = Request::create('/api/webhooks/providers/nium', 'POST', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, JSON_THROW_ON_ERROR));
        $request->headers->set('x-partner-key', $key);
        $request->headers->set('x-request-id', fake()->uuid());
        return $request;
    }
}
