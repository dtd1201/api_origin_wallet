<?php

namespace App\Services\Nium;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\ApiRequestLog;
use App\Models\KycProfile;
use App\Models\KycRelatedPerson;
use App\Models\UserProviderAccount;
use App\Models\WebhookEvent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class NiumHkSubmitKycService
{
    public function __construct(
        private readonly NiumService $niumService,
        private readonly NiumHkSubmitKycPayloadFactory $payloadFactory,
        private readonly NiumSubmitKycBiometricUrlResolver $biometricUrlResolver,
    ) {}

    public function submit(WebhookEvent $event): string
    {
        OwnerFirst::outside();
        $context = $this->context($event);
        if (! $this->claim($context)) {
            return 'already_processed';
        }

        try {
            $response = $this->niumService->post(
                path: $this->niumService->path(
                    (string) config('services.nium.customer_submit_kyc_endpoint'),
                    [
                        'client' => $this->niumService->clientId(),
                        'customer' => $context['account']->external_customer_id,
                    ],
                ),
                payload: $context['payload'],
                user: $context['account']->user,
                operation: 'submit_kyc',
                externalReference: $context['reference_id'],
            );
        } catch (ConnectionException|NiumEvidencePersistenceException) {
            $this->mark($context, 'unknown');

            return 'unknown';
        } catch (Throwable $exception) {
            $log = $this->attemptLog($context);
            $state = $log !== null && (int) $log->response_status >= 400 && (int) $log->response_status < 500
                ? 'rejected'
                : 'unknown';
            $this->mark($context, $state, $log?->response_status);

            return $state;
        }

        if (! $response->successful()) {
            $state = $response->status() >= 400 && $response->status() < 500 ? 'rejected' : 'unknown';
            $this->mark($context, $state, $response->status());

            return $state;
        }

        $body = $this->responseObject($response);
        $responseUrl = $body['biometricUrl'] ?? $body['redirectUrl'] ?? null;
        if ($context['entity_type'] === 'applicant'
            && (! is_string($responseUrl) || trim($responseUrl) === '')) {
            $responseUrl = $this->biometricUrlResolver->resolve(
                $context['account'],
                $context['external_id'],
                $context['reference_id'],
            );
            if ($responseUrl !== null) {
                $body['biometricUrl'] = $responseUrl;
            }
        }
        $state = $this->validResponse($body, $context) ? 'accepted' : 'response_review';
        $this->mark($context, $state, $response->status(), $responseUrl, $body['referenceId'] ?? null);

        return $state;
    }

    /** Submit every person entity created by the current HK Corporate Full payload. */
    public function submitAwaitingKyc(WebhookEvent $event): array
    {
        OwnerFirst::outside();
        $account = UserProviderAccount::query()->where('provider_id', $event->provider_id)
            ->where('external_customer_id', (string) data_get($event->payload, 'customerHashId'))->firstOrFail();
        $results = [];
        foreach ((array) data_get($account->metadata, 'nium_entity_kyc_states', []) as $state) {
            if (($state['entity_type'] ?? null) === 'applicant'
                && app(NiumHkApprovedKycMethod::class)->usesManualWorkflow((int) $account->user_id, (int) $account->provider_id)) {
                continue; // Applicant intent does not prevent stakeholder submission.
            }
            if (($state['kyc_status'] ?? null) !== 'kyc_required'
                || ! in_array($state['entity_type'] ?? null, ['applicant', 'individual_stakeholder'], true)
                || ! filled($state['external_id']) || ! filled($state['provider_reference_id'])) {
                continue;
            }
            $synthetic = new WebhookEvent([
                'provider_id' => $event->provider_id, 'event_type' => 'CUSTOMER_ENTITY_KYC_STATUS',
                'processing_status' => 'processed', 'processed_at' => $event->processed_at,
                'external_resource_id' => $account->external_customer_id,
                'payload' => ['customerHashId' => $account->external_customer_id, 'externalId' => $state['external_id'],
                    'entityType' => $state['entity_type'], 'referenceId' => $state['provider_reference_id'], 'kycStatus' => 'kyc_required'],
            ]);
            $results[$state['provider_reference_id']] = $this->submit($synthetic);
        }
        return $results;
    }

    /** Validate entity ownership before any notification-derived KYC mutation. */
    public function assertEntityWebhookIdentity(UserProviderAccount $account, array $payload): void
    {
        $account->loadMissing('provider');
        $customer = $payload['customerHashId'] ?? null;
        $type = $payload['entityType'] ?? null;
        $external = $payload['externalId'] ?? null;
        if (strtolower((string) $account->provider?->code) !== 'nium'
            || ! is_string($customer) || $customer === ''
            || ! hash_equals((string) $account->external_customer_id, $customer)
            || ! in_array($type, ['applicant', 'individual_stakeholder'], true)
            || ! is_string($external) || $external === ''
            || $account->customer_id_verified_at === null
            || $account->security_conflict_at !== null || filled($account->security_conflict_reason)
            || UserProviderAccount::query()->where('provider_id', $account->provider_id)
                ->where('external_customer_id', $customer)->count() !== 1) {
            throw new RuntimeException('Nium entity webhook account identity cannot be verified.');
        }
        // Reuse the approved-profile ownership/role checks, including historical IDs.
        $profile = $account->user?->kycProfile;
        if (! $profile instanceof KycProfile || (int) $profile->user_id !== (int) $account->user_id) {
            throw new RuntimeException('Nium entity webhook profile ownership cannot be verified.');
        }
        $this->resolvePerson($profile, $external, $type);
        foreach (['referenceId', 'kycMode'] as $field) {
            if (isset($payload[$field]) && (! is_string($payload[$field]) || strlen($payload[$field]) > 128
                || preg_match('/^[A-Za-z0-9._:-]+$/', $payload[$field]) !== 1)) {
                throw new RuntimeException('Nium entity webhook contains invalid optional identity.');
            }
        }
        if (isset($payload['kycMode']) && ! in_array($payload['kycMode'], ['biometric_kyc', 'manual_kyc'], true)) {
            throw new RuntimeException('Nium entity webhook KYC mode cannot be verified.');
        }
    }

    public function reconcileEntityWebhook(WebhookEvent $event, ?UserProviderAccount $verifiedAccount = null): void
    {
        // A synthetic or unverified receipt must never mutate historical evidence.
        if ($verifiedAccount === null || ! $event->exists
            || (int) $event->provider_id !== (int) $verifiedAccount->provider_id
            || $event->event_type !== 'CUSTOMER_ENTITY_KYC_STATUS'
            || (filled($event->external_resource_id)
                && $event->external_resource_id !== $verifiedAccount->external_customer_id)
            || ! in_array($event->processing_status, ['processing', 'processed'], true)) {
            throw new RuntimeException('Nium entity reconciliation requires a verified receipt and customer retrieval.');
        }
        OwnerFirst::account($verifiedAccount, function () use ($event, $verifiedAccount): void {
            $account = UserProviderAccount::query()->whereKey($verifiedAccount->id)->lockForUpdate()->firstOrFail();
            $payload = (array) $event->payload;
            $this->assertEntityWebhookIdentity($account, $payload);
            if ($account->reconciliation_status !== 'reconciled') {
                throw new RuntimeException('Nium entity reconciliation requires authoritative customer state.');
            }
            $metadata = (array) $account->metadata;
            $status = app(NiumSafeValueProjector::class)->kycStatus($payload['kycStatus'] ?? null);
            $identity = [
                'entity_type' => $payload['entityType'],
                'external_id' => $payload['externalId'],
                'provider_reference_id' => $payload['referenceId'] ?? null,
                'kyc_mode' => $payload['kycMode'] ?? null,
            ];
            $matches = [];
            foreach ((array) ($metadata['nium_submit_kyc_attempts'] ?? []) as $key => $attempt) {
                if (is_array($attempt) && ! in_array(null, $identity, true)
                    && ($attempt['entity_type'] ?? null) === $identity['entity_type']
                    && ($attempt['external_id'] ?? null) === $identity['external_id']
                    && (! filled($attempt['kyc_mode'] ?? null) || $attempt['kyc_mode'] === $identity['kyc_mode'])
                    && (! filled($attempt['provider_reference_id'] ?? null)
                        || $attempt['provider_reference_id'] === $identity['provider_reference_id'])) {
                    $matches[$key] = $attempt;
                }
            }
            $current = collect((array) ($metadata['nium_entity_kyc_states'] ?? []))->filter(
                fn ($state) => is_array($state) && ! in_array(null, $identity, true)
                    && $this->matchesEntityIdentity($state, $identity)
                    && ($state['source'] ?? null) === 'nium_v5_customer_get_response'
                    && ($state['kyc_status'] ?? null) === $status,
            );
            $candidate = count($matches) === 1 ? reset($matches) : null;
            if ($candidate === null || ($candidate['state'] ?? null) !== 'accepted'
                || ! $this->matchesEntityIdentity($candidate, $identity)
                || $current->count() !== 1 || $status === null || $status === 'unknown') {
                Log::notice('Nium entity KYC attempt attribution unresolved.', [
                    'provider_account_id' => $account->id, 'webhook_id' => $event->id,
                    'candidate_count' => count($matches),
                    'reason' => count($matches) > 1 ? 'ambiguous_attempt_identity' : 'unconfirmed_attempt_evidence',
                ]);
                return;
            }
            $key = array_key_first($matches);
            $attempt = $matches[$key];
            if (($attempt['entity_kyc_status'] ?? null) === $status) {
                return;
            }
            // Submission state, original reference, URL and submission timestamps are immutable here.
            $metadata['nium_submit_kyc_attempts'][$key] = [
                ...$attempt, 'entity_kyc_status' => $status, 'entity_status_updated_at' => now()->toISOString(),
            ];
            $account->forceFill(['metadata' => $metadata])->save();
        }, attempts: 3);
    }

    private function matchesEntityIdentity(array $record, array $identity): bool
    {
        foreach ($identity as $field => $value) {
            if (($record[$field] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function context(WebhookEvent $event): array
    {
        $event->loadMissing('provider');
        $payload = (array) $event->payload;
        $entityType = trim((string) ($payload['entityType'] ?? ''));
        $externalId = trim((string) ($payload['externalId'] ?? ''));
        $referenceId = trim((string) ($payload['referenceId'] ?? ''));
        $customerHashId = trim((string) ($payload['customerHashId'] ?? $event->external_resource_id ?? ''));

        if (strtolower((string) $event->provider?->code) !== 'nium'
            || $event->event_type !== 'CUSTOMER_ENTITY_KYC_STATUS'
            || $event->processing_status !== 'processed'
            || ($payload['kycStatus'] ?? null) !== 'kyc_required'
            || ! in_array($entityType, ['applicant', 'individual_stakeholder'], true)
            || $externalId === ''
            || $referenceId === ''
            || $customerHashId === '') {
            throw new RuntimeException('Authenticated Nium kyc_required entity evidence is invalid.');
        }

        $accounts = UserProviderAccount::query()
            ->with(['user.kycProfile.relatedPersons', 'provider'])
            ->where('provider_id', $event->provider_id)
            ->where('external_customer_id', $customerHashId)
            ->get();

        if ($accounts->count() !== 1) {
            throw new RuntimeException('Nium entity evidence does not resolve to exactly one provider account.');
        }

        $account = $accounts->sole();
        $profile = $account->user?->kycProfile;

        if (! $profile instanceof KycProfile
            || ! in_array(strtolower((string) $profile->status), ['approved', 'verified'], true)
            || $profile->applicant_type !== 'business'
            || strtoupper((string) Arr::get((array) $profile->metadata, 'nium_region')) !== 'HK'
            || strtolower((string) Arr::get((array) $profile->metadata, 'nium_kyc_type')) !== 'full'
            || ! filled($account->external_customer_id)
            || $account->customer_id_verified_at === null
            || $account->reconciliation_status !== 'reconciled'
            || $account->security_conflict_at !== null
            || filled($account->security_conflict_reason)
            || ! hash_equals((string) $account->external_customer_id, $customerHashId)
            || (int) $account->user_id !== (int) $profile->user_id
            || (int) $account->provider_id !== (int) $event->provider_id) {
            throw new RuntimeException('Nium HK Corporate Full provider account context is not eligible for Submit KYC.');
        }

        $person = $this->resolvePerson($profile, $externalId, $entityType);

        return [
            'account' => $account,
            'event' => $event,
            'entity_type' => $entityType,
            'external_id' => $externalId,
            'reference_id' => $referenceId,
            'approval_revision' => $entityType === 'applicant'
                ? (data_get($profile->metadata, 'kyc_approval_revision')
                    ?? app(\App\Services\Compliance\ComplianceEvidenceService::class)->approvalRevision($account->user, $account->provider))
                : null,
            'payload' => $this->payloadFactory->build($person, $entityType, $referenceId),
        ];
    }

    private function resolvePerson(KycProfile $profile, string $externalId, string $entityType): KycRelatedPerson
    {
        if (preg_match('/^origin-wallet-(person|applicant|stakeholder)-(\d+)$/', $externalId, $matches) !== 1) {
            throw new RuntimeException('Nium entity externalId has an unsupported format.');
        }

        $convention = $matches[1];
        if (($convention === 'applicant' && $entityType !== 'applicant')
            || ($convention === 'stakeholder' && $entityType !== 'individual_stakeholder')) {
            throw new RuntimeException('Nium entity externalId role conflicts with entityType.');
        }

        $people = $profile->relatedPersons->where('id', (int) $matches[2])->values();
        if ($people->count() !== 1) {
            throw new RuntimeException('Nium entity externalId does not resolve to exactly one approved-profile person.');
        }

        $person = $people->sole();
        $applicant = $this->corporateApplicant($profile);
        $isApplicant = $person->is($applicant);
        $relationship = strtolower(str_replace(['-', ' '], '_', trim((string) $person->relationship_type)));
        $isStakeholder = ! in_array($relationship, ['authorized_representative', 'authorised_representative'], true)
            && (! $isApplicant || $relationship === 'beneficial_owner');

        if (($entityType === 'applicant' && ! $isApplicant)
            || ($entityType === 'individual_stakeholder' && ! $isStakeholder)) {
            throw new RuntimeException('Nium entity role does not match the approved-profile person relationship.');
        }

        return $person;
    }

    private function corporateApplicant(KycProfile $profile): KycRelatedPerson
    {
        $applicant = $profile->relatedPersons->first(fn (KycRelatedPerson $person): bool =>
            strtolower((string) $person->relationship_type) === 'applicant'
            && $person->ownership_percentage !== null
            && (float) $person->ownership_percentage > 0);

        $applicant ??= $profile->relatedPersons->first(fn (KycRelatedPerson $person): bool =>
            strtolower((string) $person->relationship_type) === 'beneficial_owner'
            && $person->ownership_percentage !== null
            && (float) $person->ownership_percentage > 0);

        return $applicant ?? throw new RuntimeException('Approved corporate applicant cannot be resolved.');
    }

    private function claim(array &$context): bool
    {
        return OwnerFirst::account($context['account'], function () use (&$context): bool {
            $account = UserProviderAccount::query()->whereKey($context['account']->id)->lockForUpdate()->firstOrFail();
            KycProfile::query()->where('user_id', $account->user_id)->lockForUpdate()->sole();
            $key = $this->attemptKey($account->external_customer_id, $context['entity_type'], $context['external_id']);
            $metadata = (array) $account->metadata;
            if ($context['entity_type'] === 'applicant') {
                app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, 'biometric_kyc');
            }
            $this->assertNoIndependentManualSubmission($account, $context['entity_type']);
            $priorPost = ApiRequestLog::query()
                ->where('provider_id', $account->provider_id)
                ->where('user_id', $account->user_id)
                ->where('operation', 'submit_kyc')
                ->where('request_method', 'POST')
                ->where('external_reference', $context['reference_id'])
                ->exists();

            if ($priorPost || Arr::has($metadata, 'nium_submit_kyc_attempts.'.$key)) {
                return false;
            }

            if ($context['entity_type'] === 'applicant') {
                $evidence = app(\App\Services\Compliance\ComplianceEvidenceService::class);
                $revision = $context['approval_revision'] ?? $evidence->approvalRevision($account->user, $account->provider);
                $context['kyc_operation'] = $evidence->reserveOperation((int) $account->user_id, (int) $account->provider_id,
                    $revision, 'applicant_biometric', $context['reference_id']);
            }
            data_set($metadata, 'nium_submit_kyc_attempts.'.$key, [
                'state' => 'submitting',
                'kyc_mode' => $context['entity_type'] === 'individual_stakeholder' ? 'manual_kyc' : 'biometric_kyc',
                'entity_type' => $context['entity_type'], 'external_id' => $context['external_id'],
                'webhook_id' => $context['event']->id,
                'webhook_processed_at' => $context['event']->processed_at?->toISOString(),
                'updated_at' => now()->toISOString(),
            ]);
            $account->forceFill(['metadata' => $metadata])->save();
            if (isset($context['kyc_operation'])) {
                app(\App\Services\Compliance\ComplianceEvidenceService::class)->dispatchOperation($context['kyc_operation']);
            }
            return true;
        }, attempts: 3);
    }

    /** Called under the shared owner/account claim lock by both submission paths. */
    public function assertNoIndependentManualSubmission(UserProviderAccount $account, string $entityType): void
    {
        if ($entityType !== 'applicant') {
            return;
        }
        $approval = app(NiumHkApprovedKycMethod::class)->submission((int) $account->user_id, (int) $account->provider_id);
        if (array_key_exists('admin_initiation', (array) data_get($approval?->metadata, 'applicant_kyc_workflow', []))) {
            throw new RuntimeException('Explicit Manual Applicant intent blocks competing Applicant submission.');
        }
        $selected = collect((array) data_get($account->metadata, 'nium_submit_kyc_attempts', []))
            ->contains(fn ($attempt): bool => is_array($attempt)
                && is_string($attempt['manual_reference_id'] ?? null)
                && str_starts_with($attempt['manual_reference_id'], 'origin-wallet-independent-manual-'));
        $recorded = ApiRequestLog::query()->where('provider_id', $account->provider_id)->where('user_id', $account->user_id)
            ->where('operation', 'submit_kyc')->where('request_method', 'POST')
            ->where('external_reference', 'like', 'origin-wallet-independent-manual-%')->exists();
        if (data_get($account->metadata, 'nium_independent_manual_kyc_reference') !== null || $selected || $recorded) {
            throw new RuntimeException('An explicitly selected independent Manual KYC submission blocks automatic or legacy Applicant submission.');
        }
    }

    private function mark(array $context, string $state, ?int $httpStatus = null, mixed $redirectUrl = null, ?string $providerReference = null): void
    {
        OwnerFirst::account($context['account'], function () use ($context, $state, $httpStatus, $redirectUrl, $providerReference): void {
            $account = UserProviderAccount::query()->whereKey($context['account']->id)->lockForUpdate()->firstOrFail();
            $metadata = (array) $account->metadata;
            $key = $this->attemptKey($account->external_customer_id, $context['entity_type'], $context['external_id']);
            $log = $this->attemptLog($context);
            data_set($metadata, 'nium_submit_kyc_attempts.'.$key, array_filter([
                'state' => $state,
                'kyc_mode' => $context['entity_type'] === 'individual_stakeholder' ? 'manual_kyc' : 'biometric_kyc',
                'entity_type' => $context['entity_type'],
                'external_id' => $context['external_id'],
                'provider_http_status' => $httpStatus,
                'provider_reference_id' => $providerReference,
                'biometric_url' => is_string($redirectUrl) && trim($redirectUrl) !== ''
                    ? $redirectUrl
                    : null,
                'biometric_url_fingerprint' => is_string($redirectUrl) && trim($redirectUrl) !== ''
                    ? substr(hash('sha256', $redirectUrl), 0, 16)
                    : null,
                'redirect_url_fingerprint' => is_string($redirectUrl) && trim($redirectUrl) !== ''
                    ? substr(hash('sha256', $redirectUrl), 0, 16)
                    : null,
                'submit_kyc_log_id' => $log?->id,
                'submit_kyc_log_at' => $log?->created_at?->toISOString(),
                'webhook_id' => $context['event']->id,
                'webhook_processed_at' => $context['event']->processed_at?->toISOString(),
                'updated_at' => now()->toISOString(),
            ], static fn (mixed $value): bool => $value !== null));
            $account->forceFill(['metadata' => $metadata])->save();
        }, attempts: 3);
        if (isset($context['kyc_operation'])) {
            app(\App\Services\Compliance\ComplianceEvidenceService::class)->finishOperation($context['kyc_operation'],
                in_array($state, ['accepted', 'rejected'], true) ? 'completed' : 'unknown');
        }
    }

    private function attemptLog(array $context): ?ApiRequestLog
    {
        return ApiRequestLog::query()
            ->where('provider_id', $context['account']->provider_id)
            ->where('user_id', $context['account']->user_id)
            ->where('operation', 'submit_kyc')
            ->where('request_method', 'POST')
            ->where('external_reference', $context['reference_id'])
            ->latest('id')
            ->first();
    }

    private function validResponse(array $body, array $context): bool
    {
        $providerReference = trim((string) ($body['referenceId'] ?? ''));
        $externalReferenceRequest = str_starts_with($context['reference_id'], 'origin-wallet-');
        return ($body['entityType'] ?? null) === $context['entity_type']
            && $providerReference !== ''
            && ($externalReferenceRequest || $providerReference === $context['reference_id'])
            && (! isset($body['externalId']) || $body['externalId'] === $context['external_id'])
            && in_array($body['kycStatus'] ?? null, ['initiated', 'submitted'], true)
            && ($body['kycMode'] ?? null) === ($context['entity_type'] === 'individual_stakeholder' ? 'manual_kyc' : 'biometric_kyc')
            && ($context['entity_type'] === 'individual_stakeholder'
                || ((is_string($body['biometricUrl'] ?? null) && trim($body['biometricUrl']) !== '')
                    || (is_string($body['redirectUrl'] ?? null) && trim($body['redirectUrl']) !== '')));
    }

    private function responseObject(Response $response): array
    {
        try {
            $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    private function attemptKey(string $customerId, string $entityType, string $externalId): string
    {
        return 'entity_'.substr(hash('sha256', $customerId.'|'.$entityType.'|'.$externalId), 0, 24);
    }
}
