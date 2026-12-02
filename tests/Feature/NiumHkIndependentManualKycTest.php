<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApiRequestLog;
use App\Models\IntegrationProvider;
use App\Models\KycDocument;
use App\Models\KycProfile;
use App\Models\KycProfileCorrection;
use App\Models\NiumApiExchangeEvidence;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Models\WebhookEvent;
use App\Services\Nium\NiumCurrentBiometricKyc;
use App\Services\Nium\NiumCustomerOnboardingService;
use App\Services\Nium\NiumHkManualSubmitKycService;
use App\Services\Nium\NiumHkSubmitKycPayloadFactory;
use App\Services\Nium\NiumHkSubmitKycService;
use App\Services\Nium\NiumService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\OwnerFirstPostgresDatabase;
use Tests\TestCase;

final class NiumHkIndependentManualKycTest extends TestCase
{
    use OwnerFirstPostgresDatabase;

    public function test_standard_manual_submits_once_without_correction_or_previous_biometric_attempt(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $first = $this->submit($context);
        $second = $this->submit($context);

        $this->assertSame(1, $io->posts);
        $this->assertSame(1, $io->gets);
        $this->assertStrictJson($first, $second);
        $this->assertSame('accepted', $first['state']);
        $this->assertSame('manual_kyc', $first['kyc_mode']);
        $this->assertSame('initiated', $first['kyc_status']);
        $this->assertSame($context['reference'], $first['provider_reference_id']);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame('applicant', $io->payload['entityType']);
        $this->assertSame($context['reference'], $io->payload['entityReferenceId']);
        $this->assertSame('P1234567', $io->payload['proofOfIdentityDocument'][0]['identificationNumber']);
        $this->assertSame([$context['file_id']], $io->payload['proofOfIdentityDocument'][0]['fileIds']);
        $this->assertArrayNotHasKey('biometric_url', $first);
        $this->assertArrayNotHasKey('kyc_profile_correction_id', $first);
        $this->assertArrayNotHasKey('biometricUrl', $io->payload);
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
        $this->assertSame(0, KycProfileCorrection::query()->count());
        $this->assertSame('under_review', $context['account']->fresh()->status);
        $this->assertCount(1, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
        $evidence = ApiRequestLog::query()->findOrFail($first['submit_kyc_log_id'])->niumExchangeEvidence;
        $this->assertSame($io->payload, json_decode($evidence->raw_request_body, true));
        $this->assertSame(hash('sha256', $evidence->raw_request_body), $evidence->request_body_sha256);
    }

    public function test_supplied_approved_address_reuses_owned_upload_and_available_evidence(): void
    {
        $context = $this->context();
        $address = $context['address'];
        $io = $this->transport($context);
        $result = $this->submit($context);

        $this->assertSame('accepted', $result['state']);
        $this->assertSame(1, $io->posts);
        $this->assertStrictJson(['type' => 'proof_of_address', 'fileIds' => [$address->metadata['nium_file_id']]],
            $io->payload['proofOfAddressDocument']);
        // The transport is synthetic: this does not establish Nium's address requirement.
        $this->assertSame(2, ApiRequestLog::query()->where('request_method', 'POST')->whereNull('operation')->count());
    }

    public function test_address_omission_fails_closed_without_assuming_provider_optionality(): void
    {
        $context = $this->context(withAddress: false);
        $io = $this->transport($context, allowPost: false);
        try {
            $this->submit($context);
            $this->fail('Unverified standard-flow address omission was admitted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('address omission is blocked pending verified provider-contract evidence', $exception->getMessage());
            $this->assertSame(0, $io->posts);
            $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
        }
    }

    public static function unsafeDocuments(): array
    {
        return array_combine($cases = [
            'missing upload', 'missing file id', 'invalid file id', 'processing file', 'unapproved passport',
            'other profile', 'other person', 'wrong type', 'copied file id', 'corrupt upload',
            'wrong upload document', 'latest processing', 'latest unsuccessful', 'latest missing file id',
            'missing address file', 'unapproved address', 'identity conflict',
        ], array_map(static fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('unsafeDocuments')]
    public function test_missing_invalid_or_unowned_document_evidence_fails_before_submission(string $case): void
    {
        $context = $this->context($case !== 'missing upload');
        $document = $context['document'];
        switch ($case) {
            case 'missing file id':
            case 'invalid file id':
            case 'processing file':
                $document->update(['metadata' => [...$document->metadata,
                    'nium_file_id' => $case === 'missing file id' ? null : ($case === 'invalid file id' ? 'private://local-path' : $context['file_id']),
                    'nium_file_state' => $case === 'processing file' ? 'PROCESSING' : 'AVAILABLE']]);
                break;
            case 'unapproved passport':
                $document->update(['status' => 'pending']);
                break;
            case 'other profile':
                $other = User::factory()->create();
                $profile = $this->profile($other);
                $document->update(['kyc_profile_id' => $profile->id]);
                break;
            case 'other person':
                $other = $context['profile']->relatedPersons()->create(['relationship_type' => 'director',
                    'status' => 'approved', 'legal_name' => 'Other Person', 'residence_country_code' => 'VN']);
                $document->update(['kyc_related_person_id' => $other->id]);
                break;
            case 'wrong type':
                $document->update(['type' => 'national_id', 'metadata' => [...$document->metadata, 'nium_document_type' => 'national_id']]);
                break;
            case 'copied file id':
                $copy = $this->document($context);
                $copy->update(['status' => 'pending', 'metadata' => $document->metadata]);
                break;
            case 'corrupt upload':
                $this->upload($context, $document, corrupt: true);
                break;
            case 'wrong upload document':
                $this->upload($context, $document, documentId: $document->id + 1000);
                break;
            case 'latest processing':
            case 'latest unsuccessful':
            case 'latest missing file id':
                $this->capture($context, 'GET', '/api/v1/client/[REDACTED]/files/'.$context['file_id'],
                    ['kyc_document_id' => $document->id],
                    $case === 'latest missing file id' ? [] : ['id' => $context['file_id'], 'state' => 'PROCESSING'],
                    $case === 'latest unsuccessful' ? 500 : 200, fileId: $case === 'latest missing file id' ? null : $context['file_id']);
                break;
            case 'missing address file':
                $address = $context['address'];
                $address->update(['metadata' => ['nium_document_type' => 'proof_of_address']]);
                break;
            case 'unapproved address':
                $context['address']->update(['status' => 'pending']);
                break;
            case 'identity conflict':
                $context['person']->update(['metadata' => ['nium_biometric_identity' => ['identification_number' => 'CONFLICT']]]);
                break;
        }
        $io = $this->transport($context, allowPost: false);
        try {
            $this->submit($context);
            $this->fail('Unsafe document evidence was accepted: '.$case);
        } catch (RuntimeException) {
            $this->assertSame(0, $io->posts);
            $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata ?? []);
        }
    }

    public static function unsupportedScopes(): array
    {
        return array_combine($cases = ['individual', 'non-HK', 'not full', 'unapproved profile', 'unapproved person',
            'ambiguous applicant', 'unverified account', 'conflicted account', 'other provider'],
            array_map(static fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('unsupportedScopes')]
    public function test_unsupported_scope_or_missing_internal_approval_is_rejected(string $case): void
    {
        $context = $this->context();
        match ($case) {
            'individual' => $context['profile']->update(['applicant_type' => 'individual']),
            'non-HK' => $context['profile']->update(['metadata' => ['nium_region' => 'SG', 'nium_kyc_type' => 'full']]),
            'not full' => $context['profile']->update(['metadata' => ['nium_region' => 'HK', 'nium_kyc_type' => 'light']]),
            'unapproved profile' => $context['profile']->update(['status' => 'pending']),
            'unapproved person' => $context['person']->update(['status' => 'pending']),
            'ambiguous applicant' => $context['profile']->relatedPersons()->create(['relationship_type' => 'applicant',
                'ownership_percentage' => 25, 'status' => 'approved', 'legal_name' => 'Second Applicant']),
            'unverified account' => $context['account']->update(['customer_id_verified_at' => null]),
            'conflicted account' => $context['account']->update(['security_conflict_reason' => 'synthetic conflict']),
            'other provider' => $context['provider']->update(['code' => 'other-provider']),
        };
        $this->mock(NiumService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('get');
            $mock->shouldNotReceive('post');
        });
        $this->expectException(RuntimeException::class);
        $this->submit($context);
    }

    public static function invalidIntents(): array
    {
        return ['biometric intent' => ['biometric_kyc', 'request-1'], 'empty key' => ['manual_kyc', ''],
            'blank key' => ['manual_kyc', '  '], 'oversized key' => ['manual_kyc', str_repeat('x', 201)]];
    }

    #[DataProvider('invalidIntents')]
    public function test_explicit_manual_intent_and_idempotency_key_are_required(string $intent, string $key): void
    {
        $context = $this->context();
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        $this->expectException(RuntimeException::class);
        app(NiumHkManualSubmitKycService::class)->submitApplicantManual($context['user'], $intent, $key);
    }

    public static function eligibleApplicantModesAndStatuses(): array
    {
        return [
            'biometric required' => ['biometric_kyc', 'kyc_required'],
            'biometric retry' => ['biometric_kyc', 'retry'],
            'omitted required' => [null, 'kyc_required'],
            'omitted retry' => [null, 'retry'],
        ];
    }

    #[DataProvider('eligibleApplicantModesAndStatuses')]
    public function test_provider_mode_is_not_a_prerequisite_for_explicit_manual_submission(?string $mode, string $status): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $io->currentMode = $mode;
        $io->currentStatus = $status;
        if ($mode === null) {
            $io->omitCurrentField = 'kycMode';
        }
        $this->assertSame('accepted', $this->submit($context)['state']);
        $this->assertSame('manual_kyc', $io->payload['kycMode']);
        $this->assertSame($context['reference'], $io->payload['entityReferenceId']);
        $this->assertSame(1, $io->posts);
        $entity = collect($context['account']->fresh()->metadata['nium_entity_kyc_states'])->sole();
        $this->assertSame($mode, $entity['kyc_mode'] ?? null);
    }

    public static function incompleteCurrentApplicants(): array
    {
        return array_map(static fn (string $field): array => [$field],
            ['applicant', 'kycStatus', 'externalId', 'referenceId']);
    }

    #[DataProvider('incompleteCurrentApplicants')]
    public function test_incomplete_fresh_get_cannot_inherit_previous_manual_submission_permission(string $field): void
    {
        $context = $this->context();
        $context['account']->update(['metadata' => ['nium_entity_kyc_states' => [
            'ref_'.str_repeat('f', 16) => ['entity_type' => 'applicant', 'external_id' => $context['external'],
                'provider_reference_id' => $context['reference'], 'kyc_mode' => 'manual_kyc', 'kyc_status' => 'kyc_required',
                'source' => 'nium_v5_customer_get_response'],
        ]]]);
        $io = $this->transport($context, allowPost: false);
        $io->omitCurrentField = $field;
        try {
            $this->submit($context);
            $this->fail('Incomplete fresh GET inherited stale Manual permission.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('complete fresh Applicant GET with eligible KYC status is required', $exception->getMessage());
            $this->assertSame(0, $io->posts);
            $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
        }
    }

    public static function priorApplicantAttempts(): array
    {
        return [
            'biometric missing completed transport evidence' => ['biometric_kyc', 'accepted'],
            'unknown biometric' => ['biometric_kyc', 'unknown'],
            'submitting biometric' => ['biometric_kyc', 'submitting'],
            'response review biometric' => ['biometric_kyc', 'response_review'],
            'rejected biometric missing completed transport evidence' => ['biometric_kyc', 'rejected'],
            'unknown manual' => ['manual_kyc', 'unknown'],
            'submitting manual' => ['manual_kyc', 'submitting'],
            'accepted manual' => ['manual_kyc', 'accepted'],
        ];
    }

    #[DataProvider('priorApplicantAttempts')]
    public function test_unresolved_or_incompletely_bound_applicant_history_is_preserved_and_blocks_replay(string $mode, string $state): void
    {
        $context = $this->context();
        $key = 'entity_'.str_repeat('a', 24);
        $attempt = ['entity_type' => 'applicant', 'external_id' => $context['external'],
            'kyc_mode' => $mode, 'state' => $state, 'provider_reference_id' => 'historical-reference'];
        $context['account']->update(['metadata' => ['nium_submit_kyc_attempts' => [$key => $attempt]]]);
        $io = $this->transport($context, allowPost: false);
        try {
            $this->submit($context);
            $this->fail('Prior Applicant evidence did not prevent an unsafe new submission.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('submission history blocks', $exception->getMessage());
            $this->assertSame(0, $io->posts);
            $this->assertStrictJson($attempt, $context['account']->fresh()->metadata['nium_submit_kyc_attempts'][$key]);
        }
    }

    public function test_unknown_provider_outcome_is_not_reposted_or_replaced_by_biometric(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $io->connectionFailure = true;
        $first = $this->submit($context);
        $again = $this->submit($context);

        $this->assertSame('unknown', $first['state']);
        $this->assertSame('manual_kyc', $first['kyc_mode']);
        $this->assertStrictJson($first, $again);
        $this->assertSame(1, $io->posts);
        $this->assertSame(1, $io->gets);
        $this->assertArrayNotHasKey('biometric_url', $again);
    }

    public static function unsafeResponses(): array
    {
        return ['provider rejection' => [400, null, 'rejected'], 'provider server failure' => [503, null, 'unknown'],
            'empty response' => [200, [], 'response_review'],
            'wrong entity' => [200, ['entityType' => 'individual_stakeholder'], 'response_review'],
            'wrong external id' => [200, ['externalId' => 'origin-wallet-applicant-999999'], 'response_review'],
            'wrong mode' => [200, ['kycMode' => 'biometric_kyc'], 'response_review'],
            'malformed reference' => [200, ['referenceId' => ['unexpected']], 'response_review']];
    }

    #[DataProvider('unsafeResponses')]
    public function test_unconfirmed_responses_remain_unapproved_and_cannot_be_replayed(int $status, ?array $changes, string $state): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $io->responseStatus = $status;
        $io->responseChanges = $changes;
        $first = $this->submit($context);
        $this->assertSame($state, $first['state']);
        $this->assertSame('manual_kyc', $first['kyc_mode']);
        $this->assertSame('under_review', $context['account']->fresh()->status);
        $this->assertArrayNotHasKey('biometric_url', $first);
        $this->assertStrictJson($first, $this->submit($context));
        $this->assertSame(1, $io->posts);
        $this->assertSame(1, $io->gets);
    }

    public function test_manual_response_url_does_not_create_a_biometric_session(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $io->responseChanges = ['biometricUrl' => 'https://idv.nium.test/unexpected-session'];
        $result = $this->submit($context);
        $this->assertSame('accepted', $result['state']);
        $this->assertArrayNotHasKey('biometric_url', $result);
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
        $this->assertSame(1, $io->gets);
    }

    public function test_retained_redacted_applicant_log_blocks_submission_without_projected_attempts(): void
    {
        $context = $this->context();
        $log = $this->capture($context, 'POST', '/api/v5/client/[REDACTED]/customer/[REDACTED]/submitKyc',
            ['entityType' => 'applicant', 'kycMode' => 'biometric_kyc'], [], 503,
            operation: 'submit_kyc', reference: 'historical-biometric-reference');
        $this->transport($context, allowPost: false);
        try {
            $this->submit($context);
            $this->fail('A retained Applicant log was ignored after history projection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Retained Applicant submission evidence', $exception->getMessage());
            $this->assertSame(503, (int) $log->fresh()->response_status);
            $this->assertSame([], $context['account']->fresh()->metadata);
        }
    }

    public function test_incomplete_history_is_rejected_before_safe_projection_can_discard_it(): void
    {
        $context = $this->context();
        $history = ['invalid_legacy_key' => ['state' => 'unknown']];
        $context['account']->update(['metadata' => ['nium_submit_kyc_attempts' => $history]]);
        $this->mock(NiumService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('get', 'post'));
        try {
            $this->submit($context);
            $this->fail('Incomplete history was discarded before admission.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('submission history blocks', $exception->getMessage());
            $this->assertStrictJson($history, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
        }
    }

    public function test_owned_stakeholder_history_coexists_with_a_first_applicant_manual_submission(): void
    {
        $context = $this->context();
        $stakeholder = $context['profile']->relatedPersons()->create(['relationship_type' => 'director',
            'status' => 'approved', 'legal_name' => 'Synthetic Stakeholder']);
        $key = 'entity_'.str_repeat('e', 24);
        $history = ['entity_type' => 'individual_stakeholder', 'external_id' => 'origin-wallet-stakeholder-'.$stakeholder->id,
            'kyc_mode' => 'manual_kyc', 'state' => 'accepted', 'provider_reference_id' => 'stakeholder-reference'];
        $context['account']->update(['metadata' => ['nium_submit_kyc_attempts' => [$key => $history]]]);
        $io = $this->transport($context);
        $result = $this->submit($context);

        $this->assertSame('accepted', $result['state']);
        $this->assertSame(1, $io->posts);
        $this->assertStrictJson($history, $context['account']->fresh()->metadata['nium_submit_kyc_attempts'][$key]);
        app(NiumHkSubmitKycService::class)->assertNoIndependentManualSubmission($context['account']->fresh(), 'individual_stakeholder');
        $this->assertCount(2, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
    }

    public function test_different_key_cannot_replay_and_intent_fence_survives_projection_without_attempt_history(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $this->submit($context);
        $metadata = $context['account']->fresh()->metadata;
        $fence = $metadata['nium_independent_manual_kyc_reference'];
        unset($metadata['nium_submit_kyc_attempts']);
        $context['account']->update(['metadata' => $metadata]);
        // The ordinary authenticated GET projection must retain the local intent.
        app(NiumCustomerOnboardingService::class)->retrieveCustomer($context['account']->fresh());
        $this->assertSame($fence, $context['account']->fresh()->metadata['nium_independent_manual_kyc_reference']);
        try {
            $this->submit($context, 'different-request');
            $this->fail('A missing projected attempt authorized replay.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already reserved', $exception->getMessage());
            $this->assertSame(1, $io->posts);
        }
    }

    public function test_claim_blocks_competing_automatic_biometric_and_second_manual_before_provider_post(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $competing = [];
        $io->onPost = function () use ($context, &$competing): void {
            foreach (['automatic', 'legacy guard', 'manual'] as $path) {
                try {
                    if ($path === 'automatic') {
                        app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc'));
                    } elseif ($path === 'legacy guard') {
                        app(NiumHkSubmitKycService::class)->assertNoIndependentManualSubmission($context['account']->fresh(), 'applicant');
                    } else {
                        $this->submit($context, 'competing-request');
                    }
                    $this->fail('A competing submission bypassed the claim.');
                } catch (RuntimeException) {
                    $competing[] = $path;
                }
            }
        };
        $result = $this->submit($context);

        $this->assertSame('accepted', $result['state']);
        $this->assertSame(['automatic', 'legacy guard', 'manual'], $competing);
        $this->assertSame(1, $io->posts);
        $this->assertCount(1, $context['account']->fresh()->metadata['nium_submit_kyc_attempts']);
    }

    public function test_biometric_claim_during_authenticated_get_prevents_manual_submission(): void
    {
        $context = $this->context();
        $io = $this->transport($context, allowPost: false);
        $io->onGet = function () use ($context): void {
            $metadata = $context['account']->fresh()->metadata ?? [];
            $metadata['nium_submit_kyc_attempts']['entity_'.str_repeat('b', 24)] = [
                'entity_type' => 'applicant', 'external_id' => $context['external'],
                'kyc_mode' => 'biometric_kyc', 'state' => 'submitting',
            ];
            $context['account']->update(['metadata' => $metadata]);
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KYC state changed during customer retrieval');
        $this->submit($context);
    }

    public function test_authenticated_manual_reconciliation_changes_status_without_rewriting_submission_evidence(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $before = $this->submit($context);
        $metadata = $context['account']->fresh()->metadata;
        $historicalKey = 'entity_'.str_repeat('d', 24);
        $historical = ['state' => 'accepted', 'entity_type' => 'applicant', 'external_id' => $context['external'],
            'provider_reference_id' => $context['reference'], 'kyc_mode' => 'biometric_kyc', 'entity_kyc_status' => 'retry'];
        // A retained historical record may share a provider reference. Its mode
        // must still prevent attribution of the current Manual observation.
        $metadata['nium_submit_kyc_attempts'][$historicalKey] = $historical;
        $context['account']->update(['metadata' => $metadata]);
        $evidence = ApiRequestLog::query()->findOrFail($before['submit_kyc_log_id'])->niumExchangeEvidence;
        $originalRequest = $evidence->raw_request_body;
        $originalResponse = $evidence->raw_response_body;
        $io->currentStatus = 'submitted';
        $account = app(NiumCustomerOnboardingService::class)->retrieveCustomer($context['account']->fresh());
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->event($context, 'submitted'), $account);
        $after = collect($account->fresh()->metadata['nium_submit_kyc_attempts'])
            ->first(fn (array $attempt): bool => $attempt['kyc_mode'] === 'manual_kyc');

        $this->assertSame('submitted', $after['entity_kyc_status']);
        unset($after['entity_kyc_status'], $after['entity_status_updated_at']);
        $this->assertStrictJson($before, $after);
        $this->assertStrictJson($historical, $account->fresh()->metadata['nium_submit_kyc_attempts'][$historicalKey]);
        $this->assertSame($originalRequest, $evidence->fresh()->raw_request_body);
        $this->assertSame($originalResponse, $evidence->fresh()->raw_response_body);
        $this->assertSame('under_review', $account->fresh()->status);
        $this->assertSame(1, $io->posts);
        $this->assertNull(app(NiumCurrentBiometricKyc::class)->forUser($context['user']));
    }

    public function test_ambiguous_manual_reference_updates_current_state_without_choosing_a_historical_attempt(): void
    {
        $context = $this->context();
        $io = $this->transport($context);
        $attempt = $this->submit($context);
        $metadata = $context['account']->fresh()->metadata;
        $metadata['nium_submit_kyc_attempts']['manual_'.str_repeat('c', 24)] = [
            ...$attempt, 'manual_reference_id' => 'synthetic-historical-manual-reference',
        ];
        $context['account']->update(['metadata' => $metadata]);
        $before = $context['account']->fresh()->metadata['nium_submit_kyc_attempts'];
        $io->currentStatus = 'submitted';
        $account = app(NiumCustomerOnboardingService::class)->retrieveCustomer($context['account']->fresh());
        app(NiumHkSubmitKycService::class)->reconcileEntityWebhook($this->event($context, 'submitted'), $account);

        $this->assertStrictJson($before, $account->fresh()->metadata['nium_submit_kyc_attempts']);
        $this->assertSame('submitted', collect($account->fresh()->metadata['nium_entity_kyc_states'])->sole()['kyc_status']);
        $this->assertSame(1, $io->posts);
    }

    public function test_existing_biometric_default_and_stakeholder_manual_payload_remain_distinct(): void
    {
        $context = $this->context();
        $factory = app(NiumHkSubmitKycPayloadFactory::class);
        $biometric = $factory->build($context['person'], 'applicant', $context['reference']);
        $stakeholder = $factory->build($context['person'], 'individual_stakeholder', 'stakeholder-reference');
        $this->assertSame('biometric_kyc', $biometric['kycMode']);
        $this->assertArrayNotHasKey('fileIds', $biometric['proofOfIdentityDocument'][0]);
        $this->assertSame('manual_kyc', $stakeholder['kycMode']);
        $this->assertSame([$context['file_id']], $stakeholder['proofOfIdentityDocument'][0]['fileIds']);
        $io = $this->transport($context);
        $io->responseMode = 'biometric_kyc';
        $this->assertSame('accepted', app(NiumHkSubmitKycService::class)->submit($this->event($context, 'kyc_required', 'biometric_kyc')));
        $this->assertSame(1, $io->posts);
        $this->assertSame(0, $io->gets);
        $this->assertSame('biometric_kyc', $io->payload['kycMode']);
        $this->assertArrayNotHasKey('nium_independent_manual_kyc_reference', $context['account']->fresh()->metadata);
    }

    private function submit(array $context, string $key = 'independent-request-1'): array
    {
        return app(NiumHkManualSubmitKycService::class)->submitApplicantManual($context['user'], 'manual_kyc', $key);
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
