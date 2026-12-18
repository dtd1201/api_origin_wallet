<?php

namespace App\Services\Nium;

use App\Models\{IntegrationProvider, KycProviderSubmission, User, UserProviderAccount, WebhookEvent};
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Extends the existing onboarding job; these are local workflow states, not Nium statuses. */
final class NiumHkApprovedKycWorkflow
{
    private const STATES = ['awaiting_admin_submit', 'queued', 'awaiting_provider', 'waiting_provider_eligibility', 'waiting_documents',
        'eligible_first_submission', 'submitting', 'accepted', 'rejected', 'unknown', 'response_review', 'blocked'];
    private const CONDITIONS = ['provider_applicant_eligibility_unverified', 'documents_processing',
        'manual_document_prerequisite_missing', 'proof_of_address_contract_unverified',
        'onboarding_unconfirmed', 'admission_review_required', 'reservation_requires_review', 'customer_lookup_unconfirmed'];

    public function __construct(
        private readonly NiumHkApprovedKycMethod $methods,
        private readonly NiumCustomerOnboardingService $onboarding,
        private readonly NiumHkManualSubmitKycService $manual,
        private readonly ProviderOnboardingReadinessService $readiness,
        private readonly ComplianceEvidenceService $compliance,
    ) {}

    public function idempotencyKey(KycProviderSubmission $submission, UserProviderAccount $account): string
    {
        return 'approved-applicant-manual:'.$submission->id.':'.$submission->kyc_profile_id.':'.$account->id;
    }

