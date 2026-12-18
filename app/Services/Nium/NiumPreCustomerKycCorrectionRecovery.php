<?php

namespace App\Services\Nium;

use App\Models\{ApiRequestLog, AuditLog, KycDocument, KycProfile, KycProviderSubmission, KycRequirement, User, UserProviderAccount, WebhookEvent};
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Integrations\ProviderOnboardingReadinessService;
use App\Services\Kyc\KycRequirementPolicy;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Contact correction and evidence reuse are separate authorizations. No provider I/O or evidence repair. */
final class NiumPreCustomerKycCorrectionRecovery
{
    public const FIELD = 'kyc_approval.pre_customer_contact_correction';
    private const AUTHORIZE = 'kyc.pre_customer_contact_correction.authorized';
    private const REUSE = 'kyc.pre_customer_contact_correction.documents_linked';

    public function hasAuthorization(KycProfile $profile): bool
    {
        return data_get($this->submission($profile)?->metadata, self::FIELD) !== null;
    }

    /** Returns a draft only for this historical recovery. Ordinary corrections keep their original guard. */
    public function prepareRequest(KycProfile $profile, array $target, string $version, User $actor): ?array
    {
        abort_unless($actor->hasPermission('kyc.reject'), 403);
        try {
            return $this->prepareAuthorizedRequest($profile, $target, $version, $actor);
        } catch (\RuntimeException) {
            $this->require(false);
        }
    }

