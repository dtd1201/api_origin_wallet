<?php

namespace App\Services\Nium;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Jobs\Nium\ContinueNiumHkManualKycJob;
use App\Models\ApiRequestLog;
use App\Models\AuditLog;
use App\Models\KycDocument;
use App\Models\KycProfile;
use App\Models\KycProfileCorrection;
use App\Models\KycRelatedPerson;
use App\Models\NiumManualKycContinuation;
use App\Models\NiumManualKycResubmissionAuthorization;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class NiumHkManualSubmitKycService
{
    public function __construct(
        private readonly NiumService $niumService,
        private readonly NiumHkSubmitKycPayloadFactory $payloadFactory,
        private readonly NiumSubmitKycBiometricUrlResolver $biometricUrlResolver,
        private readonly NiumCustomerDocumentPreparationService $documentPreparation,
        private readonly NiumCustomerDocumentResolver $documentResolver,
        private readonly NiumHkManualKycResubmissionService $resubmissions,
        private readonly NiumCustomerOnboardingService $customerOnboarding,
    ) {}

    /** Independent standard entry point, also used by the Admin-approved onboarding continuation. */
    public function submitApplicantManual(User $user, string $intent, string $idempotencyKey, ?string $approvalRevision = null, ?array $controlledContinuation = null): array
    {
        OwnerFirst::outside();
        if ($intent !== 'manual_kyc' || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) {
            throw new RuntimeException('Standard Applicant Manual KYC requires explicit manual_kyc intent and a nonempty idempotency key of at most 200 characters.');
        }
        $account = $this->standardManualAccount($user);
        $approvalRevision ??= data_get($user->kycProfile?->metadata, 'kyc_approval_revision')
            ?? app(\App\Services\Compliance\ComplianceEvidenceService::class)->approvalRevision($user, $account->provider);
        app(NiumHkApprovedKycMethod::class)->assertManualInitiated($account);
        app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, 'manual_kyc');
        $reference = 'origin-wallet-independent-manual-'.substr(hash('sha256',
            $account->id.'|'.$user->id.'|'.trim($idempotencyKey)), 0, 32);
        $existing = data_get($account->metadata, 'nium_submit_kyc_attempts.'.$this->attemptKey($reference));
        if ($existing !== null) {
            $this->assertStandardAttemptBinding($existing, $reference, $account);
            return $existing;
        }
        // Reject incomplete history before the bounded safe projection can drop
        // it. Missing identity evidence must never become permission to submit.
        $this->assertStandardManualHistory($account);
        if ($controlledContinuation !== null) {
            $this->assertContinuationIdentity($account, $controlledContinuation);
            $this->assertNoPostCustomerSubmissionEvidence($account);
        }

        // Reuse Phase 01's authenticated GET, evidence capture and in-flight snapshot
        // protection. No biometric URL, failed attempt or correction is required.
        $retrievedPayload = null;
        $this->customerOnboarding->retrieveCustomer($account, user: $user, retrievedPayload: $retrievedPayload);
        $observedApplicant = $retrievedPayload['applicant'] ?? null;
        if (! is_array($observedApplicant)
            || ! in_array($observedApplicant['kycStatus'] ?? null, ['kyc_required', 'retry'], true)
            || ! is_string($observedApplicant['externalId'] ?? null)
            || ! is_string($observedApplicant['referenceId'] ?? null)) {
            throw new RuntimeException('A complete fresh Applicant GET with eligible KYC status is required.');
        }
        $this->assertApprovedManualApplicantMode($observedApplicant, $controlledContinuation !== null);
        $account = $account->fresh();
        $context = $this->standardManualContext($account, $reference);
        $context['approval_revision'] = $approvalRevision;
        $context['controlled_continuation'] = $controlledContinuation;
        if ($context['external_id'] !== $observedApplicant['externalId']
            || $context['entity_reference_id'] !== $observedApplicant['referenceId']) {
            throw new RuntimeException('Fresh Manual Applicant identity does not match the owned provider projection.');
        }

        return $this->submitPreparedContext($context, $user);
    }

    /** Read-only admission for an explicitly resumed, previously blocked first Manual submission. */
    public function assertPostCustomerContinuation(User $user, \App\Models\KycProviderSubmission $submission, string $idempotencyKey): UserProviderAccount
    {
        OwnerFirst::current([$user->id]);
        $account = $this->standardManualAccount($user);
        $this->assertPostCustomerContinuationEvidence($account, $submission);
        $reference = 'origin-wallet-independent-manual-'.substr(hash('sha256',
            $account->id.'|'.$user->id.'|'.trim($idempotencyKey)), 0, 32);
        $this->assertStandardManualClaim($account, $this->standardManualContext($account, $reference));
        return $account;
    }

    private function assertPostCustomerContinuationEvidence(UserProviderAccount $account, \App\Models\KycProviderSubmission $submission): void
    {
        $applicants = collect((array) data_get($account->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn ($entity) => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant')->values();
        if ((int) $submission->provider_account_id !== (int) $account->id
            || (int) $submission->provider_id !== (int) $account->provider_id
            || ! filled($account->external_account_id) || $account->wallet_id_verified_at === null
            || $account->reconciliation_error !== null
            || data_get($account->metadata, 'nium_independent_manual_kyc_reference') !== null
            || data_get($account->metadata, 'nium_submit_kyc_attempts', []) !== []
            || $applicants->count() !== 1 || ! in_array($applicants->sole()['kyc_mode'] ?? null, [null, 'manual_kyc'], true)) {
            throw new RuntimeException('Post-customer Manual continuation requires verified identity and no previous submission intent.');
        }
        $this->assertRetainedContinuationApplicantMode($account, $applicants->sole());
        app(NiumHkApprovedKycMethod::class)->assertManualInitiated($account);
        $profile = KycProfile::query()->where('user_id', $account->user_id)->sole();
        app(NiumPreCustomerKycCorrectionRecovery::class)->assertManualEntry($profile);
        $released = app(NiumPreCustomerKycCorrectionRecovery::class)->reusableHistoricalTokens($submission);
        foreach ((array) data_get($submission->metadata, 'kyc_operations', []) as $token => $operation) {
            if (! is_array($operation) || ! in_array($operation['operation'] ?? null, ['document_upload', 'document_preparation', 'customer_create'], true)
                || (! in_array($operation['state'] ?? null, ['completed', 'not_dispatched'], true) && ! in_array($token, $released, true))) {
                throw new RuntimeException('An existing provider operation blocks post-customer Manual continuation.');
            }
        }
        foreach ($this->documentResolver->forProfile($profile) as $document) {
            $fileId = data_get($document->metadata, 'nium_file_id');
            if (! in_array($document->status, ['approved', 'verified'], true) || ! is_string($fileId) || ! Str::isUuid($fileId)
                || data_get($document->metadata, 'nium_file_state') !== 'AVAILABLE'
                || KycDocument::query()->where('metadata->nium_file_id', $fileId)->whereKeyNot($document->id)->exists()) {
                throw new RuntimeException('Post-customer Manual continuation requires unambiguous available approved documents.');
            }
        }
        $this->assertNoPostCustomerSubmissionEvidence($account);
        $this->assertStandardManualHistory($account);
    }

    /** Missing and explicit null are supported; projection normalization is not admission evidence. */
    public function assertApprovedManualApplicantMode(array $applicant, bool $controlledContinuation = false): void
    {
        $allowed = $controlledContinuation ? [null, 'manual_kyc'] : [null, 'manual_kyc', 'biometric_kyc'];
        if (! in_array($applicant['kycMode'] ?? null, $allowed, true)) {
            throw new RuntimeException('Fresh Applicant KYC mode is unsupported or malformed.');
        }
    }

    /** Validate the latest retained GET, never fall back past failed or malformed evidence. */
    private function assertRetainedContinuationApplicantMode(UserProviderAccount $account, array $applicant): void
    {
        $template = (string) config('services.nium.customer_get_endpoint');
        $paths = array_unique([
            str_replace(['{clientHashId}', '{customerHashId}'], ['[REDACTED]', '[REDACTED]'], $template),
            str_replace(['{clientHashId}', '{customerHashId}'], ['[REDACTED]', $account->external_customer_id], $template),
            str_replace(['{clientHashId}', '{customerHashId}'], [(string) config('services.nium.client_id'), $account->external_customer_id], $template),
        ]);
        if ($template === '' || str_contains(implode('', $paths), '{')) {
            throw new RuntimeException('The authenticated Customer GET evidence contract is unavailable.');
        }
        $log = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $account->provider_id)
            ->where('user_id', $account->user_id)->where('request_method', 'GET')
            ->where(function ($query) use ($paths): void {
                foreach ($paths as $path) $query->orWhere('endpoint_path', $path)->orWhere('request_url', 'like', '%'.$path);
            })->latest('id')->first();
        $evidence = $log?->niumExchangeEvidence;
        $raw = $evidence?->raw_response_body;
        $hash = $evidence?->response_body_sha256;
        if ($log === null || $log->response_status !== 200 || ! $evidence?->response_received
            || $evidence->capture_version !== 1 || $evidence->request_method !== 'GET'
            || $evidence->request_url !== $log->request_url
            || ! in_array((string) parse_url($evidence->request_url, PHP_URL_PATH), $paths, true)
            || ! is_string($raw) || ! is_string($hash) || strlen($raw) !== $evidence->response_byte_length
            || ! hash_equals($hash, hash('sha256', $raw))) {
            throw new RuntimeException('Current authenticated Applicant mode evidence is missing or invalid.');
        }
        $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $observed = is_array($body) ? ($body['applicant'] ?? null) : null;
        if (! is_array($observed) || ($body['customerHashId'] ?? null) !== $account->external_customer_id
            || ($observed['externalId'] ?? null) !== ($applicant['external_id'] ?? null)
            || ($observed['referenceId'] ?? null) !== ($applicant['provider_reference_id'] ?? null)
            || ($observed['kycStatus'] ?? null) !== ($applicant['kyc_status'] ?? null)) {
            throw new RuntimeException('Retained Customer GET does not match the current owned Applicant.');
        }
        $this->assertApprovedManualApplicantMode($observed, controlledContinuation: true);
    }

    private function assertContinuationIdentity(UserProviderAccount $account, array $identity): void
    {
        $applicants = collect((array) data_get($account->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn ($entity) => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant')->values();
        if ((int) $account->id !== $identity['account_id'] || $account->external_customer_id !== $identity['customer_id']
            || $account->external_account_id !== $identity['wallet_id'] || $applicants->count() !== 1
            || ($applicants->sole()['external_id'] ?? null) !== $identity['applicant_external_id']
            || ($applicants->sole()['provider_reference_id'] ?? null) !== $identity['applicant_reference_id']) {
            throw new RuntimeException('The verified customer identity changed before Manual continuation.');
        }
    }

    /** Operation names alone cannot establish absence of a dispatched Submit KYC request. */
    private function assertNoPostCustomerSubmissionEvidence(UserProviderAccount $account): void
    {
        $logs = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $account->provider_id)
            ->where(function ($query) use ($account): void {
                $query->where('user_id', $account->user_id)
                    // Gateway evidence may redact customer paths. An orphaned
                    // Submit request cannot establish absence for this owner.
                    ->orWhereNull('user_id')
                    ->orWhere('request_url', 'like', '%/customer/'.$account->external_customer_id.'/%')
                    ->orWhere('endpoint_path', 'like', '%/customer/'.$account->external_customer_id.'/%')
                    ->orWhereHas('niumExchangeEvidence', fn ($evidence) => $evidence
                        ->where('request_url', 'like', '%/customer/'.$account->external_customer_id.'/%'));
            })->get();
        foreach ($logs as $log) {
            $evidence = $log->niumExchangeEvidence;
            foreach ([$log->request_url, $log->endpoint_path, $evidence?->request_url] as $url) {
                $path = (string) parse_url((string) $url, PHP_URL_PATH);
                if (preg_match('#(?:^|/)submit[-_]?kyc(?:/|$)#i', rawurldecode($path))) {
                    throw new RuntimeException('Retained Submit KYC endpoint evidence blocks a new Manual submission.');
                }
            }
            if (preg_match('/submit.*kyc|kyc.*submit/i', (string) $log->operation)) {
                throw new RuntimeException('Retained Submit KYC operation evidence blocks a new Manual submission.');
            }
            $raw = $evidence?->raw_request_body;
            foreach ([(array) $log->request_body, is_string($raw) ? json_decode($raw, true) : null] as $body) {
                if (is_array($body) && array_key_exists('entityType', $body) && array_key_exists('kycMode', $body)
                    && array_key_exists('entityReferenceId', $body)) {
                    throw new RuntimeException('Retained Submit KYC request evidence blocks a new Manual submission.');
                }
            }
        }
    }

    private function standardManualAccount(User $user): UserProviderAccount
    {
        $accounts = UserProviderAccount::query()->with('provider')->where('user_id', $user->id)
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))->get();
        if ($accounts->count() !== 1) {
            throw new RuntimeException('Standard Manual KYC requires exactly one existing Nium customer account.');
        }
        $account = $accounts->sole();
        $this->standardManualApplicant($account);

        return $account;
    }

    private function standardManualApplicant(UserProviderAccount $account): KycRelatedPerson
    {
        $profile = KycProfile::query()->where('user_id', $account->user_id)->with('relatedPersons')->sole();
        if (strtolower((string) $account->provider?->code) !== 'nium'
            || ! filled($account->external_customer_id) || $account->customer_id_verified_at === null
            || $account->reconciliation_status !== 'reconciled' || $account->security_conflict_at !== null
            || filled($account->security_conflict_reason)
            || ! in_array($profile->status, ['approved', 'verified'], true) || $profile->applicant_type !== 'business'
            || strtoupper((string) data_get($profile->metadata, 'nium_region')) !== 'HK'
            || strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) !== 'full'
            || UserProviderAccount::query()->where('provider_id', $account->provider_id)
                ->where('external_customer_id', $account->external_customer_id)->count() !== 1) {
            throw new RuntimeException('Standard Manual KYC requires an approved, verified HK Corporate Full Nium account.');
        }
        $people = $profile->relatedPersons->filter(fn (KycRelatedPerson $person): bool =>
            $person->relationship_type === 'applicant' && (float) $person->ownership_percentage > 0)->values();
        if ($people->isEmpty()) {
            $people = $profile->relatedPersons->filter(fn (KycRelatedPerson $person): bool =>
                $person->relationship_type === 'beneficial_owner' && (float) $person->ownership_percentage > 0)->values();
        }
        if ($people->count() !== 1 || ! in_array($people->sole()->status, ['approved', 'verified'], true)) {
            throw new RuntimeException('Standard Manual KYC requires one unambiguous internally approved corporate applicant.');
        }
        if ($profile->corrections()->whereIn('status', ['submitted', 'approved', 'syncing', 'verification_pending',
            'sync_failed', 'unknown', 'manual_kyc_evidence_approved', 'manual_kyc_compliance_review'])->exists()) {
            throw new RuntimeException('An unresolved Identity Correction must use its existing reviewed workflow.');
        }

        return $people->sole();
    }

    private function standardManualContext(UserProviderAccount $account, string $reference): array
    {
        $person = $this->standardManualApplicant($account);
        $entities = collect((array) data_get($account->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn ($entity): bool => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant')->values();
        $entity = $entities->count() === 1 ? $entities->sole() : [];
        $external = $entity['external_id'] ?? null;
        if (($entity['source'] ?? null) !== 'nium_v5_customer_get_response'
            || ! in_array($entity['kyc_status'] ?? null, ['kyc_required', 'retry'], true)
            || ! in_array($external, ['origin-wallet-applicant-'.$person->id, 'origin-wallet-person-'.$person->id], true)
            || ! is_string($entity['provider_reference_id'] ?? null) || $entity['provider_reference_id'] === '') {
            throw new RuntimeException('Standard Manual KYC requires one authenticated Applicant with kyc_required or retry status.');
        }
        app(NiumHkSubmitKycService::class)->assertEntityWebhookIdentity($account, [
            'customerHashId' => $account->external_customer_id, 'entityType' => 'applicant',
            'externalId' => $external, 'referenceId' => $entity['provider_reference_id'],
        ]);

        [$passport, $address] = $this->standardManualDocuments($person);
        $this->documentPreparation->assertReusableAvailableDocument($passport, $account, 'passport');
        $identity = app(NiumHkKycIdentityResolver::class)->resolve($person);
        $addressPayload = ['type' => 'proof_of_address', 'fileIds' => [
            $this->documentPreparation->assertReusableAvailableDocument($address, $account, 'proof_of_address'),
        ]];
        // Reuse the supported supplied-address shape without declaring whether
        // Nium itself requires this evidence for every standard Manual applicant.
        $payload = $this->payloadFactory->buildApplicantManual($passport, $entity['provider_reference_id'],
            $identity['is_resident'], $addressPayload);

        return [
            'account' => $account, 'entity_type' => 'applicant', 'external_id' => $external,
            'reference_id' => $reference, 'entity_reference_id' => $entity['provider_reference_id'],
            'kyc_mode' => 'manual_kyc', 'payload' => $payload, 'standard_manual' => true,
            'manual_admin_action' => false,
            'expected_kyc_metadata' => NiumProviderAccountStateService::kycMetadataSnapshot($account),
        ];
    }

    /** Shared selection and ownership checks; no upload or provider state is fabricated. */
    private function standardManualDocuments(KycRelatedPerson $person): array
    {
        $person->load('documents');
        // Resolve from actual relationships, then verify every selected document's
        // profile/person bindings rather than trusting a preloaded relation alone.
        $documents = $this->documentResolver->relatedPersonDocuments($person);
        foreach ($documents as $document) {
            if ((int) $document->kyc_profile_id !== (int) $person->kyc_profile_id
                || (int) $document->kyc_related_person_id !== (int) $person->id) {
                throw new RuntimeException('Standard Manual KYC document ownership conflicts with the applicant.');
            }
        }
        $passports = $documents->filter(fn (KycDocument $document): bool => in_array(
            strtolower((string) data_get($document->metadata, 'nium_document_type', $document->type)), ['passport', 'passport_front'], true))->values();
        $addresses = $documents->filter(fn (KycDocument $document): bool =>
            strtolower((string) data_get($document->metadata, 'nium_document_type', $document->type)) === 'proof_of_address')->values();
        $hasAddressEvidence = $person->documents->contains(fn (KycDocument $document): bool =>
            strtolower((string) data_get($document->metadata, 'nium_document_type', $document->type)) === 'proof_of_address');
        if ($hasAddressEvidence && $addresses->isEmpty()) {
            throw new RuntimeException('Supplied applicant proof-of-address evidence requires internal approval before Manual KYC.');
        }
        if ($passports->count() !== 1 || $addresses->count() > 1) {
            throw new RuntimeException('Standard Manual KYC requires one selected approved passport and unambiguous supplied address evidence.');
        }
        if ($addresses->isEmpty()) {
            // The existing builder can omit address, but its correction-specific
            // use does not verify that omission for a standard Applicant. This
            // local admission limit makes no claim about provider mandatory rules.
            throw new RuntimeException('Standard Manual KYC address omission is blocked pending verified provider-contract evidence.');
        }
        return [$passports->sole(), $addresses->sole()];
    }

    public function assertApplicantManualDocumentPrerequisites(User $user): void
    {
        OwnerFirst::outside();
        $account = $this->standardManualAccount($user);
        app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, 'manual_kyc');
        $this->standardManualDocuments($this->standardManualApplicant($account));
    }

    public function prepareApplicantManualDocuments(User $user, ?array $operation = null): array
    {
        OwnerFirst::outside();
        if ($operation === null) throw new RuntimeException('Standard Manual document preparation requires an approval operation context.');
        $account = $this->standardManualAccount($user);
        app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, 'manual_kyc');
        [$passport, $address] = $this->standardManualDocuments($this->standardManualApplicant($account));
        $pending = 0;
        foreach ([$passport, $address] as $document) {
            // Explicit standard context selects the revision-bound upload fence;
            // correction callers continue without borrowing standard approval authorization.
            if ($this->documentPreparation->prepareManualCorrectionDocument($document, $user, $operation) === 'PROCESSING') {
                $pending++;
            }
        }
        return ['ready' => $pending === 0, 'pending_document_count' => $pending];
    }

    private function assertStandardAttemptBinding(mixed $attempt, string $reference, UserProviderAccount $account): void
    {
        $person = $this->standardManualApplicant($account);
        if (! is_array($attempt) || ($attempt['kyc_mode'] ?? null) !== 'manual_kyc'
            || ($attempt['entity_type'] ?? null) !== 'applicant' || ($attempt['manual_reference_id'] ?? null) !== $reference
            || ! in_array($attempt['external_id'] ?? null,
                ['origin-wallet-applicant-'.$person->id, 'origin-wallet-person-'.$person->id], true)) {
            throw new RuntimeException('The standard Manual KYC idempotency key conflicts with immutable attempt evidence.');
        }
    }

    private function assertStandardManualClaim(UserProviderAccount $account, array $context): void
    {
        app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, 'manual_kyc');
        app(NiumHkApprovedKycMethod::class)->assertManualInitiated($account);
        if (data_get($account->metadata, 'nium_independent_manual_kyc_reference') !== null) {
            throw new RuntimeException('An independent Manual KYC intent is already reserved; missing attempt evidence cannot authorize replay.');
        }
        if (NiumProviderAccountStateService::kycMetadataSnapshot($account) !== $context['expected_kyc_metadata']) {
            throw new RuntimeException('Nium KYC state changed before standard Manual submission; retrieve current state again.');
        }
        $profile = KycProfile::query()->where('user_id', $account->user_id)->lockForUpdate()->sole();
        $profile->relatedPersons()->lockForUpdate()->get();
        KycDocument::query()->where('kyc_profile_id', $profile->id)->lockForUpdate()->get();
        $current = $this->standardManualContext($account, $context['reference_id']);
        if ($current['payload'] !== $context['payload'] || $current['external_id'] !== $context['external_id']) {
            throw new RuntimeException('Standard Manual KYC identity or document evidence changed before submission.');
        }
        $this->assertStandardManualHistory($account);
        if ($context['controlled_continuation'] ?? false) {
            $this->assertContinuationIdentity($account, $context['controlled_continuation']);
            $submission = app(NiumHkApprovedKycMethod::class)->submission((int) $account->user_id, (int) $account->provider_id);
            $this->assertPostCustomerContinuationEvidence($account, $submission);
        }
    }

    private function assertStandardManualHistory(UserProviderAccount $account): void
    {
        if (data_get($account->metadata, 'nium_independent_manual_kyc_reference') !== null) {
            throw new RuntimeException('An independent Manual KYC intent is already reserved; missing attempt evidence cannot authorize replay.');
        }
        $attempts = data_get($account->metadata, 'nium_submit_kyc_attempts', []);
        if (! is_array($attempts) || ($attempts !== [] && array_is_list($attempts))) {
            throw new RuntimeException('Standard Manual KYC cannot resolve malformed submission history.');
        }
        $logs = ApiRequestLog::query()->with('niumExchangeEvidence')
            ->where('provider_id', $account->provider_id)->where('user_id', $account->user_id)
            ->where('operation', 'submit_kyc')->where('request_method', 'POST')->get();
        // Also inspect retained logs when the bounded projection no longer contains an attempt.
        $historicalBiometric = [];
        foreach ($logs as $log) {
            if (data_get($log->request_body, 'entityType') === 'individual_stakeholder') {
                continue; // Independent Stakeholder processing is unchanged.
            }
            $historicalBiometric[$log->id] = $this->completedBiometricSubmission($account, $log);
        }
        foreach ($attempts as $attempt) {
            if (is_array($attempt) && ($attempt['entity_type'] ?? null) === 'individual_stakeholder'
                && is_string($attempt['external_id'] ?? null) && $attempt['external_id'] !== '') {
                app(NiumHkSubmitKycService::class)->assertEntityWebhookIdentity($account, [
                    'customerHashId' => $account->external_customer_id, 'entityType' => 'individual_stakeholder',
                    'externalId' => $attempt['external_id'],
                ]);
                continue;
            }
            $historical = is_array($attempt) && is_int($attempt['submit_kyc_log_id'] ?? null)
                ? ($historicalBiometric[$attempt['submit_kyc_log_id']] ?? null) : null;
            if (! is_array($attempt) || ($attempt['entity_type'] ?? null) !== 'applicant'
                || ($attempt['kyc_mode'] ?? null) !== 'biometric_kyc'
                || ! in_array($attempt['state'] ?? null, ['accepted', 'rejected'], true)
                || $historical === null || $attempt['state'] !== $historical['state']
                || ($attempt['external_id'] ?? null) !== $historical['external_id']
                || ($historical['state'] === 'accepted'
                    && ($attempt['provider_reference_id'] ?? null) !== $historical['provider_reference_id'])) {
                throw new RuntimeException('Existing Applicant or unresolved submission history blocks a new standard Manual KYC attempt.');
            }
        }
    }

    /**
     * A finished HTTP exchange is historical only alongside a fresh eligible GET at claim time.
     * Acceptance alone is not completion of KYC. Missing/unknown transport evidence stays blocked.
     */
    private function completedBiometricSubmission(UserProviderAccount $account, ApiRequestLog $log): array
    {
        $evidence = $log->niumExchangeEvidence;
        $bodies = [];
        foreach (['request', 'response'] as $side) {
            $raw = $evidence?->getAttribute('raw_'.$side.'_body');
            $hash = $evidence?->getAttribute($side.'_body_sha256');
            if (! $evidence?->response_received || ! is_string($raw) || ! is_string($hash)
                || strlen($raw) !== $evidence->getAttribute($side.'_byte_length')
                || ! hash_equals($hash, hash('sha256', $raw))) {
                throw new RuntimeException('Retained Applicant submission evidence prevents unsafe standard Manual KYC replay.');
            }
            $bodies[$side] = json_decode($raw, true);
        }
        $request = $bodies['request'];
        $response = $bodies['response'];
        $path = (string) parse_url((string) $evidence->request_url, PHP_URL_PATH);
        // Production logs redact the customer path. The unique user/provider
        // account and owned entity identity below retain the binding.
        if ($evidence->request_method !== 'POST' || $evidence->request_url !== $log->request_url
            || (! str_ends_with(rtrim($path, '/'), '/customer/'.$account->external_customer_id.'/submitKyc')
                && ! str_ends_with(rtrim($path, '/'), '/customer/[REDACTED]/submitKyc'))
            || ! is_array($request) || ($request['region'] ?? null) !== 'HK'
            || ($request['entityType'] ?? null) !== 'applicant' || ($request['kycMode'] ?? null) !== 'biometric_kyc'
            || ! is_string($request['entityReferenceId'] ?? null) || $request['entityReferenceId'] === '') {
            throw new RuntimeException('Retained Applicant submission evidence prevents unsafe standard Manual KYC replay.');
        }
        $external = $response['externalId'] ?? null;
        // A rejected exchange may not return entity identity. Recover only from
        // the exact owned provider reference, never from another customer or mode.
        if (! is_string($external)) {
            $entities = collect((array) data_get($account->metadata, 'nium_entity_kyc_states', []))
                ->filter(fn ($entity) => is_array($entity) && ($entity['entity_type'] ?? null) === 'applicant'
                    && ($entity['provider_reference_id'] ?? null) === $request['entityReferenceId']);
            $external = $entities->count() === 1 ? ($entities->sole()['external_id'] ?? null) : null;
        }
        app(NiumHkSubmitKycService::class)->assertEntityWebhookIdentity($account, [
            'customerHashId' => $account->external_customer_id, 'entityType' => 'applicant', 'externalId' => $external,
        ]);
        if ((int) $log->response_status >= 400 && (int) $log->response_status < 500 && ! $log->is_success) {
            return ['state' => 'rejected', 'external_id' => $external];
        }
        if (! $log->is_success || (int) $log->response_status < 200 || (int) $log->response_status >= 300
            || ! is_array($response) || ($response['entityType'] ?? null) !== 'applicant'
            || ($response['kycMode'] ?? null) !== 'biometric_kyc'
            || ! in_array($response['kycStatus'] ?? null, ['initiated', 'submitted'], true)
            || ! is_string($response['referenceId'] ?? null) || $response['referenceId'] === '') {
            throw new RuntimeException('Retained Applicant submission evidence prevents unsafe standard Manual KYC replay.');
        }
        return ['state' => 'accepted', 'external_id' => $external, 'provider_reference_id' => $response['referenceId']];
    }

    public function submit(User $user, ?string $idempotencyKey = null): array
    {
        OwnerFirst::outside();
        $context = $this->context($user, $idempotencyKey);

        if (isset($context['continuation'])) {
            return $this->continuationAttempt($context['continuation']);
        }

        if (($context['file_state'] ?? null) === 'PROCESSING') {
            return $this->beginContinuation($context);
        }

        return $this->submitPreparedContext($context, $user);
    }

    private function submitPreparedContext(array $context, User $user): array
    {
        $existingAttempt = $this->claim($context);

        if ($existingAttempt !== null) {
            if (($context['kyc_mode'] ?? null) === 'manual_kyc'
                && isset($context['correction_id'])
                && ($existingAttempt['state'] ?? null) === 'accepted') {
                $this->recordComplianceReviewPending($context, $existingAttempt);
            }

            return $existingAttempt;
        }

        if (isset($context['recovered_applicant'])) {
            $applicant = $context['recovered_applicant'];

            return $this->finish(
                $context,
                'accepted',
                providerReference: $applicant['referenceId'] ?? null,
                kycStatus: $applicant['kycStatus'] ?? null,
                kycMode: $applicant['kycMode'] ?? null,
                entityType: 'applicant',
                externalId: $applicant['externalId'] ?? null,
                biometricUrl: $applicant['biometricUrl'],
            );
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
                user: $user,
                operation: 'submit_kyc',
                externalReference: $context['reference_id'],
            );
        } catch (ConnectionException|NiumEvidencePersistenceException) {
            return $this->finish($context, 'unknown');
        } catch (Throwable) {
            $log = $this->attemptLog($context);
            $state = $log !== null && (int) $log->response_status >= 400 && (int) $log->response_status < 500
                ? 'rejected'
                : 'unknown';

            return $this->finish($context, $state, $log?->response_status);
        }

        if (! $response->successful()) {
            return $this->finish(
                $context,
                $response->status() >= 400 && $response->status() < 500 ? 'rejected' : 'unknown',
                $response->status(),
            );
        }

        $body = $this->responseObject($response);
        $biometricUrl = ($context['standard_manual'] ?? false)
            ? null : ($body['biometricUrl'] ?? $body['redirectUrl'] ?? null);
        $biometricUrl = is_string($biometricUrl) && trim($biometricUrl) !== '' ? $biometricUrl : null;
        if ($biometricUrl === null && ($context['kyc_mode'] ?? 'biometric_kyc') === 'biometric_kyc') {
            $biometricUrl = $this->biometricUrlResolver->resolve(
                $context['account'],
                $context['external_id'],
                $context['entity_reference_id'],
            );
        }
        $state = $this->validResponse($body, $context) ? 'accepted' : 'response_review';

        $attempt = $this->finish(
            $context,
            $state,
            $response->status(),
            $body['referenceId'] ?? null,
            $body['kycStatus'] ?? null,
            $body['kycMode'] ?? null,
            $body['entityType'] ?? null,
            $body['externalId'] ?? null,
            $biometricUrl,
        );
        if (($context['kyc_mode'] ?? null) === 'manual_kyc' && $state === 'accepted' && isset($context['correction_id'])) {
            $this->recordComplianceReviewPending($context, $attempt);
        }

        return $attempt;
    }

    private function context(User $user, ?string $idempotencyKey, ?int $activeContinuationId = null): array
    {
        $accounts = UserProviderAccount::query()
            ->with(['provider', 'user.kycProfile.relatedPersons'])
            ->where('user_id', $user->id)
            ->whereHas('provider', fn ($query) => $query->whereRaw('LOWER(code) = ?', ['nium']))
            ->whereNotNull('external_customer_id')
            ->get();

        if ($accounts->count() !== 1) {
            throw new RuntimeException('The customer does not have exactly one existing Nium customer account.');
        }

        $account = $accounts->sole();
        $profile = $account->user?->kycProfile;
        if (! $profile instanceof KycProfile
            || ! in_array(strtolower((string) $profile->status), ['approved', 'verified'], true)
            || $profile->applicant_type !== 'business'
            || strtoupper((string) Arr::get((array) $profile->metadata, 'nium_region')) !== 'HK'
            || strtolower((string) Arr::get((array) $profile->metadata, 'nium_kyc_type')) !== 'full'
            || $account->customer_id_verified_at === null
            || $account->reconciliation_status !== 'reconciled'
            || $account->security_conflict_at !== null
            || filled($account->security_conflict_reason)) {
            throw new RuntimeException('The existing Nium customer is not eligible for manual HK Submit KYC.');
        }

        $correction = $profile->corrections()->latest('id')->first();
        if ($correction !== null && in_array($correction->status, [
            'manual_kyc_evidence_approved', 'manual_kyc_compliance_review',
        ], true)) {
            return $this->manualComplianceContext($account, $profile, $correction, $idempotencyKey, $activeContinuationId);
        }
        if ($correction !== null && $correction->status === 'submitted' && $this->hasUnappliedChanges($correction)) {
            throw new RuntimeException(
                'The submitted applicant correction is not applied to the verified Nium customer; review and synchronize it before manual Submit KYC.',
            );
        }
        if ($correction !== null && in_array($correction->status, [
            'approved', 'syncing', 'verification_pending', 'sync_failed', 'unknown',
        ], true)) {
            throw new RuntimeException('The approved applicant correction must be verified as synced before manual Submit KYC.');
        }

        $person = $this->corporateApplicant($profile);
        $entityStates = collect((array) Arr::get((array) $account->metadata, 'nium_entity_kyc_states', []));
        $entities = $entityStates
            ->filter(fn (mixed $entity): bool => is_array($entity)
                && ($entity['entity_type'] ?? null) === 'applicant'
                && in_array($entity['kyc_status'] ?? null, ['kyc_required', 'retry'], true)
                && ($entity['kyc_mode'] ?? null) === 'biometric_kyc'
                && filled($entity['external_id'] ?? null)
                && filled($entity['provider_reference_id'] ?? null))
            ->values();

        if ($entities->count() > 1) {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        if ($entities->isEmpty()) {
            $retryContext = $this->retryEvidenceContext($account, $profile, $person, $idempotencyKey);
            if ($retryContext !== null) {
                return $retryContext;
            }

            // Recovery performs a provider GET. Validate first and retain this revision so
            // a concurrent reapproval cannot authorize work started under an older approval.
            $revision = app(\App\Services\Compliance\ComplianceEvidenceService::class)
                ->approvalRevision($account->user, $account->provider);

            return [...$this->recoveredContext($account, $person, $entityStates, $idempotencyKey),
                'approval_revision' => $revision];
        }

        $entity = $entities->sole();
        $externalId = trim((string) $entity['external_id']);
        $entityReferenceId = trim((string) $entity['provider_reference_id']);
        if (preg_match('/^origin-wallet-(?:person|applicant)-(\d+)$/', $externalId, $matches) !== 1) {
            throw new RuntimeException('No verified Nium applicant entity is available for manual Submit KYC.');
        }

        $people = $profile->relatedPersons->where('id', (int) $matches[1])->values();
        if ($people->count() !== 1) {
            throw new RuntimeException('The Nium applicant entity does not match the approved KYC profile.');
        }

        $resolvedPerson = $people->sole();
        if (! $resolvedPerson->is($person)) {
            throw new RuntimeException('The selected Nium entity is not the approved corporate applicant.');
        }

        $referenceId = $this->manualReferenceId($user, $idempotencyKey);

        return [
            'account' => $account,
            'entity_type' => 'applicant',
            'external_id' => $externalId,
            'reference_id' => $referenceId,
            'entity_reference_id' => $entityReferenceId,
            'payload' => $this->payloadFactory->build($resolvedPerson, 'applicant', $entityReferenceId),
            'kyc_mode' => 'biometric_kyc',
        ];
    }

    private function recoveredContext(
        UserProviderAccount $account,
        KycRelatedPerson $person,
        Collection $entityStates,
        ?string $idempotencyKey,
    ): array {
        $localApplicants = $entityStates
            ->filter(fn (mixed $entity): bool => is_array($entity)
                && ($entity['entity_type'] ?? null) === 'applicant'
                && filled($entity['external_id'] ?? null))
            ->values();
        if ($localApplicants->count() > 1) {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }
        $localApplicant = $localApplicants->count() === 1 ? $localApplicants->sole() : null;
        $externalId = is_array($localApplicant)
            ? trim((string) $localApplicant['external_id'])
            : 'origin-wallet-applicant-'.$person->id;
        $providerReferenceId = is_array($localApplicant)
            && filled($localApplicant['provider_reference_id'] ?? null)
                ? trim((string) $localApplicant['provider_reference_id'])
                : null;
        $applicant = $this->biometricUrlResolver->resolveApplicant(
            $account,
            $externalId,
            $providerReferenceId,
        );
        $biometricUrl = $applicant['biometricUrl'] ?? null;
        $kycStatus = strtolower((string) ($applicant['kycStatus'] ?? ''));

        if (! is_array($applicant)
            || ! in_array($kycStatus, ['kyc_required', 'retry', 'initiated'], true)
            || strtolower((string) ($applicant['entityType'] ?? '')) !== 'applicant'
            || strtolower((string) ($applicant['kycMode'] ?? '')) !== 'biometric_kyc'
            || ($kycStatus === 'initiated' && (! is_string($biometricUrl) || trim($biometricUrl) === ''))) {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        $remoteReferenceId = trim((string) ($applicant['referenceId'] ?? ''));
        if ($remoteReferenceId === '') {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        $context = [
            'account' => $account,
            'entity_type' => 'applicant',
            'external_id' => $externalId,
            'reference_id' => $this->manualReferenceId($account->user, $idempotencyKey),
            'entity_reference_id' => $remoteReferenceId,
            'kyc_mode' => 'biometric_kyc',
        ];

        if ($kycStatus === 'initiated') {
            $context['recovered_applicant'] = $applicant;

            return $context;
        }

        $context['payload'] = $this->payloadFactory->build($person, 'applicant', $remoteReferenceId);

        return $context;
    }

    private function retryEvidenceContext(
        UserProviderAccount $account,
        KycProfile $profile,
        KycRelatedPerson $person,
        ?string $idempotencyKey,
    ): ?array {
        $event = WebhookEvent::query()
            ->where('provider_id', $account->provider_id)
            ->where('event_type', 'CUSTOMER_ENTITY_KYC_STATUS')
            ->where('external_resource_id', $account->external_customer_id)
            ->where('processing_status', 'processed')
            ->whereNotNull('processed_at')
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->first();
        $payload = (array) ($event?->payload ?? []);

        if (($payload['kycStatus'] ?? null) !== 'retry') {
            return null;
        }

        $externalId = trim((string) ($payload['externalId'] ?? ''));
        $providerReferenceId = trim((string) ($payload['referenceId'] ?? ''));
        if (($payload['entityType'] ?? null) !== 'applicant'
            || ($payload['kycMode'] ?? null) !== 'biometric_kyc'
            || $externalId === ''
            || $providerReferenceId === '') {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        $resolvedPerson = $this->personForExternalId($profile, $externalId);
        if (! $resolvedPerson->is($person)) {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        $matchingAttempts = collect((array) Arr::get((array) $account->metadata, 'nium_submit_kyc_attempts', []))
            ->filter(fn (mixed $attempt): bool => is_array($attempt)
                && ($attempt['state'] ?? null) === 'accepted'
                && ($attempt['entity_type'] ?? null) === 'applicant'
                && ($attempt['kyc_mode'] ?? null) === 'biometric_kyc'
                && ($attempt['entity_kyc_status'] ?? null) === 'retry'
                && hash_equals($externalId, trim((string) ($attempt['external_id'] ?? '')))
                && hash_equals($providerReferenceId, trim((string) ($attempt['provider_reference_id'] ?? ''))))
            ->values();

        if ($matchingAttempts->isEmpty()) {
            throw new RuntimeException('No unique eligible Nium applicant entity is available for manual Submit KYC.');
        }

        return [
            'account' => $account,
            'entity_type' => 'applicant',
            'external_id' => $externalId,
            'reference_id' => $this->manualReferenceId($account->user, $idempotencyKey),
            'entity_reference_id' => $providerReferenceId,
            'payload' => $this->payloadFactory->build($resolvedPerson, 'applicant', $providerReferenceId),
            'kyc_mode' => 'biometric_kyc',
        ];
    }

    private function manualComplianceContext(
        UserProviderAccount $account,
        KycProfile $profile,
        KycProfileCorrection $correction,
        ?string $idempotencyKey,
        ?int $activeContinuationId = null,
    ): array {
        $person = $this->corporateApplicant($profile);
        $customerHashId = trim((string) $correction->customer_hash_id);
        $externalId = trim((string) $correction->applicant_external_id);
        $referenceId = trim((string) $correction->applicant_reference_id);
        if ((int) $correction->user_provider_account_id !== (int) $account->id
            || (int) $correction->applicant_related_person_id !== (int) $person->id
            || $customerHashId === '' || ! hash_equals($customerHashId, (string) $account->external_customer_id)
            || ! hash_equals((string) $correction->customer_hash_fingerprint, hash('sha256', $customerHashId))
            || $externalId === '' || ! hash_equals((string) $correction->applicant_external_fingerprint, hash('sha256', $externalId))
            || $referenceId === '' || ! hash_equals((string) $correction->applicant_reference_fingerprint, hash('sha256', $referenceId))) {
            throw new RuntimeException('The manual KYC correction no longer matches the verified Nium customer and applicant bindings.');
        }

        $states = collect((array) Arr::get((array) $account->metadata, 'nium_entity_kyc_states', []))
            ->filter(fn (mixed $state): bool => is_array($state)
                && ($state['entity_type'] ?? null) === 'applicant'
                && hash_equals($externalId, trim((string) ($state['external_id'] ?? '')))
                && hash_equals($referenceId, trim((string) ($state['provider_reference_id'] ?? '')))
                && in_array($state['kyc_status'] ?? null, ['kyc_required', 'retry'], true));
        if ($states->count() > 1
            || ($states->isEmpty() && ! $this->hasVerifiedManualCorrectionRetryEvidence(
                $account,
                $customerHashId,
                $externalId,
                $referenceId,
            ))) {
            throw new RuntimeException('No unique eligible Nium applicant entity matches the reviewed manual KYC correction.');
        }

        $document = $this->manualPassportDocument($person, $correction);

        $residenceCountry = strtoupper(trim((string) $person->residence_country_code));
        if (preg_match('/^[A-Z]{2}$/', $residenceCountry) !== 1) {
            throw new RuntimeException('The correction-bound applicant has no unambiguous verified residence country.');
        }
        foreach ([(array) $correction->before_snapshot, (array) $correction->proposed_values] as $correctionValues) {
            if (array_key_exists('residence_country_code', $correctionValues)
                && strtoupper(trim((string) $correctionValues['residence_country_code'])) !== $residenceCountry) {
                throw new RuntimeException('The correction residence evidence contradicts the verified applicant residence.');
            }
        }
        $isResident = $residenceCountry === 'HK';
        $addressDocument = $this->manualProofOfAddressDocument($person, $correction);
        $authorization = $this->resubmissions->pendingFor($account, $correction);

        $continuation = NiumManualKycContinuation::query()
            ->where('kyc_profile_correction_id', $correction->id)
            ->first();
        if ($continuation !== null && (int) $continuation->id !== $activeContinuationId) {
            return ['continuation' => $continuation];
        }

        if ($activeContinuationId !== null) {
            $expectedContinuation = $continuation;
            $persistedFileId = trim((string) data_get($document->metadata, 'nium_file_id'));
            $persistedAddressFileId = $addressDocument === null
                ? null
                : trim((string) data_get($addressDocument->metadata, 'nium_file_id'));
            if (! $expectedContinuation instanceof NiumManualKycContinuation
                || ! Str::isUuid($persistedFileId)
                || ! hash_equals($expectedContinuation->file_id_fingerprint, hash('sha256', $persistedFileId))
                || (int) ($expectedContinuation->proof_of_address_document_id ?? 0) !== (int) ($addressDocument?->id ?? 0)
                || ($addressDocument !== null && (! Str::isUuid($persistedAddressFileId)
                    || ! hash_equals((string) $expectedContinuation->proof_of_address_file_id_fingerprint, hash('sha256', $persistedAddressFileId))))) {
                throw new RuntimeException('The persisted Nium File ID no longer matches the continuation binding.');
            }
        }

        if ($authorization instanceof NiumManualKycResubmissionAuthorization) {
            $this->assertResubmissionEvidence(
                $authorization,
                $correction,
                $document,
                trim((string) data_get($document->metadata, 'nium_file_id')),
                $addressDocument,
                $addressDocument === null ? null : trim((string) data_get($addressDocument->metadata, 'nium_file_id')),
                $residenceCountry,
            );
        }

        $fileState = $this->documentPreparation->prepareManualCorrectionDocument($document, $account->user);
        $addressFileState = $addressDocument === null
            ? null
            : $this->documentPreparation->prepareManualCorrectionDocument($addressDocument, $account->user);
        $fileId = trim((string) data_get($document->fresh()->metadata, 'nium_file_id'));
        if (! Str::isUuid($fileId)) {
            throw new RuntimeException('The reviewed passport does not have a valid persisted Nium File ID.');
        }
        $addressFileId = $addressDocument === null
            ? null
            : trim((string) data_get($addressDocument->fresh()->metadata, 'nium_file_id'));
        if ($addressDocument !== null && ! Str::isUuid($addressFileId)) {
            throw new RuntimeException('The approved proof of address does not have a valid persisted Nium File ID.');
        }
        if ($authorization instanceof NiumManualKycResubmissionAuthorization && $addressFileId !== null) {
            $this->bindPreparedAddressFileId($authorization, $addressDocument, $addressFileId);
            $authorization->refresh();
            $this->assertResubmissionEvidence(
                $authorization,
                $correction,
                $document->fresh(),
                $fileId,
                $addressDocument?->fresh(),
                $addressFileId,
                $residenceCountry,
            );
        }
        $context = [
            'account' => $account,
            'entity_type' => 'applicant',
            'external_id' => $externalId,
            'reference_id' => $authorization?->attempt_reference
                ?? 'origin-wallet-manual-correction-'.substr(hash('sha256', $account->user_id.'|'.$correction->id.'|'.$correction->correction_version), 0, 32),
            'entity_reference_id' => $referenceId,
            'kyc_mode' => 'manual_kyc',
            'correction_id' => $correction->id,
            'correction_version' => $correction->correction_version,
            'document_id' => $document->id,
            'file_id' => $fileId,
            'proof_of_address_document_id' => $addressDocument?->id,
            'proof_of_address_file_id' => $addressFileId,
            'file_state' => in_array('PROCESSING', [$fileState, $addressFileState], true) ? 'PROCESSING' : 'AVAILABLE',
            'is_resident' => $isResident,
            'resubmission_authorization_id' => $authorization?->id,
        ];

        if ($context['file_state'] === 'AVAILABLE') {
            $proofOfAddress = $addressFileId === null ? null : [
                'type' => 'proof_of_address',
                'fileIds' => [$addressFileId],
            ];
            $context['payload'] = $this->payloadFactory->buildApplicantManual(
                $document->fresh(),
                $referenceId,
                $isResident,
                $proofOfAddress,
            );
        }

        return $context;
    }

    public function continueManualKyc(int $continuationId): ?int
    {
        OwnerFirst::outside();
        $claimToken = (string) Str::uuid();
        $continuation = DB::transaction(function () use ($continuationId, $claimToken): ?NiumManualKycContinuation {
            $row = NiumManualKycContinuation::query()->whereKey($continuationId)->lockForUpdate()->first();
            if ($row === null || in_array($row->state, [
                NiumManualKycContinuation::ACCEPTED,
                NiumManualKycContinuation::COMPLIANCE_REVIEW,
                NiumManualKycContinuation::HOLD,
                NiumManualKycContinuation::UNKNOWN,
            ], true)) {
                return null;
            }
            if ($row->state === NiumManualKycContinuation::SUBMITTING) {
                if ($row->submit_claim_expires_at === null) {
                    $this->holdLocked($row, NiumManualKycContinuation::UNKNOWN, 'submit_claim_invalid', 'The Submit KYC claim has no expiry and requires manual reconciliation.');

                    return null;
                }
                if ($row->submit_claim_expires_at->isPast()) {
                    $this->holdLocked($row, NiumManualKycContinuation::UNKNOWN, 'submit_claim_expired', 'The Submit KYC worker did not persist a trusted outcome before its durable claim expired.');

                    return null;
                }

                return $row;
            }
            if ($row->deadline_at->isPast()
                || $row->poll_attempts >= max(1, (int) config('services.nium.manual_kyc_continuation_max_attempts', 20))) {
                $this->holdLocked($row, NiumManualKycContinuation::HOLD, 'file_processing_deadline', 'The Nium File API did not report AVAILABLE within the bounded polling window.');
                return null;
            }
            if ($row->claimed_at !== null) {
                $claimTtl = max(60, (int) config('services.nium.timeout', 30) + 120);
                if ($row->claimed_at->lte(now()->subSeconds($claimTtl))) {
                    $this->holdLocked($row, NiumManualKycContinuation::HOLD, 'stale_claim', 'A continuation claim outlived the provider request safety window.');

                    return null;
                }

                return $row;
            }

            $row->forceFill([
                'claim_token' => $claimToken,
                'claimed_at' => now(),
                'poll_attempts' => $row->poll_attempts + 1,
                'next_attempt_at' => null,
            ])->save();

            return $row->fresh();
        }, 3);

        if ($continuation === null) {
            return null;
        }
        if (! hash_equals((string) $continuation->claim_token, $claimToken)) {
            return $continuation->state === NiumManualKycContinuation::SUBMITTING
                ? $this->activeSubmitClaimDelay($continuation)
                : $this->retryDelay((int) $continuation->poll_attempts);
        }

        try {
            $account = UserProviderAccount::query()->findOrFail($continuation->user_provider_account_id);
            $user = User::query()->findOrFail($account->user_id);
            $context = $this->context($user, null, $continuation->id);
            $correction = KycProfileCorrection::query()->findOrFail($continuation->kyc_profile_correction_id);

            if ((int) ($context['correction_id'] ?? 0) !== (int) $continuation->kyc_profile_correction_id
                || (int) ($context['correction_version'] ?? 0) !== (int) $continuation->correction_version
                || (int) ($context['document_id'] ?? 0) !== (int) $continuation->kyc_document_id
                || (int) ($context['resubmission_authorization_id'] ?? 0) !== (int) ($continuation->resubmission_authorization_id ?? 0)
                || (int) ($context['proof_of_address_document_id'] ?? 0) !== (int) ($continuation->proof_of_address_document_id ?? 0)
                || (int) ($context['account']->id ?? 0) !== (int) $continuation->user_provider_account_id
                || $correction->status !== 'manual_kyc_evidence_approved'
                || ! hash_equals($continuation->file_id_fingerprint, hash('sha256', (string) ($context['file_id'] ?? '')))
                || (($context['proof_of_address_file_id'] ?? null) !== null
                    && ! hash_equals((string) $continuation->proof_of_address_file_id_fingerprint, hash('sha256', $context['proof_of_address_file_id'])))) {
                throw new RuntimeException('The continuation evidence no longer matches its durable correction binding.');
            }
        } catch (Throwable $exception) {
            $this->holdClaim($continuationId, $claimToken, NiumManualKycContinuation::HOLD, 'evidence_invalid', $exception->getMessage());

            return null;
        }

        if (($context['file_state'] ?? null) === 'PROCESSING') {
            $delay = $this->retryDelay((int) $continuation->poll_attempts);
            $rescheduled = DB::transaction(function () use ($continuationId, $claimToken, $delay): bool {
                $row = NiumManualKycContinuation::query()->whereKey($continuationId)->lockForUpdate()->firstOrFail();
                if (! hash_equals((string) $row->claim_token, $claimToken)) {
                    return false;
                }

                $nextAttemptAt = now()->addSeconds($delay);
                $maxAttempts = max(1, (int) config('services.nium.manual_kyc_continuation_max_attempts', 20));
                if ($row->poll_attempts >= $maxAttempts || $nextAttemptAt->greaterThan($row->deadline_at)) {
                    $this->holdLocked($row, NiumManualKycContinuation::HOLD, 'file_processing_deadline', 'The Nium File API did not report AVAILABLE within the bounded polling window.');

                    return false;
                }

                $row->forceFill([
                    'claim_token' => null,
                    'claimed_at' => null,
                    'next_attempt_at' => $nextAttemptAt,
                ])->save();

                return true;
            }, 3);

            return $rescheduled ? $delay : null;
        }

        if (! $this->queueTimingIsSafe()) {
            $this->holdClaim(
                $continuationId,
                $claimToken,
                NiumManualKycContinuation::HOLD,
                'queue_timing_unsafe',
                'Queue retry_after, worker timeout and Nium HTTP timeout are not safely ordered for Submit KYC.',
            );

            return null;
        }

        $submitClaimExpiresAt = now()->addSeconds($this->submitClaimTtl());
        $maySubmit = DB::transaction(function () use ($continuationId, $claimToken, $submitClaimExpiresAt): bool {
            $row = NiumManualKycContinuation::query()->whereKey($continuationId)->lockForUpdate()->firstOrFail();
            if (! hash_equals((string) $row->claim_token, $claimToken)
                || $row->state !== NiumManualKycContinuation::FILE_PROCESSING) {
                return false;
            }
            $row->forceFill([
                'state' => NiumManualKycContinuation::SUBMITTING,
                'submit_started_at' => now(),
                'submit_claim_expires_at' => $submitClaimExpiresAt,
            ])->save();

            return true;
        }, 3);

        if (! $maySubmit) {
            return null;
        }

        try {
            ContinueNiumHkManualKycJob::dispatch($continuationId)
                ->delay($submitClaimExpiresAt)
                ->afterCommit();
        } catch (Throwable $exception) {
            $this->holdClaim(
                $continuationId,
                $claimToken,
                NiumManualKycContinuation::HOLD,
                'submit_watchdog_dispatch_failed',
                $exception->getMessage(),
            );

            return null;
        }

        $attempt = $this->submitPreparedContext($context, $user);
        $attemptState = (string) ($attempt['state'] ?? 'unknown');
        $terminalState = $attemptState === 'accepted'
            ? NiumManualKycContinuation::COMPLIANCE_REVIEW
            : ($attemptState === 'rejected' ? NiumManualKycContinuation::HOLD : NiumManualKycContinuation::UNKNOWN);
        $this->holdClaim(
            $continuationId,
            $claimToken,
            $terminalState,
            $attemptState === 'accepted' ? null : 'submit_'.$attemptState,
            $attemptState === 'accepted' ? null : 'Nium Submit KYC requires manual reconciliation and will not be reposted.',
        );

        return null;
    }

    public function holdFailedContinuation(int $continuationId, string $code, string $message): void
    {
        DB::transaction(function () use ($continuationId, $code, $message): void {
            $row = NiumManualKycContinuation::query()->whereKey($continuationId)->lockForUpdate()->first();
            if ($row === null || in_array($row->state, [
                NiumManualKycContinuation::COMPLIANCE_REVIEW,
                NiumManualKycContinuation::ACCEPTED,
                NiumManualKycContinuation::HOLD,
                NiumManualKycContinuation::UNKNOWN,
            ], true)) {
                return;
            }
            if ($row->state === NiumManualKycContinuation::SUBMITTING
                && $row->submit_claim_expires_at !== null
                && $row->submit_claim_expires_at->isFuture()) {
                return;
            }
            $state = $row->state === NiumManualKycContinuation::SUBMITTING
                ? NiumManualKycContinuation::UNKNOWN
                : NiumManualKycContinuation::HOLD;
            $this->holdLocked($row, $state, $code, $message);
        }, 3);
    }

    private function beginContinuation(array $context): array
    {
        $continuation = DB::transaction(function () use ($context): NiumManualKycContinuation {
            $correction = KycProfileCorrection::query()->whereKey($context['correction_id'])->lockForUpdate()->firstOrFail();
            if ((int) $correction->correction_version !== (int) $context['correction_version']
                || $correction->status !== 'manual_kyc_evidence_approved') {
                throw new RuntimeException('The approved manual KYC correction changed before continuation was persisted.');
            }
            $this->consumeAuthorizationLocked($context);

            return NiumManualKycContinuation::query()->firstOrCreate(
                ['kyc_profile_correction_id' => $correction->id],
                [
                    'resubmission_authorization_id' => $context['resubmission_authorization_id'] ?? null,
                    'kyc_document_id' => $context['document_id'],
                    'proof_of_address_document_id' => $context['proof_of_address_document_id'],
                    'user_provider_account_id' => $context['account']->id,
                    'correction_version' => $context['correction_version'],
                    'file_id_fingerprint' => hash('sha256', $context['file_id']),
                    'proof_of_address_file_id_fingerprint' => isset($context['proof_of_address_file_id'])
                        ? hash('sha256', $context['proof_of_address_file_id'])
                        : null,
                    'state' => NiumManualKycContinuation::FILE_PROCESSING,
                    'next_attempt_at' => now()->addSeconds($this->retryDelay(0)),
                    'deadline_at' => now()->addMinutes(max(1, (int) config('services.nium.manual_kyc_continuation_deadline_minutes', 60))),
                ],
            );
        }, 3);

        if ($continuation->wasRecentlyCreated) {
            ContinueNiumHkManualKycJob::dispatch($continuation->id)
                ->delay($continuation->next_attempt_at)
                ->afterCommit();
        }

        return $this->continuationAttempt($continuation);
    }

    private function continuationAttempt(NiumManualKycContinuation $continuation): array
    {
        return [
            'state' => strtolower($continuation->state),
            'continuation_state' => $continuation->state,
            'kyc_mode' => 'manual_kyc',
            'kyc_profile_correction_id' => $continuation->kyc_profile_correction_id,
            'poll_attempts' => $continuation->poll_attempts,
            'next_attempt_at' => $continuation->next_attempt_at?->toISOString(),
            'deadline_at' => $continuation->deadline_at?->toISOString(),
            'hold_code' => $continuation->hold_code,
            'submit_claim_expires_at' => $continuation->submit_claim_expires_at?->toISOString(),
        ];
    }

    private function holdClaim(int $id, string $claimToken, string $state, ?string $code, ?string $message): void
    {
        DB::transaction(function () use ($id, $claimToken, $state, $code, $message): void {
            $row = NiumManualKycContinuation::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (hash_equals((string) $row->claim_token, $claimToken)) {
                $this->holdLocked($row, $state, $code, $message);
            }
        }, 3);
    }

    private function holdLocked(NiumManualKycContinuation $row, string $state, ?string $code, ?string $message): void
    {
        $row->forceFill([
            'state' => $state,
            'claim_token' => null,
            'claimed_at' => null,
            'next_attempt_at' => null,
            'completed_at' => now(),
            'submit_claim_expires_at' => null,
            'hold_code' => $code,
            'hold_message' => $message === null ? null : Str::limit($message, 2000, ''),
        ])->save();

        if ($row->resubmission_authorization_id !== null) {
            $authorization = NiumManualKycResubmissionAuthorization::query()
                ->whereKey($row->resubmission_authorization_id)->lockForUpdate()->first();
            if ($authorization !== null && $authorization->state !== NiumManualKycResubmissionAuthorization::TERMINAL) {
                if ($state === NiumManualKycContinuation::UNKNOWN) {
                    $authorization->forceFill([
                        'state' => NiumManualKycResubmissionAuthorization::TERMINAL,
                        'outcome_state' => 'unknown',
                        'terminal_at' => now(),
                    ])->save();
                } elseif ($code === 'evidence_invalid') {
                    $authorization->forceFill([
                        'state' => NiumManualKycResubmissionAuthorization::INVALIDATED,
                        'invalidation_code' => 'evidence_changed',
                        'invalidated_at' => now(),
                    ])->save();
                }
            }
        }
    }

    private function retryDelay(int $attempt): int
    {
        $base = max(5, (int) config('services.nium.manual_kyc_continuation_delay_seconds', 30));
        $maximum = max($base, (int) config('services.nium.manual_kyc_continuation_max_delay_seconds', 300));

        return min($maximum, $base * (2 ** min(4, max(0, $attempt))));
    }

    private function submitClaimTtl(): int
    {
        $retryAfter = (int) config('queue.connections.database.retry_after', 90);

        return max(
            120,
            $retryAfter + ContinueNiumHkManualKycJob::MAX_RUNTIME_SECONDS,
            (int) config('services.nium.manual_kyc_submit_claim_ttl_seconds', 300),
        );
    }

    private function activeSubmitClaimDelay(NiumManualKycContinuation $continuation): int
    {
        if ($continuation->submit_claim_expires_at === null) {
            return 5;
        }

        return max(5, now()->diffInSeconds($continuation->submit_claim_expires_at, false) + 1);
    }

    private function queueTimingIsSafe(): bool
    {
        $httpTimeout = max(1, (int) config('services.nium.timeout', 30));
        $retryAfter = (int) config('queue.connections.database.retry_after', 90);

        return config('queue.default') === 'database'
            && ContinueNiumHkManualKycJob::MAX_RUNTIME_SECONDS >= $httpTimeout + 15
            && $retryAfter >= ContinueNiumHkManualKycJob::MAX_RUNTIME_SECONDS + 15;
    }

    private function hasVerifiedManualCorrectionRetryEvidence(
        UserProviderAccount $account,
        string $customerHashId,
        string $externalId,
        string $referenceId,
    ): bool {
        $events = WebhookEvent::query()
            ->where('provider_id', $account->provider_id)
            ->where('event_type', 'CUSTOMER_ENTITY_KYC_STATUS')
            ->where('external_resource_id', $customerHashId)
            ->where('processing_status', 'processed')
            ->whereNotNull('processed_at')
            ->orderBy('processed_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (WebhookEvent $event): bool => ($event->payload['customerHashId'] ?? null) === $customerHashId
                && ($event->payload['entityType'] ?? null) === 'applicant')
            ->values();

        $retryApplicants = $events
            ->filter(fn (WebhookEvent $event): bool => ($event->payload['kycStatus'] ?? null) === 'retry'
                && ($event->payload['kycMode'] ?? null) === 'biometric_kyc')
            ->map(fn (WebhookEvent $event): string => trim((string) ($event->payload['externalId'] ?? ''))
                .'|'.trim((string) ($event->payload['referenceId'] ?? '')))
            ->filter(fn (string $identity): bool => $identity !== '|')
            ->unique()
            ->values();
        if ($retryApplicants->count() !== 1
            || ! hash_equals($externalId.'|'.$referenceId, $retryApplicants->sole())) {
            return false;
        }

        $applicantEvents = $events->filter(fn (WebhookEvent $event): bool =>
            hash_equals($externalId, trim((string) ($event->payload['externalId'] ?? '')))
            && hash_equals($referenceId, trim((string) ($event->payload['referenceId'] ?? '')))
        )->values();
        if ($applicantEvents->isEmpty()
            || ($applicantEvents->last()->payload['kycStatus'] ?? null) !== 'retry'
            || ($applicantEvents->last()->payload['kycMode'] ?? null) !== 'biometric_kyc') {
            return false;
        }
        $retryEvents = $applicantEvents->filter(fn (WebhookEvent $event): bool =>
            ($event->payload['kycStatus'] ?? null) === 'retry'
            && ($event->payload['kycMode'] ?? null) === 'biometric_kyc'
        )->values();
        if ($retryEvents->count() !== 1) {
            return false;
        }
        $retryEvent = $retryEvents->sole();

        $attempts = collect((array) Arr::get((array) $account->metadata, 'nium_submit_kyc_attempts', []))
            ->filter(fn (mixed $attempt): bool => is_array($attempt)
                && ($attempt['state'] ?? null) === 'accepted'
                && (int) ($attempt['provider_http_status'] ?? 0) === 200
                && ($attempt['entity_type'] ?? null) === 'applicant'
                && ($attempt['kyc_mode'] ?? null) === 'biometric_kyc'
                && ($attempt['entity_kyc_status'] ?? null) === 'retry'
                && hash_equals($externalId, trim((string) ($attempt['external_id'] ?? '')))
                && hash_equals($referenceId, trim((string) ($attempt['provider_reference_id'] ?? ''))))
            ->values();
        if ($attempts->count() !== 1) {
            return false;
        }

        $attempt = $attempts->sole();
        if (! is_string($attempt['webhook_processed_at'] ?? null)
            || ! is_string($attempt['entity_status_updated_at'] ?? null)) {
            return false;
        }

        try {
            $attemptWebhookProcessedAt = CarbonImmutable::parse($attempt['webhook_processed_at']);
            $entityStatusUpdatedAt = CarbonImmutable::parse($attempt['entity_status_updated_at']);
        } catch (Throwable) {
            return false;
        }

        if ($entityStatusUpdatedAt->lessThan($attemptWebhookProcessedAt)
            || $retryEvent->processed_at->lessThan($entityStatusUpdatedAt)
            || $retryEvent->processed_at->diffInMinutes($entityStatusUpdatedAt) > 5) {
            return false;
        }

        $precedingEvents = $applicantEvents->filter(fn (WebhookEvent $event): bool =>
            $event->id !== $retryEvent->id
            && $event->processed_at->lessThan($retryEvent->processed_at)
        );
        if ($precedingEvents->contains(fn (WebhookEvent $event): bool =>
            $event->processed_at->lessThan($attemptWebhookProcessedAt)
                ? false
                : $event->processed_at->greaterThan($entityStatusUpdatedAt)
        )) {
            return false;
        }

        if (array_key_exists('webhook_id', $attempt)) {
            $originWebhookId = filter_var($attempt['webhook_id'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($originWebhookId === false) {
                return false;
            }

            $originEvent = $applicantEvents->firstWhere('id', $originWebhookId);
            if (! $originEvent instanceof WebhookEvent
                || ! $attemptWebhookProcessedAt->equalTo($originEvent->processed_at)
                || ($originEvent->payload['kycMode'] ?? null) !== 'biometric_kyc'
                || ! in_array($originEvent->payload['kycStatus'] ?? null, ['kyc_required', 'submitted', 'retry'], true)) {
                return false;
            }
        }

        return true;
    }

    private function personForExternalId(KycProfile $profile, string $externalId): KycRelatedPerson
    {
        if (preg_match('/^origin-wallet-(?:person|applicant)-(\d+)$/', $externalId, $matches) !== 1) {
            throw new RuntimeException('No verified Nium applicant entity is available for manual Submit KYC.');
        }

        $people = $profile->relatedPersons->where('id', (int) $matches[1])->values();

        return $people->count() === 1
            ? $people->sole()
            : throw new RuntimeException('The Nium applicant entity does not match the approved KYC profile.');
    }

    private function corporateApplicant(KycProfile $profile): KycRelatedPerson
    {
        $applicant = $profile->relatedPersons->first(fn (KycRelatedPerson $person): bool => strtolower((string) $person->relationship_type) === 'applicant'
            && $person->ownership_percentage !== null
            && (float) $person->ownership_percentage > 0);
        $applicant ??= $profile->relatedPersons->first(fn (KycRelatedPerson $person): bool => strtolower((string) $person->relationship_type) === 'beneficial_owner'
            && $person->ownership_percentage !== null
            && (float) $person->ownership_percentage > 0);

        return $applicant ?? throw new RuntimeException('The approved corporate applicant cannot be resolved.');
    }

    private function manualProofOfAddressDocument(
        KycRelatedPerson $person,
        KycProfileCorrection $correction,
    ): ?KycDocument {
        $requested = collect((array) $correction->requested_document_types)
            ->contains(fn (mixed $type): bool => strtolower(trim((string) $type)) === 'proof_of_address');
        $rawAddressEvidence = $person->documents()->get()->filter(fn (KycDocument $candidate): bool =>
            strtolower(trim((string) data_get($candidate->metadata, 'nium_document_type', $candidate->type))) === 'proof_of_address');
        $documents = $this->documentResolver->relatedPersonDocuments($person)
            ->filter(fn (KycDocument $candidate): bool =>
                (int) $candidate->kyc_profile_id === (int) $correction->kyc_profile_id
                && (int) $candidate->kyc_related_person_id === (int) $person->id
                && strtolower(trim((string) data_get(
                    $candidate->metadata,
                    'nium_document_type',
                    $candidate->type,
                ))) === 'proof_of_address'
                && in_array(strtolower(trim((string) $candidate->status)), ['approved', 'verified'], true))
            ->filter(function (KycDocument $candidate) use ($correction, $requested): bool {
                $sourceCorrectionId = data_get($candidate->metadata, 'source_correction_id');

                return $sourceCorrectionId === null
                    ? ! $requested
                    : (int) $sourceCorrectionId === (int) $correction->id;
            })
            ->values();

        if ($documents->isEmpty() && $rawAddressEvidence->isNotEmpty()) {
            throw new RuntimeException('The applicant has proof-of-address evidence, but none is current, approved and correction-relevant.');
        }
        if ($documents->count() > 1) {
            throw new RuntimeException('Multiple current approved proof-of-address documents match the applicant; operator review is required.');
        }
        if ($requested && $documents->isEmpty()) {
            throw new RuntimeException('An approved correction-bound proof of address is required before manual Submit KYC.');
        }

        return $documents->first();
    }

    private function manualPassportDocument(
        KycRelatedPerson $person,
        KycProfileCorrection $correction,
    ): KycDocument {
        $documents = $person->documents()->get()
            ->filter(fn (KycDocument $candidate): bool =>
                (int) $candidate->kyc_profile_id === (int) $correction->kyc_profile_id
                && (int) $candidate->kyc_related_person_id === (int) $person->id
                && in_array(strtolower(trim((string) data_get(
                    $candidate->metadata,
                    'nium_document_type',
                    $candidate->type,
                ))), ['passport', 'passport_front'], true)
                && (int) data_get($candidate->metadata, 'source_correction_id') === (int) $correction->id
                && data_get($candidate->metadata, 'source') === 'admin_reviewed_correction'
                && $candidate->status === 'manual_kyc_evidence_approved')
            ->values();

        if ($documents->count() !== 1) {
            throw new RuntimeException('Exactly one approved correction-bound passport is required for manual Submit KYC.');
        }

        return $documents->sole();
    }

    private function assertResubmissionEvidence(
        NiumManualKycResubmissionAuthorization $authorization,
        KycProfileCorrection $correction,
        KycDocument $passport,
        string $passportFileId,
        ?KycDocument $address,
        ?string $addressFileId,
        string $residenceCountry,
    ): void {
        $valid = $authorization->state === NiumManualKycResubmissionAuthorization::PENDING
                || $authorization->state === NiumManualKycResubmissionAuthorization::CONSUMED
                || $authorization->state === NiumManualKycResubmissionAuthorization::TERMINAL;
        $valid = $valid
            && (int) $authorization->kyc_profile_correction_id === (int) $correction->id
            && (int) $authorization->correction_version === (int) $correction->correction_version
            && (int) $authorization->passport_document_id === (int) $passport->id
            && (int) ($authorization->proof_of_address_document_id ?? 0) === (int) ($address?->id ?? 0)
            && hash_equals($authorization->applicant_reference_fingerprint, hash('sha256', (string) $correction->applicant_reference_id))
            && hash_equals($authorization->residence_fingerprint, hash('sha256', $residenceCountry))
            && hash_equals($authorization->passport_evidence_fingerprint, $this->resubmissions->evidenceFingerprint($passport))
            && Str::isUuid($passportFileId)
            && hash_equals($authorization->passport_file_id_fingerprint, hash('sha256', $passportFileId));
        if ($valid && $address !== null) {
            $valid = is_string($authorization->proof_of_address_evidence_fingerprint)
                && hash_equals(
                    $authorization->proof_of_address_evidence_fingerprint,
                    $this->resubmissions->evidenceFingerprint($address),
                );
        }
        if ($valid && $authorization->proof_of_address_file_id_fingerprint !== null) {
            $valid = is_string($addressFileId) && Str::isUuid($addressFileId)
                && hash_equals($authorization->proof_of_address_file_id_fingerprint, hash('sha256', $addressFileId));
        }
        if ($valid) {
            return;
        }

        DB::transaction(function () use ($authorization): void {
            $locked = NiumManualKycResubmissionAuthorization::query()->whereKey($authorization->id)
                ->lockForUpdate()->firstOrFail();
            if ($locked->state === NiumManualKycResubmissionAuthorization::PENDING) {
                $locked->forceFill([
                    'state' => NiumManualKycResubmissionAuthorization::INVALIDATED,
                    'invalidation_code' => 'evidence_changed',
                    'invalidated_at' => now(),
                ])->save();
            }
        }, 3);

        throw new RuntimeException('The manual KYC resubmission authorization evidence changed and was invalidated.');
    }

    private function consumeAuthorizationLocked(array $context): void
    {
        if (! isset($context['resubmission_authorization_id'])) {
            return;
        }
        $authorization = NiumManualKycResubmissionAuthorization::query()
            ->whereKey($context['resubmission_authorization_id'])->lockForUpdate()->firstOrFail();
        if (! hash_equals($authorization->attempt_reference, (string) $context['reference_id'])
            || $authorization->state === NiumManualKycResubmissionAuthorization::INVALIDATED
            || $authorization->state === NiumManualKycResubmissionAuthorization::TERMINAL) {
            throw new RuntimeException('The manual KYC resubmission authorization is no longer consumable.');
        }
        if ($authorization->state === NiumManualKycResubmissionAuthorization::PENDING) {
            $authorization->forceFill([
                'state' => NiumManualKycResubmissionAuthorization::CONSUMED,
                'consumed_at' => now(),
            ])->save();
            AuditLog::query()->create([
                'user_id' => $authorization->authorized_by_user_id,
                'action' => 'kyc.nium_manual_resubmission_consumed',
                'entity_type' => 'nium_manual_kyc_resubmission_authorization',
                'entity_id' => (string) $authorization->id,
                'old_data' => ['state' => NiumManualKycResubmissionAuthorization::PENDING],
                'new_data' => [
                    'state' => NiumManualKycResubmissionAuthorization::CONSUMED,
                    'correction_id' => $authorization->kyc_profile_correction_id,
                    'correction_version' => $authorization->correction_version,
                    'prior_api_request_log_id' => $authorization->prior_api_request_log_id,
                ],
            ]);
        }
    }

    private function bindPreparedAddressFileId(
        NiumManualKycResubmissionAuthorization $authorization,
        ?KycDocument $address,
        string $fileId,
    ): void {
        DB::transaction(function () use ($authorization, $address, $fileId): void {
            $locked = NiumManualKycResubmissionAuthorization::query()->whereKey($authorization->id)
                ->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', $fileId);
            if ((int) ($locked->proof_of_address_document_id ?? 0) !== (int) ($address?->id ?? 0)
                || ! Str::isUuid($fileId)
                || ($locked->proof_of_address_file_id_fingerprint !== null
                    && ! hash_equals($locked->proof_of_address_file_id_fingerprint, $fingerprint))) {
                throw new RuntimeException('The prepared proof-of-address File ID does not match its authorization binding.');
            }
            if ($locked->proof_of_address_file_id_fingerprint === null) {
                if ($locked->state !== NiumManualKycResubmissionAuthorization::PENDING) {
                    throw new RuntimeException('The proof-of-address File ID cannot be bound after authorization consumption.');
                }
                $locked->forceFill(['proof_of_address_file_id_fingerprint' => $fingerprint])->save();
            }
        }, 3);
    }

    private function hasUnappliedChanges(KycProfileCorrection $correction): bool
    {
        if (collect((array) $correction->proposed_documents)->contains(
            fn (mixed $document): bool => is_array($document) && filled($document['file_path'] ?? null),
        )) {
            return true;
        }

        $before = (array) $correction->before_snapshot;
        $proposed = (array) $correction->proposed_values;

        foreach (['legal_name', 'first_name', 'last_name', 'date_of_birth'] as $field) {
            if (array_key_exists($field, $proposed) && ($proposed[$field] ?? null) !== ($before[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function claim(array &$context): ?array
    {
        return OwnerFirst::account($context['account'], function () use (&$context): ?array {
            $account = UserProviderAccount::query()->whereKey($context['account']->id)->lockForUpdate()->firstOrFail();
            KycProfile::query()->where('user_id', $account->user_id)->lockForUpdate()->sole();
            $metadata = (array) $account->metadata;
            $key = $this->attemptKey($context['reference_id']);
            $existing = data_get($metadata, 'nium_submit_kyc_attempts.'.$key);

            if (! isset($context['correction_id']) || ($context['kyc_mode'] ?? 'biometric_kyc') === 'biometric_kyc') {
                app(NiumHkApprovedKycMethod::class)->assertApplicantMode($account, $context['kyc_mode'] ?? 'biometric_kyc');
            }
            if (is_array($existing)) {
                if ($context['standard_manual'] ?? false) {
                    $this->assertStandardAttemptBinding($existing, $context['reference_id'], $account);
                }
                if (($existing['entity_type'] ?? null) !== $context['entity_type']
                    || ($existing['external_id'] ?? null) !== $context['external_id']) {
                    throw new RuntimeException('The Submit KYC idempotency key is already bound to another entity.');
                }

                return $existing;
            }

            if ($context['standard_manual'] ?? false) {
                $this->assertStandardManualClaim($account, $context);
                $metadata['nium_independent_manual_kyc_reference'] = $context['reference_id'];
            } else {
                app(NiumHkSubmitKycService::class)->assertNoIndependentManualSubmission($account, $context['entity_type']);
            }

            if (! isset($context['correction_id']) && $context['entity_type'] === 'applicant') {
                $evidence = app(\App\Services\Compliance\ComplianceEvidenceService::class);
                $revision = $context['approval_revision'] ?? $evidence->approvalRevision($account->user, $account->provider);
                $context['kyc_operation'] = $evidence->reserveOperation((int) $account->user_id, (int) $account->provider_id,
                    $revision, ($context['kyc_mode'] ?? 'biometric_kyc') === 'manual_kyc' ? 'applicant_manual' : 'applicant_biometric',
                    $context['reference_id']);
            }
            $this->consumeAuthorizationLocked($context);

            data_set($metadata, 'nium_submit_kyc_attempts.'.$key, [
                'state' => 'submitting',
                'kyc_mode' => $context['kyc_mode'] ?? 'biometric_kyc',
                'entity_type' => $context['entity_type'],
                'external_id' => $context['external_id'],
                'manual_reference_id' => $context['reference_id'],
                'manual_admin_action' => $context['manual_admin_action'] ?? true,
                'kyc_profile_correction_id' => $context['correction_id'] ?? null,
                'updated_at' => now()->toISOString(),
            ]);
            $account->forceFill(['metadata' => $metadata])->save();

            if (isset($context['kyc_operation'])) {
                app(\App\Services\Compliance\ComplianceEvidenceService::class)->dispatchOperation($context['kyc_operation']);
            }
            return null;
        }, attempts: 3);
    }

    private function finish(
        array $context,
        string $state,
        ?int $httpStatus = null,
        mixed $providerReference = null,
        mixed $kycStatus = null,
        mixed $kycMode = null,
        mixed $entityType = null,
        mixed $externalId = null,
        ?string $biometricUrl = null,
    ): array {
        $attempt = OwnerFirst::account($context['account'], function () use ($context, $state, $httpStatus, $providerReference, $kycStatus, $kycMode, $entityType, $externalId, $biometricUrl): array {
            $account = UserProviderAccount::query()->whereKey($context['account']->id)->lockForUpdate()->firstOrFail();
            $metadata = (array) $account->metadata;
            $log = $this->attemptLog($context);
            $trustedResponse = $state === 'accepted';
            $attempt = array_filter([
                'state' => $state,
                'kyc_status' => is_string($kycStatus) ? strtolower($kycStatus) : null,
                'kyc_mode' => $trustedResponse && is_string($kycMode)
                    ? strtolower($kycMode)
                    : ($context['kyc_mode'] ?? 'biometric_kyc'),
                'entity_type' => $trustedResponse && is_string($entityType)
                    ? strtolower($entityType)
                    : $context['entity_type'],
                'external_id' => $trustedResponse && is_string($externalId)
                    ? $externalId
                    : $context['external_id'],
                'manual_reference_id' => $context['reference_id'],
                'provider_http_status' => $httpStatus,
                'provider_reference_id' => $trustedResponse && is_string($providerReference) ? $providerReference : null,
                'biometric_url' => $biometricUrl,
                'biometric_url_fingerprint' => $biometricUrl !== null
                    ? substr(hash('sha256', $biometricUrl), 0, 16)
                    : null,
                'submit_kyc_log_id' => $log?->id,
                'submit_kyc_log_at' => $log?->created_at?->toISOString(),
                'manual_admin_action' => $context['manual_admin_action'] ?? true,
                'kyc_profile_correction_id' => $context['correction_id'] ?? null,
                'updated_at' => now()->toISOString(),
            ], static fn (mixed $value): bool => $value !== null);
            data_set($metadata, 'nium_submit_kyc_attempts.'.$this->attemptKey($context['reference_id']), $attempt);
            $account->forceFill(['metadata' => $metadata])->save();

            if (isset($context['resubmission_authorization_id'])) {
                $authorization = NiumManualKycResubmissionAuthorization::query()
                    ->whereKey($context['resubmission_authorization_id'])->lockForUpdate()->firstOrFail();
                if ($authorization->state !== NiumManualKycResubmissionAuthorization::TERMINAL) {
                    $authorization->forceFill([
                        'state' => NiumManualKycResubmissionAuthorization::TERMINAL,
                        'outcome_state' => $state === 'accepted' ? 'compliance_review' : $state,
                        'new_api_request_log_id' => $log?->id,
                        'terminal_at' => now(),
                    ])->save();
                }
            }

            return $attempt;
        }, attempts: 3);

        if (isset($context['kyc_operation'])) {
            app(\App\Services\Compliance\ComplianceEvidenceService::class)->finishOperation($context['kyc_operation'],
                in_array($state, ['accepted', 'rejected'], true) ? 'completed' : 'unknown');
        }
        return $attempt;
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
        if ($context['standard_manual'] ?? false) {
            foreach (['entityType', 'externalId', 'referenceId', 'kycStatus', 'kycMode'] as $field) {
                if (! is_string($body[$field] ?? null)) {
                    return false;
                }
            }
            if (strlen($body['referenceId']) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/', $body['referenceId']) !== 1) {
                return false;
            }
        }

        return strtolower((string) ($body['entityType'] ?? '')) === $context['entity_type']
            && filled($body['referenceId'] ?? null)
            && (! isset($body['externalId']) || $body['externalId'] === $context['external_id'])
            && in_array(strtolower((string) ($body['kycStatus'] ?? '')), ['initiated', 'submitted'], true)
            && strtolower((string) ($body['kycMode'] ?? '')) === ($context['kyc_mode'] ?? 'biometric_kyc');
    }

    private function recordComplianceReviewPending(array $context, array $attempt): void
    {
        DB::transaction(function () use ($context, $attempt): void {
            $correction = KycProfileCorrection::query()->whereKey($context['correction_id'])
                ->lockForUpdate()->firstOrFail();
            if ((int) $correction->correction_version !== (int) $context['correction_version']) {
                throw new RuntimeException('The manual KYC correction version changed before provider submission was recorded.');
            }
            if (! in_array($correction->status, ['manual_kyc_evidence_approved', 'manual_kyc_compliance_review'], true)) {
                throw new RuntimeException('The manual KYC correction is no longer eligible for Compliance review.');
            }
            if ($correction->status === 'manual_kyc_compliance_review') {
                return;
            }

            $correction->update(['status' => 'manual_kyc_compliance_review']);
            AuditLog::query()->create([
                'user_id' => null,
                'action' => 'kyc.manual_submission_pending_nium_compliance_review',
                'entity_type' => 'kyc_profile_correction',
                'entity_id' => (string) $context['correction_id'],
                'old_data' => ['status' => 'manual_kyc_evidence_approved'],
                'new_data' => [
                    'status' => 'manual_kyc_compliance_review',
                    'provider_account_id' => $context['account']->id,
                    'attempt_reference_fingerprint' => substr(hash('sha256', (string) $context['reference_id']), 0, 16),
                    'provider_http_status' => $attempt['provider_http_status'] ?? null,
                    'operator_notification_required' => true,
                ],
            ]);
        }, 3);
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

    private function attemptKey(string $referenceId): string
    {
        return 'manual_'.substr(hash('sha256', $referenceId), 0, 24);
    }

    private function manualReferenceId(User $user, ?string $idempotencyKey): string
    {
        $idempotencyKey = trim((string) $idempotencyKey);

        if ($idempotencyKey === '') {
            return 'origin-wallet-manual-'.Str::uuid();
        }

        return 'origin-wallet-manual-'.substr(hash('sha256', $user->id.'|'.$idempotencyKey), 0, 32);
    }
}