    /** Local evidence only: no provider request, state repair, reservation or initiation. */
    public function postCustomerContinuationEligible(User $user): bool
    {
        // A best-effort status projection must not poison an enclosing mutation
        // transaction when a joined admission guard rejects stale evidence.
        if (\Illuminate\Support\Facades\DB::connection()->transactionLevel() !== 0) return false;
        try {
            $submission = $this->methods->submission((int) $user->id);
            if (data_get($submission?->metadata, 'applicant_kyc_workflow.state') !== 'blocked'
                || data_get($submission?->metadata, 'applicant_kyc_workflow.condition') !== 'admission_review_required') return false;
            OwnerFirst::users([$user->id], fn () => $this->postCustomerContinuationContext($user));
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Called with initiation in the endpoint's owner transaction, before reservation recovery. */
    public function manualContinuationContext(User $user): ?array
    {
        OwnerFirst::current([$user->id]);
        $submission = $this->methods->submission((int) $user->id);
        if (data_get($submission?->metadata, 'applicant_kyc_workflow.state') !== 'blocked'
            || data_get($submission?->metadata, 'applicant_kyc_workflow.condition') !== 'admission_review_required') return null;
        $account = UserProviderAccount::query()->where('user_id', $user->id)->where('provider_id', $submission->provider_id)->first();
        if ($account === null || (! filled($account->external_customer_id) && $account->customer_id_verified_at === null
            && ! filled($account->external_account_id) && $account->wallet_id_verified_at === null)) return null;
        return $this->postCustomerContinuationContext($user);
    }

    private function postCustomerContinuationContext(User $user): array
    {
        OwnerFirst::current([$user->id]);
        $submission = $this->methods->submission((int) $user->id);
        if ($submission === null || $submission->provider?->status !== 'active'
            || $this->methods->forUser((int) $user->id) !== 'manual_kyc' || ! $this->methods->manualInitiated($submission)
            || data_get($submission->metadata, 'applicant_kyc_workflow.state') !== 'blocked'
            || data_get($submission->metadata, 'applicant_kyc_workflow.condition') !== 'admission_review_required') {
            throw new RuntimeException('This workflow is not eligible for controlled post-customer continuation.');
        }
        $this->compliance->assertCurrentApproval($submission, (string) data_get($submission->metadata, 'kyc_approval.revision'));
        $this->readiness->assertReady($submission->provider, $user->fresh(), true, false);
        $this->compliance->assertNoBlockingNiumCompliance((int) $user->id);
        $account = UserProviderAccount::query()->where('user_id', $user->id)->where('provider_id', $submission->provider_id)->lockForUpdate()->sole();
        $this->manual->assertPostCustomerContinuation($user->fresh(), $submission, $this->idempotencyKey($submission, $account));
        $applicant = collect((array) data_get($account->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn ($entity) => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant')->sole();
        return ['account_id' => (int) $account->id, 'customer_id' => $account->external_customer_id,
            'wallet_id' => $account->external_account_id, 'revision' => data_get($submission->metadata, 'kyc_approval.revision'),
            'applicant_external_id' => $applicant['external_id'], 'applicant_reference_id' => $applicant['provider_reference_id']];
    }

    public function advance(User $user, IntegrationProvider $provider, ?string $approvalRevision = null, ?array $existingCustomer = null): array
    {
        OwnerFirst::outside();
        $approvalRevision ??= data_get($user->kycProfile?->metadata, 'kyc_approval_revision')
            ?? $this->compliance->approvalRevision($user, $provider);
        $user = $user->fresh()->load('kycProfile');
        OwnerFirst::users([$user->id], function () use ($user, $provider, $approvalRevision): void {
            $this->compliance->assertCurrentApproval($this->methods->submission((int) $user->id, (int) $provider->id), $approvalRevision);
        });
        if (strtolower((string) $provider->code) !== 'nium' || $provider->status !== 'active'
            || $this->methods->usesManualWorkflow((int) $user->id, (int) $provider->id) === false) {
            throw new RuntimeException('Independent Manual KYC requires internal approval and explicit Manual intent.');
        }
        $approval = $this->methods->submission((int) $user->id, (int) $provider->id);
        if (! $this->methods->manualInitiated($approval)) {
            return $this->record($user, $provider, 'awaiting_admin_submit', null);
        }
        $lock = Cache::lock('nium-approved-applicant:'.$user->id.':'.$provider->id, 120);
        if (! $lock->get()) {
            return ['state' => 'submitting', 'condition' => null, 'retry' => true];
        }
        try {
            $submission = $this->readiness->assertReady($provider, $user->fresh(), allowCompletedSubmission: true);
            $account = UserProviderAccount::query()->where('user_id', $user->id)->where('provider_id', $provider->id)->first();
            // Jobs/webhooks cannot borrow the newly supported null mode to
            // resume a post-customer admission hold without Admin confirmation.
            if ($existingCustomer === null && $account !== null
                && (filled($account->external_customer_id) || $account->customer_id_verified_at !== null
                    || filled($account->external_account_id) || $account->wallet_id_verified_at !== null)
                && data_get($submission->metadata, 'applicant_kyc_workflow.state') === 'blocked'
                && data_get($submission->metadata, 'applicant_kyc_workflow.condition') === 'admission_review_required') {
                return ['state' => 'blocked', 'condition' => 'admission_review_required', 'retry' => false];
            }
            if ($existingCustomer !== null) {
                $current = OwnerFirst::users([$user->id], fn () => $this->postCustomerContinuationContext($user));
                if ($current !== $existingCustomer || $approvalRevision !== $existingCustomer['revision']) {
                    throw new RuntimeException('The verified customer or approval changed before Manual continuation.');
                }
                $account = $account->fresh();
            }
            if ($account !== null && data_get($account->metadata, 'nium_independent_manual_kyc_reference') !== null) {
                // Re-enter with the SAME logical key only. Phase 02 returns the
                // existing attempt or refuses when projection has lost evidence.
                try {
                    $attempt = $this->manual->submitApplicantManual($user, 'manual_kyc', $this->idempotencyKey($submission, $account), $approvalRevision);
                    return $this->record($user, $provider, $attempt['state'], null, $account);
                } catch (RuntimeException) {
                    return $this->record($user, $provider, 'blocked', 'reservation_requires_review', $account);
                }
            }

            if ($account === null || ! filled($account->external_customer_id)) {
                if ($existingCustomer !== null) throw new RuntimeException('Controlled continuation cannot create another customer.');
                // The verified existing customer payload is unchanged. No field
                // selecting an initial Applicant mode has been established.
                $result = $this->onboarding->beginOnboarding($provider, $user->fresh(), approvalRevision: $approvalRevision);
                $account = $result->providerAccount;
                if ((int) data_get($result->metadata, 'pending_document_count', 0) > 0) {
                    return $this->record($user, $provider, 'waiting_documents', 'documents_processing', $account, true);
                }
                if ($account === null || ! filled($account->external_customer_id)) {
                    return $this->record($user, $provider, 'blocked',
                        data_get($result->metadata, 'lookup_condition') === 'customer_lookup_unconfirmed'
                            ? 'customer_lookup_unconfirmed' : 'onboarding_unconfirmed', $account);
                }
            }
            OwnerFirst::account($account, function () use ($user, $provider, $account, $approval, $approvalRevision): void {
                $this->compliance->assertCurrentApproval($approval->fresh(), $approvalRevision);
                $current = UserProviderAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                if ((int) $current->user_id !== (int) $user->id || (int) $current->provider_id !== (int) $provider->id) {
                    throw new RuntimeException('Customer onboarding account does not belong to this approval.');
                }
                $this->methods->assertApplicantMode($current, 'manual_kyc');
                if ($approval->status !== 'approved') {
                    $this->compliance->markNiumSubmissionSubmitted($approval, (int) $current->id);
                }
            });
            $payload = null;
            $account = $this->onboarding->retrieveCustomer($account->fresh(), user: $user, retrievedPayload: $payload);
            $rawApplicant = $payload['applicant'] ?? null;
            if (is_array($rawApplicant)) $this->manual->assertApprovedManualApplicantMode($rawApplicant, $existingCustomer !== null);
            try {
                $this->manual->assertApplicantManualDocumentPrerequisites($user);
            } catch (RuntimeException $exception) {
                return $this->record($user, $provider, 'waiting_documents',
                    str_contains($exception->getMessage(), 'address omission') ? 'proof_of_address_contract_unverified'
                        : 'manual_document_prerequisite_missing', $account);
            }
            $applicant = $payload['applicant'] ?? null;
            if (! is_array($applicant)
                || ! in_array($applicant['kycStatus'] ?? null, ['kyc_required', 'retry'], true)
                || ! is_string($applicant['externalId'] ?? null) || ! is_string($applicant['referenceId'] ?? null)) {
                return $this->record($user, $provider, 'waiting_provider_eligibility', 'provider_applicant_eligibility_unverified', $account);
            }
            try {
                $preparation = $this->compliance->performOperation($user, $provider, $approvalRevision,
                    'document_preparation', 'manual-documents:'.\Illuminate\Support\Str::uuid(),
                    fn (array $operation) => $this->manual->prepareApplicantManualDocuments($user, $operation));
            } catch (\Throwable) {
                return $this->record($user, $provider, 'waiting_documents', 'manual_document_prerequisite_missing', $account);
            }
            if (! $preparation['ready']) {
                return $this->record($user, $provider, 'waiting_documents', 'documents_processing', $account, true);
            }
            $this->record($user, $provider, 'eligible_first_submission', null, $account);
            $attempt = $this->manual->submitApplicantManual($user, 'manual_kyc', $this->idempotencyKey($submission, $account), $approvalRevision,
                controlledContinuation: $existingCustomer);

            return $this->record($user, $provider, $attempt['state'], null, $account);
        } catch (NiumCustomerLookupUnconfirmedException) {
            return $this->record($user, $provider, 'blocked', 'customer_lookup_unconfirmed');
        } catch (RuntimeException) {
            return $this->record($user, $provider, 'blocked', 'admission_review_required');
        } catch (\Throwable) {
            return $this->record($user, $provider, 'blocked', 'onboarding_unconfirmed');
        } finally {
            $lock->release();
        }
    }

    public function continueAfterWebhook(WebhookEvent $event): void
    {
        if ($event->processing_status !== 'processed'
            || ! in_array($event->event_type, ['CUSTOMER_STATUS_WEBHOOK', 'CUSTOMER_ENTITY_KYC_STATUS'], true)) {
            return;
        }
        $customer = data_get($event->payload, 'customerHashId', $event->external_resource_id);
        $accounts = UserProviderAccount::query()->where('provider_id', $event->provider_id)->where('external_customer_id', $customer)->get();
        if ($accounts->count() === 1) {
            $account = $accounts->sole();
            if ($this->methods->usesManualWorkflow((int) $account->user_id, (int) $account->provider_id)) {
                $result = $this->advance($account->user, $account->provider);
                if ($result['retry'] ?? false) {
                    \App\Jobs\Nium\ContinueNiumCustomerOnboardingJob::dispatch((int) $account->user_id, (int) $account->provider_id,
                        data_get($this->methods->submission((int) $account->user_id, (int) $account->provider_id)->metadata, 'kyc_approval.revision'))
                        ->delay(now()->addSeconds(30))->afterCommit();
                }
            }
        }
    }

    private function record(User $user, IntegrationProvider $provider, string $state, ?string $condition,
        ?UserProviderAccount $account = null, bool $retry = false): array
    {
        return OwnerFirst::users([$user->id], function () use ($user, $provider, $state, $condition, $account, $retry): array {
            $submission = KycProviderSubmission::query()->where('user_id', $user->id)->where('provider_id', $provider->id)->lockForUpdate()->sole();
            if (data_get($submission->metadata, 'kyc_approval.active') !== true
                || data_get($submission->metadata, 'kyc_approval.revision') !== data_get($user->kycProfile?->metadata, 'kyc_approval_revision')) {
                return ['state' => 'blocked', 'condition' => 'admission_review_required', 'retry' => false];
            }
            if (! in_array($state, self::STATES, true) || ($condition !== null && ! in_array($condition, self::CONDITIONS, true))
                || $this->methods->usesManualWorkflow((int) $user->id, (int) $provider->id) === false) {
                throw new RuntimeException('Manual workflow state cannot be recorded against this approval.');
            }
            $metadata = (array) $submission->metadata;
            if ($state === 'awaiting_admin_submit' && $this->methods->manualInitiated($submission)) {
                // An Admin may have initiated after the background read. Do not
                // regress that operation to a pre-initiation state.
                $current = (array) ($metadata['applicant_kyc_workflow'] ?? []);
                return ['state' => in_array($current['state'] ?? null, self::STATES, true) ? $current['state'] : 'blocked',
                    'condition' => in_array($current['condition'] ?? null, self::CONDITIONS, true) ? $current['condition'] : null,
                    'retry' => false];
            }
            $workflow = ['state' => $state, 'condition' => $condition];
            $metadata['applicant_kyc_workflow'] = [...(array) ($metadata['applicant_kyc_workflow'] ?? []), ...$workflow];
            $submission->forceFill(['metadata' => $metadata, 'provider_account_id' => $account?->id ?? $submission->provider_account_id])->save();
            return [...$workflow, 'retry' => $retry];
        });
    }

    /** Explicit allowlist for Phase 04; never return submission metadata or raw evidence. */
    public function statusFor(User $user): array
    {
        try {
            $approved = $this->methods->forUser((int) $user->id);
            $submission = $this->methods->submission((int) $user->id);
            $manual = $this->methods->usesManualWorkflow((int) $user->id);
        } catch (RuntimeException) {
            return ['approved_method' => null, 'provider_mode' => null, 'current_status' => null,
                'workflow_state' => 'blocked', 'condition' => 'invalid_approval', 'biometric_url' => null];
        }
        $accounts = $user->providerAccounts()->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))->get();
        $entities = $accounts->count() === 1 ? collect((array) data_get($accounts->sole()->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn ($entity) => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant')->values() : collect();
        $entity = $entities->count() === 1 ? $entities->sole() : [];
        $workflow = data_get($submission?->metadata, 'applicant_kyc_workflow', []);
        if ($manual && ! $this->methods->manualInitiated($submission)) {
            $workflow = ['state' => 'awaiting_admin_submit', 'condition' => null];
        }
        if ($manual && $accounts->count() === 1
            && ($fence = data_get($accounts->sole()->metadata, 'nium_independent_manual_kyc_reference')) !== null) {
            $attempts = collect((array) data_get($accounts->sole()->metadata, 'nium_submit_kyc_attempts', []))
                ->filter(fn ($attempt) => is_array($attempt) && ($attempt['manual_reference_id'] ?? null) === $fence
                    && ($attempt['entity_type'] ?? null) === 'applicant' && ($attempt['kyc_mode'] ?? null) === 'manual_kyc');
            $workflow = $attempts->count() === 1 && in_array($attempts->sole()['state'] ?? null, self::STATES, true)
                ? ['state' => $attempts->sole()['state'], 'condition' => null]
                : ['state' => 'blocked', 'condition' => 'reservation_requires_review'];
        }
        return ['approved_method' => $approved,
            'provider_mode' => app(NiumSafeValueProjector::class)->kycMode($entity['kyc_mode'] ?? null),
            'current_status' => app(NiumSafeValueProjector::class)->kycStatus($entity['kyc_status'] ?? null),
            'workflow_state' => in_array($workflow['state'] ?? null, self::STATES, true) ? $workflow['state'] : null,
            'condition' => in_array($workflow['condition'] ?? null, self::CONDITIONS, true) ? $workflow['condition'] : null,
            'post_customer_continuation_eligible' => $manual && $this->postCustomerContinuationEligible($user),
            'biometric_url' => $manual ? null : data_get(app(NiumCurrentBiometricKyc::class)->forUser($user), 'url'),
            'document_upload_recovery' => $manual ? app(NiumRejectedDocumentUploadRecovery::class)->statusFor($user)
                : ['state' => 'not_applicable', 'eligible' => false, 'evaluation_allowed' => false, 'condition' => null, 'rejected_document_count' => 0]];
    }
}