    private function prepareAuthorizedRequest(KycProfile $profile, array $target, string $version, User $actor): ?array
    {
        OwnerFirst::current([$profile->user_id]);
        abort_unless($actor->hasPermission('kyc.reject'), 403);
        $submission = $this->submission($profile);
        if ($submission === null) return null;
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        $historical = collect($operations)->contains(fn ($op) => is_array($op) && ($op['operation'] ?? null) === 'document_upload'
            && ! in_array($op['state'] ?? null, ['completed', 'not_dispatched'], true));
        if (! $historical) return null;
        $this->require(data_get($submission->metadata, self::FIELD) === null);
        $this->target($profile, $target);
        $approval = (array) data_get($submission->metadata, 'kyc_approval', []);
        app(ComplianceEvidenceService::class)->assertCurrentApproval($submission, (string) ($approval['revision'] ?? ''));
        app(ProviderOnboardingReadinessService::class)->assertReady($submission->provider, $profile->user->fresh(), true, false);
        $methods = app(NiumHkApprovedKycMethod::class);
        $this->require($methods->forUser((int) $profile->user_id) === 'manual_kyc' && $methods->manualInitiated($submission)
            && Str::isUuid($version));
        $this->originalInitiation($submission, (array) data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation'));
        $account = $this->account($profile, $submission);
        $this->noCustomerDispatch($profile, $submission, $account);
        $documents = $this->documents($profile);
        $draft = ['schema' => 1, 'id' => (string) Str::uuid(), 'request_version' => $version,
            'target' => $target, 'original_approval' => $approval,
            'original_initiation' => data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation'),
            'user_id' => (int) $profile->user_id, 'provider_id' => (int) $submission->provider_id,
            'profile_id' => (int) $profile->id, 'submission_id' => (int) $submission->id,
            'account_id' => (int) $account->id, 'external_reference' => $account->external_reference,
            'source_sha256' => $this->sourceHash($profile, $target['related_person_id']),
            'graph_sha256' => $this->hash(app(KycRequirementPolicy::class)->supersessionGraph($profile)),
            'operations' => array_map(fn ($op) => $this->hash($op), $operations), 'documents' => $documents];
        foreach ($documents as $id => $document) {
            $draft['document_operations'][$id] = array_keys(array_filter($operations,
                fn ($op) => ($op['operation'] ?? null) === 'document_upload' && ($op['document_id'] ?? null) === $id));
        }
        $this->evidence($profile, $submission, $draft);
        return $draft;
    }

    /** The request and its authorization commit with the normal invalidation, under the owner lock. */
    public function recordRequest(KycProfile $profile, KycRequirement $requirement, array $draft, User $actor): void
    {
        OwnerFirst::current([$profile->user_id]);
        abort_unless($actor->hasPermission('kyc.reject'), 403);
        $submission = $this->submission($profile);
        $this->require($submission !== null && data_get($submission->metadata, self::FIELD) === null
            && data_get($requirement->metadata, 'request_version') === $draft['request_version']
            && $this->hash(app(KycRequirementPolicy::class)->target($profile->fresh(), $requirement) ?? []) === $this->hash($draft['target']));
        $draft['requirement_id'] = (int) $requirement->id;
        $audit = $this->audit($submission, $actor, self::AUTHORIZE, $draft);
        $metadata = (array) $submission->metadata;
        data_set($metadata, self::FIELD, ['authorization_audit_id' => (int) $audit->id]);
        $submission->update(['metadata' => $metadata]);
    }

    /** Deliberately usable while the original approval is invalidated; never calls active-provider admission. */
    public function assertPending(KycProfile $profile, ?KycRequirement $requirement = null, bool $review = false): void
    {
        try {
            $this->checkPending($profile, $requirement, $review);
        } catch (\RuntimeException) {
            $this->require(false);
        }
    }

    private function checkPending(KycProfile $profile, ?KycRequirement $requirement, bool $review): void
    {
        OwnerFirst::current([$profile->user_id]);
        $submission = $this->submission($profile);
        $this->require($submission !== null && data_get($submission->metadata, self::FIELD.'.reuse_audit_id') === null);
        $auth = $this->authorization($submission);
        $this->require($requirement === null ? $review : (int) $requirement->id === $auth['requirement_id']);
        $approval = (array) data_get($submission->metadata, 'kyc_approval', []);
        $this->require(app(ComplianceEvidenceService::class)->isCorrectionInvalidated($submission)
            && ($approval['active'] ?? null) === false
            && $this->hash(Arr::except($approval, ['active', 'invalidated_reason', 'correction_invalidated', 'pre_customer_contact_correction']))
                === $this->hash(Arr::except($auth['original_approval'], ['active', 'invalidated_reason', 'correction_invalidated', 'pre_customer_contact_correction']))
            && data_get($profile->metadata, 'kyc_approval_revision') === $auth['original_approval']['revision']
            && $this->hash(data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation', [])) === $this->hash($auth['original_initiation']));
        $this->requirement($profile, $auth, $review ? ['submitted', 'under_review'] : KycRequirementPolicy::OPEN);
        $account = $this->account($profile, $submission);
        $this->noCustomerDispatch($profile, $submission, $account);
        $this->unchanged($profile, $submission, $auth);
        $this->evidence($profile, $submission, $auth);
        if ($review) $this->require(! app(KycRequirementPolicy::class)->evaluate($profile->fresh())['has_blockers']);
    }

    /** Called after new approval/method binding, in the same approval transaction. */
    public function linkRevision(KycProfile $profile, User $actor): void
    {
        OwnerFirst::current([$profile->user_id]);
        abort_unless($actor->hasPermission('kyc.approve'), 403);
        $submission = $this->submission($profile);
        if ($submission === null || data_get($submission->metadata, self::FIELD) === null) return;
        $this->require(data_get($submission->metadata, self::FIELD.'.reuse_audit_id') === null);
        $auth = $this->authorization($submission);
        $revision = (string) data_get($submission->metadata, 'kyc_approval.revision');
        $this->require($revision !== $auth['original_approval']['revision']
            && data_get($submission->metadata, 'kyc_approval.initiation') === 'historical'
            && data_get($submission->metadata, 'applicant_kyc_workflow.admin_initiation') === null);
        app(ComplianceEvidenceService::class)->assertCurrentApproval($submission, $revision);
        app(ProviderOnboardingReadinessService::class)->assertReady($submission->provider, $profile->user->fresh(), true, false);
        $this->requirement($profile, $auth, ['approved', 'verified']);
        $this->unchanged($profile, $submission, $auth);
        $this->noCustomerDispatch($profile, $submission, $this->account($profile, $submission));
        $this->evidence($profile, $submission, $auth);
        $link = ['schema' => 1, 'authorization_id' => $auth['id'], 'original_revision' => $auth['original_approval']['revision'],
            'revision' => $revision, 'documents' => $auth['documents'], 'document_operations' => $auth['document_operations'],
            'contact_sha256' => $this->contactHash($profile, $auth)];
        $audit = $this->audit($submission, $actor, self::REUSE, $link);
        $metadata = (array) $submission->metadata;
        data_set($metadata, self::FIELD.'.reuse_audit_id', (int) $audit->id);
        $submission->update(['metadata' => $metadata]);
    }

    /** Revalidates before Manual recovery/revocation, including the state of every new operation. */
    public function assertManualEntry(KycProfile $profile): void
    {
        $submission = $this->submission($profile);
        if ($submission !== null && data_get($submission->metadata, self::FIELD) !== null) $this->reuse($submission);
    }

    /** Only exact old upload tokens are released at the scoped call sites. Global terminal rules are unchanged. */
    public function reusableHistoricalTokens(KycProviderSubmission $submission, ?array $preparation = null): array
    {
        if (data_get($submission->metadata, self::FIELD) === null) return [];
        try {
            $auth = $this->reuse($submission, preparation: $preparation);
            return array_keys(array_filter((array) data_get($submission->metadata, 'kyc_operations', []),
                fn ($op, $token) => isset($auth['operations'][$token]) && ($op['operation'] ?? null) === 'document_upload', ARRAY_FILTER_USE_BOTH));
        } catch (\Throwable) {
            return []; // Invalid authorization never suppresses a reconciliation hold.
        }
    }

    public function assertDispatch(KycProviderSubmission $submission, array $ticket): void
    {
        if (data_get($submission->metadata, self::FIELD) !== null) $this->reuse($submission, $ticket['token']);
    }

    public function assertDocument(KycProviderSubmission $submission, KycDocument $document, array $preparation): void
    {
        if (data_get($submission->metadata, self::FIELD) === null) return;
        $auth = $this->reuse($submission, preparation: $preparation);
        $this->require(isset($auth['documents'][$document->id]));
    }

    private function reuse(KycProviderSubmission $submission, ?string $dispatchToken = null, ?array $preparation = null): array
    {
        OwnerFirst::current([$submission->user_id]);
        $submission = $submission->fresh();
        if ($preparation !== null) {
            $stored = data_get($submission->metadata, 'kyc_operations.'.($preparation['token'] ?? ''));
            $this->require(is_array($stored) && ($stored['operation'] ?? null) === 'document_preparation'
                && ($stored['state'] ?? null) === 'dispatching');
            foreach ($preparation as $key => $value) $this->require(($stored[$key] ?? null) === $value);
        }
        $auth = $this->authorization($submission);
        $link = $this->readAudit($submission, 'reuse_audit_id', self::REUSE);
        $profile = KycProfile::query()->whereKey($submission->kyc_profile_id)->where('user_id', $submission->user_id)->lockForUpdate()->sole();
        $this->require(($link['authorization_id'] ?? null) === $auth['id']
            && ($link['original_revision'] ?? null) === $auth['original_approval']['revision']
            && ($link['revision'] ?? null) !== $auth['original_approval']['revision']
            && $this->hash($link['documents'] ?? []) === $this->hash($auth['documents'])
            && $this->hash($link['document_operations'] ?? []) === $this->hash($auth['document_operations'])
            && ($link['contact_sha256'] ?? null) === $this->contactHash($profile, $auth));
        app(ComplianceEvidenceService::class)->assertCurrentApproval($submission, (string) ($link['revision'] ?? ''));
        app(ProviderOnboardingReadinessService::class)->assertReady($submission->provider, $profile->user->fresh(), true, false);
        $this->require(collect(data_get($submission->metadata, 'manual_initiation_history', []))->contains(
            fn ($marker) => is_array($marker) && $this->hash($marker) === $this->hash($auth['original_initiation'])));
        $this->require(collect(data_get($submission->metadata, 'kyc_approval_history', []))->contains(
            fn ($approval) => is_array($approval) && ($approval['revision'] ?? null) === $auth['original_approval']['revision']
                && ($approval['active'] ?? null) === false && ($approval['correction_invalidated'] ?? null) === true));
        $this->requirement($profile, $auth, ['approved', 'verified']);
        $this->unchanged($profile, $submission, $auth);
        $account = $this->account($profile, $submission);
        foreach ((array) data_get($submission->metadata, 'kyc_operations', []) as $token => $op) {
            if (isset($auth['operations'][$token])) continue;
            $this->require(is_array($op));
            $this->binding($op, $token, $profile, $submission, $link['revision']);
            $this->require(in_array($op['operation'], ['document_preparation', 'customer_create', 'applicant_manual'], true));
            if ($op['operation'] === 'document_preparation') {
                $this->require(($op['account_id'] ?? null) === (int) $account->id
                    && ($op['account_reference'] ?? null) === $account->external_reference
                    && ($op['document_group_version'] ?? null) === 1
                    && $this->ids($op['document_ids'] ?? []) === $this->ids(array_keys($auth['documents'])));
                // Only the exact validated preparation may be executing while it verifies its files.
                $this->require(($op['state'] ?? null) === 'completed'
                    || ($token === ($preparation['token'] ?? null) && $op['state'] === 'dispatching')
                    || ($token === $dispatchToken && $op['state'] === 'reserved'));
            } else {
                $this->require(in_array($op['state'] ?? null, ['completed', 'not_dispatched'], true)
                    || ($token === $dispatchToken && ($op['state'] ?? null) === 'reserved'));
                if ($op['operation'] === 'customer_create') $this->require($op['identity'] === $auth['external_reference']);
            }
        }
        $dispatchOperation = data_get($submission->metadata, 'kyc_operations.'.($dispatchToken ?? '').'.operation');
        $allowProcessing = ! in_array($dispatchOperation, ['customer_create', 'applicant_manual'], true);
        if (! $allowProcessing) $this->documents($profile); // A provider write still requires AVAILABLE files.
        $this->evidence($profile, $submission, $auth, $allowProcessing);
        return $auth;
    }

    private function authorization(KycProviderSubmission $submission): array
    {
        $auth = $this->readAudit($submission, 'authorization_audit_id', self::AUTHORIZE);
        $this->require(($auth['schema'] ?? null) === 1 && Str::isUuid($auth['id'] ?? '')
            && is_array($auth['target'] ?? null) && is_array($auth['documents'] ?? null)
            && is_array($auth['operations'] ?? null) && is_array($auth['document_operations'] ?? null)
            && ($auth['user_id'] ?? null) === (int) $submission->user_id
            && ($auth['provider_id'] ?? null) === (int) $submission->provider_id
            && ($auth['profile_id'] ?? null) === (int) $submission->kyc_profile_id
            && ($auth['submission_id'] ?? null) === (int) $submission->id
            && ($auth['original_approval']['active'] ?? null) === true
            && Str::isUuid($auth['original_approval']['revision'] ?? '')
            && ($auth['original_initiation']['approval_revision'] ?? null) === $auth['original_approval']['revision']
            && ($auth['original_initiation']['profile_id'] ?? null) === (int) $submission->kyc_profile_id
            && is_int($auth['original_initiation']['user_id'] ?? null)
            && is_int($auth['original_approval']['reviewer_id'] ?? null)
            && data_get($submission->metadata, NiumHkApprovedKycMethod::FIELD) === 'manual_kyc'
            && (int) data_get($submission->metadata, 'approved_applicant_kyc_profile_id') === (int) $submission->kyc_profile_id);
        $this->originalInitiation($submission, $auth['original_initiation']);
        return $auth;
    }

    private function requirement(KycProfile $profile, array $auth, array $statuses): void
    {
        $requirement = $profile->requirements()->whereKey($auth['requirement_id'])->lockForUpdate()->sole();
        $target = app(KycRequirementPolicy::class)->target($profile->fresh(), $requirement);
        $this->require(in_array($requirement->status, $statuses, true)
            && data_get($requirement->metadata, 'request_version') === $auth['request_version']
            && $this->hash($target ?? []) === $this->hash($auth['target']));
        $this->target($profile, $target);
    }

    private function target(KycProfile $profile, array $target): void
    {
        $this->require($profile->applicant_type === 'business'
            && strtoupper((string) data_get($profile->metadata, 'nium_region')) === 'HK'
            && strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) === 'full'
            && ($target['kind'] ?? null) === 'related_person' && ($target['subject_type'] ?? null) === 'related_person'
            && ($target['strict_fields'] ?? null) === true
            && ($target['document_type'] ?? null) === null && ($target['previous_document_id'] ?? null) === null
            && $this->hash($this->sorted($target['requested_fields'] ?? [])) === $this->hash($this->sorted(KycRequirementPolicy::CONTACT_FIELDS)));
        $profile->load('relatedPersons');
        $person = app(NiumCustomerPayloadFactory::class)->corporateApplicant($profile, requireUnambiguous: true);
        $this->require((int) $person->kyc_profile_id === (int) $profile->id
            && ($target['related_person_id'] ?? null) === (int) $person->id
            && ($target['subject_id'] ?? null) === (int) $person->id);
    }

    private function account(KycProfile $profile, KycProviderSubmission $submission): UserProviderAccount
    {
        $accounts = UserProviderAccount::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)->lockForUpdate()->get();
        $this->require($accounts->count() === 1 && $submission->provider?->code === 'nium' && $submission->provider?->status === 'active'
            && $profile->user->kycProviderSubmissions()->count() === 1);
        $account = $accounts->sole();
        $this->require((int) $submission->provider_account_id === (int) $account->id && filled($account->external_reference)
            && $account->security_conflict_at === null && ! filled($account->security_conflict_reason)
            && ! UserProviderAccount::query()->where('provider_id', $submission->provider_id)
                ->where('external_reference', $account->external_reference)->whereKeyNot($account->id)->exists()
            && ! KycProviderSubmission::query()->where('provider_account_id', $account->id)->whereKeyNot($submission->id)->exists());
        return $account;
    }

    private function noCustomerDispatch(KycProfile $profile, KycProviderSubmission $submission, UserProviderAccount $account): void
    {
        $this->require($account->external_customer_id === null && $account->external_account_id === null
            && $account->customer_id_verified_at === null && $account->wallet_id_verified_at === null
            && $account->reconciliation_error === 'customer_create_failed'
            && data_get($account->metadata, 'is_resubmission_allowed') === true
            && data_get($account->metadata, 'nium_submit_kyc_attempts') === null
            && data_get($account->metadata, 'nium_independent_manual_kyc_reference') === null
            && ! filled(data_get($account->metadata, 'nium_entity_kyc_states'))
            && ! filled(data_get($account->metadata, 'customer_v5_submission_history'))
            && ! filled(data_get($account->metadata, 'customer_v5_previous_submission'))
            && ! filled(data_get($account->metadata, 'customer_v5_submission_marker'))
            && ! filled(data_get($account->metadata, 'customer_v5_submission_state'))
            && ! filled(data_get($account->metadata, 'nium_sandbox_simulation_submit_kyc_attempt')));
        $creates = 0;
        foreach ((array) data_get($submission->metadata, 'kyc_operations', []) as $op) {
            $this->require(is_array($op) && ! in_array($op['operation'] ?? null, ['applicant_manual', 'applicant_biometric'], true));
            if (($op['operation'] ?? null) !== 'customer_create') continue;
            ++$creates;
            $this->require(($op['state'] ?? null) === 'not_dispatched' && ($op['dispatched_at'] ?? null) === null
                && ! isset($op['recovered_by']) && ! isset($op['recovered_at'])
                && is_string($op['reserved_at'] ?? null) && is_string($op['transitioned_at'] ?? null)
                && ($op['identity'] ?? null) === $account->external_reference);
            $this->require(! AuditLog::query()->where('action', 'kyc.provider_reservation_revoked_before_dispatch')
                ->where('entity_type', 'kyc_provider_submission')->where('entity_id', (string) $submission->id)
                ->where('new_data->token', $op['token'])->exists());
        }
        $this->require($creates > 0);
        $references = [$account->external_reference];
        foreach ($profile->relatedPersons()->pluck('id') as $id) {
            $references[] = 'origin-wallet-applicant-'.$id;
            $references[] = 'origin-wallet-person-'.$id;
        }
        foreach (WebhookEvent::query()->where('provider_id', $submission->provider_id)->get() as $event) {
            // A matching historical notification is conflicting provider evidence, even if unprocessed.
            $this->require(! $this->containsReference((array) $event->payload, $references)
                && ! in_array($event->external_resource_id, $references, true));
        }
        // Inspect every retained POST, not merely the most recent attempt or operation-name projection.
        foreach (ApiRequestLog::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)
            ->where('request_method', 'POST')->get() as $log) {
            $this->require(data_get($log->request_body, 'kyc_document_id') !== null
                && ! in_array($log->operation, ['customer_create', 'submit_kyc'], true)
                && ! preg_match('#/(?:customers|submitKyc)/?$#i', (string) $log->request_url));
        }
        foreach (ApiRequestLog::query()->with('niumExchangeEvidence')->where('user_id', $profile->user_id)
            ->where('provider_id', $submission->provider_id)->get() as $log) {
            $this->require(! in_array($log->request_method, ['PUT', 'PATCH', 'DELETE'], true));
            $this->require(! $this->customerFact((array) $log->response_body));
            if ($log->request_method !== 'GET') continue;
            $evidence = $log->niumExchangeEvidence;
            $raw = $evidence?->raw_response_body;
            if ($raw === null && $log->is_success === false) continue; // A failed read cannot dispatch a write.
            $this->require(is_string($raw) && strlen($raw) === $evidence->response_byte_length
                && hash_equals((string) $evidence->response_body_sha256, hash('sha256', $raw)));
            $body = json_decode($raw, true);
            $this->require((is_array($body) && ! $this->customerFact($body)) || ($body === null && $log->is_success === false));
        }
    }

