<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\Nium\ContinueNiumCustomerOnboardingJob;
use App\Models\AuditLog;
use App\Models\IntegrationProvider;
use App\Models\KycProfile;
use App\Models\KycProviderSubmission;
use App\Models\User;
use App\Services\Aml\AmlScreeningService;
use App\Services\Aml\StagingAmlProviderUnavailableBypass;
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Kyc\KycRequirementPolicy;
use App\Services\Integrations\ProviderOnboardingEligibilityException;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Nium\NiumCurrentBiometricKyc;
use App\Services\Nium\NiumHkApprovedKycMethod;
use App\Services\Nium\NiumHkApprovedKycWorkflow;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Nium\NiumCustomerOnboardingService;
use App\Services\Nium\NiumHkManualSubmitKycService;
use App\Services\Nium\NiumHkManualKycResubmissionService;
use App\Services\Nium\NiumProviderRequestException;
use App\Support\KycAuditProjection;
use App\Support\PrimaryProvider;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class UserKycSubmissionController extends Controller
{
    public function manualKycResubmissionState(
        User $user,
        NiumHkManualKycResubmissionService $service,
    ): JsonResponse {
        $user = $this->resolveManageableUser($user);
        $authorization = $service->latestFor($user);

        return response()->json([
            'authorization' => $authorization === null ? null : [
                'id' => $authorization->id,
                'state' => strtolower($authorization->state),
                'outcome_state' => $authorization->outcome_state,
                'correction_id' => $authorization->kyc_profile_correction_id,
                'correction_version' => $authorization->correction_version,
                'prior_attempt' => [
                    'state' => 'rejected',
                    'http_status' => 400,
                    'api_request_log_id' => $authorization->prior_api_request_log_id,
                ],
                'new_api_request_log_id' => $authorization->new_api_request_log_id,
                'authorized_at' => $authorization->authorized_at?->toISOString(),
                'consumed_at' => $authorization->consumed_at?->toISOString(),
                'invalidated_at' => $authorization->invalidated_at?->toISOString(),
                'terminal_at' => $authorization->terminal_at?->toISOString(),
                'invalidation_code' => $authorization->invalidation_code,
            ],
        ]);
    }

    public function authorizeManualKycResubmission(
        Request $request,
        User $user,
        NiumHkManualKycResubmissionService $service,
    ): JsonResponse {
        $user = $this->resolveManageableUser($user);
        $validated = $request->validate([
            'prior_api_request_log_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        try {
            $authorization = $service->authorize(
                $user,
                $request->user(),
                (int) $validated['prior_api_request_log_id'],
                $validated['reason'],
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'authorization' => [
                'id' => $authorization->id,
                'state' => strtolower($authorization->state),
                'outcome_state' => $authorization->outcome_state,
                'correction_id' => $authorization->kyc_profile_correction_id,
                'correction_version' => $authorization->correction_version,
                'prior_api_request_log_id' => $authorization->prior_api_request_log_id,
                'authorized_at' => $authorization->authorized_at?->toISOString(),
                'consumed_at' => $authorization->consumed_at?->toISOString(),
                'invalidated_at' => $authorization->invalidated_at?->toISOString(),
                'terminal_at' => $authorization->terminal_at?->toISOString(),
            ],
        ], $authorization->wasRecentlyCreated ? 201 : 200);
    }

    public function submitKyc(Request $request, User $user, NiumHkManualSubmitKycService $submitKycService): JsonResponse
    {
        $user = $this->resolveManageableUser($user);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if (strlen($idempotencyKey) > 200) {
            return response()->json(['message' => 'The Idempotency-Key header may not exceed 200 characters.'], 422);
        }
        $submitLock = Cache::lock("manual-nium-submit-kyc:{$user->id}", 120);

        if (! $submitLock->get()) {
            return response()->json([
                'message' => 'Manual Nium Submit KYC is already being processed for this customer.',
                'code' => 'manual_nium_submit_kyc_in_progress',
            ], 409);
        }

        try {
            try {
                $attempt = $submitKycService->submit($user, $idempotencyKey !== '' ? $idempotencyKey : null);
            } catch (RuntimeException $exception) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            $state = (string) ($attempt['state'] ?? '');
            $successful = in_array($state, ['accepted', 'compliance_review'], true);
            $pending = in_array($state, ['file_processing', 'submitting'], true);

            return response()->json([
                'message' => $pending
                    ? 'The reviewed passport is still processing at Nium. Manual KYC will continue automatically.'
                    : ($successful
                    ? (($attempt['kyc_mode'] ?? null) === 'manual_kyc'
                        ? 'Manual KYC submitted and pending Nium Compliance review. Notify Su for provider review.'
                        : 'Nium Submit KYC completed.')
                    : 'Nium Submit KYC did not complete successfully.'),
                'kyc_status' => $attempt['kyc_status'] ?? null,
                'kyc_mode' => $attempt['kyc_mode'] ?? null,
                'reference_id' => $attempt['provider_reference_id'] ?? null,
                'biometric_url' => $attempt['biometric_url'] ?? null,
                'state' => $attempt['state'] ?? null,
                'continuation_state' => $attempt['continuation_state'] ?? null,
                'next_attempt_at' => $attempt['next_attempt_at'] ?? null,
                'deadline_at' => $attempt['deadline_at'] ?? null,
                'hold_code' => $attempt['hold_code'] ?? null,
                'compliance_review_pending' => ($attempt['kyc_mode'] ?? null) === 'manual_kyc' && $successful,
            ], $successful ? 200 : ($pending ? 202 : 502));
        } finally {
            $submitLock->release();
        }
    }

    public function submitManualKyc(Request $request, User $user, NiumHkApprovedKycMethod $methods,
        NiumHkApprovedKycWorkflow $workflow): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('kyc.approve') === true, 403);
        $user = $this->resolveManageableUser($user);
        // Share the existing Admin submission lock; server-side identity supplies
        // the stable key, regardless of repeated clicks or client reloads.
        $lock = Cache::lock("manual-nium-submit-kyc:{$user->id}", 120);
        if (! $lock->get()) {
            return response()->json(['message' => 'A KYC submission is already in progress. Refresh the application status.',
                'state' => 'submitting', 'condition' => null, 'biometric_url' => null], 409);
        }
        try {
            try {
                [$submission, $existingCustomer] = \App\Services\Wallet\Concurrency\OwnerFirst::users([$user->id], function () use ($workflow, $methods, $user, $request): array {
                    $existingCustomer = $workflow->manualContinuationContext($user);
                    return [$methods->initiateManual($user, $request->user()), $existingCustomer];
                });
                $result = $workflow->advance($user->fresh(), $submission->provider, data_get($submission->metadata, 'kyc_approval.revision'), $existingCustomer);
                if ($result['retry'] ?? false) {
                    ContinueNiumCustomerOnboardingJob::dispatch((int) $user->id, (int) $submission->provider_id, data_get($submission->metadata, 'kyc_approval.revision'))
                        ->delay(now()->addSeconds(30))->afterCommit();
                }
            } catch (RuntimeException) {
                $recovery = app(\App\Services\Nium\NiumRejectedDocumentUploadRecovery::class)->statusFor($user);
                if ($recovery['state'] === 'reconciliation_required') {
                    return response()->json(['message' => app(\App\Services\Nium\NiumRejectedDocumentUploadRecovery::class)->messageFor($recovery['condition']),
                        'state' => 'blocked', 'condition' => $recovery['condition'], 'biometric_url' => null,
                        'applicant_kyc' => $workflow->statusFor($user)], 409);
                }
                return response()->json(['message' => 'Manual KYC requires an eligible internally approved HK Corporate Full application. Review any unresolved submission or invalid application evidence.',
                    'state' => 'blocked', 'condition' => 'manual_approval_required', 'biometric_url' => null,
                    'applicant_kyc' => $workflow->statusFor($user)], 409);
            } catch (Throwable) {
                return response()->json(['message' => 'Manual KYC could not be confirmed. Refresh the application status and review the existing operation before trying again.',
                    'state' => 'blocked', 'condition' => 'admission_review_required', 'biometric_url' => null,
                    'applicant_kyc' => $workflow->statusFor($user)], 409);
            }
            $state = $result['state'];
            $condition = $result['condition'];
            $message = match ($condition) {
                'provider_applicant_eligibility_unverified' => 'Manual KYC requires authenticated Applicant identity and an eligible KYC status. Review current Nium details before submission.',
                'proof_of_address_contract_unverified' => 'Manual KYC is blocked: approved Applicant Proof of Address evidence is missing and the provider contract for omitting it is unverified.',
                'manual_document_prerequisite_missing' => 'Manual KYC is blocked: review approved Applicant passport/address documents and their Nium upload evidence.',
                'documents_processing' => 'Manual KYC is pending while approved documents become available. The initiated operation will continue automatically.',
                'reservation_requires_review' => 'An existing Manual submission reservation requires review. No provider request will be replayed.',
                'onboarding_unconfirmed' => 'Customer onboarding is unconfirmed. Review its existing reconciliation state before continuing Manual KYC.',
                'customer_lookup_unconfirmed' => 'Customer lookup is unconfirmed. The existing external reference is preserved; no Customer Creation request is authorized until an authoritative lookup completes.',
                'admission_review_required' => 'Manual KYC is blocked by current eligibility or submission evidence. Review the application status before continuing.',
                default => match ($state) {
                    'accepted' => 'Manual KYC submitted and awaiting Nium compliance review. Submission acceptance is not KYC approval.',
                    'rejected' => 'Nium rejected this Manual submission. Review the existing result; automatic resubmission is blocked.',
                    'unknown' => 'The Manual submission outcome is unknown. Reconcile the existing operation; it will not be replayed.',
                    'response_review' => 'The Manual submission response requires review. It will not be replayed.',
                    default => 'Manual KYC is pending. Refresh the application status before taking further action.',
                },
            };
            $held = in_array($state, ['blocked', 'waiting_provider_eligibility', 'waiting_documents'], true)
                && ! ($result['retry'] ?? false);
            $pending = in_array($state, ['queued', 'submitting', 'waiting_documents', 'eligible_first_submission'], true);
            return response()->json(['message' => $message, 'state' => $state, 'condition' => $condition,
                'biometric_url' => null, 'applicant_kyc' => $workflow->statusFor($user)], $held ? 409 : ($pending ? 202 : 200));
        } finally {
            $lock->release();
        }
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(['draft', 'submitted', 'under_review', 'needs_more_info', 'verified', 'rejected', 'expired'])],
        ]);

        $profiles = KycProfile::query()
            ->with([
                'user.providerAccounts' => function ($query) {
                    $query->whereHas('provider', fn (Builder $providerQuery) => $providerQuery->whereRaw('LOWER(code) = ?', ['nium']));
                },
                'reviewedBy',
                'documents',
                'relatedPersons.documents',
                'companyDirectors.documents',
                'requirements',
                'amlScreenings' => fn ($query) => $query->whereNull('superseded_at'),
                'amlScreenings.matches',
            ])
            ->whereHas('user', fn (Builder $query) => $query->nonAdmin())
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status'])
            )
            ->latest('submitted_at')
            ->paginate(15);

        return response()->json(
            $profiles->through(function ($profile) {
                $account = $profile->user?->providerAccounts?->first();

                return array_merge(app(KycRequirementPolicy::class)->project($profile), [
                    'provider_status' => $account?->provider_status,
                    'provider_sub_status' => $account?->provider_sub_status,
                    'rfi_status' => $account?->rfi_status,
                    'odd_status' => $account?->odd_status,
                ]);
            })
        );
    }

    public function show(User $user, NiumCurrentBiometricKyc $currentBiometricKyc): JsonResponse
    {
        $user = $this->resolveManageableUser($user)
            ->load([
                'kycProfile.documents',
                'kycProfile.relatedPersons.documents',
                'kycProfile.companyDirectors.documents',
                'kycProfile.requirements',
                'kycProfile.amlScreenings' => fn ($query) => $query->whereNull('superseded_at'),
                'kycProfile.amlScreenings.matches',
                'kycProfile.reviewedBy',
            ]);

        return response()->json([
            'user' => $user,
            'kyc_profile' => app(KycRequirementPolicy::class)->project($user->kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($user->kycProfile),
            'biometric_kyc' => $currentBiometricKyc->forUser($user),
            'applicant_kyc' => app(NiumHkApprovedKycWorkflow::class)->statusFor($user),
            'permissions' => ['submit_manual_kyc' => request()->user()?->hasPermission('kyc.approve') === true],
        ]);
    }

    public function approve(
        Request $request,
        User $user,
        AmlScreeningService $amlScreeningService,
        ComplianceEvidenceService $complianceEvidenceService,
        ProviderOnboardingReadinessService $readinessService,
        NiumCustomerOnboardingService $onboardingService,
    ): JsonResponse {
        $user = $this->resolveManageableUser($user);

        $validated = $request->validate([
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'applicant_kyc_method' => ['sometimes', 'string', Rule::in(['biometric_kyc', 'manual_kyc'])],
        ]);
        abort_unless($request->user()?->hasPermission('kyc.approve') === true, 403);

        $approvalLock = Cache::lock("kyc-approval:{$user->id}", 120);

        if (! $approvalLock->get()) {
            return response()->json([
                'message' => 'This KYC approval is already being processed. Refresh the review before retrying.',
                'code' => 'kyc_approval_in_progress',
            ], 409);
        }

        try {
            $methods = app(NiumHkApprovedKycMethod::class);
            $provider = IntegrationProvider::query()->where('code', PrimaryProvider::code())->where('status', 'active')->first();
            $amlBypassApplied = false;
            $approvalAlreadyCommitted = false;
            $kycProfile = $this->reviewProfile(
                request: $request,
                user: $user,
                status: 'verified',
                reviewNote: $validated['review_note'] ?? null,
                amlScreeningService: $amlScreeningService,
                complianceEvidenceService: $complianceEvidenceService,
                amlBypassApplied: $amlBypassApplied,
                applicantKycMethod: $validated['applicant_kyc_method'] ?? null,
                approvalAlreadyCommitted: $approvalAlreadyCommitted,
            );

            if ($approvalAlreadyCommitted) {
                return response()->json(['message' => 'The KYC approval and Applicant method are already committed.',
                    'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile), 'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
                    'applicant_kyc' => app(NiumHkApprovedKycWorkflow::class)->statusFor($user)]);
            }

            if ($methods->forUser((int) $user->id) === 'manual_kyc') {
                return response()->json(['message' => 'KYC approved for Manual KYC. An authorized Admin must use Submit Manual KYC to initiate submission; provider eligibility remains required.',
                    'user' => $user->fresh(), 'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile), 'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
                    'applicant_kyc' => app(NiumHkApprovedKycWorkflow::class)->statusFor($user)], 202);
            }

            if ($provider === null) {
                return response()->json([
                    'message' => 'KYC was approved, but Nium onboarding is not configured.',
                ], 422);
            }

            $submission = KycProviderSubmission::query()
                ->where('user_id', $user->id)
                ->where('provider_id', $provider->id)
                ->firstOrFail();
            // Bind all finalization to this request's approval, even if a correction commits before I/O.
            $approvalRevision = data_get($kycProfile->metadata, 'kyc_approval_revision');
            abort_if(data_get($submission->metadata, 'kyc_approval.revision') !== $approvalRevision,
                409, 'The KYC approval changed. Refresh the review before continuing.');

            try {
                $readyUser = $user->fresh()->load('profile', 'kycProfile.documents', 'kycProfile.relatedPersons.documents', 'providerAccounts.provider');
                $readinessService->assertReady($provider, $readyUser);
                $onboarding = $onboardingService->beginOnboarding($provider, $readyUser, approvalRevision: $approvalRevision);
                $providerAccount = $onboarding->providerAccount;

                if ($providerAccount === null) {
                    throw new RuntimeException('Nium onboarding did not return a provider account.');
                }

                if ((int) data_get($onboarding->metadata, 'pending_document_count', 0) > 0) {
                    $complianceEvidenceService->markNiumSubmissionPendingDocuments($submission, $providerAccount->id);
                    ContinueNiumCustomerOnboardingJob::dispatch($user->id, $provider->id, data_get($submission->metadata, 'kyc_approval.revision'))->afterCommit();

                    return response()->json([
                        'message' => 'KYC profile approved. Nium onboarding workflow started and will continue automatically.',
                        'user' => $user->fresh(),
                        'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
                        'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
                        'provider_account' => $providerAccount,
                        'applicant_kyc' => app(NiumHkApprovedKycWorkflow::class)->statusFor($user),
                    ], 202);
                }

                if (! filled($providerAccount->external_customer_id)) {
                    throw new RuntimeException('Nium onboarding did not confirm a customer account.');
                }

                $complianceEvidenceService->markNiumSubmissionSubmitted($submission, $providerAccount->id);
            } catch (ProviderOnboardingEligibilityException $exception) {
                $complianceEvidenceService->markNiumSubmissionFailed($submission, 'nium_onboarding_validation_failed');

                return response()->json([
                    'message' => 'KYC was approved, but the persisted profile is not ready for Nium onboarding.',
                    'code' => 'nium_onboarding_validation_failed',
                ], 422);
            } catch (NiumProviderRequestException $exception) {
                $complianceEvidenceService->markNiumSubmissionFailed($submission, 'nium_onboarding_failed');
                $this->logNiumOnboardingFailure($exception, $user, $submission);

                return response()->json([
                    'message' => $exception->getMessage(),
                    'code' => 'nium_onboarding_failed',
                ], 422);
            } catch (RuntimeException $exception) {
                $complianceEvidenceService->markNiumSubmissionFailed($submission, 'nium_onboarding_failed');
                $this->logNiumOnboardingFailure($exception, $user, $submission);

                return response()->json([
                    'message' => 'KYC was approved, but Nium onboarding could not be completed. The submission can be retried safely.',
                    'code' => 'nium_onboarding_failed',
                ], 422);
            } catch (Throwable $exception) {
                $complianceEvidenceService->markNiumSubmissionFailed($submission, 'nium_onboarding_failed');
                $this->logNiumOnboardingFailure($exception, $user, $submission);

                return response()->json([
                    'message' => 'KYC was approved, but Nium onboarding could not be completed. The submission can be retried safely.',
                    'code' => 'nium_onboarding_failed',
                ], 422);
            }

            return response()->json([
                'message' => $amlBypassApplied
                    ? 'AML provider unavailable. Staging bypass applied.'
                    : 'KYC profile approved and Nium onboarding submitted.',
                'aml_bypass_reason' => $amlBypassApplied ? StagingAmlProviderUnavailableBypass::REASON : null,
                'user' => $user->fresh(),
                'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
                'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
                'provider_account' => $providerAccount,
                'applicant_kyc' => app(NiumHkApprovedKycWorkflow::class)->statusFor($user),
            ]);
        } finally {
            $approvalLock->release();
        }
    }

    public function reject(Request $request, User $user, ComplianceEvidenceService $complianceEvidenceService): JsonResponse
    {
        $user = $this->resolveManageableUser($user);

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'requirements' => ['sometimes', 'array'],
            'requirements.*.key' => ['required_with:requirements', 'string', 'max:100'],
            'requirements.*.status' => ['sometimes', 'string', Rule::in(['rejected', 'needs_more_info'])],
            'requirements.*.rejection_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $kycProfile = $this->reviewProfile(
            request: $request,
            user: $user,
            status: 'rejected',
            reviewNote: $validated['review_note'] ?? null,
            rejectionReason: $validated['rejection_reason'],
            requirementReviews: $validated['requirements'] ?? [],
            complianceEvidenceService: $complianceEvidenceService,
        );

        return response()->json([
            'message' => 'KYC profile rejected.',
            'user' => $user->fresh(),
            'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
        ]);
    }

    public function requestUpdate(
        Request $request,
        User $user,
        ComplianceEvidenceService $complianceEvidenceService,
    ): JsonResponse {
        $user = $this->resolveManageableUser($user);
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100'],
            'label' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:50'],
            'requirement_type' => ['required', Rule::in(['document', 'related_person', 'form', 'profile'])],
            'subject_type' => ['nullable', Rule::in(['document', 'related_person', 'profile'])],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'existing_requirement_id' => ['sometimes', 'integer', 'min:1'],
            'retarget_legacy' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:2000'],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'metadata' => ['sometimes', 'array'],
            'metadata.document_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'metadata.related_person_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'metadata.requested_fields' => ['sometimes', 'array'],
        ]);
        $allowedMetadata = ['document_type', 'related_person_id', 'related_person_name', 'relationship_type',
            'requested_fields', 'applicant_type', 'target_user_id'];
        if (array_diff(array_keys($validated['metadata'] ?? []), $allowedMetadata) !== []) {
            throw ValidationException::withMessages(['metadata' => 'Request target metadata contains unsupported fields.']);
        }

        $kycProfile = OwnerFirst::users([$user->id], function () use ($request, $user, $validated, $complianceEvidenceService): KycProfile {
            $kycProfile = $user->kycProfile()->lockForUpdate()->firstOrFail();
            $kycProfile->load(['documents', 'relatedPersons', 'requirements']);
            $policy = app(KycRequirementPolicy::class);
            $target = $policy->normalizeTarget($kycProfile, $validated);
            $requestVersion = (string) Str::uuid();
            $contactRecovery = app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class);
            $contactAuthorization = $contactRecovery->prepareRequest($kycProfile, $target, $requestVersion, $request->user());
            if ($contactAuthorization === null) $complianceEvidenceService->assertCorrectionAllowed($kycProfile);
            $existingId = $validated['existing_requirement_id'] ?? null;
            $existing = $existingId === null
                ? $kycProfile->requirements->firstWhere('key', $validated['key'])
                : $kycProfile->requirements->firstWhere('id', $existingId);
            abort_if($existingId !== null && $existing === null, 404);
            if ($existing !== null && $existing->key !== $validated['key']) {
                throw ValidationException::withMessages(['key' => 'The existing requirement key must be preserved.']);
            }
            $oldTarget = $existing === null ? null : $policy->target($kycProfile, $existing);
            $identity = ['kind', 'subject_type', 'subject_id', 'related_person_id', 'document_type'];
            if ($existing !== null) {
                if ($oldTarget === null) {
                    if (! ($validated['retarget_legacy'] ?? false)
                        || in_array($existing->status, ['approved', 'verified'], true)) {
                        throw ValidationException::withMessages(['retarget_legacy' => 'Explicit confirmation is required to repair an unresolved legacy target.']);
                    }
                    $existingKind = match ($existing->requirement_type) {
                        'form', 'profile' => 'profile', default => $existing->requirement_type,
                    };
                    if ($target['kind'] !== $existingKind) {
                        throw ValidationException::withMessages(['target' => 'A legacy repair must preserve the existing correction type.']);
                    }
                    $namedTypes = [...KycRequirementPolicy::PERSONAL_DOCUMENT_TYPES, 'selfie_liveness',
                        'proof_of_business_address', 'ownership_structure', 'account_opening_application_form',
                        'business_registration', 'certificate_of_incorporation'];
                    // Historical default address requirements also accepted company address evidence.
                    // Only an unresolved, unbound HK legacy request can be explicitly disambiguated.
                    $legacyCompanyAddress = $kycProfile->applicant_type === 'business'
                        && strtoupper((string) data_get($kycProfile->metadata, 'nium_region', $kycProfile->registered_country_code ?? $kycProfile->country_code)) === 'HK'
                        && $existing->key === 'proof_of_address' && $existing->subject_type === null && $existing->subject_id === null
                        && ! array_key_exists('document_type', (array) $existing->metadata)
                        && ! array_key_exists('related_person_id', (array) $existing->metadata)
                        && ! array_key_exists('request_target', (array) $existing->metadata)
                        && $target['document_type'] === 'proof_of_business_address' && $target['related_person_id'] === null;
                    if ($target['kind'] === 'document' && in_array($existing->key, $namedTypes, true)
                        && $target['document_type'] !== $existing->key && ! $legacyCompanyAddress) {
                        throw ValidationException::withMessages(['target' => 'Preserve the document type of this legacy requirement.']);
                    }
                } elseif (array_intersect_key($oldTarget, array_flip($identity)) !== array_intersect_key($target, array_flip($identity))) {
                    throw ValidationException::withMessages(['target' => 'An existing valid request cannot be retargeted. Create a separate request.']);
                }
            } elseif ($validated['retarget_legacy'] ?? false) {
                throw ValidationException::withMessages(['existing_requirement_id' => 'Select the existing legacy requirement to repair.']);
            }

            $key = $existing?->key ?? match ($target['kind']) {
                'document' => $target['previous_document_id'] !== null
                    ? 'document_'.$target['previous_document_id']
                    : ($target['related_person_id'] === null ? 'profile_'.$kycProfile->id : 'related_person_'.$target['related_person_id']).'_document_'.$target['document_type'],
                'related_person' => 'related_person_'.$target['related_person_id'].'_fields_'.substr($policy->fingerprint($target['requested_fields']), 0, 12),
                default => 'profile_information',
            };
            $collision = $kycProfile->requirements->firstWhere('key', $key);
            if ($existing === null && $collision !== null) {
                $collisionTarget = $policy->target($kycProfile, $collision);
                if ($collisionTarget === null || array_intersect_key($collisionTarget, array_flip($identity)) !== array_intersect_key($target, array_flip($identity))) {
                    throw ValidationException::withMessages(['key' => 'The generated request key is already bound to another scope.']);
                }
                $existing = $collision;
            }
            $duplicate = $kycProfile->requirements->first(function ($row) use ($policy, $kycProfile, $target, $existing): bool {
                if ($kycProfile->applicant_type !== 'business'
                    || strtoupper((string) data_get($kycProfile->metadata, 'nium_region', $kycProfile->registered_country_code ?? $kycProfile->country_code)) !== 'HK'
                    || $row->id === $existing?->id || ! in_array($row->status, [...KycRequirementPolicy::OPEN, 'submitted', 'under_review'], true)) return false;
                $other = $policy->target($kycProfile, $row);
                return $other !== null && $other['kind'] === $target['kind']
                    && $other['related_person_id'] === $target['related_person_id']
                    && $other['document_type'] === $target['document_type']
                    && ($target['kind'] === 'document' || ($other['subject_id'] === $target['subject_id']
                        && $other['requested_fields'] === $target['requested_fields']
                        && $other['strict_fields'] === $target['strict_fields']));
            });
            if ($duplicate !== null) {
                throw ValidationException::withMessages(['target' => 'An open request already exists for this subject and item. Resend that request.']);
            }
            if ($target['kind'] === 'document') {
                $submittedId = data_get($existing?->metadata, 'resubmitted_document_id');
                $previous = $submittedId === null ? null : $kycProfile->documents->firstWhere('id', (int) $submittedId);
                if ($previous === null && $target['subject_type'] === 'related_person') {
                    $previous = $kycProfile->documents->filter(fn ($document): bool =>
                        (int) $document->kyc_related_person_id === $target['related_person_id']
                        && strtolower((string) $document->type) === $target['document_type']
                        && in_array($document->status, ['submitted', 'approved', 'verified'], true))->sortByDesc('id')->first();
                }
                if ($previous !== null) {
                    if ((string) $previous->kyc_related_person_id !== (string) $target['related_person_id']
                        || strtolower((string) $previous->type) !== $target['document_type']) {
                        throw ValidationException::withMessages(['target' => 'The prior submission does not belong to this correction target.']);
                    }
                    $target['previous_document_id'] = (int) $previous->id;
                }
            }
            $previousStatus = $kycProfile->status;
            $oldData = KycAuditProjection::profile($kycProfile, $previousStatus, ['requirements']);
            $reviewer = $request->user()->id;
            $metadata = (array) ($existing?->metadata ?? []);
            $history = (array) ($metadata['request_history'] ?? []);
            if ($existing !== null) {
                $history[] = ['target' => $policy->target($kycProfile, $existing), 'status' => $existing->status,
                    'subject_type' => $existing->subject_type, 'subject_id' => $existing->subject_id,
                    'document_type' => $metadata['document_type'] ?? null,
                    'related_person_id' => $metadata['related_person_id'] ?? null,
                    'requested_by_user_id' => $metadata['requested_by_user_id'] ?? null,
                    'request_version' => $metadata['request_version'] ?? null,
                    'requested_at' => $metadata['requested_at'] ?? null, 'reason' => $existing->rejection_reason];
            }
            $person = $target['related_person_id'] === null ? null : $kycProfile->relatedPersons->firstWhere('id', $target['related_person_id']);
            $metadata = [...$metadata,
                'document_type' => $target['document_type'], 'related_person_id' => $target['related_person_id'],
                'related_person_name' => $person?->legal_name, 'relationship_type' => $person?->relationship_type,
                'request_target' => $target, 'request_version' => $requestVersion,
                'requested_by_user_id' => $reviewer, 'requested_at' => now()->toISOString(), 'request_history' => $history,
            ];
            // Default generic form requests allow a partial update; explicit field lists require every requested field.
            if ($target['strict_fields']) {
                $metadata['requested_fields'] = $target['requested_fields'];
            } else {
                unset($metadata['requested_fields']);
            }
            $requirement = $existing ?? $kycProfile->requirements()->make(['key' => $key]);
            $requirement->fill([
                'label' => $validated['label'],
                'category' => $target['kind'] === 'document' ? ($person === null ? 'document' : 'related_person_document') : $target['kind'],
                'requirement_type' => $target['kind'] === 'profile' ? 'form' : $target['kind'],
                'subject_type' => $target['subject_type'], 'subject_id' => $target['subject_id'],
                'status' => 'needs_more_info', 'review_note' => $validated['review_note'] ?? null,
                'rejection_reason' => $validated['reason'], 'metadata' => $metadata,
            ])->save();
            if ($contactAuthorization !== null) $contactRecovery->recordRequest($kycProfile, $requirement, $contactAuthorization, $request->user());
            $kycProfile->update(['status' => 'needs_more_info', 'reviewed_by_user_id' => $reviewer,
                'reviewed_at' => now(), 'review_note' => $validated['review_note'] ?? null, 'rejection_reason' => null]);
            if ($target['previous_document_id'] !== null) {
                $kycProfile->documents()->whereKey($target['previous_document_id'])->update(['status' => 'needs_more_info']);
            }
            if ($person !== null) {
                $person->update(['status' => 'needs_more_info']);
            }
            $user->update(['status' => 'pending', 'kyc_status' => 'needs_more_info']);
            $complianceEvidenceService->invalidateNiumSubmission(
                profile: $kycProfile->fresh(), reason: 'kyc_update_requested', actorUserId: $reviewer,
                ipAddress: $request->ip(), userAgent: $request->userAgent(),
            );
            AuditLog::query()->create([
                'user_id' => $reviewer, 'action' => 'kyc.update_requested', 'entity_type' => 'kyc_profile',
                'entity_id' => (string) $kycProfile->id, 'old_data' => $oldData,
                'new_data' => [...KycAuditProjection::profile(
                    $kycProfile->fresh(['documents', 'relatedPersons', 'requirements']), $previousStatus,
                    ['status', 'requirements.'.$requirement->id],
                ), 'requirement_id' => $requirement->id, 'request_target' => $target,
                    'target_repaired' => $validated['retarget_legacy'] ?? false],
                'ip_address' => $request->ip(), 'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);
            return $kycProfile->fresh(['user', 'reviewedBy', 'documents', 'relatedPersons.documents',
                'companyDirectors.documents', 'requirements', 'amlScreenings.matches']);
        });
        return response()->json([
            'message' => 'KYC update requested.', 'user' => $user->fresh(),
            'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
        ]);
    }

    private function reviewProfile(
        Request $request,
        User $user,
        string $status,
        ?string $reviewNote,
        ?string $rejectionReason = null,
        array $requirementReviews = [],
        ?AmlScreeningService $amlScreeningService = null,
        ?ComplianceEvidenceService $complianceEvidenceService = null,
        ?bool &$amlBypassApplied = null,
        ?string $applicantKycMethod = null,
        ?bool &$approvalAlreadyCommitted = null,
    ): KycProfile {
        /** @var KycProfile $kycProfile */
        $kycProfile = $user->kycProfile()
            ->with(['documents', 'relatedPersons', 'requirements'])
            ->firstOrFail();

        return OwnerFirst::users([$user->id], function () use ($request, $user, $kycProfile, $status, $reviewNote, $rejectionReason, $requirementReviews, $complianceEvidenceService, $amlScreeningService, &$amlBypassApplied, $applicantKycMethod, &$approvalAlreadyCommitted): KycProfile {
            $kycProfile = KycProfile::query()->whereKey($kycProfile->id)->lockForUpdate()->firstOrFail();
            $contactRecovery = app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class);
            $contactReview = $status === 'verified' && $contactRecovery->hasAuthorization($kycProfile);
            if ($contactReview) {
                // Inspect original states BEFORE any automatic reservation revocation.
                $contactRecovery->assertPending($kycProfile, review: true);
            } elseif ($status === 'verified') {
                $complianceEvidenceService?->recoverUndispatchedOperations($kycProfile, $request->user());
            }
            $complianceEvidenceService?->assertCorrectionAllowed($kycProfile, contactReview: $contactReview);
            if ($status === 'verified') {
                abort_if($this->hasBlockingRequiredRequirements($kycProfile), 422, 'All required KYC requirements must be submitted before approval.');
                try {
                    $amlBypassApplied = $amlScreeningService?->assertProfileClear($kycProfile) ?? false;
                    $complianceEvidenceService?->assertNoBlockingNiumCompliance($user->id);
                } catch (RuntimeException $exception) {
                    abort(422, $exception->getMessage());
                }
                $methods = app(NiumHkApprovedKycMethod::class);
                $methods->assertRequested((int) $user->id, $applicantKycMethod);
                $committed = $methods->submission((int) $user->id);
                if ($committed !== null && in_array($committed->status, ['submitted', 'approved'], true)
                    && in_array($kycProfile->status, ['approved', 'verified'], true)) {
                    $approvalAlreadyCommitted = true;
                    return $kycProfile->fresh();
                }
                if ($committed !== null && $committed->status === 'failed') {
                    if ($complianceEvidenceService->isCorrectionInvalidated($committed)) {
                        $complianceEvidenceService->assertCorrectionReapproval($committed);
                    } elseif (! $this->isSafeNiumOnboardingRetry($committed)) {
                        abort(409, 'This failed Nium onboarding submission is not eligible for automatic retry.');
                    }
                }
                if ($methods->methodForApproval((int) $user->id) !== null
                    && in_array($kycProfile->status, ['approved', 'verified'], true)
                    && ($committed->status !== 'failed' || ! $this->isSafeNiumOnboardingRetry($committed))
                    && ($committed->status !== 'pending' || $methods->methodForApproval((int) $user->id) === 'manual_kyc'
                        || $committed->provider_account_id !== null)) {
                    $approvalAlreadyCommitted = true;
                    return $kycProfile->fresh();
                }
            }
            $previousStatus = $kycProfile->status;
            $reviewedByUserId = $request->user()?->id;

            $kycProfile->update([
                'status' => $status,
                'reviewed_by_user_id' => $reviewedByUserId,
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
                'rejection_reason' => $status === 'rejected' ? $rejectionReason : null,
            ]);

            if ($status === 'verified') {
                $graph = app(KycRequirementPolicy::class)->supersessionGraph($kycProfile);
                abort_if($graph['state'] === 'invalid', 422, $graph['reason'] ?? 'Invalid document supersession.');
                $kycProfile->documents()->whereNotIn('id', array_keys($graph['historical']))
                    ->whereIn('status', ['submitted', 'approved', 'verified'])->update(['status' => 'approved']);
                $kycProfile->relatedPersons()->whereIn('status', ['submitted', 'approved', 'verified'])->update(['status' => 'approved']);
                $evaluation = app(KycRequirementPolicy::class)->evaluate($kycProfile);
                $reviewed = collect($evaluation['requirements'])->filter(fn ($row): bool => $row['applicable'] && ! $row['blocking'])->keys()->all();
                $kycProfile->requirements()->whereIn('id', $reviewed)->whereIn('status', ['submitted', 'under_review'])->update([
                    'status' => 'approved', 'review_note' => $reviewNote, 'rejection_reason' => null,
                ]);
            } else {
                $this->applyRequirementRejections($kycProfile, $requirementReviews, $rejectionReason);
            }

            $user->update([
                'status' => $status === 'verified' ? 'active' : 'pending',
                'kyc_status' => $status === 'verified' ? 'verified' : 'rejected',
            ]);

            if ($status === 'verified') {
                $complianceEvidenceService?->prepareNiumSubmission(
                    profile: $kycProfile->fresh(),
                    reviewerUserId: $reviewedByUserId,
                    reviewNote: $reviewNote,
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                );
                app(NiumHkApprovedKycMethod::class)->bindApproval($kycProfile, $request->user(), $applicantKycMethod, $previousStatus);
                if ($contactReview) $contactRecovery->linkRevision($kycProfile->fresh(), $request->user());
            } else {
                $complianceEvidenceService?->invalidateNiumSubmission(
                    profile: $kycProfile->fresh(),
                    reason: 'internal_kyc_rejected',
                    actorUserId: $reviewedByUserId,
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                );
            }

            AuditLog::query()->create([
                'user_id' => $reviewedByUserId,
                'action' => $status === 'verified' ? 'kyc.approved' : 'kyc.rejected',
                'entity_type' => 'kyc_profile',
                'entity_id' => (string) $kycProfile->id,
                'old_data' => null,
                'new_data' => KycAuditProjection::profile(
                    $kycProfile->fresh(['documents', 'relatedPersons', 'requirements']),
                    $previousStatus,
                    ['status', 'reviewed_by_user_id', 'reviewed_at', 'review_note', 'rejection_reason', 'documents.*.status', 'related_persons.*.status', 'requirements.*.status'],
                ),
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);

            if ($status === 'verified' && $amlBypassApplied === true) {
                AuditLog::query()->create([
                    'user_id' => $reviewedByUserId,
                    'action' => 'kyc.aml_bypass_applied',
                    'entity_type' => 'kyc_profile',
                    'entity_id' => (string) $kycProfile->id,
                    'old_data' => null,
                    'new_data' => ['reason' => StagingAmlProviderUnavailableBypass::REASON],
                    'ip_address' => $request->ip(),
                    'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
                ]);
            }

            return $kycProfile->fresh([
                'user',
                'reviewedBy',
                'documents',
                'relatedPersons.documents',
                'companyDirectors.documents',
                'requirements',
                'amlScreenings' => fn ($query) => $query->whereNull('superseded_at'),
                'amlScreenings.matches',
            ]);
        });
    }

    private function hasBlockingRequiredRequirements(KycProfile $profile): bool
    {
        return app(KycRequirementPolicy::class)->evaluate($profile)['has_blockers'];
    }

    private function assertRequirementsUnderLock(User $user): void
    {
        OwnerFirst::users([$user->id], function () use ($user): void {
            $profile = $user->kycProfile()->lockForUpdate()->firstOrFail();
            abort_if($this->hasBlockingRequiredRequirements($profile), 422, 'All required KYC requirements must be submitted before approval.');
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $requirementReviews
     */
    private function applyRequirementRejections(KycProfile $kycProfile, array $requirementReviews, ?string $defaultReason): void
    {
        if ($requirementReviews === []) {
            $kycProfile->requirements()
                ->whereIn('status', ['required', 'submitted'])
                ->update([
                    'status' => 'needs_more_info',
                    'rejection_reason' => $defaultReason,
                ]);

            return;
        }

        foreach ($requirementReviews as $review) {
            $kycProfile->requirements()
                ->where('key', $review['key'])
                ->update([
                    'status' => $review['status'] ?? 'needs_more_info',
                    'rejection_reason' => $review['rejection_reason'] ?? $defaultReason,
                ]);
        }
    }

    private function resolveManageableUser(User $user): User
    {
        $user->loadMissing('roles');

        abort_if($user->isAdmin(), 404);

        return $user;
    }

    private function isSafeNiumOnboardingRetry(KycProviderSubmission $submission): bool
    {
        if ($submission->failure_reason !== 'nium_onboarding_failed') {
            return false;
        }

        $providerAccount = $submission->providerAccount
            ?? $submission->user->providerAccounts()
                ->where('provider_id', $submission->provider_id)
                ->latest('id')
                ->first();

        return $providerAccount === null
            || (! filled($providerAccount->external_customer_id)
                && ! filled($providerAccount->external_account_id));
    }

    private function logNiumOnboardingFailure(
        Throwable $exception,
        User $user,
        KycProviderSubmission $submission,
    ): void {
        $httpStatus = null;
        $providerCode = null;
        $providerField = null;
        $providerPath = null;

        if ($exception instanceof NiumProviderRequestException) {
            $httpStatus = $exception->httpStatus;
            $providerCode = $exception->providerCode;
            $providerField = $exception->providerField;
            $providerPath = $exception->providerPath;
        } elseif ($exception instanceof RequestException) {
            $httpStatus = $exception->response->status();
        }

        $sanitizer = app(SensitiveDataSanitizer::class);

        Log::error('Direct Nium onboarding failed after KYC approval.', [
            'exception_class' => $exception::class,
            'exception_message' => $sanitizer->sanitize($exception->getMessage()),
            'http_status' => $httpStatus,
            'provider_code' => $providerCode,
            'provider_field' => $providerField,
            'provider_path' => $providerPath,
            'user_id' => $user->id,
            'kyc_submission_id' => $submission->id,
        ]);
    }
}
