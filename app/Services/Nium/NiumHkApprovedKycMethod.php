<?php

namespace App\Services\Nium;

use App\Models\{ApiRequestLog, AuditLog, KycProfile, KycProviderSubmission, User, UserProviderAccount};
use Illuminate\Validation\ValidationException;
use RuntimeException;
use App\Services\Compliance\ComplianceEvidenceService;

/** Local approval and explicit submission intent; neither changes provider KYC mode. */
final class NiumHkApprovedKycMethod
{
    public const FIELD = 'approved_applicant_kyc_method';

    public function submission(int $userId, ?int $providerId = null): ?KycProviderSubmission
    {
        $records = KycProviderSubmission::query()->where('user_id', $userId)
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))
            ->when($providerId !== null, fn ($query) => $query->where('provider_id', $providerId))->limit(2)->get();
        if ($records->count() > 1) {
            throw new RuntimeException('Nium approval tracking is ambiguous.');
        }
        return $records->first();
    }

    public function forUser(int $userId, ?int $providerId = null): ?string
    {
        $submission = $this->submission($userId, $providerId);
        $metadata = (array) $submission?->metadata;
        if (! array_key_exists(self::FIELD, $metadata)) {
            return null; // Legacy automatic Applicant behavior remains Biometric.
        }
        $method = $metadata[self::FIELD];
        if (! in_array($method, ['manual_kyc', 'biometric_kyc'], true)
            || $submission->reviewed_by_user_id === null || $submission->reviewed_at === null
            || (int) $submission->kyc_profile_id !== (int) data_get($metadata, 'approved_applicant_kyc_profile_id')
            || ! KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $userId)->exists()) {
            throw new RuntimeException('The persisted Applicant KYC approval is invalid or no longer bound to this application.');
        }

        return $method;
    }

    public function assertRequested(int $userId, ?string $requested): void
    {
        if ($requested !== null && ! in_array($requested, ['manual_kyc', 'biometric_kyc'], true)) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'Invalid Applicant KYC method.']);
        }
        try {
            $method = $this->methodForApproval($userId);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'The persisted approval requires review before this application can be approved again.']);
        }
        if ($method !== null && $requested !== null && $method !== $requested) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'The committed Applicant KYC method cannot be replaced.']);
        }
        if ($method === null && UserProviderAccount::query()->where('user_id', $userId)
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))
            ->whereNotNull('metadata->nium_independent_manual_kyc_reference')->exists()) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'Existing independent Manual reservation requires review; initial method selection is closed.']);
        }
        if ($method === null && $requested === 'manual_kyc'
            && (KycProfile::query()->where('user_id', $userId)->whereIn('status', ['approved', 'verified'])->exists()
                || UserProviderAccount::query()->where('user_id', $userId)
                    ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))
                    ->where(fn ($query) => $query->whereNotNull('external_customer_id')->orWhereNotNull('customer_id_verified_at')
                        ->orWhereNotNull('reconciliation_error')->orWhereNotNull('metadata->nium_submit_kyc_attempts')
                        ->orWhereNotNull('metadata->nium_independent_manual_kyc_reference'))->exists()
                || $this->hasStartedTransport($userId))) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'An existing approval or started onboarding cannot be converted to Manual KYC.']);
        }
    }

    /** Approval-only recovery. Read projections and provider entry points retain strict forUser(). */
    public function methodForApproval(int $userId): ?string
    {
        $submission = $this->submission($userId);
        if ($submission !== null && app(ComplianceEvidenceService::class)->isCorrectionInvalidated($submission)) {
            app(ComplianceEvidenceService::class)->assertCorrectionReapproval($submission);
            $method = data_get($submission->metadata, self::FIELD);
            if ($method !== null && (! in_array($method, ['manual_kyc', 'biometric_kyc'], true)
                || (int) data_get($submission->metadata, 'approved_applicant_kyc_profile_id') !== (int) $submission->kyc_profile_id)) {
                throw new RuntimeException('The historical committed method binding requires review.');
            }
            return $method;
        }
        return $this->forUser($userId);
    }

    /** Called inside the existing approval transaction, after the owner/profile lock. */
    public function bindApproval(KycProfile $profile, User $admin, ?string $requested, string $previousStatus): void
    {
        abort_unless($admin->hasPermission('kyc.approve'), 403);
        \App\Services\Wallet\Concurrency\OwnerFirst::current([$profile->user_id]);
        if (! in_array($profile->status, ['approved', 'verified'], true)
            || (int) $profile->reviewed_by_user_id !== (int) $admin->id) {
            throw new RuntimeException('Method selection must be part of the authorized internal approval decision.');
        }
        // Request and conflicting selection were checked before approval. Only
        // compare the committed method here: the profile is already verified in
        // this transaction, so first-selection checks use previousStatus below.
        $committed = $this->forUser((int) $profile->user_id);
        if ($requested !== null && (! in_array($requested, ['manual_kyc', 'biometric_kyc'], true)
            || ($committed !== null && $committed !== $requested))) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'The committed Applicant KYC method cannot be replaced.']);
        }
        $isHk = $profile->applicant_type === 'business'
            && strtoupper((string) data_get($profile->metadata, 'nium_region')) === 'HK'
            && strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) === 'full';
        if (! $isHk) {
            if ($requested !== null) {
                throw ValidationException::withMessages(['applicant_kyc_method' => 'Applicant method selection is supported only for HK Corporate Full KYC.']);
            }
            return;
        }
        $submission = $this->submission((int) $profile->user_id);
        if ($submission === null) {
            if ($requested === null) {
                return; // Preserve legacy approval with an unconfigured provider.
            }
            throw ValidationException::withMessages(['applicant_kyc_method' => 'Nium approval tracking must be configured before method selection.']);
        }
        if ($this->forUser((int) $profile->user_id) !== null) {
            return;
        }
        if (UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)
            ->whereNotNull('metadata->nium_independent_manual_kyc_reference')->exists()) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'Existing independent Manual reservation requires review; initial method selection is closed.']);
        }
        $method = $requested ?? 'biometric_kyc';
        if ($method === 'manual_kyc' && (in_array($previousStatus, ['approved', 'verified'], true)
            || UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)
                ->where(fn ($query) => $query->whereNotNull('external_customer_id')->orWhereNotNull('customer_id_verified_at')
                    ->orWhereNotNull('reconciliation_error')->orWhereNotNull('metadata->nium_submit_kyc_attempts')
                    ->orWhereNotNull('metadata->nium_independent_manual_kyc_reference'))->exists()
            || $this->hasStartedTransport((int) $profile->user_id))) {
            throw ValidationException::withMessages(['applicant_kyc_method' => 'An existing approval or started onboarding cannot be converted to Manual KYC.']);
        }
        $submission->forceFill(['metadata' => [
            ...(array) $submission->metadata, self::FIELD => $method,
            'approved_applicant_kyc_profile_id' => $profile->id,
            'applicant_kyc_workflow' => ['state' => $method === 'manual_kyc' ? 'awaiting_admin_submit' : 'awaiting_provider', 'condition' => null],
        ]])->save();
        AuditLog::query()->create(['user_id' => $admin->id, 'action' => 'kyc.applicant_method_approved',
            'entity_type' => 'kyc_profile', 'entity_id' => (string) $profile->id,
            'new_data' => ['applicant_kyc_method' => $method, 'provider_submission_id' => $submission->id]]);
    }

    /** A submission action, not another internal approval or permission to change methods. */
    public function initiateManual(User $user, User $admin): KycProviderSubmission
    {
        abort_unless($admin->hasPermission('kyc.approve'), 403);

        return \App\Services\Wallet\Concurrency\OwnerFirst::users([$user->id], function () use ($user, $admin): KycProviderSubmission {
            $submission = $this->submission((int) $user->id);
            $profile = $user->kycProfile()->lockForUpdate()->first();
            if ($profile !== null) app(NiumPreCustomerKycCorrectionRecovery::class)->assertManualEntry($profile);
            // Evaluate retained outcomes before revoking or reconciling any reservation.
            app(NiumRejectedDocumentUploadRecovery::class)->recoverForAdmin($user, $admin);
            if ($profile !== null) app(ComplianceEvidenceService::class)->recoverUndispatchedOperations($profile, $admin);
            if ($submission === null || $profile === null
                || (int) $submission->kyc_profile_id !== (int) $profile->id
                || $submission->reviewed_by_user_id === null || $submission->reviewed_at === null
                || ! in_array($submission->status, ['pending', 'submitted', 'approved'], true)
                || ! in_array($profile->status, ['approved', 'verified'], true)
                || ! in_array($user->fresh()->kyc_status, ['approved', 'verified'], true)
                || $profile->applicant_type !== 'business'
                || strtoupper((string) data_get($profile->metadata, 'nium_region')) !== 'HK'
                || strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) !== 'full'
                || $submission->provider?->status !== 'active') {
                throw new RuntimeException('Manual submission requires an eligible HK Corporate Full application with valid internal approval.');
            }
            $this->forUser((int) $user->id); // Validate any retained method without replacing it.
            app(ComplianceEvidenceService::class)->approvalRevision($user, $submission->provider);
            $submission = $submission->fresh();
            if ($this->manualInitiated($submission)) {
                return $submission; // Keep the original actor, application and logical operation.
            }
            // A malformed existing marker must never become a new authorization.
            $metadata = (array) $submission->metadata;
            if (array_key_exists('admin_initiation', (array) ($metadata['applicant_kyc_workflow'] ?? []))) {
                throw new RuntimeException('Manual initiation evidence requires review.');
            }
            $metadata['applicant_kyc_workflow'] = [
                ...(array) ($metadata['applicant_kyc_workflow'] ?? []),
                'admin_initiation' => ['user_id' => (int) $admin->id, 'profile_id' => (int) $profile->id,
                    'initiated_at' => now()->toISOString(),
                    'approval_revision' => data_get($submission->metadata, 'kyc_approval.revision')],
                'state' => 'queued', 'condition' => null,
            ];
            $submission->forceFill(['metadata' => $metadata])->save();
            AuditLog::query()->create(['user_id' => $admin->id, 'action' => 'kyc.applicant_manual_initiated',
                'entity_type' => 'kyc_profile', 'entity_id' => (string) $profile->id,
                'new_data' => ['provider_submission_id' => $submission->id, 'applicant_kyc_method' => 'manual_kyc']]);

            return $submission;
        });
    }

    public function manualInitiated(KycProviderSubmission $submission): bool
    {
        $marker = data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation');
        return is_array($marker) && is_int($marker['user_id'] ?? null) && $marker['user_id'] > 0
            && ($marker['profile_id'] ?? null) === (int) $submission->kyc_profile_id
            && (data_get($submission->metadata, 'kyc_approval.revision') === null
                || ($marker['approval_revision'] ?? null) === data_get($submission->metadata, 'kyc_approval.revision'))
            && is_string($marker['initiated_at'] ?? null) && $marker['initiated_at'] !== '';
    }

    /** Explicit Manual action takes precedence for this operation, preserving the original approval. */
    public function usesManualWorkflow(int $userId, ?int $providerId = null): bool
    {
        $approved = $this->forUser($userId, $providerId);
        $submission = $this->submission($userId, $providerId);
        $workflow = (array) data_get($submission?->metadata, 'applicant_kyc_workflow', []);
        if (array_key_exists('admin_initiation', $workflow) && ! $this->manualInitiated($submission)) {
            throw new RuntimeException('Manual initiation evidence requires review.');
        }
        return $approved === 'manual_kyc' || ($submission !== null && $this->manualInitiated($submission));
    }

    public function assertManualInitiated(UserProviderAccount $account): void
    {
        // Preserve Phase 02's explicit internal legacy contract. All approved-method
        // orchestration and the new Admin endpoint additionally require this marker.
        if ($this->forUser((int) $account->user_id, (int) $account->provider_id) !== null
            && ! $this->manualInitiated($this->submission((int) $account->user_id, (int) $account->provider_id))) {
            throw new RuntimeException('An explicit authorized Admin Submit Manual KYC action is required.');
        }
    }

    public function assertApplicantMode(UserProviderAccount $account, string $mode): void
    {
        $approved = $this->forUser((int) $account->user_id, (int) $account->provider_id);
        $manual = $this->usesManualWorkflow((int) $account->user_id, (int) $account->provider_id);
        if (($mode === 'biometric_kyc' && $manual)
            || ($mode === 'manual_kyc' && $approved !== null && ! $manual)) {
            throw new RuntimeException('Applicant submission conflicts with the persisted Admin-approved KYC method.');
        }
        if ($approved !== null || $manual) {
            $submission = $this->submission((int) $account->user_id, (int) $account->provider_id);
            if (! in_array($submission->status, $mode === 'manual_kyc' ? ['pending', 'submitted', 'approved'] : ['pending', 'submitted'], true)
                || ! KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $account->user_id)
                    ->whereIn('status', ['approved', 'verified'])->exists()
                || ! User::query()->whereKey($account->user_id)->whereIn('kyc_status', ['approved', 'verified'])->exists()) {
                throw new RuntimeException('The committed Applicant approval is no longer eligible for submission.');
            }
        }
    }

    private function hasStartedTransport(int $userId): bool
    {
        return ApiRequestLog::query()->where('user_id', $userId)->where('request_method', 'POST')
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))
            ->whereIn('operation', ['customer_create', 'submit_kyc'])->exists();
    }
}