    private function unchanged(KycProfile $profile, KycProviderSubmission $submission, array $auth): void
    {
        $account = $this->account($profile, $submission);
        $this->require((int) $account->id === $auth['account_id'] && $account->external_reference === $auth['external_reference']
            && $this->sourceHash($profile, $auth['target']['related_person_id']) === $auth['source_sha256']
            && $this->hash(app(KycRequirementPolicy::class)->supersessionGraph($profile->fresh())) === $auth['graph_sha256']
            && $this->hash($this->documents($profile, data_get($submission->metadata, self::FIELD.'.reuse_audit_id') !== null)) === $this->hash($auth['documents']));
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        foreach ($auth['operations'] as $token => $hash) $this->require(isset($operations[$token]) && $this->hash($operations[$token]) === $hash);
        if (data_get($submission->metadata, self::FIELD.'.reuse_audit_id') === null) {
            $this->require(count($operations) === count($auth['operations']));
        }
    }

    private function evidence(KycProfile $profile, KycProviderSubmission $submission, array $auth, bool $allowProcessing = false): void
    {
        $operations = (array) data_get($submission->metadata, 'kyc_operations', []);
        $original = clone $submission;
        $original->setAttribute('metadata', [...(array) $submission->metadata,
            'applicant_kyc_workflow' => ['admin_initiation' => $auth['original_initiation']],
            NiumHkApprovedKycMethod::FIELD => 'manual_kyc']);
        $successes = $proofs = [];
        $groups = 0;
        foreach ($auth['operations'] as $token => $hash) {
            $op = $operations[$token] ?? [];
            $this->require($this->hash($op) === $hash);
            $this->binding($op, $token, $profile, $submission, $auth['original_approval']['revision']);
            if ($op['operation'] === 'customer_create') {
                $this->require($op['state'] === 'not_dispatched' && $op['identity'] === $auth['external_reference']);
                continue;
            }
            $this->require(($op['account_id'] ?? null) === $auth['account_id'] && ($op['account_reference'] ?? null) === $auth['external_reference']);
            if ($op['operation'] === 'document_preparation') {
                ++$groups;
                $this->require(($op['document_group_version'] ?? null) === 1 && ($op['state'] ?? null) === 'completed'
                    && $this->ids($op['document_ids'] ?? []) === $this->ids(array_keys($auth['documents'])));
                continue;
            }
            $this->require($op['operation'] === 'document_upload' && isset($auth['documents'][$op['document_id'] ?? 0])
                && isset($auth['operations'][$op['parent_token'] ?? ''])
                && in_array($op['state'] ?? null, ['completed', 'unknown', 'rejected', 'not_dispatched'], true));
            $parent = $operations[$op['parent_token']];
            $this->require(($parent['operation'] ?? null) === 'document_preparation'
                && in_array($op['document_id'], $parent['document_ids'] ?? [], true)
                && is_string($op['request_id'] ?? null) && Str::isUuid($op['request_id'])
                && $op['identity'] === 'document:'.$op['document_id'].':'.$op['revision'].':'.($op['file_hash'] ?? ''));
            if ($op['state'] === 'not_dispatched') {
                $this->require(($op['dispatched_at'] ?? null) === null
                    && ! ApiRequestLog::query()->where('request_headers->x-request-id', $op['request_id'])->exists());
                continue;
            }
            $proof = app(NiumFileService::class)->inspectBoundUpload($op, $profile);
            $this->require($proof !== null);
            $proofs[$token] = $proof;
            if ($op['state'] === 'completed') {
                $this->require(! isset($successes[$op['document_id']]));
                $successes[$op['document_id']] = $op;
            }
        }
        $this->require($groups > 0 && count($successes) === count($auth['documents']));
        foreach ($auth['operations'] as $token => $hash) {
            $op = $operations[$token];
            if ($op['operation'] !== 'document_upload') continue;
            if ($op['state'] === 'not_dispatched') {
                $source = $operations[$op['recovery_from_token'] ?? ''] ?? [];
                $this->require(isset($auth['operations'][$op['recovery_from_token'] ?? '']));
                $fields = ['document_id', 'document_owner_id', 'document_type', 'document_type_override', 'storage_disk',
                    'file_path', 'file_hash', 'file_size', 'mime_type', 'original_name', 'environment', 'client_fingerprint'];
                $this->require($this->hash(Arr::only($op, $fields)) === $this->hash(Arr::only($successes[$op['document_id']], $fields)));
                app(NiumRejectedDocumentUploadRecovery::class)->assertHistoricalRetryLink($op, $source, $original);
                continue;
            }
            app(NiumRejectedDocumentUploadRecovery::class)->assertHistoricalReuse($op, $successes[$op['document_id']], $profile, $original);
            if (isset($op['recovery_from_token'])) {
                $source = $operations[$op['recovery_from_token']] ?? [];
                $this->require(isset($auth['operations'][$op['recovery_from_token']]));
                app(NiumRejectedDocumentUploadRecovery::class)->assertHistoricalRetryLink($op, $source, $original);
            }
        }
        foreach (ApiRequestLog::query()->where('user_id', $profile->user_id)->where('provider_id', $submission->provider_id)
            ->where('request_method', 'POST')->whereNotNull('request_body->kyc_document_id')->get() as $log) {
            $this->require(count(array_filter($proofs, fn ($proof) => (int) $proof['log']->id === (int) $log->id)) === 1);
        }
        foreach ($successes as $id => $success) {
            $document = $profile->documents()->findOrFail($id);
            $failures = array_map(fn ($proof) => (int) $proof['log']->id,
                array_filter($proofs, fn ($proof) => $proof['document']->id === $id && $proof['log']->is_success === false));
            app(NiumFileService::class)->assertHistoricalAvailability($document, (int) $submission->provider_id,
                (int) $proofs[$success['token']]['log']->id, array_values($failures), $allowProcessing);
        }
    }

