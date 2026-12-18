<?php

namespace App\Services\Compliance;

use App\Models\AuditLog;
use App\Models\IntegrationProvider;
use App\Models\KycProfile;
use App\Models\KycDocument;
use App\Models\KycProviderSubmission;
use App\Models\NiumRfiCase;
use App\Models\ApiRequestLog;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Kyc\KycRequirementPolicy;
use App\Services\Nium\NiumRejectedDocumentUploadRecovery;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Support\KycAuditProjection;
use App\Support\PrimaryProvider;
use Illuminate\Support\Str;
use RuntimeException;

class ComplianceEvidenceService
{
    public function prepareNiumSubmission(
        KycProfile $profile,
        int $reviewerUserId,
        ?string $reviewNote,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): ?KycProviderSubmission {
        $provider = $this->niumProvider();

        if ($provider === null) {
            return null;
        }

        $submission = KycProviderSubmission::query()->firstOrNew([
            'user_id' => $profile->user_id,
            'provider_id' => $provider->id,
        ]);
        $previousStatus = $submission->exists ? $submission->status : null;
        OwnerFirst::current([$profile->user_id]);
        $metadata = (array) $submission->metadata;
        if (isset($metadata['kyc_approval'])) {
            $metadata['kyc_approval_history'][] = $metadata['kyc_approval'];
        }
        $revision = (string) Str::uuid();
        $metadata['kyc_approval'] = [
            'revision' => $revision, 'user_id' => (int) $profile->user_id,
            'profile_id' => (int) $profile->id, 'provider_id' => (int) $provider->id,
            'reviewer_id' => $reviewerUserId, 'active' => true,
            'initiation' => $this->hasProviderInitiation($profile, $provider->id, $submission) ? 'historical' : 'not_started',
            ...(isset($metadata['kyc_approval']['pre_customer_contact_correction'])
                ? ['pre_customer_contact_correction' => $metadata['kyc_approval']['pre_customer_contact_correction']] : []),
        ];
        // A fresh approval never inherits an authorization to start Manual KYC.
        if (isset($metadata['applicant_kyc_workflow']['admin_initiation'])) {
            $metadata['manual_initiation_history'][] = $metadata['applicant_kyc_workflow']['admin_initiation'];
            unset($metadata['applicant_kyc_workflow']['admin_initiation']);
        }
        $profile->update(['metadata' => [...(array) $profile->metadata, 'kyc_approval_revision' => $revision]]);

        $submission->fill([
            'kyc_profile_id' => $profile->id,
            'status' => 'pending',
            'reviewed_by_user_id' => $reviewerUserId,
            'reviewed_at' => now(),
            'approved_at' => null,
            'submitted_at' => null,
            'rejected_at' => null,
            'review_note' => $reviewNote,
            'rejection_reason' => null,
            'failure_reason' => null,
            'metadata' => [
                ...$metadata,
                'submission_source' => 'internal_kyc_approval',
                'kyc_profile_id' => $profile->id,
            ],
        ])->save();

        $this->audit($submission, $reviewerUserId, 'kyc_provider_submission.prepared_from_kyc', 'internal_kyc_approved', $previousStatus, $ipAddress, $userAgent);

        return $submission->fresh();
    }

    public function invalidateNiumSubmission(
        KycProfile $profile,
        string $reason,
        ?int $actorUserId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): ?KycProviderSubmission {
        $provider = $this->niumProvider();
        $submission = $provider === null ? null : KycProviderSubmission::query()
            ->where('user_id', $profile->user_id)
            ->where('provider_id', $provider->id)
            ->first();

        if ($submission === null) {
            return $submission;
        }

        $previousStatus = $submission->status;
        $metadata = (array) $submission->metadata;
        if (isset($metadata['previous_submission'])) {
            $metadata['invalidation_history'][] = $metadata['previous_submission'];
        }
        if (isset($metadata['kyc_approval'])) {
            $metadata['kyc_approval']['active'] = false;
            $metadata['kyc_approval']['invalidated_reason'] = $reason;
            if (in_array($reason, ['kyc_update_requested', 'kyc_requirement_resubmitted'], true)) {
                $metadata['kyc_approval']['correction_invalidated'] = true;
            }
        }
        $metadata['previous_submission'] = [
            'reviewed_by_user_id' => $submission->reviewed_by_user_id,
            'reviewed_at' => $submission->reviewed_at?->toISOString(),
            'approved_at' => $submission->approved_at?->toISOString(),
            'submitted_at' => $submission->submitted_at?->toISOString(),
            'provider_account_id' => $submission->provider_account_id,
            'invalidated_reason' => $reason,
            'invalidated_at' => now()->toISOString(),
        ];

        $submission->update([
            'kyc_profile_id' => $profile->id,
            'status' => 'failed',
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'approved_at' => null,
            'submitted_at' => null,
            'rejected_at' => null,
            'review_note' => null,
            'rejection_reason' => null,
            'failure_reason' => $reason,
            'metadata' => $metadata,
        ]);

        $this->audit($submission, $actorUserId, 'kyc_provider_submission.invalidated', $reason, $previousStatus, $ipAddress, $userAgent);

        return $submission->fresh();
    }

    public function markNiumSubmissionSubmitted(KycProviderSubmission $submission, int $providerAccountId): KycProviderSubmission
    {
        return $this->finalizeCurrent($submission, $providerAccountId, [
            'status' => 'submitted',
            'provider_account_id' => $providerAccountId,
            'submitted_at' => $submission->submitted_at ?? now(),
            'approved_at' => null,
            'failure_reason' => null,
        ]);

    }

    public function markNiumSubmissionPendingDocuments(KycProviderSubmission $submission, int $providerAccountId): KycProviderSubmission
    {
        return $this->finalizeCurrent($submission, $providerAccountId, [
            'status' => 'pending',
            'provider_account_id' => $providerAccountId,
            'submitted_at' => null,
            'approved_at' => null,
            'failure_reason' => null,
        ]);

    }

