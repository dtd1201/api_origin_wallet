<?php

namespace App\Services\Nium;

use App\Models\{ApiRequestLog, AuditLog, KycDocument, KycProfile, KycProviderSubmission, User, UserProviderAccount};
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;

/** Standard, approved, originally Admin-initiated HK Manual onboarding only. */
final class NiumRejectedDocumentUploadRecovery
{
    private const REASONS = ['file_upload_non_creation_unproven', 'gateway_challenge_unverified',
        'gateway_transport_unverified', 'gateway_origin_outcome_unproven', 'gateway_technical_evidence_unverified', 'retained_upload_evidence_invalid',
        'upload_reservation_unresolved', 'approval_or_compliance_blocked', 'upload_recovery_conflict'];

    public function statusFor(User $user): array
    {
        try {
            return OwnerFirst::users([$user->id], function () use ($user): array {
                $context = $this->context($user);
                if ($context === null) return ['state' => 'not_applicable', 'eligible' => false,
                    'evaluation_allowed' => false, 'condition' => null, 'rejected_document_count' => 0];
                try {
                    $plan = $this->plan($user, $context);
                    return ['state' => 'retry_available', 'eligible' => true, 'evaluation_allowed' => true,
                        'condition' => null, 'rejected_document_count' => count($plan['rejections'])];
                } catch (\Throwable $exception) {
                    return $this->hold($exception, true);
                }
            });
        } catch (\Throwable $exception) {
            return $this->hold($exception, false);
        }
    }

    public function messageFor(?string $condition): string
    {
        return match ($condition) {
            'file_upload_non_creation_unproven' => 'The retained upload outcome is unresolved and does not qualify for the controlled technical retry policy. Upload retry remains blocked.',
            'gateway_technical_evidence_unverified', 'gateway_challenge_unverified', 'gateway_transport_unverified',
                'gateway_origin_outcome_unproven' => 'The retained Cloudflare response does not match the verified technical failure policy. Upload retry remains blocked.',
            'retained_upload_evidence_invalid' => 'Retained upload evidence or stored document integrity could not be verified. Upload retry remains blocked.',
            'upload_reservation_unresolved' => 'An upload reservation or ambiguous provider outcome requires reconciliation before retry.',
            'approval_or_compliance_blocked' => 'Current approval, original Manual initiation, AML or onboarding readiness does not permit recovery.',
            default => 'Upload ownership, provider account or conflicting provider evidence requires reconciliation before retry.',
        };
    }

    private function hold(\Throwable $exception, bool $evaluationAllowed): array
    {
        return ['state' => 'reconciliation_required', 'eligible' => false, 'evaluation_allowed' => $evaluationAllowed,
            'condition' => in_array($exception->getMessage(), self::REASONS, true)
                ? $exception->getMessage() : 'retained_upload_evidence_invalid', 'rejected_document_count' => null];
    }

    /** Called before any existing Manual-initiation mutation, within its owner transaction. */
    public function recoverForAdmin(User $user, User $admin): void
    {
        OwnerFirst::current([$user->id]);
        abort_unless($admin->hasPermission('kyc.approve'), 403);
        $plan = $this->plan($user);
        if ($plan === null) return;
        $submission = $plan['submission'];
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        foreach ([...$plan['rejections'], ...$plan['reuses']] as $token => $receipt) {
            if ($this->releasedForStandardPreparation($operations[$token], $submission)) continue;
            $technical = ($receipt['schema'] ?? null) === 4;
            $reuse = ($receipt['schema'] ?? null) === 5;
            // Keep the dispatched state and unknown remote outcome. This is a local disposition only.
            $operations[$token] = [...$operations[$token],
                ...($technical || $reuse ? ['recovery_disposition' => $technical ? 'technical_retry_authorized' : 'owned_file_reuse']
                    : ['state' => 'rejected']),
                'recovery' => [...$receipt, 'authorized_by' => (int) $admin->id,
                    'authorized_at' => now()->toISOString(), 'authorized_retry_tokens' => []]];
            AuditLog::query()->create(['user_id' => $admin->id, 'action' => $technical ? 'kyc.document_upload.technical_retry_authorized'
                    : ($reuse ? 'kyc.document_upload.owned_file_reuse_authorized' : 'kyc.document_upload.definitive_rejection_recovered'),
                'entity_type' => 'kyc_provider_submission', 'entity_id' => (string) $submission->id,
                'new_data' => ['token' => $token, 'document_id' => $operations[$token]['document_id'],
                    'api_request_log_id' => $receipt['expected']['api_request_log_id'],
                    'evidence_sha256' => $receipt['evidence_sha256'], 'revision' => $operations[$token]['revision'],
                    'classification' => $receipt['basis']['classification'] ?? 'nium_business_rejection',
                    ...($technical || $reuse ? ['remote_outcome' => 'unknown'] : [])]]);
        }
        $submission->update(['metadata' => [...(array) $submission->metadata, 'kyc_operations' => $operations]]);
        // Existing reconciliation recovers owned successes and closes only genuinely terminal groups.
        app(ComplianceEvidenceService::class)->recoverUndispatchedOperations($plan['profile'], $admin);
    }