    private function documents(KycProfile $profile, bool $allowProcessing = false): array
    {
        $result = [];
        foreach (app(NiumCustomerDocumentResolver::class)->forProfile($profile->fresh())->sortBy('id') as $document) {
            $file = data_get($document->metadata, 'nium_file_id');
            $this->require(in_array($document->status, ['approved', 'verified'], true) && Str::isUuid((string) $file)
                && in_array(data_get($document->metadata, 'nium_file_state'), $allowProcessing ? ['AVAILABLE', 'PROCESSING'] : ['AVAILABLE'], true)
                && ! KycDocument::query()->where('metadata->nium_file_id', $file)->whereKeyNot($document->id)->exists());
            $result[$document->id] = ['binding_sha256' => $this->hash(Arr::except($document->getAttributes(), ['status', 'created_at', 'updated_at', 'metadata'])),
                'metadata_sha256' => $this->hash(Arr::except((array) $document->metadata,
                    ['nium_file_state', 'nium_file_checked_at', 'nium_file_last_checked_at', 'nium_last_checked_at', 'nium_available_at', 'nium_file_recovery_requires_verification', 'nium_file_id'])),
                'file_id' => $file];
        }
        $this->require($result !== []);
        return $result;
    }

    private function sourceHash(KycProfile $profile, int $applicantId): string
    {
        $profile = $profile->fresh(['relatedPersons', 'user']);
        $metadata = Arr::except((array) $profile->metadata, ['kyc_approval_revision']);
        $people = [];
        foreach ($profile->relatedPersons->sortBy('id') as $person) {
            $people[$person->id] = [...Arr::except($person->getAttributes(), ['status', 'created_at', 'updated_at', 'metadata']),
                'metadata' => (int) $person->id === $applicantId
                    ? Arr::except((array) $person->metadata, ['phone', 'mobile_country_code']) : (array) $person->metadata];
        }
        return $this->hash(['profile' => Arr::except($profile->getAttributes(), ['status', 'metadata', 'reviewed_by_user_id', 'reviewed_at',
            'review_note', 'rejection_reason', 'submitted_at', 'created_at', 'updated_at']), 'metadata' => $metadata, 'people' => $people,
            'user' => ['id' => (int) $profile->user_id, 'email' => $profile->user->email, 'phone' => $profile->user->phone]]);
    }

