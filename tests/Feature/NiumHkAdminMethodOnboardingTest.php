<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Nium\{ContinueNiumCustomerOnboardingJob, SubmitNiumHkEntityKycJob};
use App\Models\{ApiRequestLog, AuditLog, IntegrationProvider, KycDocument, KycProfile, KycProviderSubmission, NiumApiExchangeEvidence, User, UserProviderAccount, WebhookEvent};
use App\Services\Aml\AmlScreeningService;
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Integrations\DataObjects\ProviderOnboardingResult;
use App\Services\Nium\{NiumCurrentBiometricKyc, NiumCustomerDocumentPreparationService, NiumCustomerOnboardingService, NiumFileService, NiumHkApprovedKycMethod, NiumHkApprovedKycWorkflow, NiumHkManualSubmitKycService, NiumHkSubmitKycService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Http\Client\{ConnectionException, Response};
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\OwnerFirstPostgresDatabase;
use Tests\TestCase;

final class NiumHkAdminMethodOnboardingTest extends TestCase
{
    use OwnerFirstPostgresDatabase;

    private function approved(array $context, string $method = 'manual_kyc', bool $initiated = true): KycProviderSubmission
    {
        $admin = $this->admin();
        $context['user']->update(['kyc_status' => 'verified', 'status' => 'active']);
        $submission = KycProviderSubmission::query()->create([
            'user_id' => $context['user']->id, 'kyc_profile_id' => $context['profile']->id,
            'provider_id' => $context['provider']->id, 'provider_account_id' => $context['account']->id,
            'status' => 'pending', 'reviewed_by_user_id' => $admin->id, 'reviewed_at' => now(),
            'metadata' => ['approved_applicant_kyc_method' => $method,
                'approved_applicant_kyc_profile_id' => $context['profile']->id,
                'applicant_kyc_workflow' => ['state' => 'queued', 'condition' => null]],
        ]);
        $this->mock(ProviderOnboardingReadinessService::class, function (MockInterface $mock) use ($submission): void {
            $mock->shouldReceive('assertReady')->andReturnUsing(fn () => $submission->fresh());
        });
        // Orchestration fixtures model an explicit authorized submission action.
        // Tests of approval/background admission opt out to retain no initiation.
        return $method === 'manual_kyc' && $initiated
            ? app(NiumHkApprovedKycMethod::class)->initiateManual($context['user'], $admin) : $submission;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->create(['role_code' => 'admin']);
        return $admin;
    }

    private function token(User $user): string
    {
        $token = Str::random(80);
        \App\Models\ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phase03-offline',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        return $token;
    }

    private function pendingApplication(): array
    {
        Queue::fake();
        $context = $this->context();
        $context['account']->delete();
        $context['profile']->update(['status' => 'submitted']);
        $context['user']->update(['kyc_status' => 'pending', 'status' => 'pending']);
        $context['profile']->documents()->create(['type' => 'business_registration', 'status' => 'submitted',
            'file_url' => 'private://synthetic-registration']);
        $this->mock(AmlScreeningService::class, fn (MockInterface $mock) => $mock->shouldReceive('assertProfileClear')->andReturn(false));
        return $context;
    }

    private function advance(array $context): array
    {
        return app(NiumHkApprovedKycWorkflow::class)->advance($context['user']->fresh(), $context['provider']);
    }

    public function test_admin_manual_approval_commits_method_but_waits_for_explicit_submit_without_dispatch(): void
    {
        $context = $this->pendingApplication();
        $admin = $this->admin();
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $response = $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve',
            ['applicant_kyc_method' => 'manual_kyc']);
        $response->assertStatus(202)->assertJsonPath('applicant_kyc.approved_method', 'manual_kyc');
        $this->assertSame('verified', $context['profile']->fresh()->status);
        $this->assertSame('manual_kyc', app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        $this->assertSame(1, AuditLog::query()->where('action', 'kyc.applicant_method_approved')->count());
        $response->assertJsonPath('applicant_kyc.workflow_state', 'awaiting_admin_submit');
        Queue::assertNotPushed(ContinueNiumCustomerOnboardingJob::class);
        $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve',
            ['applicant_kyc_method' => 'manual_kyc'])->assertOk();
        Queue::assertNotPushed(ContinueNiumCustomerOnboardingJob::class);
        $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve',
            ['applicant_kyc_method' => 'biometric_kyc'])->assertStatus(422);
    }

    public static function biometricSelections(): array
    {
        return ['explicit' => [['applicant_kyc_method' => 'biometric_kyc']], 'legacy omitted' => [[]]];
    }

    #[DataProvider('biometricSelections')]
    public function test_biometric_and_legacy_approval_reuse_existing_onboarding(array $input): void
    {
        $context = $this->pendingApplication();
        $submission = null;
        $this->mock(ProviderOnboardingReadinessService::class, function (MockInterface $mock) use (&$submission, $context): void {
            $mock->shouldReceive('assertReady')->once()->andReturnUsing(function () use (&$submission, $context) {
                return $submission = KycProviderSubmission::query()->where('user_id', $context['user']->id)->sole();
            });
        });
        $context['account']->exists = false;
        $context['account']->save();
        $account = $context['account'];
        $this->mock(NiumCustomerOnboardingService::class, function (MockInterface $mock) use ($account): void {
            $mock->shouldReceive('beginOnboarding')->once()->andReturn(new ProviderOnboardingResult($account, 'pending', 'awaiting_kyc', 'Synthetic existing flow.'));
        });
        $admin = $this->admin();
        $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve', $input)->assertOk();
        $this->assertSame('biometric_kyc', app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        $this->assertSame('submitted', $submission->fresh()->status);
        $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve', $input)->assertOk();
        Queue::assertNotPushed(ContinueNiumCustomerOnboardingJob::class);
    }

    public function test_invalid_and_unauthorized_admin_selection_cannot_commit(): void
    {
        $context = $this->pendingApplication();
        $url = '/api/admin/users/'.$context['user']->id.'/kyc-profile/approve';
        $this->withToken($this->token($this->admin()))->postJson($url, ['applicant_kyc_method' => 'automatic'])->assertStatus(422);
        $support = User::factory()->create();
        $support->roles()->create(['role_code' => 'support_agent']);
        $this->withToken($this->token($support))->postJson($url, ['applicant_kyc_method' => 'manual_kyc'])->assertForbidden();
        $this->assertNull(app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        $this->assertSame('submitted', $context['profile']->fresh()->status);
    }

    public static function customerMethodInputs(): array
    {
        return [
            'request method' => [['applicant_kyc_method' => 'biometric_kyc']],
            'approved method' => [['approved_applicant_kyc_method' => 'biometric_kyc']],
            'metadata method' => [['metadata' => ['applicant_kyc_method' => 'biometric_kyc']]],
            'metadata approved method' => [['metadata' => ['approved_applicant_kyc_method' => 'biometric_kyc']]],
        ];
    }

    #[DataProvider('customerMethodInputs')]
    public function test_customer_method_input_cannot_override_approval(array $input): void
    {
        $context = $this->context();
        $this->approved($context);
        $this->withToken($this->token($context['user']))->putJson('/api/user/users/'.$context['user']->id.'/kyc-profile',
            $input)->assertStatus(422);
        $this->assertSame('manual_kyc', app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
    }

    public function test_existing_customer_cannot_be_converted_by_new_manual_approval(): void
    {
        $context = $this->pendingApplication();
        $context['account']->exists = false;
        $context['account']->save();
        $admin = $this->admin();
        $this->withToken($this->token($admin))->postJson('/api/admin/users/'.$context['user']->id.'/kyc-profile/approve',
            ['applicant_kyc_method' => 'manual_kyc'])->assertStatus(422);
        $this->assertSame('submitted', $context['profile']->fresh()->status);
        $this->assertNull(app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        Queue::assertNotPushed(ContinueNiumCustomerOnboardingJob::class);
    }

    public function test_manual_workflow_submits_once_with_stable_key_and_no_second_approval(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $io = $this->transport($context);
        $first = $this->advance($context);
        $again = $this->advance($context);
        $this->assertSame('accepted', $first['state']);
        $this->assertSame('accepted', $again['state']);
        $this->assertSame(1, $io->posts);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame('submitted', $submission->fresh()->status); // Customer onboarding, not KYC approval.
        $this->assertSame('under_review', $context['account']->fresh()->status);
        $this->assertSame(0, \App\Models\KycProfileCorrection::query()->count());
        $this->assertSame('manual_kyc', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['approved_method']);
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
        $this->assertSame('approved-applicant-manual:'.$submission->id.':'.$context['profile']->id.':'.$context['account']->id,
            app(NiumHkApprovedKycWorkflow::class)->idempotencyKey($submission, $context['account']));
    }

    public static function ineligibleStatuses(): array
    {
        return [['initiated'], ['submitted'], ['approved'], ['rejected'], [null]];
    }

    #[DataProvider('ineligibleStatuses')]
    public function test_ineligible_provider_status_holds_manual_without_biometric_fallback(?string $status): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context, allowPost: false);
        $io->currentStatus = $status;
        $result = $this->advance($context);
        $this->assertSame('waiting_provider_eligibility', $result['state']);
        $this->assertSame('provider_applicant_eligibility_unverified', $result['condition']);
        $this->assertSame(0, $io->posts);
        $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
    }

    public function test_manual_customer_creation_reuses_existing_contract_without_mode_fields(): void
    {
        $context = $this->context();
        $this->approved($context);
        $account = $context['account'];
        $account->update(['external_customer_id' => null, 'customer_id_verified_at' => null]);
        $this->mock(NiumCustomerOnboardingService::class, function (MockInterface $mock) use ($account): void {
            $mock->shouldReceive('beginOnboarding')->once()->andReturnUsing(function () use ($account) {
                $account->update(['external_customer_id' => 'synthetic-created-customer', 'customer_id_verified_at' => now()]);
                return new ProviderOnboardingResult($account->fresh(), 'pending', 'awaiting_kyc', 'Synthetic creation.');
            });
            $mock->shouldReceive('retrieveCustomer')->once()->andReturnUsing(function ($account, $user, $verifiedCustomerHashId = null, $requestId = null, &$retrievedPayload = null) {
                $retrievedPayload = ['applicant' => ['kycMode' => 'biometric_kyc', 'kycStatus' => 'kyc_required']];
                return $account;
            });
        });
        $this->assertSame('waiting_provider_eligibility', $this->advance($context)['state']);
        $this->assertSame(1, $context['user']->providerAccounts()->count());
        // Contract field assertions belong to the actual unchanged payload tests;
        // the orchestration does not accept or pass any mode parameter to create.
    }

    public function test_preparation_waits_and_polls_existing_files_without_duplicate_upload(): void
    {
        $context = $this->context();
        $this->approved($context);
        $context['document']->update(['metadata' => [...$context['document']->metadata, 'nium_file_state' => 'PROCESSING']]);
        $this->mock(NiumFileService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createFile');
            $mock->shouldReceive('refreshDocumentState')->once()->andReturn(['state' => 'PROCESSING']);
        });
        $io = $this->transport($context, allowPost: false);
        $result = $this->advance($context);
        $this->assertSame('waiting_documents', $result['state']);
        $this->assertSame('documents_processing', $result['condition']);
        $this->assertTrue($result['retry']);
        $this->assertSame(0, $io->posts);
    }

    public function test_existing_file_service_prepares_new_documents_and_retains_trusted_evidence(): void
    {
        $context = $this->context(withUpload: false);
        $this->approved($context);
        foreach ([$context['document'], $context['address']] as $document) {
            $document->update(['metadata' => ['nium_document_type' => $document->type]]);
        }
        $this->mock(NiumFileService::class, function (MockInterface $mock) use ($context): void {
            $mock->shouldReceive('createFile')->twice()->andReturnUsing(function (KycDocument $document) use ($context): array {
                $this->assertSame(0, DB::transactionLevel());
                $fileId = (string) Str::uuid();
                $document->update(['metadata' => [...$document->metadata, 'nium_file_id' => $fileId, 'nium_file_state' => 'AVAILABLE']]);
                $this->upload($context, $document);
                return ['id' => $fileId, 'state' => 'AVAILABLE'];
            });
            $mock->shouldNotReceive('refreshDocumentState');
        });
        $io = $this->transport($context);
        $this->assertSame('accepted', $this->advance($context)['state']);
        $this->assertSame('accepted', $this->advance($context)['state']);
        $this->assertSame(1, $io->posts);
        $this->assertSame(2, ApiRequestLog::query()->where('request_method', 'POST')->whereNull('operation')->count());
    }

    public function test_unknown_file_upload_is_not_repeated_on_orchestration_retry(): void
    {
        $context = $this->context(withUpload: false);
        $this->approved($context);
        $context['document']->update(['metadata' => ['nium_document_type' => 'passport']]);
        $this->mock(NiumFileService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createFile')->once()->andThrow(new ConnectionException('Synthetic uncertain file upload.'));
        });
        $io = $this->transport($context, allowPost: false);
        $this->assertSame('waiting_documents', $this->advance($context)['state']);
        $this->assertSame('waiting_documents', $this->advance($context)['state']);
        $this->assertSame('unknown', $context['document']->fresh()->metadata['nium_manual_file_upload_outcome']);
        $this->assertSame(0, $io->posts);
    }

    public function test_competing_orchestration_and_biometric_claim_cannot_double_submit(): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context);
        $io->onPost = function () use ($context): void {
            $this->assertSame('submitting', $this->advance($context)['state']);
            try {
                app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc'));
                $this->fail('Competing Biometric claim ignored Manual intent.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('persisted Admin-approved', $exception->getMessage());
            }
        };
        $this->assertSame('accepted', $this->advance($context)['state']);
        $this->assertSame(1, $io->posts);
        $this->assertCount(1, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
    }

    #[DataProvider('manualAndBiometricApprovals')]
    public function test_manual_applicant_intent_does_not_block_stakeholder_submission(string $method): void
    {
        $context = $this->context();
        $this->approved($context, $method, false);
        app(NiumHkApprovedKycMethod::class)->initiateManual($context['user'], $this->admin());
        $person = $context['profile']->relatedPersons()->create(['relationship_type' => 'director', 'status' => 'approved',
            'legal_name' => 'Synthetic Stakeholder', 'residence_country_code' => 'VN']);
        $stakeholderContext = [...$context, 'person' => $person];
        $this->document($stakeholderContext);
        $event = $this->event($context, 'kyc_required');
        $event->update(['payload' => [...$event->payload, 'entityType' => 'individual_stakeholder', 'externalId' => 'origin-wallet-stakeholder-'.$person->id]]);
        $io = $this->transport($context);
        $io->responseChanges = ['entityType' => 'individual_stakeholder', 'externalId' => 'origin-wallet-stakeholder-'.$person->id];
        $this->assertSame('accepted', app(NiumHkSubmitKycService::class)->submit($event));
        $this->assertSame('individual_stakeholder', $io->payload['entityType']);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame(1, $io->posts);
    }

    public function test_biometric_approved_application_preserves_existing_automatic_payload(): void
    {
        $context = $this->context();
        $this->approved($context, 'biometric_kyc');
        $io = $this->transport($context);
        $io->responseMode = 'biometric_kyc';
        $this->assertSame('accepted', app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc')));
        $this->assertSame('biometric_kyc', $io->payload['kycMode']);
        $this->assertArrayNotHasKey('fileIds', $io->payload['proofOfIdentityDocument'][0]);
        $this->assertSame(1, $io->posts);
        $this->assertSame(0, $io->gets);
    }

    public function test_missing_poa_holds_with_specific_contract_prerequisite(): void
    {
        $context = $this->context(withAddress: false);
        $this->approved($context);
        $io = $this->transport($context, allowPost: false);
        $result = $this->advance($context);
        $this->assertSame('waiting_documents', $result['state']);
        $this->assertSame('proof_of_address_contract_unverified', $result['condition']);
        $this->assertSame(0, $io->posts);
    }

    public function test_unapproved_document_holds_without_upload_or_submission(): void
    {
        $context = $this->context();
        $this->approved($context);
        $context['document']->update(['status' => 'pending']);
        $this->mock(NiumFileService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('createFile', 'refreshDocumentState'));
        $io = $this->transport($context, allowPost: false);
        $this->assertSame('manual_document_prerequisite_missing', $this->advance($context)['condition']);
        $this->assertSame(0, $io->posts);
    }

    public function test_persisted_manual_intent_blocks_all_biometric_claims_but_not_stakeholders(): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context, allowPost: false);
        try {
            app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc'));
            $this->fail('Automatic Biometric claim ignored persisted Manual approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('persisted Admin-approved', $exception->getMessage());
        }
        try {
            app(NiumHkManualSubmitKycService::class)->submit($context['user']);
            $this->fail('Legacy Applicant submission ignored persisted Manual approval.');
        } catch (RuntimeException) {
            $this->assertSame(0, $io->posts);
        }
        $this->assertSame(0, ApiRequestLog::query()->where('operation', 'submit_kyc')->count());
        app(NiumHkSubmitKycService::class)->assertNoIndependentManualSubmission($context['account'], 'individual_stakeholder');
    }

    public static function manualAndBiometricApprovals(): array
    {
        return [['manual_kyc'], ['biometric_kyc']];
    }

    public static function existingApprovalMethods(): array
    {
        return [['biometric_kyc'], [null]];
    }

    #[DataProvider('existingApprovalMethods')]
    public function test_existing_biometric_or_legacy_approval_can_explicitly_initiate_manual(?string $method): void
    {
        $context = $this->context();
        $submission = $this->approved($context, $method ?? 'biometric_kyc', false);
        if ($method === null) {
            $metadata = $submission->metadata;
            unset($metadata['approved_applicant_kyc_method'], $metadata['approved_applicant_kyc_profile_id']);
            $submission->update(['metadata' => $metadata]);
        }
        $io = $this->transport($context);
        $io->currentMode = 'biometric_kyc';
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted')
            ->assertJsonPath('applicant_kyc.approved_method', $method)->assertJsonPath('biometric_url', null);
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted');
        $this->assertSame(1, $io->posts);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame($method, app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        $this->assertTrue(app(NiumHkApprovedKycMethod::class)->manualInitiated($submission->fresh()));
    }

    public static function completedBiometricHistories(): array
    {
        return [['accepted', true], ['accepted', false], ['rejected', true]];
    }

    #[DataProvider('completedBiometricHistories')]
    public function test_completed_biometric_history_allows_one_manual_post_and_preserves_evidence(string $state, bool $withAttempt): void
    {
        $context = $this->context();
        $submission = $this->approved($context, 'biometric_kyc', false);
        $submission->update(['status' => 'approved', 'approved_at' => now()->subDay()]);
        $approvalBefore = $submission->fresh()->only(['reviewed_at', 'reviewed_by_user_id']);
        app(NiumHkApprovedKycMethod::class)->initiateManual($context['user'], $this->admin());
        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertNotNull($submission->fresh()->approved_at);
        $request = ['region' => 'HK', 'entityType' => 'applicant', 'kycMode' => 'biometric_kyc',
            'entityReferenceId' => $context['reference']];
        $response = ['entityType' => 'applicant', 'externalId' => $context['external'],
            'referenceId' => $context['reference'], 'kycMode' => 'biometric_kyc', 'kycStatus' => 'initiated',
            'biometricUrl' => 'https://idv.nium.test/historical-session'];
        $log = $this->capture($context, 'POST', '/api/v5/client/[REDACTED]/customer/[REDACTED]/submitKyc',
            $request, $response, $state === 'accepted' ? 200 : 400,
            operation: 'submit_kyc', reference: 'historical-biometric-operation');
        $key = 'entity_'.str_repeat('b', 24);
        $attempt = ['entity_type' => 'applicant', 'external_id' => $context['external'], 'kyc_mode' => 'biometric_kyc',
            'state' => $state, 'provider_reference_id' => $context['reference'], 'submit_kyc_log_id' => $log->id,
            'biometric_url' => $response['biometricUrl'], 'submit_kyc_log_at' => $log->created_at->toISOString()];
        if ($withAttempt) {
            $context['account']->update(['metadata' => ['nium_submit_kyc_attempts' => [$key => $attempt]]]);
        }
        $logBefore = $log->fresh()->getRawOriginal();
        $evidenceBefore = $log->niumExchangeEvidence->fresh()->getRawOriginal();
        $io = $this->transport($context);
        $io->currentMode = 'biometric_kyc';
        $io->currentStatus = 'retry';
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted');
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted');
        $this->assertSame(1, $io->posts);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        if ($withAttempt) {
            $this->assertStrictJson($attempt, $context['account']->fresh()->metadata['nium_submit_kyc_attempts'][$key]);
        }
        $this->assertSame($logBefore, $log->fresh()->getRawOriginal());
        $this->assertSame($evidenceBefore, $log->niumExchangeEvidence->fresh()->getRawOriginal());
        $this->assertEquals($approvalBefore, $submission->fresh()->only(array_keys($approvalBefore)));
        $this->assertSame('biometric_kyc', app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
    }

    public static function manualComplianceReadiness(): array
    {
        return [['clear', true], ['pending_review', false]];
    }

    #[DataProvider('manualComplianceReadiness')]
    public function test_previously_approved_customer_keeps_real_aml_readiness_gate(string $decision, bool $allowed): void
    {
        $context = $this->context();
        $submission = $this->approved($context, 'biometric_kyc', false);
        $submission->update(['status' => 'approved', 'approved_at' => now()->subDay()]);
        $context['profile']->amlScreenings()->create(['user_id' => $context['user']->id,
            'subject_type' => 'applicant', 'subject_id' => $context['person']->id,
            'subject_name' => 'Synthetic Applicant', 'status' => 'completed', 'compliance_decision' => $decision]);
        $this->app->forgetInstance(ProviderOnboardingReadinessService::class);
        $io = $this->transport($context, allowPost: $allowed);
        $this->manualAction($context)->assertStatus($allowed ? 200 : 409)
            ->assertJsonPath('state', $allowed ? 'accepted' : 'blocked');
        $this->assertSame($allowed ? 1 : 0, $io->posts);
        if (! $allowed) {
            $this->assertSame(0, $io->gets);
            $this->assertTrue(AuditLog::query()->where('action', 'provider_onboarding.blocked')->exists());
        }
    }

    public function test_explicit_manual_intent_fences_biometric_before_any_manual_reservation(): void
    {
        $context = $this->context();
        $this->approved($context, 'biometric_kyc', false);
        app(NiumHkApprovedKycMethod::class)->initiateManual($context['user'], $this->admin());
        $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $this->expectException(RuntimeException::class);
        app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc'));
    }

    public function test_unknown_outcome_duplicate_webhook_and_job_do_not_replay_or_fallback(): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context);
        $io->connectionFailure = true;
        $this->assertSame('unknown', $this->advance($context)['state']);
        $before = $context['account']->fresh()->metadata;
        $job = new ContinueNiumCustomerOnboardingJob($context['user']->id, $context['provider']->id);
        $job->handle(app(NiumCustomerDocumentPreparationService::class), app(NiumCustomerOnboardingService::class), app(ComplianceEvidenceService::class));
        $event = $this->event($context, 'kyc_required');
        $webhookJob = new SubmitNiumHkEntityKycJob($event->id);
        $webhookJob->handle(app(NiumHkSubmitKycService::class));
        $webhookJob->handle(app(NiumHkSubmitKycService::class));
        $this->assertSame(1, $io->posts);
        $this->assertStrictJson($before, $context['account']->fresh()->metadata);
        $this->assertSame('unknown', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['workflow_state']);
    }

    public function test_pruned_attempt_remains_blocked_by_durable_reservation(): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context);
        $this->advance($context);
        $metadata = $context['account']->fresh()->metadata;
        unset($metadata['nium_submit_kyc_attempts']);
        $context['account']->update(['metadata' => $metadata]);
        $result = $this->advance($context);
        $this->assertSame('blocked', $result['state']);
        $this->assertSame('reservation_requires_review', $result['condition']);
        $this->assertSame(1, $io->posts);
        $this->assertSame($metadata['nium_independent_manual_kyc_reference'], $context['account']->fresh()->metadata['nium_independent_manual_kyc_reference']);
    }

    public static function uncertainOrRejectedResponses(): array
    {
        return ['rejected' => [400, null, 'rejected'], 'unknown' => [500, null, 'unknown'],
            'review' => [200, [], 'response_review']];
    }

    #[DataProvider('uncertainOrRejectedResponses')]
    public function test_terminal_submission_outcomes_remain_visible_and_cannot_replay(int $status, ?array $changes, string $state): void
    {
        $context = $this->context();
        $this->approved($context);
        $io = $this->transport($context);
        $io->responseStatus = $status;
        $io->responseChanges = $changes;
        $this->assertSame($state, $this->advance($context)['state']);
        $this->assertSame($state, $this->advance($context)['state']);
        $this->assertSame($state, app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['workflow_state']);
        $this->assertSame(1, $io->posts);
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
    }

    public function test_invalidated_submission_cannot_be_marked_submitted_or_reach_transport(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $submission->update(['status' => 'failed']);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        // The mocked readiness result is deliberately stale; admission must be
        // rechecked under the shared owner/account lock before tracking changes.
        $this->assertSame('blocked', $this->advance($context)['state']);
        $this->assertSame('failed', $submission->fresh()->status);
        $this->assertNull($submission->fresh()->submitted_at);
    }

    public function test_job_created_before_approval_waits_for_explicit_manual_action(): void
    {
        $context = $this->context();
        $job = new ContinueNiumCustomerOnboardingJob($context['user']->id, $context['provider']->id);
        $this->approved($context, initiated: false);
        $io = $this->transport($context, allowPost: false);
        $io->currentMode = 'biometric_kyc';
        $job->handle(app(NiumCustomerDocumentPreparationService::class), app(NiumCustomerOnboardingService::class), app(ComplianceEvidenceService::class));
        $this->assertSame('awaiting_admin_submit', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['workflow_state']);
        $this->assertSame(0, $io->gets);
        $this->assertSame(0, $io->posts);
    }

    public function test_response_allowlist_separates_intent_provider_state_and_private_evidence(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $io = $this->transport($context, allowPost: false);
        $io->currentMode = 'biometric_kyc';
        $io->currentStatus = 'submitted';
        $this->advance($context);
        $submission->refresh()->update(['metadata' => [...$submission->metadata, 'secret' => 'must-not-serialize']]);
        $status = app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user']);
        $this->assertSame(['approved_method', 'provider_mode', 'current_status', 'workflow_state', 'condition', 'biometric_url'], array_keys($status));
        $this->assertSame('manual_kyc', $status['approved_method']);
        $this->assertSame('biometric_kyc', $status['provider_mode']);
        $this->assertNull($status['biometric_url']);
        $this->assertStringNotContainsString('must-not-serialize', json_encode($status, JSON_THROW_ON_ERROR));
    }

    public function test_manual_acceptance_and_authoritative_current_status_remain_distinct(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $io = $this->transport($context);
        $this->advance($context);
        $before = $context['account']->fresh()->metadata['nium_submit_kyc_attempts'];
        $io->currentStatus = 'approved';
        app(NiumCustomerOnboardingService::class)->retrieveCustomer($context['account']->fresh());
        $status = app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user']);
        $this->assertSame('approved', $status['current_status']);
        $this->assertSame('accepted', $status['workflow_state']);
        $this->assertSame('manual_kyc', $status['approved_method']);
        $this->assertSame('manual_kyc', $submission->fresh()->metadata['approved_applicant_kyc_method']);
        $this->assertStrictJson($before, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
        $this->assertSame(1, $io->posts);
    }

    public function test_malformed_committed_method_fails_closed_in_jobs_and_response(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $submission->update(['metadata' => [...$submission->metadata, 'approved_applicant_kyc_method' => 'automatic']]);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $status = app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user']);
        $this->assertSame('invalid_approval', $status['condition']);
        $this->assertNull($status['biometric_url']);
        $this->expectException(RuntimeException::class);
        (new ContinueNiumCustomerOnboardingJob($context['user']->id, $context['provider']->id))
            ->handle(app(NiumCustomerDocumentPreparationService::class), app(NiumCustomerOnboardingService::class), app(ComplianceEvidenceService::class));
    }

    public function test_approval_transaction_rollback_cannot_dispatch_or_persist_manual_method(): void
    {
        $context = $this->pendingApplication();
        $admin = $this->admin();
        try {
            OwnerFirst::users([$context['user']->id], function () use ($context, $admin): void {
                $profile = $context['profile']->fresh();
                $profile->update(['status' => 'verified', 'reviewed_by_user_id' => $admin->id, 'reviewed_at' => now()]);
                app(ComplianceEvidenceService::class)->prepareNiumSubmission($profile, $admin->id, null);
                app(NiumHkApprovedKycMethod::class)->bindApproval($profile, $admin, 'manual_kyc', 'submitted');
                throw new RuntimeException('Synthetic approval rollback.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic approval rollback.', $exception->getMessage());
        }
        $this->assertSame('submitted', $context['profile']->fresh()->status);
        $this->assertNull(app(NiumHkApprovedKycMethod::class)->forUser($context['user']->id));
        Queue::assertNotPushed(ContinueNiumCustomerOnboardingJob::class);
        $this->assertSame(0, AuditLog::query()->where('action', 'kyc.applicant_method_approved')->count());
    }

    private function manualAction(array $context, ?User $admin = null): \Illuminate\Testing\TestResponse
    {
        return $this->withToken($this->token($admin ?? $this->admin()))->postJson(
            '/api/admin/users/'.$context['user']->id.'/kyc-profile/submit-manual-kyc');
    }

    public function test_authorized_manual_action_submits_independently_and_duplicates_keep_one_operation(): void
    {
        $context = $this->context();
        $submission = $this->approved($context, initiated: false);
        $reviewedAt = $submission->reviewed_at->toISOString();
        $io = $this->transport($context);
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted')
            ->assertJsonPath('biometric_url', null)->assertJsonPath('applicant_kyc.current_status', 'kyc_required');
        $marker = $submission->fresh()->metadata['applicant_kyc_workflow']['admin_initiation'];
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'accepted');
        $this->assertSame(1, $io->posts);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame($reviewedAt, $submission->fresh()->reviewed_at->toISOString());
        $this->assertStrictJson($marker, $submission->fresh()->metadata['applicant_kyc_workflow']['admin_initiation']);
        $this->assertSame(1, AuditLog::query()->where('action', 'kyc.applicant_manual_initiated')->count());
        $this->assertSame(0, \App\Models\KycProfileCorrection::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'kyc.approved')->count());
    }

    public function test_unauthorized_manual_action_and_customer_cannot_initiate(): void
    {
        $context = $this->context();
        $submission = $this->approved($context, initiated: false);
        $support = User::factory()->create();
        $support->roles()->create(['role_code' => 'support_agent']);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $this->manualAction($context, $support)->assertForbidden();
        $this->manualAction($context, $context['user'])->assertForbidden(); // Baseline Admin role middleware rejects an authenticated customer.
        $this->assertFalse(app(NiumHkApprovedKycMethod::class)->manualInitiated($submission->fresh()));
        $this->assertSame(0, AuditLog::query()->where('action', 'kyc.applicant_manual_initiated')->count());
    }

    public static function invalidManualApplications(): array
    {
        return [['profile'], ['user'], ['scope']];
    }

    #[DataProvider('invalidManualApplications')]
    public function test_manual_action_rejects_missing_internal_approval_or_scope(string $invalid): void
    {
        $context = $this->context();
        $submission = $this->approved($context, initiated: false);
        if ($invalid === 'profile') {
            $context['profile']->update(['status' => 'submitted']);
        } elseif ($invalid === 'user') {
            $context['user']->update(['kyc_status' => 'pending']);
        } elseif ($invalid === 'scope') {
            $context['profile']->update(['metadata' => ['nium_region' => 'SG', 'nium_kyc_type' => 'full']]);
        }
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $this->manualAction($context)->assertStatus(409)->assertJsonPath('condition', 'manual_approval_required');
        $this->assertFalse(app(NiumHkApprovedKycMethod::class)->manualInitiated($submission->fresh()));
    }

    public function test_webhook_and_old_queued_workflow_cannot_initiate_manual_submission(): void
    {
        $context = $this->context();
        $submission = $this->approved($context, initiated: false);
        $io = $this->transport($context, allowPost: false);
        $this->assertSame('awaiting_admin_submit', $this->advance($context)['state']);
        (new SubmitNiumHkEntityKycJob($this->event($context, 'kyc_required')->id))->handle(app(NiumHkSubmitKycService::class));
        $this->assertSame(0, $io->gets);
        $this->assertSame(0, $io->posts);
        $this->assertFalse(app(NiumHkApprovedKycMethod::class)->manualInitiated($submission->fresh()));
        $this->assertSame(0, AuditLog::query()->where('action', 'kyc.applicant_manual_initiated')->count());
        $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
    }

    public function test_bound_standard_service_cannot_bypass_explicit_manual_action(): void
    {
        $context = $this->context();
        $this->approved($context, initiated: false);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('explicit authorized Admin');
        app(NiumHkManualSubmitKycService::class)->submitApplicantManual($context['user'], 'manual_kyc', 'bypass-action');
    }

    #[DataProvider('ineligibleStatuses')]
    public function test_manual_action_exposes_sanitized_provider_eligibility_hold(?string $status): void
    {
        $context = $this->context();
        $this->approved($context, initiated: false);
        $io = $this->transport($context, allowPost: false);
        $io->currentStatus = $status;
        $response = $this->manualAction($context)->assertStatus(409)
            ->assertJsonPath('condition', 'provider_applicant_eligibility_unverified')->assertJsonPath('biometric_url', null);
        $this->assertSame(['message', 'state', 'condition', 'biometric_url', 'applicant_kyc'], array_keys($response->json()));
        $this->assertStringNotContainsString($context['external'], $response->getContent());
        $this->assertSame(0, $io->posts);
    }

    public function test_manual_action_keeps_unverified_poa_omission_blocked(): void
    {
        $context = $this->context(withAddress: false);
        $this->approved($context, initiated: false);
        $io = $this->transport($context, allowPost: false);
        $this->manualAction($context)->assertStatus(409)->assertJsonPath('condition', 'proof_of_address_contract_unverified');
        $this->assertSame(0, $io->posts);
    }

    #[DataProvider('manualAndBiometricApprovals')]
    public function test_only_initiated_processing_documents_can_continue_to_first_manual_post(string $method): void
    {
        Queue::fake();
        $context = $this->context();
        $submission = $this->approved($context, $method, false);
        $context['document']->update(['metadata' => [...$context['document']->metadata, 'nium_file_state' => 'PROCESSING']]);
        $this->mock(NiumFileService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createFile');
            $mock->shouldReceive('refreshDocumentState')->once()->andReturn(['state' => 'PROCESSING']);
        });
        $io = $this->transport($context);
        $this->manualAction($context)->assertStatus(202)->assertJsonPath('condition', 'documents_processing');
        $this->assertSame(0, $io->posts);
        Queue::assertPushed(ContinueNiumCustomerOnboardingJob::class, 1);
        $marker = $submission->fresh()->metadata['applicant_kyc_workflow']['admin_initiation'];
        $context['document']->update(['metadata' => [...$context['document']->fresh()->metadata, 'nium_file_state' => 'AVAILABLE']]);
        (new ContinueNiumCustomerOnboardingJob($context['user']->id, $context['provider']->id))
            ->handle(app(NiumCustomerDocumentPreparationService::class), app(NiumCustomerOnboardingService::class), app(ComplianceEvidenceService::class));
        $this->assertSame(1, $io->posts);
        $this->assertSame('accepted', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['workflow_state']);
        $this->assertStrictJson($marker, $submission->fresh()->metadata['applicant_kyc_workflow']['admin_initiation']);
    }

    #[DataProvider('manualAndBiometricApprovals')]
    public function test_manual_action_unknown_outcome_is_not_replayed_by_click_job_or_webhook(string $method): void
    {
        $context = $this->context();
        $this->approved($context, $method, false);
        $io = $this->transport($context);
        $io->connectionFailure = true;
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'unknown');
        $before = $context['account']->fresh()->metadata;
        $this->manualAction($context)->assertOk()->assertJsonPath('state', 'unknown');
        (new ContinueNiumCustomerOnboardingJob($context['user']->id, $context['provider']->id))
            ->handle(app(NiumCustomerDocumentPreparationService::class), app(NiumCustomerOnboardingService::class), app(ComplianceEvidenceService::class));
        (new SubmitNiumHkEntityKycJob($this->event($context, 'kyc_required')->id))->handle(app(NiumHkSubmitKycService::class));
        $this->assertSame(1, $io->posts);
        $this->assertStrictJson($before, $context['account']->fresh()->metadata);
    }

    public function test_authenticated_sync_preserves_all_admin_owned_fields_and_initiation(): void
    {
        $context = $this->context();
        $submission = $this->approved($context);
        $io = $this->transport($context);
        $this->advance($context);
        $fields = ['approved_applicant_kyc_method', 'approved_applicant_kyc_profile_id', 'applicant_kyc_workflow'];
        $before = array_intersect_key($submission->fresh()->metadata, array_flip($fields));
        $io->currentStatus = 'approved';
        app(NiumCustomerOnboardingService::class)->retrieveCustomer($context['account']->fresh());
        $this->assertStrictJson($before, array_intersect_key($submission->fresh()->metadata, array_flip($fields)));
        $this->assertSame('approved', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['current_status']);
        $this->assertSame('accepted', app(NiumHkApprovedKycWorkflow::class)->statusFor($context['user'])['workflow_state']);
        $this->assertSame(1, $io->posts);
    }

    public function test_manual_action_shares_existing_admin_submission_lock(): void
    {
        $context = $this->context();
        $submission = $this->approved($context, initiated: false);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $lock = Cache::lock('manual-nium-submit-kyc:'.$context['user']->id, 120);
        $this->assertTrue($lock->get());
        try {
            $this->manualAction($context)->assertStatus(409)->assertJsonPath('state', 'submitting');
            $this->assertFalse(app(NiumHkApprovedKycMethod::class)->manualInitiated($submission->fresh()));
        } finally {
            $lock->release();
        }
    }

    private function profile(User $user): KycProfile
    {
        return $user->kycProfile()->create(['applicant_type' => 'business', 'status' => 'approved',
            'legal_name' => 'Synthetic Corporate Applicant', 'country_code' => 'HK',
            'address_line1' => '88 Example Road', 'city' => 'Hong Kong',
            'metadata' => ['nium_region' => 'HK', 'nium_kyc_type' => 'full']]);
    }

    private function context(bool $withUpload = true, bool $withAddress = true): array
    {
        config(['services.nium.client_id' => 'synthetic-client']);
        $provider = IntegrationProvider::query()->firstOrCreate(['code' => 'nium'], ['name' => 'Nium', 'status' => 'active']);
        $user = User::factory()->create();
        $profile = $this->profile($user);
        $person = $profile->relatedPersons()->create(['relationship_type' => 'applicant', 'status' => 'approved',
            'ownership_percentage' => 100, 'legal_name' => 'Synthetic Applicant', 'residence_country_code' => 'VN']);
        $account = $user->providerAccounts()->create(['provider_id' => $provider->id,
            'external_customer_id' => 'synthetic-kyc-customer-'.$user->id, 'external_reference' => 'origin-wallet-user-'.$user->id,
            'customer_id_verified_at' => now(), 'reconciliation_status' => 'reconciled', 'status' => 'pending', 'metadata' => []]);
        $context = compact('provider', 'user', 'profile', 'person', 'account') + [
            'external' => 'origin-wallet-applicant-'.$person->id, 'reference' => 'synthetic-manual-reference',
        ];
        $document = $this->document($context);
        if ($withUpload) {
            $this->upload($context, $document);
        }
        $address = $withAddress ? $this->document($context, 'proof_of_address') : null;
        if ($withUpload && $address !== null) {
            $this->upload($context, $address);
        }
        return $context + ['document' => $document, 'file_id' => $document->metadata['nium_file_id'], 'address' => $address];
    }

    private function document(array $context, string $type = 'passport'): KycDocument
    {
        return $context['person']->documents()->create(['kyc_profile_id' => $context['profile']->id, 'type' => $type,
            'status' => 'approved', 'document_number' => $type === 'passport' ? 'P1234567' : null,
            'issuing_country_code' => 'VN', 'expires_at' => '2099-12-31', 'file_url' => 'private://synthetic-'.$type,
            'file_size' => 32, 'metadata' => ['nium_document_type' => $type,
                'nium_file_id' => (string) Str::uuid(), 'nium_file_state' => 'AVAILABLE']]);
    }

    private function upload(array $context, KycDocument $document, bool $corrupt = false, ?int $documentId = null): void
    {
        $this->capture($context, 'POST', '/api/v1/client/[REDACTED]/files', [
            'capture_type' => 'multipart_metadata', 'parts' => [
                ['name' => 'file', 'document_id' => $documentId ?? $document->id, 'byte_length' => $document->file_size],
                ['name' => 'metadata', 'body' => ['documentType' => $document->type, 'isVerified' => true, 'environment' => 'sandbox']],
            ],
        ], ['id' => $document->metadata['nium_file_id'], 'state' => 'AVAILABLE'], 200,
            documentId: $document->id, fileId: $document->metadata['nium_file_id'], corrupt: $corrupt);
    }

    private function capture(array $context, string $method, string $path, array $request, array $response,
        int $status = 200, ?string $operation = null, ?string $reference = null,
        ?int $documentId = null, ?string $fileId = null, bool $corrupt = false): ApiRequestLog
    {
        $rawRequest = json_encode($request, JSON_THROW_ON_ERROR);
        $rawResponse = json_encode($response, JSON_THROW_ON_ERROR);
        $log = ApiRequestLog::query()->create(['provider_id' => $context['provider']->id, 'user_id' => $context['user']->id,
            'operation' => $operation, 'external_reference' => $reference, 'request_method' => $method, 'request_url' => $path,
            'request_body' => $documentId === null ? $request : ['kyc_document_id' => $documentId],
            'response_body' => $fileId === null ? $response : ['nium_file_id' => $fileId, 'state' => $response['state'] ?? null],
            'response_status' => $status, 'is_success' => $status >= 200 && $status < 300]);
        NiumApiExchangeEvidence::query()->create(['api_request_log_id' => $log->id, 'request_method' => $method,
            'request_url' => $path, 'raw_request_body' => $rawRequest, 'raw_response_body' => $rawResponse,
            'request_byte_length' => strlen($rawRequest), 'response_byte_length' => strlen($rawResponse),
            'request_body_sha256' => hash('sha256', $rawRequest),
            'response_body_sha256' => $corrupt ? str_repeat('0', 64) : hash('sha256', $rawResponse),
            'request_headers' => [], 'response_headers' => [],
            'request_headers_sha256' => hash('sha256', '[]'), 'response_headers_sha256' => hash('sha256', '[]'),
            'capture_version' => 1, 'response_received' => true]);
        return $log;
    }

    private function transport(array $context, bool $allowPost = true): object
    {
        $io = (object) ['gets' => 0, 'posts' => 0, 'payload' => [], 'currentMode' => 'manual_kyc',
            'currentStatus' => 'kyc_required', 'responseMode' => 'manual_kyc', 'connectionFailure' => false,
            'responseStatus' => 200, 'responseChanges' => null, 'omitCurrentField' => null,
            'onGet' => null, 'onPost' => null];
        $this->mock(NiumService::class, function (MockInterface $mock) use ($context, $io, $allowPost): void {
            $mock->shouldReceive('clientId')->andReturn('synthetic-client');
            $mock->shouldReceive('path')->andReturnUsing(static fn (string $template, array $values): string =>
                '/api/v5/client/'.$values['client'].'/customer/'.$values['customer'].(str_contains($template, 'submitKyc') ? '/submitKyc' : ''));
            $mock->shouldReceive('get')->andReturnUsing(function (...$arguments) use ($context, $io): Response {
                $this->assertSame(0, DB::transactionLevel());
                $io->gets++;
                if ($io->onGet !== null) {
                    ($io->onGet)();
                }
                $body = ['customerHashId' => $context['account']->external_customer_id,
                    'status' => 'pending', 'subStatus' => 'awaiting_kyc', 'applicant' => [
                        'externalId' => $context['external'], 'referenceId' => $context['reference'],
                        'kycMode' => $io->currentMode, 'kycStatus' => $io->currentStatus]];
                if ($io->omitCurrentField === 'applicant') {
                    unset($body['applicant']);
                } elseif ($io->omitCurrentField !== null) {
                    unset($body['applicant'][$io->omitCurrentField]);
                }
                $this->capture($context, 'GET', $arguments[0], [], $body);
                return $this->response($body);
            });
            if (! $allowPost) {
                $mock->shouldNotReceive('post');
                return;
            }
            $mock->shouldReceive('post')->andReturnUsing(function (...$arguments) use ($context, $io): Response {
                $this->assertSame(0, DB::transactionLevel());
                $io->posts++;
                $io->payload = $arguments[1];
                if ($io->onPost !== null) {
                    ($io->onPost)();
                }
                if ($io->connectionFailure) {
                    throw new ConnectionException('Synthetic unknown submission outcome.');
                }
                $body = ['entityType' => 'applicant', 'externalId' => $context['external'],
                    'referenceId' => $context['reference'], 'kycMode' => $io->responseMode, 'kycStatus' => 'initiated'];
                if ($io->responseMode === 'biometric_kyc') {
                    $body['biometricUrl'] = 'https://idv.nium.test/synthetic-default-session';
                }
                if ($io->responseChanges !== null) {
                    $body = $io->responseChanges === [] ? [] : array_replace($body, $io->responseChanges);
                }
                $this->capture($context, 'POST', $arguments[0], $arguments[1], $body,
                    $io->responseStatus, operation: 'submit_kyc', reference: $arguments[5]);
                return $this->response($body, $io->responseStatus);
            });
        });
        return $io;
    }

    private function event(array $context, string $status, string $mode = 'manual_kyc'): WebhookEvent
    {
        return WebhookEvent::query()->create(['provider_id' => $context['provider']->id, 'event_id' => (string) Str::uuid(),
            'event_type' => 'CUSTOMER_ENTITY_KYC_STATUS', 'external_resource_id' => $context['account']->external_customer_id,
            'processing_status' => 'processed', 'processed_at' => now(), 'payload' => [
                'customerHashId' => $context['account']->external_customer_id, 'entityType' => 'applicant',
                'externalId' => $context['external'], 'referenceId' => $context['reference'],
                'kycMode' => $mode, 'kycStatus' => $status]]);
    }

    private function response(array $body, int $status = 200): Response
    {
        return new Response(new \GuzzleHttp\Psr7\Response($status, [], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    private function assertStrictJson(array $expected, array $actual): void
    {
        $normalize = static function (array $value) use (&$normalize): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $normalize($item);
                }
            }
            if (! array_is_list($value)) {
                ksort($value);
            }
            return $value;
        };
        $this->assertSame($normalize($expected), $normalize($actual));
    }
}