    /** Definitive non-creation stays separate from an authorized technical retry. */
    public function terminalRejection(array $operation, KycProviderSubmission $submission): bool
    {
        return ($operation['state'] ?? null) === 'rejected' && $this->retryAuthorized($operation, $submission);
    }

    /** Local fence release for standard preparation only; Identity Correction keeps its own strict gate. */
    public function releasedForStandardPreparation(array $operation, KycProviderSubmission $submission): bool
    {
        if ($this->retryAuthorized($operation, $submission)) return true;
        try {
            $receipt = $operation['recovery'] ?? [];
            $expected = $receipt['expected'] ?? [];
            $basis = $receipt['basis'] ?? [];
            $successExpected = $basis['success_expected'] ?? [];
            $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
            $parent = $operations[$operation['parent_token'] ?? ''] ?? [];
            $success = $operations[$successExpected['token'] ?? ''] ?? [];
            $successParent = $operations[$success['parent_token'] ?? ''] ?? [];
            return ($operation['operation'] ?? null) === 'document_upload'
                && in_array($operation['state'] ?? null, ['unknown', 'dispatching'], true)
                && ($operation['recovery_disposition'] ?? null) === 'owned_file_reuse'
                && ($receipt['schema'] ?? null) === 5 && ($receipt['remote_outcome'] ?? null) === 'unknown'
                && ($receipt['original_state'] ?? null) === $operation['state']
                && is_int($receipt['authorized_by'] ?? null) && is_string($receipt['authorized_at'] ?? null)
                && ($receipt['authorized_retry_tokens'] ?? null) === []
                && ($basis['classification'] ?? null) === 'owned_file_reuse'
                && Str::isUuid((string) ($basis['file_id'] ?? ''))
                && ($expected['token'] ?? null) === ($operation['token'] ?? null)
                && ($expected['binding_sha256'] ?? null) === $this->bindingFingerprint($operation, $parent, $submission)
                && ($success['operation'] ?? null) === 'document_upload'
                && ($success['document_id'] ?? null) === ($operation['document_id'] ?? null)
                && ($successExpected['binding_sha256'] ?? null) === $this->bindingFingerprint($success, $successParent, $submission)
                && ($receipt['evidence_sha256'] ?? null) === NiumDocumentUploadOutcomePolicy::fingerprint(compact('expected', 'basis'));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Receipt validation only. Reservation and dispatch revalidate the retained exchange. */
    public function retryAuthorized(array $operation, KycProviderSubmission $submission): bool
    {
        try {
            $receipt = $operation['recovery'] ?? null;
            $technical = ($receipt['basis']['classification'] ?? null) === 'verified_cloudflare_technical_failure';
            if (($technical
                    ? ! in_array($operation['state'] ?? null, ['unknown', 'dispatching'], true)
                        || ($operation['recovery_disposition'] ?? null) !== 'technical_retry_authorized'
                        || ($receipt['remote_outcome'] ?? null) !== 'unknown'
                        || ($receipt['original_state'] ?? null) !== $operation['state']
                    : ($operation['state'] ?? null) !== 'rejected')
                || ($operation['operation'] ?? null) !== 'document_upload' || ! is_array($receipt)
                || ! is_int($receipt['authorized_by'] ?? null) || ! is_string($receipt['authorized_at'] ?? null)
                || ! is_array($receipt['basis'] ?? null) || ! is_array($receipt['expected'] ?? null)
                || ! is_array($receipt['authorized_retry_tokens'] ?? null)
                || ! is_array($parent = data_get($submission->metadata, 'kyc_operations.'.($operation['parent_token'] ?? '')))
                || ($receipt['expected']['binding_sha256'] ?? null) !== $this->bindingFingerprint($operation, $parent, $submission)
                || ($receipt['expected']['token'] ?? null) !== ($operation['token'] ?? null)
                || ($receipt['basis']['http_status'] ?? null) !== ($receipt['expected']['http_status'] ?? null)
                || ($receipt['basis']['endpoint_path'] ?? null) !== ($operation['endpoint_path'] ?? null)
                || ($receipt['evidence_sha256'] ?? null) !== NiumDocumentUploadOutcomePolicy::fingerprint([
                    'expected' => $receipt['expected'], 'basis' => $receipt['basis']])) return false;
            $gateway = ($receipt['basis']['classification'] ?? null) === 'verified_pre_origin_gateway_rejection';
            if (($receipt['schema'] ?? null) !== ($technical ? 4 : ($gateway ? 3 : 2))) return false;
            if ($technical && (($receipt['expected']['response_format'] ?? null) !== 'html'
                || ($receipt['expected']['response_media_type'] ?? null) !== 'text/html')) return false;
            if ($gateway && (($receipt['expected']['response_format'] ?? null) !== 'html'
                || ($receipt['expected']['response_media_type'] ?? null) !== 'text/html'
                || ($receipt['expected']['transport_sha256'] ?? null) !== NiumDocumentUploadOutcomePolicy::fingerprint(
                    NiumDocumentUploadOutcomePolicy::DIRECT_UPLOAD_TRANSPORT))) return false;
            return app(NiumDocumentUploadOutcomePolicy::class)->recognizes($receipt['basis']);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Every historical POST needs its own bound retry decision. Unbound legacy history stays held. */
    public function historyPermitsRetry(KycProviderSubmission $submission, KycDocument $document): bool
    {
        if (filled(data_get($document->metadata, 'nium_manual_file_upload_outcome'))) return false;
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        $logs = ApiRequestLog::query()->where('user_id', $submission->user_id)->where('provider_id', $submission->provider_id)
            ->where('request_method', 'POST')->where('request_body->kyc_document_id', $document->id)->get();
        foreach ($logs as $log) {
            $matches = array_filter($operations, fn ($operation) => is_array($operation)
                && ($operation['document_id'] ?? null) === (int) $document->id
                && ($operation['recovery']['expected']['api_request_log_id'] ?? null) === (int) $log->id
                && $this->retryAuthorized($operation, $submission));
            if (count($matches) !== 1) return false;
        }
        return $logs->isNotEmpty();
    }

    /** Under reserveOperation's owner lock. A consumed decision cannot authorize concurrent dispatch. */
    public function retrySource(array $operations, array $binding, KycProviderSubmission $submission, KycProfile $profile): ?array
    {
        $sources = [];
        foreach ($operations as $token => $operation) {
            if (! is_array($operation) || ($operation['operation'] ?? null) !== 'document_upload'
                || ($operation['document_id'] ?? null) !== ($binding['document_id'] ?? null)
                || ! ($operation['state'] === 'rejected' || isset($operation['recovery_disposition']))) continue;
            if (($operation['recovery_disposition'] ?? null) === 'owned_file_reuse') continue;
            $this->require($this->retryAuthorized($operation, $submission), 'upload_recovery_conflict');
            $used = $operation['recovery']['authorized_retry_tokens'];
            if ($used !== []) {
                foreach ($used as $retryToken) {
                    $retry = $operations[$retryToken] ?? null;
                    if (! is_array($retry) || ($retry['recovery_from_token'] ?? null) !== $token
                        || !(($retry['state'] ?? null) === 'not_dispatched' || $this->retryAuthorized($retry, $submission))) {
                        $this->require(false, 'upload_reservation_unresolved');
                    }
                }
                // A newer rejection requires its own evaluation; do not reuse the earlier decision.
                if (collect($used)->contains(fn ($retryToken) => $this->retryAuthorized($operations[$retryToken], $submission))) continue;
            }
            $proof = app(NiumFileService::class)->inspectBoundUpload($operation, $profile);
            $this->require($proof !== null && $this->noConflicts($operation, $proof), 'retained_upload_evidence_invalid');
            $this->assertCurrentDecision($operation, $proof, $submission);
            $sources[] = $operation;
        }
        $this->require(count($sources) <= 1, 'upload_recovery_conflict');
        return $sources[0] ?? null;
    }

    public function assertRetryDispatch(array $ticket, KycProviderSubmission $submission, KycProfile $profile): void
    {
        if (! isset($ticket['recovery_from_token'])) return;
        $source = data_get($submission->metadata, 'kyc_operations.'.$ticket['recovery_from_token']);
        $this->require(is_array($source) && $this->retryAuthorized($source, $submission)
            && in_array($ticket['token'], $source['recovery']['authorized_retry_tokens'], true)
            && ($ticket['recovery_evidence_sha256'] ?? null) === $source['recovery']['evidence_sha256'], 'upload_recovery_conflict');
        $proof = app(NiumFileService::class)->inspectBoundUpload($source, $profile);
        $this->require($proof !== null && $this->noConflicts($source, $proof), 'retained_upload_evidence_invalid');
        $this->assertCurrentDecision($source, $proof, $submission);
    }

    private function assertCurrentDecision(array $operation, array $proof, KycProviderSubmission $submission): void
    {
        $policy = app(NiumDocumentUploadOutcomePolicy::class);
        $basis = ($operation['recovery']['schema'] ?? null) === 3
            ? $policy->rejectionBasis($proof) : $policy->recoveryBasis($proof);
        $this->require($basis !== null, app(NiumDocumentUploadOutcomePolicy::class)->unresolvedCondition($proof));
        $this->require(NiumDocumentUploadOutcomePolicy::fingerprint(['expected' => $this->expected($operation, $proof, $submission),
            'basis' => $basis]) === $operation['recovery']['evidence_sha256'], 'retained_upload_evidence_invalid');
    }

    public function bindingFingerprint(array $operation, array $parent, KycProviderSubmission $submission): string
    {
        $fields = ['token', 'user_id', 'provider_id', 'profile_id', 'submission_id', 'revision', 'operation', 'identity',
            'account_id', 'account_reference', 'parent_token', 'request_id', 'document_id', 'document_owner_id',
            'document_type', 'document_type_override', 'storage_disk', 'file_path', 'file_hash', 'file_size',
            'mime_type', 'original_name', 'environment', 'client_fingerprint', 'request_body_sha256', 'endpoint_path',
            'endpoint_fingerprint', 'recovery_from_token', 'recovery_evidence_sha256'];
        return NiumDocumentUploadOutcomePolicy::fingerprint([
            'operation' => Arr::only($operation, $fields),
            'parent' => Arr::only($parent, ['token', 'user_id', 'provider_id', 'profile_id', 'submission_id', 'revision',
                'operation', 'identity', 'account_id', 'account_reference', 'document_group_version', 'document_ids']),
            'admin_initiation' => data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation'),
            'approved_method' => data_get($submission->metadata, NiumHkApprovedKycMethod::FIELD),
        ]);
    }

    /** Read-only proof for an explicitly preserved original context; never authorizes a new upload. */
    public function assertHistoricalReuse(array $operation, array $success, KycProfile $profile, KycProviderSubmission $original): void
    {
        OwnerFirst::current([$profile->user_id]);
        $proof = app(NiumFileService::class)->inspectBoundUpload($operation, $profile);
        $owned = app(NiumFileService::class)->inspectBoundUpload($success, $profile);
        $this->require($proof !== null && $owned !== null && $this->successful($owned)
            && ($success['state'] ?? null) === 'completed'
            && ($success['document_id'] ?? null) === ($operation['document_id'] ?? null)
            && data_get($owned['document']->metadata, 'nium_file_id') === $owned['response']['id'], 'retained_upload_evidence_invalid');
        if (($operation['state'] ?? null) === 'completed') {
            $this->require($operation === $success, 'upload_recovery_conflict');
            return;
        }
        $this->require($this->releasedForStandardPreparation($operation, $original)
            && NiumDocumentUploadOutcomePolicy::fingerprint($this->expected($operation, $proof, $original))
                === NiumDocumentUploadOutcomePolicy::fingerprint($operation['recovery']['expected'] ?? [])
            && $this->noFileIdentifier($proof['response']) && $this->noFileIdentifier((array) $proof['log']->response_body)
            && (($proof['response_format'] ?? null) !== 'html'
                || ! app(NiumDocumentUploadOutcomePolicy::class)->htmlHasFileIdentifier($proof['raw_response'])), 'retained_upload_evidence_invalid');
        if (($operation['recovery']['schema'] ?? null) === 5) {
            $this->require(($operation['recovery']['basis']['file_id'] ?? null) === $owned['response']['id']
                && NiumDocumentUploadOutcomePolicy::fingerprint($operation['recovery']['basis']['success_expected'] ?? [])
                    === NiumDocumentUploadOutcomePolicy::fingerprint($this->expected($success, $owned, $original)),
                'retained_upload_evidence_invalid');
        } else {
            $this->assertCurrentDecision($operation, $proof, $original);
            $operations = (array) data_get($original->metadata, 'kyc_operations', []);
            $used = $operation['recovery']['authorized_retry_tokens'] ?? null;
            $this->require(is_array($used) && array_is_list($used) && count($used) === count(array_unique($used))
                && in_array($success['token'], $used, true), 'upload_reservation_unresolved');
            foreach ($used as $token) {
                $retry = $operations[$token] ?? [];
                $this->require(($retry['recovery_from_token'] ?? null) === $operation['token']
                    && ($retry['recovery_evidence_sha256'] ?? null) === $operation['recovery']['evidence_sha256']
                    && ($retry['document_id'] ?? null) === $operation['document_id']
                    && (($retry['state'] ?? null) === 'not_dispatched' || $retry === $success), 'upload_reservation_unresolved');
            }
        }
        $this->require(AuditLog::query()->where('user_id', $operation['recovery']['authorized_by'])
            ->where('entity_type', 'kyc_provider_submission')->where('entity_id', (string) $original->id)
            ->whereIn('action', ['kyc.document_upload.technical_retry_authorized', 'kyc.document_upload.owned_file_reuse_authorized',
                'kyc.document_upload.definitive_rejection_recovered'])
            ->where('new_data->token', $operation['token'])->where('new_data->revision', $operation['revision'])
            ->where('new_data->api_request_log_id', $operation['recovery']['expected']['api_request_log_id'])
            ->where('new_data->evidence_sha256', $operation['recovery']['evidence_sha256'])->exists(), 'retained_upload_evidence_invalid');
    }

    /** A later owned-file disposition may supersede a retry receipt, but never its retained dispatch provenance. */
    public function assertHistoricalRetryLink(array $retry, array $source, KycProviderSubmission $original): void
    {
        $this->require(($retry['recovery_from_token'] ?? null) === ($source['token'] ?? null)
            && ($retry['document_id'] ?? null) === ($source['document_id'] ?? null)
            && is_string($retry['recovery_evidence_sha256'] ?? null), 'upload_recovery_conflict');
        if (($source['recovery']['schema'] ?? null) !== 5) {
            $this->require(in_array($retry['token'], $source['recovery']['authorized_retry_tokens'] ?? [], true)
                && $retry['recovery_evidence_sha256'] === ($source['recovery']['evidence_sha256'] ?? null), 'upload_recovery_conflict');
        }
        $reservation = AuditLog::query()->where('action', 'kyc.document_upload.authorized_retry_reserved')
            ->where('entity_type', 'kyc_provider_submission')->where('entity_id', (string) $original->id)
            ->where('new_data->source_token', $source['token'])->where('new_data->retry_token', $retry['token'])
            ->where('new_data->request_id', $retry['request_id'])
            ->where('new_data->evidence_sha256', $retry['recovery_evidence_sha256'])->sole();
        $this->require(AuditLog::query()->where('user_id', $reservation->user_id)
            ->whereIn('action', ['kyc.document_upload.technical_retry_authorized', 'kyc.document_upload.definitive_rejection_recovered'])
            ->where('entity_type', 'kyc_provider_submission')->where('entity_id', (string) $original->id)
            ->where('new_data->token', $source['token'])->where('new_data->revision', $source['revision'])
            ->where('new_data->evidence_sha256', $retry['recovery_evidence_sha256'])->exists(), 'upload_recovery_conflict');
    }

    /** Internal retained decision binding; hashes and IDs only. Never part of statusFor(). */
    public function expected(array $operation, array $proof, KycProviderSubmission $submission): array
    {
        $evidence = $proof['evidence'];
        return ['token' => $operation['token'], 'binding_sha256' => $this->bindingFingerprint($operation, $proof['parent'], $submission),
            'api_request_log_id' => (int) $proof['log']->id, 'http_status' => (int) $proof['log']->response_status,
            'request_body_sha256' => $evidence->request_body_sha256, 'response_body_sha256' => $evidence->response_body_sha256,
            'request_headers_sha256' => $evidence->request_headers_sha256, 'response_headers_sha256' => $evidence->response_headers_sha256,
            'request_byte_length' => $evidence->request_byte_length, 'response_byte_length' => $evidence->response_byte_length,
            ...(($proof['response_format'] ?? null) === 'html' ? ['response_format' => 'html', 'response_media_type' => 'text/html',
                'transport_sha256' => NiumDocumentUploadOutcomePolicy::fingerprint($proof['request']['transport'] ?? [])] : [])];
    }

    private function context(User $user): ?array
    {
        OwnerFirst::current([$user->id]);
        $methods = app(NiumHkApprovedKycMethod::class);
        $submission = $methods->submission((int) $user->id);
        if ($submission === null) return null;
        $submission = KycProviderSubmission::query()->whereKey($submission->id)->lockForUpdate()->sole();
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        $linked = app(NiumPreCustomerKycCorrectionRecovery::class)->reusableHistoricalTokens($submission);
        $candidates = array_filter($operations, function ($operation) use ($operations, $submission) {
            if (! is_array($operation) || ($operation['operation'] ?? null) !== 'document_upload') return false;
            if ($this->releasedForStandardPreparation($operation, $submission)) {
                return ($operation['recovery_disposition'] ?? null) !== 'owned_file_reuse'
                    && ! collect($operation['recovery']['authorized_retry_tokens'])->contains(
                        fn ($token) => ($operations[$token]['state'] ?? null) !== 'not_dispatched');
            }
            return in_array($operation['state'] ?? null, ['dispatching', 'unknown', 'rejected'], true);
        });
        $candidates = array_diff_key($candidates, array_fill_keys($linked, true));
        // A new failed attempt after a consumed decision must pass this policy again.
        if ($candidates === []) return null;
        try {
            $profile = $user->kycProfile()->lockForUpdate()->sole();
            $this->require($methods->forUser((int) $user->id) === 'manual_kyc' && $methods->manualInitiated($submission)
                && $profile->applicant_type === 'business'
                && strtoupper((string) data_get($profile->metadata, 'nium_region')) === 'HK'
                && strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) === 'full'
                && $submission->provider?->status === 'active', 'approval_or_compliance_blocked');
            app(ComplianceEvidenceService::class)->assertCurrentApproval($submission, (string) data_get($submission->metadata, 'kyc_approval.revision'));
            app(ProviderOnboardingReadinessService::class)->assertReady($submission->provider, $user->fresh(), true, false);
        } catch (\Throwable) {
            throw new RuntimeException('approval_or_compliance_blocked');
        }
        $accounts = UserProviderAccount::query()->where('user_id', $user->id)->where('provider_id', $submission->provider_id)->lockForUpdate()->get();
        $this->require($accounts->count() === 1, 'upload_recovery_conflict');
        $account = $accounts->sole();
        $this->require((int) $submission->provider_account_id === (int) $account->id && filled($account->external_reference)
            && $account->external_customer_id === null && $account->external_account_id === null
            && $account->customer_id_verified_at === null && $account->wallet_id_verified_at === null
            && ! in_array($account->reconciliation_error, ['customer_create_submitting', 'customer_create_unknown', 'customer_create_failed'], true)
            && data_get($account->metadata, 'nium_independent_manual_kyc_reference') === null
            && data_get($account->metadata, 'nium_submit_kyc_attempts') === null, 'upload_recovery_conflict');
        $this->require(! ApiRequestLog::query()->where('user_id', $user->id)->where('provider_id', $submission->provider_id)
            ->where('request_method', 'POST')->whereIn('operation', ['customer_create', 'submit_kyc'])->exists(),
            'upload_reservation_unresolved');
        foreach ($operations as $operation) {
            $this->require(is_array($operation)
                && in_array($operation['operation'] ?? null, ['document_upload', 'document_preparation'], true),
                'upload_reservation_unresolved');
        }
        return compact('submission', 'profile', 'account', 'operations', 'candidates');
    }

    private function plan(User $user, ?array $context = null): ?array
    {
        $context ??= $this->context($user);
        if ($context === null) return null;
        ['submission' => $submission, 'profile' => $profile, 'account' => $account,
            'operations' => $operations, 'candidates' => $candidates] = $context;
        $effective = app(NiumCustomerDocumentResolver::class)->forProfile($profile->fresh());
        $effectiveIds = $effective->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        // Do not weaken any customer/applicant reservation, legacy group, or unresolved child.
        foreach ($operations as $token => $operation) {
            $this->require(is_array($operation) && Str::isUuid((string) $token) && ($operation['token'] ?? null) === $token,
                'upload_reservation_unresolved');
            foreach (['user_id' => (int) $user->id, 'provider_id' => (int) $submission->provider_id,
                'profile_id' => (int) $profile->id, 'submission_id' => (int) $submission->id,
                'revision' => data_get($submission->metadata, 'kyc_approval.revision'), 'account_id' => (int) $account->id,
                'account_reference' => $account->external_reference] as $field => $value) {
                $this->require(($operation[$field] ?? null) === $value, 'upload_recovery_conflict');
            }
            $this->require(in_array($operation['operation'] ?? null, ['document_upload', 'document_preparation'], true)
                && in_array($operation['state'] ?? null, ['completed', 'not_dispatched', 'unknown', 'dispatching', 'rejected'], true),
                'upload_reservation_unresolved');
            if ($operation['operation'] === 'document_preparation') {
                $this->require(($operation['document_group_version'] ?? null) === 1
                    && is_array($operation['document_ids'] ?? null)
                    && collect($operation['document_ids'])->sort()->values()->all() === $effectiveIds,
                    'upload_reservation_unresolved');
            } elseif (($operation['state'] ?? null) === 'rejected' || isset($operation['recovery_disposition'])) {
                $this->require($this->releasedForStandardPreparation($operation, $submission), 'upload_recovery_conflict');
            } elseif (($operation['state'] ?? null) === 'completed') {
                $proof = app(NiumFileService::class)->inspectBoundUpload($operation, $profile);
                $this->require($proof !== null && $this->successful($proof), 'retained_upload_evidence_invalid');
            }
        }
        foreach ($effective as $document) {
            $this->require(! filled(data_get($document->metadata, 'nium_manual_file_upload_outcome')), 'upload_recovery_conflict');
            $history = ApiRequestLog::query()->where('user_id', $user->id)->where('provider_id', $submission->provider_id)
                ->where('request_method', 'POST')->where('request_body->kyc_document_id', $document->id)->get();
            foreach ($history as $log) {
                $bound = array_filter($operations, fn ($operation) => ($operation['operation'] ?? null) === 'document_upload'
                    && ($operation['document_id'] ?? null) === (int) $document->id
                    && ($operation['request_id'] ?? null) === data_get($log->request_headers, 'x-request-id')
                    && in_array($operation['state'] ?? null, ['unknown', 'dispatching', 'completed', 'rejected'], true));
                $this->require(count($bound) === 1, 'retained_upload_evidence_invalid');
            }
        }
        // Inspect owned successes before any new upload decision, including a lost metadata write.
        $successes = [];
        foreach ($operations as $token => $operation) {
            if ($operation['operation'] !== 'document_upload' || $operation['state'] === 'not_dispatched') continue;
            $proof = app(NiumFileService::class)->inspectBoundUpload($operation, $profile);
            $this->require($proof !== null, 'retained_upload_evidence_invalid');
            if ($proof['log']->is_success === true || ($proof['log']->response_status >= 200 && $proof['log']->response_status < 300)) {
                $this->require($this->successful($proof), 'upload_recovery_conflict');
            }
            if (! $this->successful($proof)) continue;
            $id = $proof['response']['id'];
            $this->require(data_get($proof['log']->response_body, 'nium_file_id') === $id, 'upload_recovery_conflict');
            $this->require(! isset($successes[$operation['document_id']]), 'upload_recovery_conflict');
            $this->require(! KycDocument::query()->where('metadata->nium_file_id', $id)->whereKeyNot($operation['document_id'])->exists(), 'upload_recovery_conflict');
            $successes[$operation['document_id']] = ['operation' => $operation, 'proof' => $proof];
        }
        $rejections = [];
        $reuses = [];
        $documents = [];
        foreach ($candidates as $token => $operation) {
            $proof = app(NiumFileService::class)->inspectBoundUpload($operation, $profile);
            $this->require($proof !== null, 'retained_upload_evidence_invalid');
            if ($this->successful($proof)) continue; // Existing successful recovery owns this result.
            if (isset($successes[$operation['document_id']])) {
                $success = $successes[$operation['document_id']];
                $this->require($this->noFileIdentifier($proof['response']) && $this->noFileIdentifier((array) $proof['log']->response_body), 'upload_recovery_conflict');
                $this->require(($proof['response_format'] ?? null) !== 'html'
                    || ! app(NiumDocumentUploadOutcomePolicy::class)->htmlHasFileIdentifier($proof['raw_response']), 'upload_recovery_conflict');
                $expected = $this->expected($operation, $proof, $submission);
                $basis = ['classification' => 'owned_file_reuse', 'file_id' => $success['proof']['response']['id'],
                    'success_expected' => $this->expected($success['operation'], $success['proof'], $submission)];
                $reuses[$token] = ['schema' => 5, 'original_state' => $operation['state'], 'remote_outcome' => 'unknown',
                    'expected' => $expected, 'basis' => $basis,
                    'evidence_sha256' => NiumDocumentUploadOutcomePolicy::fingerprint(compact('expected', 'basis'))];
                continue;
            }
            $this->require(! isset($documents[$operation['document_id']]), 'upload_recovery_conflict');
            $documents[$operation['document_id']] = true;
            $status = (int) $proof['log']->response_status;
            $this->require($proof['log']->is_success === false && $status >= 400 && $status < 500
                && ! in_array($status, [408, 409, 425, 429], true), 'upload_reservation_unresolved');
            $this->require($this->noConflicts($operation, $proof), 'upload_recovery_conflict');
            $expected = $this->expected($operation, $proof, $submission);
            $basis = app(NiumDocumentUploadOutcomePolicy::class)->recoveryBasis($proof);
            $this->require($basis !== null, app(NiumDocumentUploadOutcomePolicy::class)->unresolvedCondition($proof));
            $technical = ($basis['classification'] ?? null) === 'verified_cloudflare_technical_failure';
            $rejections[$token] = ['schema' => $technical ? 4 : (($basis['classification'] ?? null) === 'verified_pre_origin_gateway_rejection' ? 3 : 2),
                ...($technical ? ['original_state' => $operation['state'], 'remote_outcome' => 'unknown'] : []),
                'expected' => $expected, 'basis' => $basis,
                'evidence_sha256' => NiumDocumentUploadOutcomePolicy::fingerprint(compact('expected', 'basis'))];
        }
        // Expose the existing retained-success reconciliation path to the same Admin action too.
        // Successful uploads need no rejection decision and are never replayed.
        return compact('submission', 'profile', 'rejections', 'reuses');
    }

    private function successful(array $proof): bool
    {
        return $proof['log']->is_success === true && $proof['log']->response_status >= 200 && $proof['log']->response_status < 300
            && is_string($proof['response']['id'] ?? null) && Str::isUuid($proof['response']['id'])
            && in_array($proof['response']['state'] ?? null, ['AVAILABLE', 'PROCESSING'], true)
            && (data_get($proof['document']->metadata, 'nium_file_id') === null
                || data_get($proof['document']->metadata, 'nium_file_id') === $proof['response']['id']);
    }

    private function noConflicts(array $operation, array $proof): bool
    {
        // Missing File ID is a conflict check, never proof of remote non-creation.
        $otherLogs = ApiRequestLog::query()->where('user_id', $operation['user_id'])->where('provider_id', $operation['provider_id'])
            ->where('request_method', 'POST')->where('request_body->kyc_document_id', $operation['document_id'])
            ->where('id', '<>', $proof['log']->id)->get();
        foreach ($otherLogs as $log) {
            if (($log->response_status >= 200 && $log->response_status < 300)
                || ! $this->noFileIdentifier((array) $log->response_body)) return false;
        }
        return $this->noFileIdentifier($proof['response']) && $this->noFileIdentifier((array) $proof['log']->response_body)
            && data_get($proof['document']->metadata, 'nium_file_id') === null
            && ! filled(data_get($proof['document']->metadata, 'nium_manual_file_upload_outcome'));
    }

    private function noFileIdentifier(array $value): bool
    {
        foreach ($value as $key => $nested) {
            if (in_array(strtolower((string) $key), ['id', 'fileid', 'file_id', 'nium_file_id'], true)
                && $nested !== null && $nested !== '') return false;
            if (is_array($nested) && ! $this->noFileIdentifier($nested)) return false;
        }
        return true;
    }

    private function require(bool $condition, string $reason): void
    {
        if (! $condition) throw new RuntimeException($reason);
    }
}