    private function contactHash(KycProfile $profile, array $auth): string
    {
        $person = $profile->relatedPersons()->whereKey($auth['target']['related_person_id'])->sole();
        $phone = data_get($person->metadata, 'phone');
        $code = data_get($person->metadata, 'mobile_country_code');
        $this->require(is_string($phone) && preg_match('/^\+[1-9][0-9]{6,14}$/D', $phone) === 1
            && is_string($code) && preg_match('/^[1-9][0-9]{0,2}$/D', $code) === 1 && str_starts_with($phone, '+'.$code));
        return $this->hash(['phone' => $phone, 'mobile_country_code' => $code]);
    }

    private function binding(array $op, string $token, KycProfile $profile, KycProviderSubmission $submission, string $revision): void
    {
        $this->require(Str::isUuid($token) && ($op['token'] ?? null) === $token && ($op['revision'] ?? null) === $revision
            && ($op['user_id'] ?? null) === (int) $profile->user_id && ($op['profile_id'] ?? null) === (int) $profile->id
            && ($op['provider_id'] ?? null) === (int) $submission->provider_id && ($op['submission_id'] ?? null) === (int) $submission->id
            && is_string($op['identity'] ?? null) && $op['identity'] !== '');
    }

    private function submission(KycProfile $profile): ?KycProviderSubmission
    {
        OwnerFirst::current([$profile->user_id]);
        return KycProviderSubmission::query()->where('user_id', $profile->user_id)->where('kyc_profile_id', $profile->id)
            ->whereHas('provider', fn ($q) => $q->whereRaw('LOWER(code) = ?', ['nium']))->lockForUpdate()->first();
    }

