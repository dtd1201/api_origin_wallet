<?php

namespace App\Services\Nium;

use App\Exceptions\NiumFileUploadOutcomeUnknownException;
use App\Models\KycDocument;
use App\Models\ApiRequestLog;
use App\Models\UserProviderAccount;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class NiumCustomerDocumentPreparationService
{
    public function __construct(
        private readonly NiumFileService $fileService,
        private readonly NiumCustomerDocumentResolver $documentResolver,
    ) {}

    /**
     * @return array{ready: bool, pending_document_count: int}
     */
    public function prepare(User $user, ?array $operation = null): array
    {
        if ($operation === null) throw new RuntimeException('Standard document preparation requires an approval operation context.');
        $user->loadMissing(['kycProfile.documents', 'kycProfile.relatedPersons.documents']);
        $profile = $user->kycProfile;

        if ($profile === null || ! in_array(strtolower((string) $profile->status), ['approved', 'verified'], true)) {
            throw new RuntimeException('An approved internal KYC/KYB profile is required for Nium document preparation.');
        }

        $pendingDocumentCount = 0;
        $firstFailure = null;
        $manualIntent = app(NiumHkApprovedKycMethod::class)->usesManualWorkflow((int) $user->id);

        foreach (
            $this->documentResolver->forProfile($profile)
                ->sortBy(fn (KycDocument $document): int => (int) $document->getKey()) as $document
        ) {
            try {
                $state = $manualIntent ? $this->prepareManualCorrectionDocument($document, $user, $operation)
                    : $this->prepareDocument($document, $user, $operation);
                if ($state === 'PROCESSING') {
                    $pendingDocumentCount++;
                }
            } catch (Throwable $exception) {
                $firstFailure ??= $exception;
            }
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }

        return [
            'ready' => $pendingDocumentCount === 0,
            'pending_document_count' => $pendingDocumentCount,
        ];
    }

    public function prepareManualCorrectionDocument(KycDocument $document, User $user, ?array $operation = null): string
    {
        if ($operation !== null) return $this->prepareDocument($document, $user, $operation, true);
        $lock = $this->documentLock($document);
        try {
            $acquired = $lock->get();
        } catch (Throwable $exception) {
            throw $this->lockConfigurationException($exception);
        }
        if ($acquired !== true) {
            throw new RuntimeException('The reviewed passport is already being prepared for Nium.');
        }

        try {
            $document->refresh();
            $metadata = (array) $document->metadata;
            $fileId = $this->metadataString($document, 'nium_file_id');
            $outcome = strtolower((string) ($metadata['nium_manual_file_upload_outcome'] ?? ''));
            if ($fileId === null && in_array($outcome, ['submitting', 'unknown'], true)) {
                throw new RuntimeException('The reviewed passport has an unresolved Nium File upload outcome.');
            }
            if ($fileId === null) {
                $metadata['nium_manual_file_upload_outcome'] = 'submitting';
                $metadata['nium_manual_file_upload_started_at'] = now()->toISOString();
                $document->forceFill(['metadata' => $metadata])->save();
            }

            try {
                $state = $this->prepareLockedDocument($document, $user);
            } catch (Throwable $exception) {
                $document->refresh();
                if ($this->metadataString($document, 'nium_file_id') === null) {
                    $metadata = (array) $document->metadata;
                    $metadata['nium_manual_file_upload_outcome'] = $exception instanceof ConnectionException
                        || $exception instanceof NiumFileUploadOutcomeUnknownException
                        || $exception instanceof NiumEvidencePersistenceException
                            ? 'unknown'
                            : 'failed';
                    $metadata['nium_manual_file_upload_failed_at'] = now()->toISOString();
                    $document->forceFill(['metadata' => $metadata])->save();
                }
                throw $exception;
            }

            $document->refresh();
            $metadata = (array) $document->metadata;
            $metadata['nium_manual_file_upload_outcome'] = strtolower($state);
            $metadata['nium_manual_file_upload_completed_at'] = now()->toISOString();
            $document->forceFill(['metadata' => $metadata])->save();

            return $state;
        } finally {
            $lock->release();
        }
    }

    /** Reuse an owned, already uploaded file. This method never uploads or polls. */
    public function assertReusableAvailableDocument(
        KycDocument $document,
        UserProviderAccount $account,
        string $documentType,
    ): string {
        $document->loadMissing(['kycProfile', 'relatedPerson']);
        $fileId = $this->metadataString($document, 'nium_file_id');
        $localTypes = $documentType === 'passport' ? ['passport', 'passport_front'] : ['proof_of_address'];
        if (! in_array($documentType, ['passport', 'proof_of_address'], true)
            || (int) $document->kycProfile?->user_id !== (int) $account->user_id
            || $document->relatedPerson === null
            || (int) $document->relatedPerson->kyc_profile_id !== (int) $document->kyc_profile_id
            || ! in_array(strtolower((string) $document->status), ['approved', 'verified'], true)
            || ! in_array(strtolower((string) $document->type), $localTypes, true)
            || $fileId === null || ! Str::isUuid($fileId) || $this->normalizedState($document) !== 'AVAILABLE'
            || KycDocument::query()->where('metadata->nium_file_id', $fileId)->whereKeyNot($document->id)->exists()) {
            throw new RuntimeException('Manual KYC requires an owned approved document with an unambiguous AVAILABLE Nium File ID.');
        }

        $client = trim((string) config('services.nium.client_id'));
        // NiumFileService redacts the client segment in both the log and raw
        // exchange envelope. Match that retained contract, not an invented URL.
        $createPath = str_replace('{clientHashId}', '[REDACTED]', (string) config('services.nium.file_create_endpoint'));
        $detailsPath = str_replace(['{clientHashId}', '{fileId}'], ['[REDACTED]', $fileId],
            (string) config('services.nium.file_details_endpoint'));
        if ($client === '' || $createPath === '' || $detailsPath === ''
            || str_contains($createPath, '{') || str_contains($detailsPath, '{')) {
            throw new RuntimeException('Manual KYC file evidence requires the configured Nium client and file contract.');
        }
        $logs = ApiRequestLog::query()->with('niumExchangeEvidence')
            ->where('provider_id', $account->provider_id)->where('user_id', $account->user_id)
            ->where('request_body->kyc_document_id', $document->id)->orderByDesc('id')->get();
        $upload = $logs->first(fn (ApiRequestLog $log): bool => $log->request_method === 'POST'
            && $log->request_url === $createPath && data_get($log->response_body, 'nium_file_id') === $fileId);
        if ($upload === null) {
            throw new RuntimeException('Manual KYC requires retained Nium upload evidence bound to the applicant document.');
        }
        $request = $this->verifiedFileEvidenceBody($upload, 'request');
        $response = $this->verifiedFileEvidenceBody($upload, 'response');
        $parts = $request['parts'] ?? null;
        $fileParts = is_array($parts) ? collect($parts)->where('name', 'file')->values() : collect();
        $metadataParts = is_array($parts) ? collect($parts)->where('name', 'metadata')->values() : collect();
        $file = $fileParts->count() === 1 ? $fileParts->sole() : [];
        $metadata = $metadataParts->count() === 1 ? ($metadataParts->sole()['body'] ?? []) : [];
        if (($request['capture_type'] ?? null) !== 'multipart_metadata'
            || ! is_array($file) || ! is_array($metadata)
            || ($file['document_id'] ?? null) !== (int) $document->id
            || ($file['byte_length'] ?? null) !== $document->file_size || $document->file_size <= 0
            || ($metadata['documentType'] ?? null) !== $documentType
            || ($metadata['isVerified'] ?? null) !== true
            || ($metadata['environment'] ?? null) !== (app()->environment('production') ? 'production' : 'sandbox')
            || ($response['id'] ?? null) !== $fileId) {
            throw new RuntimeException('Manual KYC upload evidence does not match the approved applicant document.');
        }

        // The newest retained observation must be valid; never fall back past a
        // later failed/corrupt/PROCESSING observation to an old AVAILABLE response.
        $latest = $logs->first();
        if ($latest === null || ! (($latest->request_method === 'POST' && $latest->request_url === $createPath)
            || ($latest->request_method === 'GET' && $latest->request_url === $detailsPath))) {
            throw new RuntimeException('Manual KYC file availability evidence has an incompatible provider endpoint.');
        }
        $available = $this->verifiedFileEvidenceBody($latest, 'response');
        if (($available['id'] ?? null) !== $fileId || ($available['state'] ?? null) !== 'AVAILABLE') {
            throw new RuntimeException('Manual KYC requires trusted current AVAILABLE Nium file evidence.');
        }

        return $fileId;
    }

    private function verifiedFileEvidenceBody(ApiRequestLog $log, string $side): array
    {
        $evidence = $log->niumExchangeEvidence;
        $raw = $evidence?->{'raw_'.$side.'_body'};
        if ($log->is_success !== true || (int) $log->response_status < 200 || (int) $log->response_status >= 300
            || $evidence?->response_received !== true || $evidence->capture_version !== 1
            || $evidence->request_method !== $log->request_method
            || $evidence->request_url !== $log->request_url || ! is_string($raw)
            || strlen($raw) !== $evidence->{$side.'_byte_length'}
            || ! is_string($evidence->{$side.'_body_sha256'})
            || ! hash_equals($evidence->{$side.'_body_sha256'}, hash('sha256', $raw))) {
            throw new RuntimeException('Manual KYC file evidence is missing, unsuccessful or fails integrity validation.');
        }
        $body = json_decode($raw, true);
        if (! is_array($body) || array_is_list($body)) {
            throw new RuntimeException('Manual KYC file evidence is not a provider JSON object.');
        }

        return $body;
    }

    /**
     * The cache lock is an optimization. Standard onboarding additionally uses its durable
     * per-document dispatch fence. The separate legacy correction path retains its existing
     * unknown-upload hold; x-request-id is not treated as a provider idempotency key.
     */
    private function prepareDocument(KycDocument $document, User $user, ?array $operation = null, bool $manual = false): string
    {
        $lock = $this->documentLock($document);

        try {
            $acquired = $lock->get();
        } catch (Throwable $exception) {
            throw $this->lockConfigurationException($exception);
        }

        if ($acquired !== true) {
            if ($manual) throw new RuntimeException('The reviewed passport is already being prepared for Nium.');
            return 'PROCESSING';
        }

        try {
            return $this->prepareLockedDocument($document, $user, $operation);
        } finally {
            $lock->release();
        }
    }

    private function prepareLockedDocument(KycDocument $document, User $user, ?array $operation = null): string
    {
        if ($operation !== null) $this->fileService->assertApprovedPreparation($document, $user, $operation);
        $document->refresh();
        $fileId = $this->metadataString($document, 'nium_file_id');
        $verifyManualFile = $operation !== null
            && app(NiumHkApprovedKycMethod::class)->usesManualWorkflow((int) $user->id);

        if ($fileId === null) {
            $created = $this->fileService->createFile($document, $user, $operation);
            $document->refresh();
            $persistedFileId = $this->metadataString($document, 'nium_file_id');

            if (
                $persistedFileId === null
                || ! Str::isUuid($persistedFileId)
                || ! hash_equals($persistedFileId, (string) ($created['id'] ?? ''))
            ) {
                throw new RuntimeException('Nium file creation returned an invalid file id.');
            }

            $state = $this->acceptedState($document, $created['state'] ?? null);

            if ($verifyManualFile || $state === 'PROCESSING') {
                $details = $this->fileService->refreshDocumentState($document, $user);

                return $this->acceptedState($document, $details['state'] ?? null);
            }

            return $state;
        }

        if (! Str::isUuid($fileId)) {
            throw new RuntimeException("KYC document [{$document->getKey()}] has an invalid Nium file id.");
        }

        if ($operation !== null && ($verifyManualFile || data_get($document->metadata, 'nium_file_recovery_requires_verification') === true)) {
            // Verify the current state of reused standard Manual files through authenticated details.
            $details = $this->fileService->refreshDocumentState($document, $user);
            $state = $this->acceptedState($document, $details['state'] ?? null);
            \App\Services\Wallet\Concurrency\OwnerFirst::users([$user->id], function () use ($document, $fileId): void {
                $current = KycDocument::query()->whereKey($document->id)->lockForUpdate()->sole();
                if ($this->metadataString($current, 'nium_file_id') !== $fileId) throw new RuntimeException('Recovered file identity changed during verification.');
                $current->update(['metadata' => [...(array) $current->metadata, 'nium_file_recovery_requires_verification' => false]]);
            });
            return $state;
        }

        $state = $this->normalizedState($document);

        if ($state === 'AVAILABLE') {
            return $state;
        }

        if ($state !== 'PROCESSING') {
            throw new RuntimeException("KYC document [{$document->getKey()}] has an invalid Nium file state.");
        }

        $details = $this->fileService->refreshDocumentState($document, $user);

        return $this->acceptedState($document, $details['state'] ?? null);
    }

    private function documentLock(KycDocument $document): Lock
    {
        $storeName = (string) config('cache.default');
        $driver = (string) config("cache.stores.{$storeName}.driver");

        try {
            $store = Cache::store($storeName)->getStore();
        } catch (Throwable $exception) {
            throw $this->lockConfigurationException($exception);
        }

        if (! $store instanceof LockProvider || $driver === 'null') {
            throw $this->lockConfigurationException();
        }

        $ttl = max(1, (int) config('services.nium.timeout', 30)) + 30;

        try {
            return $store->lock(
                'provider:nium:kyc-document:'.$document->getKey(),
                $ttl,
            );
        } catch (Throwable $exception) {
            throw $this->lockConfigurationException($exception);
        }
    }

    private function lockConfigurationException(?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException(
            'Nium document preparation requires a configured cache store with atomic lock support.',
            0,
            $previous,
        );
    }

    private function acceptedState(KycDocument $document, mixed $state): string
    {
        $state = strtoupper(trim(is_scalar($state) ? (string) $state : ''));

        if (! in_array($state, ['AVAILABLE', 'PROCESSING'], true)) {
            throw new RuntimeException(
                "KYC document [{$document->getKey()}] received an invalid Nium file state.",
            );
        }

        return $state;
    }

    private function normalizedState(KycDocument $document): string
    {
        return strtoupper((string) ($this->metadataString($document, 'nium_file_state') ?? ''));
    }

    private function metadataString(KycDocument $document, string $key): ?string
    {
        $value = ((array) $document->metadata)[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