    public function markNiumSubmissionFailed(KycProviderSubmission $submission, string $reasonCode): KycProviderSubmission
    {
        return $this->finalizeCurrent($submission, null, [
            'status' => 'failed',
            'failure_reason' => $reasonCode,
        ]);

    }

    /** Called while the owner/profile are locked, before any correction is persisted. */
    public function assertCorrectionAllowed(KycProfile $profile, ?\App\Models\KycRequirement $contactRequirement = null, bool $contactReview = false): void
    {
        OwnerFirst::current([$profile->user_id]);
        $contactRecovery = app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class);
        if (($contactRequirement !== null || $contactReview) && $contactRecovery->hasAuthorization($profile)) {
            $contactRecovery->assertPending($profile, $contactRequirement, $contactReview);
            return;
        }
        foreach ($profile->user->kycProviderSubmissions()->get() as $submission) {
            foreach ((array) data_get($submission->metadata, 'kyc_operations', []) as $token => $operation) {
                abort_if(! $this->operationBelongsTo($operation, (string) $token, $submission, $profile)
                    || ! in_array($operation['state'] ?? null, ['completed', 'not_dispatched'], true),
                    409, 'A provider operation is reserved, in flight, or requires reconciliation. Resolve it before correcting KYC.');
            }
        }
        foreach (UserProviderAccount::query()->where('user_id', $profile->user_id)
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))->get() as $account) {
            abort_if(in_array($account->reconciliation_error, ['customer_create_submitting', 'customer_create_unknown'], true),
                409, 'Customer creation must be reconciled before correcting KYC.');
            foreach ((array) data_get($account->metadata, 'nium_submit_kyc_attempts', []) as $attempt) {
                abort_if(! is_array($attempt) || in_array($attempt['state'] ?? null, ['submitting', 'unknown', 'response_review'], true),
                    409, 'An unresolved KYC submission must be reconciled before correcting KYC.');
            }
        }
    }

    public function assertCorrectionReapproval(KycProviderSubmission $submission): void
    {
        OwnerFirst::current([$submission->user_id]);
        $profile = KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $submission->user_id)->firstOrFail();
        $approval = (array) data_get($submission->metadata, 'kyc_approval', []);
        $contactRecovery = app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class);
        if ($contactRecovery->hasAuthorization($profile)) {
            $contactRecovery->assertPending($profile, review: true);
            return;
        }
        $this->assertCorrectionAllowed($profile);
        if (! $this->isCorrectionInvalidated($submission)
            || ($approval['active'] ?? null) !== false || ($approval['initiation'] ?? null) !== 'not_started'
            || ($approval['user_id'] ?? null) !== (int) $profile->user_id
            || ($approval['profile_id'] ?? null) !== (int) $profile->id
            || ($approval['provider_id'] ?? null) !== (int) $submission->provider_id
            || ! is_int($approval['reviewer_id'] ?? null) || ! Str::isUuid($approval['revision'] ?? '')
            || data_get($profile->metadata, 'kyc_approval_revision') !== $approval['revision']
            || $this->hasProviderInitiation($profile, $submission->provider_id, $submission)
            || app(KycRequirementPolicy::class)->evaluate($profile)['has_blockers']) {
            throw new RuntimeException('Correction reapproval requires completed corrections and retained proof of an uninitiated approval. Existing provider operations require their supported correction/reconciliation workflow.');
        }
    }

    public function isCorrectionInvalidated(KycProviderSubmission $submission): bool
    {
        return $submission->status === 'failed'
            && data_get($submission->metadata, 'kyc_approval.correction_invalidated') === true
            && in_array($submission->failure_reason, ['kyc_update_requested', 'kyc_requirement_resubmitted',
                'aml_screening_prepared', 'aml_screening_rerun', 'aml_compliance_decision_changed'], true);
    }

    /** Adopt only a currently approved legacy record; legacy invalidation is never proof of no dispatch. */
    public function approvalRevision(User $user, IntegrationProvider $provider): string
    {
        return OwnerFirst::users([$user->id], function () use ($user, $provider): string {
            $profile = $user->kycProfile()->lockForUpdate()->firstOrFail();
            $submissions = KycProviderSubmission::query()->where('user_id', $user->id)
                ->where('provider_id', $provider->id)->lockForUpdate()->limit(2)->get();
            if ($submissions->count() !== 1) {
                throw new RuntimeException('Exactly one current provider approval submission is required before Submit KYC; review the internal approval tracking.');
            }
            $submission = $submissions->sole();
            $revision = data_get($submission->metadata, 'kyc_approval.revision');
            if ($revision === null) {
                if (! in_array($profile->status, ['approved', 'verified'], true)
                    || ! in_array($submission->status, ['pending', 'submitted', 'approved'], true)
                    || (int) $submission->kyc_profile_id !== (int) $profile->id
                    || $submission->reviewed_by_user_id === null || $submission->reviewed_at === null
                    || ! in_array($user->fresh()->kyc_status, ['approved', 'verified'], true)) {
                    throw new RuntimeException('An eligible current approval is required; legacy queued work cannot infer a new approval.');
                }
                $revision = (string) Str::uuid();
                $metadata = (array) $submission->metadata;
                $marker = data_get($metadata, 'applicant_kyc_workflow.admin_initiation');
                if (is_array($marker) && is_int($marker['user_id'] ?? null)
                    && ($marker['profile_id'] ?? null) === (int) $profile->id
                    && is_string($marker['initiated_at'] ?? null) && $marker['initiated_at'] !== '') {
                    $metadata['applicant_kyc_workflow']['admin_initiation']['approval_revision'] = $revision;
                }
                $submission->update(['metadata' => [...$metadata, 'kyc_approval' => [
                    'revision' => $revision, 'user_id' => (int) $user->id, 'profile_id' => (int) $profile->id,
                    'provider_id' => (int) $provider->id, 'reviewer_id' => (int) $submission->reviewed_by_user_id,
                    'active' => true, 'initiation' => 'legacy_unproven',
                ]]]);
                $profile->update(['metadata' => [...(array) $profile->metadata, 'kyc_approval_revision' => $revision]]);
            }
            $this->assertCurrentApproval($submission, $revision);
            return $revision;
        });
    }

    public function assertCurrentApproval(KycProviderSubmission $submission, string $revision): void
    {
        OwnerFirst::current([$submission->user_id]);
        $profile = KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $submission->user_id)->lockForUpdate()->firstOrFail();
        $approval = (array) data_get($submission->metadata, 'kyc_approval', []);
        if (! Str::isUuid($revision) || ($approval['revision'] ?? null) !== $revision
            || ($approval['active'] ?? null) !== true || ($approval['user_id'] ?? null) !== (int) $submission->user_id
            || ($approval['profile_id'] ?? null) !== (int) $profile->id
            || ($approval['provider_id'] ?? null) !== (int) $submission->provider_id
            || data_get($profile->metadata, 'kyc_approval_revision') !== $revision
            || ! in_array($submission->status, ['pending', 'submitted', 'approved'], true)
            || $submission->reviewed_at === null || $submission->reviewed_by_user_id === null
            || ($approval['reviewer_id'] ?? null) !== (int) $submission->reviewed_by_user_id
            || ! in_array($profile->status, ['approved', 'verified'], true)
            || ! User::query()->whereKey($submission->user_id)->whereIn('kyc_status', ['approved', 'verified'])->exists()
            || app(KycRequirementPolicy::class)->hasActiveAdminRequest($profile)
            || app(KycRequirementPolicy::class)->evaluate($profile)['has_blockers']) {
            throw new RuntimeException('The approval revision is stale, invalidated, or has unresolved corrections.');
        }
    }

    /** A durable dispatch fence, not a replacement for Nium's existing idempotency/attempt state. */
    public function reserveOperation(int $userId, int $providerId, string $revision, string $operation, string $identity, array $binding = []): array
    {
        if (! in_array($operation, ['document_preparation', 'document_upload', 'customer_create', 'applicant_manual', 'applicant_biometric'], true) || $identity === '') {
            throw new RuntimeException('Unsupported or unbound KYC provider operation.');
        }
        return OwnerFirst::users([$userId], function () use ($userId, $providerId, $revision, $operation, $identity, $binding): array {
            $profile = User::query()->findOrFail($userId)->kycProfile()->lockForUpdate()->firstOrFail();
            $submission = KycProviderSubmission::query()->where('user_id', $userId)->where('provider_id', $providerId)->lockForUpdate()->sole();
            $this->assertCurrentApproval($submission, $revision);
            $provider = IntegrationProvider::query()->findOrFail($providerId);
            app(ProviderOnboardingReadinessService::class)->assertReady($provider, User::query()->findOrFail($userId), allowCompletedSubmission: $operation !== 'customer_create');
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            $historicalUploads = app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class)->reusableHistoricalTokens($submission);
            $retrySource = $operation === 'document_upload'
                ? app(NiumRejectedDocumentUploadRecovery::class)->retrySource($operations, $binding, $submission, $profile) : null;
            if ($retrySource !== null) {
                $binding = [...$binding, 'recovery_from_token' => $retrySource['token'],
                    'recovery_evidence_sha256' => $retrySource['recovery']['evidence_sha256']];
            }
            foreach ($operations as $token => $existing) {
                if ($operation === 'document_upload' && ($binding['parent_token'] ?? null) === $token
                    && ($existing['document_group_version'] ?? null) === 1 && ($existing['state'] ?? null) === 'dispatching'
                    && ($existing['revision'] ?? null) === $revision) continue;
                if ($operation === 'document_upload' && ($existing['operation'] ?? null) === 'document_upload'
                    && ($existing['parent_token'] ?? null) === ($binding['parent_token'] ?? null)
                    && ($existing['document_id'] ?? null) !== ($binding['document_id'] ?? null)
                    && $this->operationBelongsTo($existing, (string) $token, $submission, $profile)) continue;
                if (! $this->operationBelongsTo($existing, (string) $token, $submission, $profile)
                    || (! $this->terminalOperation($existing, $submission) && ! in_array($token, $historicalUploads, true))
                    || (($existing['operation'] ?? null) === $operation && ($existing['identity'] ?? null) === $identity
                        && ($existing['revision'] ?? null) === $revision
                        && ! (($existing['state'] ?? null) === 'not_dispatched'
                            || app(NiumRejectedDocumentUploadRecovery::class)->retryAuthorized($existing, $submission)))) {
                    throw new RuntimeException('An existing provider reservation must be completed or reconciled; no duplicate dispatch is allowed.');
                }
            }
            $ticket = ['token' => (string) Str::uuid(), 'user_id' => $userId, 'provider_id' => $providerId,
                'profile_id' => (int) $submission->kyc_profile_id, 'submission_id' => (int) $submission->id,
                'revision' => $revision, 'operation' => $operation, 'identity' => $identity];
            if (array_intersect_key($binding, $ticket) !== []) throw new RuntimeException('Operation binding cannot replace reservation identity.');
            $ticket = [...$ticket, ...$binding];
            if ($operation === 'document_preparation') {
                $ticket['document_ids'] = app(\App\Services\Nium\NiumCustomerDocumentResolver::class)
                    ->forProfile(KycProfile::query()->findOrFail($submission->kyc_profile_id))->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
            $operations[$ticket['token']] = [...$ticket, 'state' => 'reserved', 'reserved_at' => now()->toISOString()];
            if ($retrySource !== null) {
                $operations[$retrySource['token']]['recovery']['authorized_retry_tokens'][] = $ticket['token'];
                AuditLog::query()->create(['user_id' => $retrySource['recovery']['authorized_by'],
                    'action' => 'kyc.document_upload.authorized_retry_reserved', 'entity_type' => 'kyc_provider_submission',
                    'entity_id' => (string) $submission->id,
                    'new_data' => ['source_token' => $retrySource['token'], 'retry_token' => $ticket['token'],
                        'request_id' => $ticket['request_id'], 'evidence_sha256' => $retrySource['recovery']['evidence_sha256']]]);
            }
            $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
            return $ticket;
        });
    }

    public function dispatchOperation(array $ticket): void
    {
        if (($ticket['operation'] ?? null) === 'document_upload') throw new RuntimeException('Document uploads must use the validated multipart dispatch boundary.');
        $this->transitionOperation($ticket, 'dispatching');
    }

    public function finishOperation(array $ticket, string $state): void
    {
        if (! in_array($state, ['completed', 'unknown', 'not_dispatched'], true)) {
            throw new RuntimeException('Invalid provider operation outcome.');
        }
        $this->transitionOperation($ticket, $state);
    }

    private function transitionOperation(array $ticket, string $state): void
    {
        OwnerFirst::users([$ticket['user_id']], function () use ($ticket, $state): void {
            $profile = KycProfile::query()->whereKey($ticket['profile_id'])->where('user_id', $ticket['user_id'])->lockForUpdate()->firstOrFail();
            $submission = KycProviderSubmission::query()->whereKey($ticket['submission_id'])->where('user_id', $ticket['user_id'])
                ->where('provider_id', $ticket['provider_id'])->where('kyc_profile_id', $profile->id)->lockForUpdate()->sole();
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            $stored = $operations[$ticket['token']] ?? [];
            foreach ($ticket as $key => $value) {
                if (($stored[$key] ?? null) !== $value) throw new RuntimeException('Provider reservation ownership or operation binding mismatch.');
            }
            if (isset($stored['recovery_disposition'])) {
                throw new RuntimeException('The historical operation was fenced by an explicit recovery disposition.');
            }
            if (! in_array($state, ['dispatching', 'not_dispatched'], true) && (($stored['state'] ?? null) === $state
                || (($stored['state'] ?? null) === 'completed' && $state === 'unknown'))) return;
            $expected = in_array($state, ['dispatching', 'not_dispatched'], true) ? 'reserved' : 'dispatching';
            if (($stored['state'] ?? null) !== $expected) throw new RuntimeException('Provider reservation was already used or requires reconciliation.');
            if ($state === 'dispatching') {
                $this->assertCurrentApproval($submission, $ticket['revision']);
                app(\App\Services\Nium\NiumPreCustomerKycCorrectionRecovery::class)->assertDispatch($submission, $ticket);
            }
            $operations[$ticket['token']] = [...$stored, 'state' => $state, 'transitioned_at' => now()->toISOString()];
            $metadata = [...(array) $submission->metadata, 'kyc_operations' => $operations];
            if ($state === 'dispatching' && ($stored['document_group_version'] ?? null) !== 1) $metadata['kyc_approval']['initiation'] = 'started';
            $submission->update(['metadata' => $metadata]);
        });
    }

    /** Explicit Admin retry may revoke a pre-dispatch token; a paused worker then fails its CAS. No TTL takeover. */
    public function recoverUndispatchedOperations(KycProfile $profile, User $admin): void
    {
        OwnerFirst::current([$profile->user_id]);
        abort_unless($admin->hasPermission('kyc.approve'), 403);
        foreach (KycProviderSubmission::query()->where('user_id', $profile->user_id)->where('kyc_profile_id', $profile->id)->lockForUpdate()->get() as $submission) {
            $this->reconcileRetainedOperations($submission, $profile);
            $submission->refresh();
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            foreach ($operations as $token => &$operation) {
                if ($this->operationBelongsTo($operation, $token, $submission, $profile)
                    && ($operation['state'] ?? null) === 'reserved') {
                    $operation = [...$operation, 'state' => 'not_dispatched', 'recovered_by' => (int) $admin->id, 'recovered_at' => now()->toISOString()];
                    AuditLog::query()->create(['user_id' => $admin->id, 'action' => 'kyc.provider_reservation_revoked_before_dispatch',
                        'entity_type' => 'kyc_provider_submission', 'entity_id' => (string) $submission->id,
                        'new_data' => ['operation' => $operation['operation'], 'token' => $operation['token'], 'revision' => $operation['revision']]]);
                    // No worker can cross dispatch after this token has been revoked under the owner lock.
                    if (($operation['operation'] ?? null) === 'customer_create') {
                        UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)
                            ->where('external_reference', $operation['identity'])
                            ->whereNull('external_customer_id')->whereNull('customer_id_verified_at')
                            ->where('reconciliation_error', 'customer_create_submitting')
                            ->update(['reconciliation_error' => null, 'reconciliation_status' => 'pending']);
                    }
                }
            }
            unset($operation);
            $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
            $this->reconcileRetainedOperations($submission->fresh(), $profile);
        }
    }

    public function performOperation(User $user, IntegrationProvider $provider, string $revision, string $operation, string $identity, \Closure $work): mixed
    {
        OwnerFirst::outside();
        $binding = [];
        if ($operation === 'document_preparation') {
            OwnerFirst::users([$user->id], function () use ($user, $provider): void {
                $profile = $user->kycProfile()->lockForUpdate()->firstOrFail();
                $submission = KycProviderSubmission::query()->where('user_id', $user->id)->where('provider_id', $provider->id)->lockForUpdate()->sole();
                $this->reconcileRetainedOperations($submission, $profile);
            });
            $account = UserProviderAccount::query()->where('user_id', $user->id)->where('provider_id', $provider->id)->sole();
            $binding = ['document_group_version' => 1, 'account_id' => (int) $account->id,
                'account_reference' => $account->external_reference];
        }
        $ticket = $this->reserveOperation((int) $user->id, (int) $provider->id, $revision, $operation, $identity, $binding);
        $this->dispatchOperation($ticket);
        try {
            $result = $operation === 'document_preparation' ? $work($ticket) : $work();
        } catch (\Throwable $exception) {
            if ($operation === 'document_preparation') $this->settleDocumentGroup($ticket, 'preparation_failed');
            else $this->finishOperation($ticket, 'unknown');
            throw $exception;
        }
        if ($operation === 'document_preparation') $this->settleDocumentGroup($ticket, (is_array($result) && ($result['ready'] ?? false)) ? 'ready' : 'processing');
        else $this->finishOperation($ticket, 'completed');
        return $result;
    }

    /** Standard onboarding only. Identity Correction never acquires this context implicitly. */
    public function approvedDocumentContext(array $parent, KycDocument $document, User $user): array
    {
        return OwnerFirst::users([$user->id], function () use ($parent, $document, $user): array {
            $profile = $user->kycProfile()->lockForUpdate()->firstOrFail();
            $submission = KycProviderSubmission::query()->whereKey($parent['submission_id'])->where('user_id', $user->id)
                ->where('provider_id', $parent['provider_id'])->where('kyc_profile_id', $profile->id)->lockForUpdate()->sole();
            $stored = data_get($submission->metadata, 'kyc_operations.'.$parent['token'], []);
            foreach ($parent as $key => $value) {
                if (($stored[$key] ?? null) !== $value) throw new RuntimeException('Document preparation context changed.');
            }
            if (($stored['document_group_version'] ?? null) !== 1 || ($stored['state'] ?? null) !== 'dispatching'
                || $parent['operation'] !== 'document_preparation' || $parent['user_id'] !== (int) $user->id) {
                throw new RuntimeException('An active server-controlled document preparation context is required.');
            }
            $this->assertCurrentApproval($submission, $parent['revision']);
            if ($submission->provider?->status !== 'active') throw new RuntimeException('An active provider is required for document preparation.');
            $methods = app(\App\Services\Nium\NiumHkApprovedKycMethod::class);
            if ($methods->usesManualWorkflow((int) $user->id, (int) $submission->provider_id) && ! $methods->manualInitiated($submission)) {
                throw new RuntimeException('Explicit Admin Manual initiation is required before standard document preparation.');
            }
            app(ProviderOnboardingReadinessService::class)->assertReady($submission->provider, $user->fresh(), allowCompletedSubmission: true);
            UserProviderAccount::query()->whereKey($parent['account_id'])->where('user_id', $user->id)
                ->where('provider_id', $parent['provider_id'])->where('external_reference', $parent['account_reference'])->sole();
            $current = $profile->documents()->whereKey($document->id)->lockForUpdate()->sole();
            if (data_get($current->metadata, 'nium_file_id') === null
                && (filled(data_get($current->metadata, 'nium_manual_file_upload_outcome'))
                    || ApiRequestLog::query()->where('user_id', $user->id)->where('provider_id', $parent['provider_id'])
                        ->where('request_method', 'POST')->where('request_body->kyc_document_id', $current->id)->exists())
                && ! app(NiumRejectedDocumentUploadRecovery::class)->historyPermitsRetry($submission, $current)) {
                throw new RuntimeException('An earlier unbound document upload must be reconciled before standard preparation.');
            }
            if (! in_array((int) $current->id, $parent['document_ids'], true)
                || ! app(\App\Services\Nium\NiumCustomerDocumentResolver::class)->forProfile($profile->fresh())->contains('id', $current->id)) {
                throw new RuntimeException('Document is not effective evidence for this approved profile.');
            }
            return ['account_id' => $parent['account_id'], 'account_reference' => $parent['account_reference'],
                'document_id' => (int) $current->id, 'document_owner_id' => $current->kyc_related_person_id === null ? null : (int) $current->kyc_related_person_id,
                'document_type' => (string) $current->type, 'document_type_override' => data_get($current->metadata, 'nium_document_type'),
                'storage_disk' => (string) ($current->storage_disk ?: config('services.kyc.documents_disk', 'kyc_private')),
                'file_path' => (string) $current->file_path, 'file_hash' => (string) $current->file_hash,
                'file_size' => (int) $current->file_size, 'mime_type' => (string) $current->mime_type,
                'original_name' => (string) $current->original_name,
                'environment' => app()->environment('production') ? 'production' : 'sandbox',
                'client_fingerprint' => hash('sha256', trim((string) config('services.nium.client_id')))];
        });
    }

    public function reserveDocumentUpload(array $parent, KycDocument $document, User $user, string $requestId): array
    {
        return OwnerFirst::users([$user->id], function () use ($parent, $document, $user, $requestId): array {
            $binding = $this->approvedDocumentContext($parent, $document, $user);
            return $this->reserveOperation((int) $user->id, $parent['provider_id'], $parent['revision'], 'document_upload',
                'document:'.$document->id.':'.$parent['revision'].':'.$binding['file_hash'],
                [...$binding, 'parent_token' => $parent['token'], 'request_id' => $requestId]);
        });
    }

    public function dispatchDocumentUpload(array $ticket, array $parent, KycDocument $document, User $user, array $request): array
    {
        return OwnerFirst::users([$user->id], function () use ($ticket, $parent, $document, $user, $request): array {
            $binding = $this->approvedDocumentContext($parent, $document, $user);
            foreach ($binding as $key => $value) {
                if (($ticket[$key] ?? null) !== $value) throw new RuntimeException('Document identity or integrity changed before dispatch.');
            }
            $submission = KycProviderSubmission::query()->findOrFail($ticket['submission_id']);
            app(NiumRejectedDocumentUploadRecovery::class)->assertRetryDispatch($ticket, $submission, $user->kycProfile()->sole());
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            $stored = $operations[$ticket['token']] ?? [];
            foreach ($ticket as $key => $value) {
                if (($stored[$key] ?? null) !== $value) throw new RuntimeException('Upload reservation binding changed.');
            }
            if (($stored['state'] ?? null) !== 'reserved' || array_intersect_key($request, $stored) !== []) {
                throw new RuntimeException('Upload reservation is no longer available.');
            }
            $operations[$ticket['token']] = [...$stored, ...$request];
            $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
            $bound = [...$ticket, ...$request];
            $this->transitionOperation($bound, 'dispatching');
            return $bound;
        });
    }

    public function abandonDocumentUpload(array $ticket, string $reason): void
    {
        OwnerFirst::users([$ticket['user_id']], function () use ($ticket, $reason): void {
            $submission = KycProviderSubmission::query()->whereKey($ticket['submission_id'])->lockForUpdate()->sole();
            $operation = data_get($submission->metadata, 'kyc_operations.'.$ticket['token']);
            if (($operation['state'] ?? null) === 'not_dispatched') return; // Explicit recovery already revoked this token.
            $this->finishOperation($ticket, 'not_dispatched');
            $submission->refresh();
            $metadata = (array) $submission->metadata;
            $metadata['kyc_operations'][$ticket['token']]['local_failure'] = $reason;
            $submission->update(['metadata' => $metadata]);
            AuditLog::query()->create(['user_id' => $ticket['user_id'], 'action' => 'kyc.document_upload.not_dispatched',
                'entity_type' => 'kyc_provider_submission', 'entity_id' => (string) $submission->id,
                'new_data' => ['token' => $ticket['token'], 'document_id' => $ticket['document_id'], 'reason' => $reason]]);
        });
    }

    private function settleDocumentGroup(array $ticket, string $outcome): void
    {
        // Closing this execution fence is not a readiness assertion: PROCESSING/failed preparation
        // still returns the original pending count/error and cannot initiate customer onboarding.
        OwnerFirst::users([$ticket['user_id']], function () use ($ticket, $outcome): void {
            $submission = KycProviderSubmission::query()->whereKey($ticket['submission_id'])->lockForUpdate()->sole();
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            $stored = $operations[$ticket['token']] ?? [];
            if (($stored['state'] ?? null) !== 'dispatching') return;
            $unresolved = collect($operations)->contains(fn ($operation): bool => is_array($operation)
                && ($operation['parent_token'] ?? null) === $ticket['token']
                && ! $this->terminalOperation($operation, $submission));
            $operations[$ticket['token']] = [...$stored, 'state' => $unresolved ? 'unknown' : 'completed',
                'preparation_outcome' => $outcome, 'transitioned_at' => now()->toISOString()];
            $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
        });
    }

    /** Existing authenticated customer reconciliation may resolve a dispatched create, never authorize another create. */
    public function reconcileCustomerCreation(UserProviderAccount $account): void
    {
        OwnerFirst::current([$account->user_id]);
        if (! filled($account->external_customer_id) || $account->customer_id_verified_at === null
            || $account->reconciliation_status !== 'reconciled' || filled($account->reconciliation_error)) return;
        $submission = KycProviderSubmission::query()->where('user_id', $account->user_id)->where('provider_id', $account->provider_id)->lockForUpdate()->first();
        if ($submission === null) return;
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        $profile = KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $account->user_id)->first();
        if ($profile === null) return;
        foreach ($operations as $token => &$operation) {
            if ($this->operationBelongsTo($operation, $token, $submission, $profile)
                && ($operation['operation'] ?? null) === 'customer_create'
                && ($operation['user_id'] ?? null) === (int) $account->user_id
                && ($operation['provider_id'] ?? null) === (int) $account->provider_id
                && ($operation['profile_id'] ?? null) === (int) $submission->kyc_profile_id
                && ($operation['submission_id'] ?? null) === (int) $submission->id
                && Str::isUuid(is_string($operation['revision'] ?? null) ? $operation['revision'] : '')
                && ($operation['identity'] ?? null) === (string) $account->external_reference
                && in_array($operation['state'] ?? null, ['dispatching', 'unknown'], true)) {
                $operation = [...$operation, 'state' => 'completed', 'reconciled_account_id' => (int) $account->id,
                    'reconciled_at' => now()->toISOString()];
            }
        }
        unset($operation);
        $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
    }

    /** Resolve a crashed worker only from the already retained, bound HTTP response. Never replay its POST. */
    private function reconcileRetainedOperations(KycProviderSubmission $submission, KycProfile $profile): void
    {
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        foreach ($operations as $token => &$operation) {
            if (! $this->operationBelongsTo($operation, $token, $submission, $profile)
                || ! in_array($operation['state'] ?? null, ['dispatching', 'unknown'], true)) continue;
            if (($operation['operation'] ?? null) === 'document_upload') {
                if (isset($operation['recovery_disposition'])) continue;
                $logId = app(\App\Services\Nium\NiumFileService::class)->recoverApprovedUpload($operation, $profile);
                if ($logId !== null) $operation = [...$operation, 'state' => 'completed', 'reconciled_log_id' => $logId,
                    'reconciled_at' => now()->toISOString()];
                continue;
            }
            if (($operation['operation'] ?? null) === 'document_preparation') {
                if (($operation['document_group_version'] ?? null) === 1) continue;
                if ($this->reconcilePreparedDocuments($operation, $profile, $submission->provider_id)) {
                    $operation = [...$operation, 'state' => 'completed', 'reconciled_at' => now()->toISOString()];
                }
                continue;
            }
            if (! in_array($operation['operation'] ?? null, ['applicant_manual', 'applicant_biometric'], true)) continue;
            $logs = ApiRequestLog::query()->with('niumExchangeEvidence')->where('user_id', $profile->user_id)
                ->where('provider_id', $submission->provider_id)->where('operation', 'submit_kyc')
                ->where('request_method', 'POST')->where('external_reference', $operation['identity'])->get();
            if ($logs->count() !== 1) continue;
            $log = $logs->sole();
            $bodies = $this->retainedBodies($log);
            if ($bodies === null) continue;
            $mode = $operation['operation'] === 'applicant_manual' ? 'manual_kyc' : 'biometric_kyc';
            if (($bodies['request']['entityType'] ?? null) !== 'applicant'
                || ($bodies['request']['kycMode'] ?? null) !== $mode) continue;
            // Existing attempt/reconciliation owns the result. A response alone must not invent an entity binding.
            $account = UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)->first();
            if ($account === null) continue;
            $attempts = collect((array) data_get($account->metadata, 'nium_submit_kyc_attempts', []))
                ->filter(fn ($attempt): bool => is_array($attempt) && ($attempt['submit_kyc_log_id'] ?? null) === (int) $log->id
                    && ($attempt['entity_type'] ?? null) === 'applicant' && ($attempt['kyc_mode'] ?? null) === $mode
                    && in_array($attempt['state'] ?? null, ['accepted', 'rejected'], true));
            if ($attempts->count() !== 1) continue;
            $operation = [...$operation, 'state' => 'completed', 'reconciled_log_id' => (int) $log->id,
                'reconciled_at' => now()->toISOString()];
        }
        unset($operation);
        // A versioned group cannot itself issue I/O. Once every child is terminal it can be fenced off,
        // even if its worker died before creating a child. Any paused worker then fails the parent CAS.
        foreach ($operations as &$group) {
            if (! is_array($group) || ($group['document_group_version'] ?? null) !== 1
                || ! in_array($group['state'] ?? null, ['dispatching', 'unknown'], true)) continue;
            $unresolved = collect($operations)->contains(fn ($child): bool => is_array($child)
                && ($child['parent_token'] ?? null) === ($group['token'] ?? null)
                && ! $this->terminalOperation($child, $submission));
            if (! $unresolved) $group = [...$group, 'state' => 'completed', 'preparation_outcome' => 'recovered_interrupted_preparation',
                'reconciled_at' => now()->toISOString()];
        }
        unset($group);
        $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
    }

    private function reconcilePreparedDocuments(array $operation, KycProfile $profile, int $providerId): bool
    {
        $ids = $operation['document_ids'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids) || $ids === []) return false;
        $createPath = str_replace('{clientHashId}', '[REDACTED]', (string) config('services.nium.file_create_endpoint'));
        if (trim((string) config('services.nium.client_id')) === '' || $createPath === '' || str_contains($createPath, '{')) return false;
        $fileIds = [];
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) return false;
            $document = $profile->documents()->whereKey($id)->lockForUpdate()->first();
            if ($document === null || ! in_array($document->status, ['approved', 'verified'], true)) return false;
            $logs = ApiRequestLog::query()->with('niumExchangeEvidence')->where('user_id', $profile->user_id)->where('provider_id', $providerId)
                ->where('request_method', 'POST')->where('request_url', $createPath)->where('request_body->kyc_document_id', $id)->get();
            if ($logs->count() !== 1) return false;
            $log = $logs->sole();
            $bodies = $this->retainedBodies($log);
            if ($bodies === null || ! $log->is_success || $log->response_status < 200 || $log->response_status >= 300) return false;
            $fileId = $bodies['response']['id'] ?? null;
            $state = strtoupper((string) ($bodies['response']['state'] ?? ''));
            $parts = collect($bodies['request']['parts'] ?? []);
            $file = $parts->where('name', 'file')->values();
            $metadata = $parts->where('name', 'metadata')->values();
            if (! Str::isUuid(is_string($fileId) ? $fileId : '') || ! in_array($state, ['AVAILABLE', 'PROCESSING'], true)
                || isset($fileIds[$fileId]) || ($bodies['request']['capture_type'] ?? null) !== 'multipart_metadata'
                || $metadata->count() !== 1 || data_get($metadata->first(), 'body.isVerified') !== true
                || data_get($metadata->first(), 'body.environment') !== (app()->environment('production') ? 'production' : 'sandbox')
                || $file->count() !== 1 || data_get($file->first(), 'document_id') !== (int) $id
                || $document->file_size <= 0 || data_get($file->first(), 'byte_length') !== (int) $document->file_size
                || \App\Models\KycDocument::query()->where('metadata->nium_file_id', $fileId)->whereKeyNot($id)->exists()
                || data_get($document->metadata, 'nium_file_id') !== $fileId
                || ! in_array(data_get($document->metadata, 'nium_file_state'), ['AVAILABLE', 'PROCESSING'], true)) return false;
            $fileIds[$fileId] = true;
        }
        // Only release the dispatch fence when the original file path already persisted its owned result.
        // A retained response without that result remains held; never reconstruct or replay an orphan upload here.
        return true;
    }

    private function terminalOperation(array $operation, KycProviderSubmission $submission): bool
    {
        return in_array($operation['state'] ?? null, ['completed', 'not_dispatched'], true)
            || app(NiumRejectedDocumentUploadRecovery::class)->releasedForStandardPreparation($operation, $submission);
    }

    private function operationBelongsTo(mixed $operation, string $token, KycProviderSubmission $submission, KycProfile $profile): bool
    {
        return is_array($operation) && Str::isUuid($token) && ($operation['token'] ?? null) === $token
            && ($operation['user_id'] ?? null) === (int) $profile->user_id
            && ($operation['profile_id'] ?? null) === (int) $profile->id
            && ($operation['provider_id'] ?? null) === (int) $submission->provider_id
            && ($operation['submission_id'] ?? null) === (int) $submission->id
            && is_string($operation['revision'] ?? null) && Str::isUuid($operation['revision'])
            && is_string($operation['identity'] ?? null) && $operation['identity'] !== ''
            && in_array($operation['operation'] ?? null, ['document_preparation', 'document_upload', 'customer_create', 'applicant_manual', 'applicant_biometric'], true);
    }

    private function retainedBodies(ApiRequestLog $log): ?array
    {
        $evidence = $log->niumExchangeEvidence;
        if (! $evidence?->response_received || $evidence->capture_version !== 1 || $evidence->request_method !== $log->request_method
            || $evidence->request_url !== $log->request_url) return null;
        $bodies = [];
        foreach (['request', 'response'] as $side) {
            $raw = $evidence->getAttribute('raw_'.$side.'_body');
            $hash = $evidence->getAttribute($side.'_body_sha256');
            if (! is_string($raw) || ! is_string($hash) || strlen($raw) !== $evidence->getAttribute($side.'_byte_length')
                || ! hash_equals($hash, hash('sha256', $raw))) return null;
            $bodies[$side] = json_decode($raw, true);
            if (! is_array($bodies[$side])) return null;
        }
        return $bodies;
    }

    public function hasProviderInitiation(KycProfile $profile, int $providerId, ?KycProviderSubmission $submission = null): bool
    {
        if ($submission?->submitted_at !== null || $submission?->provider_account_id !== null
            || data_get($submission?->metadata, 'previous_submission.submitted_at') !== null
            || data_get($submission?->metadata, 'previous_submission.provider_account_id') !== null) return true;
        foreach ((array) data_get($submission?->metadata, 'kyc_operations', []) as $operation) {
            if (is_array($operation) && ($operation['document_group_version'] ?? null) === 1) continue;
            if (! is_array($operation) || ($operation['state'] ?? null) !== 'not_dispatched') return true;
        }
        if ($profile->documents()->where(fn ($query) => $query->whereNotNull('metadata->nium_file_id')
            ->orWhereNotNull('metadata->nium_manual_file_upload_outcome'))->exists()) return true;
        if (ApiRequestLog::query()->where('user_id', $profile->user_id)->where('provider_id', $providerId)
            ->where('request_method', 'POST')->where(fn ($query) => $query
                ->whereIn('operation', ['customer_create', 'submit_kyc', 'file_create', 'file_upload'])
                ->orWhereNotNull('request_body->kyc_document_id'))->exists()) return true;
        return UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $providerId)
            ->where(fn ($query) => $query->whereNotNull('external_customer_id')->orWhereNotNull('customer_id_verified_at')
                ->orWhereNotNull('reconciliation_error')->orWhereNotNull('metadata->nium_submit_kyc_attempts')
                ->orWhereNotNull('metadata->nium_independent_manual_kyc_reference'))->exists();
    }

    private function finalizeCurrent(KycProviderSubmission $snapshot, ?int $accountId, array $updates): KycProviderSubmission
    {
        $revision = data_get($snapshot->metadata, 'kyc_approval.revision');
        return OwnerFirst::users([$snapshot->user_id], function () use ($snapshot, $revision, $accountId, $updates): KycProviderSubmission {
            $profile = KycProfile::query()->whereKey($snapshot->kyc_profile_id)->where('user_id', $snapshot->user_id)->lockForUpdate()->firstOrFail();
            $current = KycProviderSubmission::query()->whereKey($snapshot->id)->where('user_id', $snapshot->user_id)
                ->where('provider_id', $snapshot->provider_id)->where('kyc_profile_id', $profile->id)->lockForUpdate()->sole();
            if ($accountId !== null && ! UserProviderAccount::query()->whereKey($accountId)->where('user_id', $snapshot->user_id)->where('provider_id', $snapshot->provider_id)->exists()) {
                throw new RuntimeException('Provider account does not belong to this approval.');
            }
            // Legacy finalizers and stale responses cannot manufacture current approval evidence.
            if (! is_string($revision) || data_get($current->metadata, 'kyc_approval.revision') !== $revision
                || data_get($current->metadata, 'kyc_approval.active') !== true
                || data_get($profile->metadata, 'kyc_approval_revision') !== $revision
                || ! in_array($profile->status, ['approved', 'verified'], true)
                || $current->reviewed_at === null || $current->reviewed_by_user_id === null
                || ! User::query()->whereKey($snapshot->user_id)->whereIn('kyc_status', ['approved', 'verified'])->exists()
                || app(KycRequirementPolicy::class)->hasActiveAdminRequest($profile)) return $current;
            $current->update($updates);
            return $current->fresh();
        });
    }

    public function assertNoBlockingNiumCompliance(int $userId): void
    {
        $provider = $this->niumProvider();

        if ($provider === null) {
            return;
        }

        $account = $provider->userAccounts()->where('user_id', $userId)->latest('id')->first();

        if ($account === null) {
            return;
        }

        $providerStatus = strtolower((string) $account->provider_status);
        $providerSubStatus = strtolower((string) $account->provider_sub_status);
        $complianceStatus = strtolower((string) $account->compliance_status);
        $rfiStatus = strtolower((string) $account->rfi_status);
        $hasBlockingRfi = NiumRfiCase::query()
            ->where('provider_id', $provider->id)
            ->where('user_provider_account_id', $account->id)
            ->whereIn('status', ['provisional', 'requested', 'responded_under_review'])
            ->exists();

        if (in_array($providerStatus, ['blocked', 'closed', 'failed', 'rejected', 'suspended', 'terminated'], true)
            || in_array($providerSubStatus, ['blocked', 'failed', 'rejected', 'rfi_requested'], true)
            || in_array($complianceStatus, ['blocked', 'failed', 'rejected'], true)
            || in_array($rfiStatus, ['action_required', 'requested', 'responded', 'responded_under_review'], true)
            || $account->security_conflict_at !== null
            || filled($account->security_conflict_reason)
            || $hasBlockingRfi) {
            throw new RuntimeException('Blocking provider compliance or RFI state prevents KYC approval for Nium onboarding.');
        }
    }

    private function niumProvider(): ?IntegrationProvider
    {
        return IntegrationProvider::query()->where('code', PrimaryProvider::code())->first();
    }

    private function audit(
        KycProviderSubmission $submission,
        ?int $actorUserId,
        string $action,
        string $reason,
        ?string $previousStatus,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        AuditLog::query()->create([
            'user_id' => $actorUserId,
            'action' => $action,
            'entity_type' => 'kyc_provider_submission',
            'entity_id' => (string) $submission->id,
            'old_data' => null,
            'new_data' => KycAuditProjection::providerSubmission($submission, $previousStatus, $reason),
            'ip_address' => $ipAddress,
            'user_agent' => Str::limit((string) $userAgent, 1000, ''),
        ]);
    }
}