    private function audit(KycProviderSubmission $submission, User $actor, string $action, array $data): AuditLog
    {
        return AuditLog::query()->create(['user_id' => $actor->id, 'action' => $action,
            'entity_type' => 'kyc_provider_submission', 'entity_id' => (string) $submission->id,
            'new_data' => ['authorization' => $data, 'sha256' => $this->hash($data)]]);
    }

    private function readAudit(KycProviderSubmission $submission, string $key, string $action): array
    {
        $id = data_get($submission->metadata, self::FIELD.'.'.$key);
        $this->require(is_int($id) && $id > 0);
        $audit = AuditLog::query()->whereKey($id)->where('action', $action)->where('entity_type', 'kyc_provider_submission')
            ->where('entity_id', (string) $submission->id)->sole();
        $data = data_get($audit->new_data, 'authorization');
        $this->require(is_array($data) && $audit->user_id !== null && data_get($audit->new_data, 'sha256') === $this->hash($data));
        return $data;
    }

    private function originalInitiation(KycProviderSubmission $submission, array $marker): void
    {
        $this->require(AuditLog::query()->where('user_id', $marker['user_id'] ?? null)
            ->where('action', 'kyc.applicant_manual_initiated')->where('entity_type', 'kyc_profile')
            ->where('entity_id', (string) $submission->kyc_profile_id)
            ->where('new_data->provider_submission_id', (int) $submission->id)
            ->where('new_data->applicant_kyc_method', 'manual_kyc')->exists());
    }

    private function hash(array $value): string { return app(KycRequirementPolicy::class)->fingerprint($value); }
    private function containsReference(array $value, array $references): bool
    {
        foreach ($value as $item) {
            if (is_array($item) ? $this->containsReference($item, $references) : in_array($item, $references, true)) return true;
        }
        return false;
    }
    private function customerFact(array $value): bool
    {
        foreach ($value as $key => $item) {
            if (in_array(strtolower((string) $key), ['customerhashid', 'wallethashid', 'wallethashids', 'external_customer_id', 'external_account_id'], true)
                && $item !== null && $item !== '' && $item !== []) return true;
            if (is_array($item) && $this->customerFact($item)) return true;
        }
        return false;
    }
    private function sorted(array $value): array { sort($value); return $value; }
    private function ids(array $value): array
    {
        $this->require(array_is_list($value) && count($value) === count(array_unique($value))
            && collect($value)->every(fn ($id) => is_int($id) && $id > 0));
        sort($value);
        return $value;
    }
    private function require(bool $condition): void
    {
        abort_unless($condition, 409, 'Pre-customer contact correction requires complete, unchanged and authorized provider evidence.');
    }
}
