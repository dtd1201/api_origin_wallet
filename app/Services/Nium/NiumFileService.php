<?php

namespace App\Services\Nium;

use App\Exceptions\NiumFileUploadOutcomeUnknownException;
use App\Models\ApiRequestLog;
use App\Models\IntegrationProvider;
use App\Models\KycDocument;
use App\Models\KycProfile;
use App\Models\UserProviderAccount;
use App\Models\User;
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class NiumFileService
{
    public function __construct(
        private readonly NiumApiExchangeEvidenceStore $evidenceStore,
    ) {}

    public function createFile(KycDocument $document, ?User $user = null, ?array $operation = null): array
    {
        if ($operation !== null) {
            if ($user === null) throw new RuntimeException('An approved upload requires its bound user.');
            return $this->createApprovedFile($document, $user, $operation);
        }
        $this->assertNoStandardUploadClaim($document);
        return $this->createLegacyFile($document, $user);
    }

    private function assertNoStandardUploadClaim(KycDocument $document): void
    {
        $profile = $document->kycProfile;
        if ($profile === null) return;
        OwnerFirst::users([$profile->user_id], function () use ($profile, $document): void {
            $submissions = \App\Models\KycProviderSubmission::query()->where('user_id', $profile->user_id)->where('kyc_profile_id', $profile->id)->get();
            foreach ($submissions as $submission) {
                foreach ((array) data_get($submission->metadata, 'kyc_operations', []) as $operation) {
                    if (is_array($operation) && ($operation['operation'] ?? null) === 'document_upload'
                        && ($operation['document_id'] ?? null) === (int) $document->id
                        && ($operation['state'] ?? null) !== 'not_dispatched') {
                        throw new RuntimeException('The document already has a standard upload claim or result requiring reuse/reconciliation.');
                    }
                }
            }
        });
    }

    /** Existing Identity Correction and operator upload paths retain their separate authorization. */
    private function createLegacyFile(KycDocument $document, ?User $user = null): array
    {
        $diskName = trim((string) ($document->storage_disk
            ?: config('services.kyc.documents_disk', 'kyc_private')));
        $path = trim((string) $document->file_path);

        if ($diskName === '' || $path === '' || ! Storage::disk($diskName)->exists($path)) {
            throw new RuntimeException('The KYC document file is not available for Nium upload.');
        }

        $stream = Storage::disk($diskName)->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException('The KYC document file could not be opened for Nium upload.');
        }

        try {
            $fileName = $this->fileName($document, $path);
            $fileType = $this->fileType($document, $diskName, $path);
            $metadata = $this->createMetadata($document, $fileName, $fileType);
            $requestId = (string) Str::uuid();
            $url = $this->url(
                (string) config('services.nium.file_create_endpoint'),
                ['clientHashId' => $this->clientId()],
            );
            $startedAt = microtime(true);
            $requestHeaders = $this->headers($requestId);
            $evidenceRequestBody = json_encode([
                'capture_type' => 'multipart_metadata',
                'parts' => [
                    [
                        'name' => 'file',
                        'document_id' => $document->getKey(),
                        'filename' => $fileName,
                        'content_type' => $fileType,
                        'byte_length' => Storage::disk($diskName)->size($path),
                        'contents_included' => false,
                    ],
                    [
                        'name' => 'metadata',
                        'content_type' => 'application/json',
                        'body' => $metadata,
                    ],
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            try {
                $response = Http::timeout((int) config('services.nium.timeout', 30))
                    ->acceptJson()
                    ->withHeaders($requestHeaders)
                    ->attach('file', $stream, $fileName, ['Content-Type' => $fileType])
                    ->attach(
                        'metadata',
                        json_encode($metadata, JSON_THROW_ON_ERROR),
                        null,
                        ['Content-Type' => 'application/json'],
                    )
                    ->post($url);
            } catch (ConnectionException $exception) {
                $this->logConnectionFailure(
                    method: 'POST',
                    url: $url,
                    requestId: $requestId,
                    durationMs: $this->durationMs($startedAt),
                    user: $user ?? $document->kycProfile?->user,
                    document: $document,
                    rawRequestBody: $evidenceRequestBody,
                    requestContentType: 'multipart/form-data; capture=metadata-only',
                    requestHeaders: $requestHeaders,
                );

                throw $exception;
            }
        } finally {
            fclose($stream);
        }

        $data = $this->decodedResponse($response);
        $this->logResponse(
            method: 'POST',
            url: $url,
            requestId: $requestId,
            fileId: $this->responseString($data, 'id'),
            state: $this->responseString($data, 'state'),
            response: $response,
            durationMs: $this->durationMs($startedAt),
            user: $user ?? $document->kycProfile?->user,
            document: $document,
            rawRequestBody: $evidenceRequestBody,
            requestContentType: 'multipart/form-data; capture=metadata-only',
            requestHeaders: $requestHeaders,
        );

        if ($response->serverError()) {
            throw new NiumFileUploadOutcomeUnknownException(
                "Nium file creation outcome is unknown after HTTP status {$response->status()}.",
            );
        }
        if (! $response->successful()) {
            throw new RuntimeException("Nium file creation failed with HTTP status {$response->status()}.");
        }

        $sanitized = $this->sanitizeCreateResponse($data);
        $now = now()->toISOString();

        $document->forceFill([
            'metadata' => [
                ...(array) $document->metadata,
                'nium_file_id' => $sanitized['id'],
                'nium_file_state' => $sanitized['state'] ?? null,
                'nium_uploaded_at' => $now,
                'nium_last_checked_at' => $now,
            ],
        ])->save();

        return $sanitized;
    }

    private function createApprovedFile(KycDocument $document, User $user, array $parent): array
    {
        OwnerFirst::outside();
        $compliance = app(ComplianceEvidenceService::class);
        $requestId = (string) Str::uuid();
        $ticket = $compliance->reserveDocumentUpload($parent, $document, $user, $requestId);
        $stream = null;
        $dispatched = false;
        $localStage = 'file_integrity_validation';
        try {
            $document->refresh();
            if ($this->metadataString($document, 'nium_file_id') !== null) throw new RuntimeException('An uploaded document must be reused, never uploaded again.');
            $stream = $this->verifiedFileStream($ticket);
            $localStage = 'request_preparation';
            $fileName = $this->fileName($document, $ticket['file_path']);
            $fileType = $this->fileType($document, $ticket['storage_disk'], $ticket['file_path']);
            $metadata = $this->createMetadata($document, $fileName, $fileType);
            $url = $this->url((string) config('services.nium.file_create_endpoint'), ['clientHashId' => $this->clientId()]);
            $headers = $this->headers($requestId);
            $raw = json_encode(['capture_type' => 'multipart_metadata',
                'transport' => NiumDocumentUploadOutcomePolicy::DIRECT_UPLOAD_TRANSPORT,
                'operation' => \Illuminate\Support\Arr::only($ticket, ['token', 'identity', 'parent_token', 'request_id',
                    'user_id', 'provider_id', 'profile_id', 'submission_id', 'revision', 'account_id',
                    'document_id', 'document_owner_id', 'document_type', 'environment', 'client_fingerprint']), 'parts' => [
                ['name' => 'file', 'document_id' => $document->id, 'filename' => $fileName,
                    'content_type' => $fileType, 'byte_length' => $ticket['file_size'],
                    'file_sha256' => $ticket['file_hash'], 'contents_included' => false],
                ['name' => 'metadata', 'content_type' => 'application/json', 'body' => $metadata],
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            // Construct the complete pending request before consuming the single-use dispatch token.
            $pending = Http::timeout((int) config('services.nium.timeout', 30))->acceptJson()->withHeaders($headers)
                ->withoutRedirecting()->retry(1, 0, throw: false)->withOptions(['verify' => true])
                ->attach('file', $stream, $fileName, ['Content-Type' => $fileType])
                ->attach('metadata', json_encode($metadata, JSON_THROW_ON_ERROR), null, ['Content-Type' => 'application/json']);
            $localStage = 'dispatch_validation';
            $ticket = $compliance->dispatchDocumentUpload($ticket, $parent, $document, $user, [
                'request_body_sha256' => hash('sha256', $raw), 'endpoint_path' => $this->safeEndpointPath($url),
                'endpoint_fingerprint' => hash('sha256', $url),
            ]);
            $dispatched = true;
            $startedAt = microtime(true);
            try {
                $response = $pending->post($url);
            } catch (ConnectionException $exception) {
                $this->logConnectionFailure('POST', $url, $requestId, $this->durationMs($startedAt), $user, $document,
                    $raw, 'multipart/form-data; capture=metadata-only', $headers);
                throw $exception;
            }
            $data = $this->decodedResponse($response);
            $this->logResponse('POST', $url, $requestId, $this->responseString($data, 'id'), $this->responseString($data, 'state'),
                $response, $this->durationMs($startedAt), $user, $document, $raw, 'multipart/form-data; capture=metadata-only', $headers);
            if (! $response->successful()) {
                // A rejected response is retained, but never treated as permission for an upload retry.
                throw new NiumFileUploadOutcomeUnknownException('The dispatched file upload requires reconciliation.');
            }
            $sanitized = $this->sanitizeCreateResponse($data);
            if (! Str::isUuid($sanitized['id']) || ! in_array($sanitized['state'] ?? null, ['AVAILABLE', 'PROCESSING'], true)) {
                throw new NiumFileUploadOutcomeUnknownException('The dispatched file upload returned an unverifiable result.');
            }
            OwnerFirst::users([$user->id], function () use ($document, $sanitized, $ticket, $compliance): void {
                $this->persistApprovedFile($document, $sanitized, $ticket);
                $compliance->finishOperation($ticket, 'completed');
            });
            return $sanitized;
        } catch (\Throwable $exception) {
            if ($dispatched) $compliance->finishOperation($ticket, 'unknown');
            else $compliance->abandonDocumentUpload($ticket, $localStage);
            throw $exception;
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
    }

    /** Private snapshot prevents a filesystem change between integrity validation and multipart POST. */
    private function verifiedFileStream(array $binding): mixed
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $binding['file_hash']) || $binding['file_size'] <= 0
            || $binding['storage_disk'] === '' || $binding['file_path'] === '') throw new RuntimeException('The approved file integrity descriptor is incomplete.');
        $disk = Storage::disk($binding['storage_disk']);
        if (! $disk->exists($binding['file_path'])) throw new RuntimeException('The approved document file is missing.');
        $source = $disk->readStream($binding['file_path']);
        if (! is_resource($source)) throw new RuntimeException('The approved document file is unreadable.');
        $copy = fopen('php://temp', 'w+b');
        try {
            if (! is_resource($copy) || stream_copy_to_stream($source, $copy) !== $binding['file_size'] || ! rewind($copy)) {
                throw new RuntimeException('The approved document size changed or cannot be read.');
            }
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $copy);
            if ($bytes !== $binding['file_size'] || ! hash_equals($binding['file_hash'], hash_final($hash)) || ! rewind($copy)) {
                throw new RuntimeException('The approved document integrity check failed.');
            }
            return $copy;
        } catch (\Throwable $exception) {
            if (is_resource($copy)) fclose($copy);
            throw $exception;
        } finally {
            fclose($source);
        }
    }

    public function assertApprovedPreparation(KycDocument $document, User $user, array $parent): void
    {
        app(ComplianceEvidenceService::class)->approvedDocumentContext($parent, $document, $user);
        $document->refresh();
        $id = $this->metadataString($document, 'nium_file_id');
        if ($id === null) return;
        OwnerFirst::users([$user->id], function () use ($parent, $document): void {
            $submission = \App\Models\KycProviderSubmission::query()->findOrFail($parent['submission_id']);
            app(NiumPreCustomerKycCorrectionRecovery::class)->assertDocument($submission, $document, $parent);
        });
        if (! Str::isUuid($id) || KycDocument::query()->where('metadata->nium_file_id', $id)->whereKeyNot($document->id)->exists()) {
            throw new RuntimeException('The approved document file identity is ambiguous.');
        }
        $logs = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $parent['provider_id'])
            ->where('user_id', $user->id)->where('request_body->kyc_document_id', $document->id)
            ->where('request_method', 'POST')->where('response_body->nium_file_id', $id)->get();
        if ($logs->count() !== 1 || ! $this->ownedUploadEvidence($logs->sole(), $document, $id)) {
            throw new RuntimeException('Owned retained upload evidence is required before reusing the file.');
        }
        if (data_get($document->metadata, 'nium_file_state') === 'AVAILABLE'
            && data_get($document->metadata, 'nium_file_recovery_requires_verification') !== true) {
            $latest = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $parent['provider_id'])
                ->where('user_id', $user->id)->where('request_body->kyc_document_id', $document->id)->latest('id')->first();
            $detailsPath = $this->safeEndpointPath($this->url((string) config('services.nium.file_details_endpoint'),
                ['clientHashId' => $this->clientId(), 'fileId' => $id]));
            $observation = $latest === null ? null : $this->verifiedUploadExchange($latest);
            // Reused files are polled by preparation. An older failed operation cannot force a reupload,
            // but an unrelated later observation still requires reconciliation.
            $submission = \App\Models\KycProviderSubmission::query()->findOrFail($parent['submission_id']);
            $linked = OwnerFirst::users([$user->id], fn () => app(NiumPreCustomerKycCorrectionRecovery::class)->reusableHistoricalTokens($submission, $parent));
            $historicalFailure = $latest !== null && $latest->request_method === 'POST'
                && collect((array) data_get($submission->metadata, 'kyc_operations', []))
                    ->contains(fn ($operation) => is_array($operation)
                        && ($operation['document_id'] ?? null) === (int) $document->id
                        && ($operation['recovery']['expected']['api_request_log_id'] ?? null) === (int) $latest->id
                        && (in_array($operation['token'] ?? null, $linked, true)
                            || app(NiumRejectedDocumentUploadRecovery::class)->releasedForStandardPreparation($operation, $submission)));
            if (! $historicalFailure && ($latest === null || ! (($latest->request_method === 'POST' && $latest->id === $logs->sole()->id)
                || ($latest->request_method === 'GET' && $latest->request_url === $detailsPath))
                || ($observation['response']['id'] ?? null) !== $id || ($observation['response']['state'] ?? null) !== 'AVAILABLE')) {
                throw new RuntimeException('The latest retained file observation does not prove availability.');
            }
        }
    }

    /** All standard document types; read-only latest-observation check for correction authorization. */
    public function assertHistoricalAvailability(KycDocument $document, int $providerId, int $successLogId, array $validatedFailureLogIds, bool $allowProcessing = false): void
    {
        OwnerFirst::current([$document->kycProfile->user_id]);
        $latest = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $providerId)
            ->where('user_id', $document->kycProfile->user_id)->where('request_body->kyc_document_id', $document->id)->latest('id')->first();
        if ($latest !== null && $latest->request_method === 'POST' && in_array((int) $latest->id, $validatedFailureLogIds, true)) return;
        $id = $this->metadataString($document, 'nium_file_id');
        $path = $this->safeEndpointPath($this->url((string) config('services.nium.file_details_endpoint'),
            ['clientHashId' => $this->clientId(), 'fileId' => $id]));
        $exchange = $latest === null ? null : $this->verifiedUploadExchange($latest);
        if ($latest === null || ! (($latest->request_method === 'POST' && (int) $latest->id === $successLogId)
            || ($latest->request_method === 'GET' && $latest->request_url === $path))
            || ($exchange['response']['id'] ?? null) !== $id
            || ! in_array($exchange['response']['state'] ?? null, $allowProcessing ? ['AVAILABLE', 'PROCESSING'] : ['AVAILABLE'], true)) {
            throw new RuntimeException('Historical file reuse requires trusted latest availability evidence.');
        }
        foreach (['request', 'response'] as $side) {
            $evidence = $latest->niumExchangeEvidence;
            $headers = $evidence->{$side.'_headers'};
            if (! is_array($headers) || ! hash_equals((string) $evidence->{$side.'_headers_sha256'},
                hash('sha256', json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))) {
                throw new RuntimeException('Historical availability headers fail integrity validation.');
            }
        }
    }

    /** Called under OwnerFirst; no provider request, no retry, and no new approval evidence. */
    public function recoverApprovedUpload(array $operation, KycProfile $profile): ?int
    {
        OwnerFirst::current([$profile->user_id]);
        // Malformed durable bindings are reconciliation holds, never candidate recovery inputs.
        foreach (['token', 'request_id', 'parent_token', 'revision'] as $key) {
            if (! is_string($operation[$key] ?? null) || ! Str::isUuid($operation[$key])) return null;
        }
        foreach (['user_id', 'provider_id', 'profile_id', 'submission_id', 'account_id', 'document_id', 'file_size'] as $key) {
            if (! is_int($operation[$key] ?? null) || $operation[$key] <= 0) return null;
        }
        foreach (['file_hash', 'request_body_sha256', 'endpoint_fingerprint', 'client_fingerprint'] as $key) {
            if (! is_string($operation[$key] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $operation[$key])) return null;
        }
        foreach (['storage_disk', 'file_path', 'endpoint_path'] as $key) {
            if (! is_string($operation[$key] ?? null) || $operation[$key] === '') return null;
        }
        if (($operation['operation'] ?? null) !== 'document_upload'
            || ! in_array($operation['state'] ?? null, ['dispatching', 'unknown'], true)
            || ! array_key_exists('account_reference', $operation)
            || ($operation['account_reference'] !== null && ! is_string($operation['account_reference']))
            || ($operation['identity'] ?? null) !== 'document:'.$operation['document_id'].':'.$operation['revision'].':'.$operation['file_hash']) return null;
        $submission = \App\Models\KycProviderSubmission::query()->whereKey($operation['submission_id'])->where('user_id', $profile->user_id)
            ->where('provider_id', $operation['provider_id'])->where('kyc_profile_id', $profile->id)->first();
        $parent = data_get($submission?->metadata, 'kyc_operations.'.($operation['parent_token'] ?? ''), []);
        if (! is_array($parent) || ! is_array($parent['document_ids'] ?? null)
            || ($parent['document_group_version'] ?? null) !== 1 || ($parent['revision'] ?? null) !== ($operation['revision'] ?? null)
            || ($parent['account_id'] ?? null) !== ($operation['account_id'] ?? null)
            || ! in_array($operation['document_id'], $parent['document_ids'] ?? [], true)) return null;
        $document = $profile->documents()->whereKey($operation['document_id'] ?? 0)->lockForUpdate()->first();
        if ($document === null || ! $this->matchesFileBinding($document, $operation)
            || ($operation['user_id'] ?? null) !== (int) $profile->user_id
            || ($operation['profile_id'] ?? null) !== (int) $profile->id
            || ($operation['environment'] ?? null) !== (app()->environment('production') ? 'production' : 'sandbox')
            || ($operation['client_fingerprint'] ?? null) !== hash('sha256', $this->clientId())
            || ! UserProviderAccount::query()->whereKey($operation['account_id'] ?? 0)->where('user_id', $profile->user_id)
                ->where('provider_id', $operation['provider_id'])->where('external_reference', $operation['account_reference'])->exists()) return null;
        $url = $this->url((string) config('services.nium.file_create_endpoint'), ['clientHashId' => $this->clientId()]);
        if (($operation['endpoint_fingerprint'] ?? null) !== hash('sha256', $url)
            || ($operation['endpoint_path'] ?? null) !== $this->safeEndpointPath($url)) return null;
        $logs = ApiRequestLog::query()->with('niumExchangeEvidence')->where('provider_id', $operation['provider_id'])
            ->where('user_id', $profile->user_id)->where('request_method', 'POST')->where('request_url', $operation['endpoint_path'])
            ->where('request_body->kyc_document_id', $document->id)->where('request_headers->x-request-id', $operation['request_id'] ?? '')->get();
        if ($logs->count() !== 1) return null;
        $log = $logs->sole();
        $exchange = $this->verifiedUploadExchange($log);
        $id = $exchange['response']['id'] ?? null;
        if (! is_array($exchange['request']['operation'] ?? null)) return null;
        foreach (['token', 'identity', 'parent_token', 'request_id', 'user_id', 'provider_id', 'profile_id',
            'submission_id', 'revision', 'account_id', 'document_id', 'document_owner_id', 'document_type', 'environment', 'client_fingerprint'] as $key) {
            if (! array_key_exists($key, $operation) || ! array_key_exists($key, $exchange['request']['operation'] ?? [])
                || $operation[$key] !== $exchange['request']['operation'][$key]) return null;
        }
        if ($exchange === null || ! is_string($id) || ! Str::isUuid($id)
            || ($operation['request_body_sha256'] ?? null) !== $log->niumExchangeEvidence->request_body_sha256
            || data_get($exchange, 'request.parts.0.file_sha256') !== $operation['file_hash']
            || ! $this->ownedUploadEvidence($log, $document, $id)
            || ! in_array($exchange['response']['state'] ?? null, ['AVAILABLE', 'PROCESSING'], true)) return null;
        $existingId = $this->metadataString($document, 'nium_file_id');
        if (($existingId !== null && $existingId !== $id)
            || KycDocument::query()->where('metadata->nium_file_id', $id)->whereKeyNot($document->id)->exists()) return null;
        // Re-read the actual owned bytes; document metadata alone cannot establish integrity for recovery.
        try { $stream = $this->verifiedFileStream($operation); } catch (\Throwable) { return null; }
        fclose($stream);
        $this->persistApprovedFile($document, $this->sanitizeCreateResponse($exchange['response']), $operation, true);
        \App\Models\AuditLog::query()->create(['user_id' => $profile->user_id, 'action' => 'kyc.document_upload.recovered_from_retained_response',
            'entity_type' => 'kyc_provider_submission', 'entity_id' => (string) $operation['submission_id'],
            'new_data' => ['document_id' => $document->id, 'token' => $operation['token'], 'request_id' => $operation['request_id'],
                'api_request_log_id' => $log->id, 'approval_revision' => $operation['revision']]]);
        return (int) $log->id;
    }

    /** Internal inspection only: never return these retained bodies through an API. No writes/I/O to Nium. */
    public function inspectBoundUpload(array $operation, KycProfile $profile): ?array
    {
        OwnerFirst::current([$profile->user_id]);
        try {
            foreach (['token', 'parent_token', 'request_id', 'revision'] as $field) {
                if (! is_string($operation[$field] ?? null) || ! Str::isUuid($operation[$field])) return null;
            }
            foreach (['user_id', 'provider_id', 'profile_id', 'submission_id', 'account_id', 'document_id', 'file_size'] as $field) {
                if (! is_int($operation[$field] ?? null) || $operation[$field] <= 0) return null;
            }
            foreach (['file_hash', 'client_fingerprint', 'endpoint_fingerprint', 'request_body_sha256'] as $field) {
                if (! is_string($operation[$field] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $operation[$field])) return null;
            }
            if (($operation['operation'] ?? null) !== 'document_upload'
                || ($operation['user_id'] ?? null) !== (int) $profile->user_id
                || ($operation['profile_id'] ?? null) !== (int) $profile->id
                || ($operation['environment'] ?? null) !== (app()->environment('production') ? 'production' : 'sandbox')
                || $operation['client_fingerprint'] !== hash('sha256', $this->clientId())
                || ($operation['identity'] ?? null) !== 'document:'.$operation['document_id'].':'.$operation['revision'].':'.$operation['file_hash']) return null;
            $submission = \App\Models\KycProviderSubmission::query()->whereKey($operation['submission_id'])
                ->where('user_id', $profile->user_id)->where('provider_id', $operation['provider_id'])
                ->where('kyc_profile_id', $profile->id)->lockForUpdate()->sole();
            $parent = data_get($submission->metadata, 'kyc_operations.'.$operation['parent_token']);
            if (! is_array($parent) || ($parent['token'] ?? null) !== $operation['parent_token']
                || ($parent['operation'] ?? null) !== 'document_preparation' || ($parent['document_group_version'] ?? null) !== 1
                || ! is_array($parent['document_ids'] ?? null) || ! array_is_list($parent['document_ids'])
                || ! in_array($operation['document_id'], $parent['document_ids'], true)) return null;
            foreach (['user_id', 'provider_id', 'profile_id', 'submission_id', 'revision', 'account_id', 'account_reference'] as $field) {
                if (! array_key_exists($field, $operation) || ! array_key_exists($field, $parent)
                    || $parent[$field] !== $operation[$field]) return null;
            }
            $account = UserProviderAccount::query()->whereKey($operation['account_id'])->where('user_id', $profile->user_id)
                ->where('provider_id', $operation['provider_id'])->where('external_reference', $operation['account_reference'])->sole();
            if (! is_string($operation['account_reference']) || $operation['account_reference'] === ''
                || (int) $submission->provider_account_id !== (int) $account->id) return null;
            $document = $profile->documents()->whereKey($operation['document_id'])->lockForUpdate()->sole();
            if (! $this->matchesFileBinding($document, $operation)
                || ! in_array($document->status, ['approved', 'verified'], true)
                || ($document->kyc_related_person_id !== null && ! $profile->relatedPersons()->whereKey($document->kyc_related_person_id)->exists())
                || ! app(NiumCustomerDocumentResolver::class)->forProfile($profile->fresh())->contains('id', $document->id)) return null;
            $url = $this->url((string) config('services.nium.file_create_endpoint'), ['clientHashId' => $this->clientId()]);
            if (($operation['endpoint_path'] ?? null) !== $this->safeEndpointPath($url)
                || $operation['endpoint_fingerprint'] !== hash('sha256', $url)) return null;
            // Global request-ID uniqueness prevents adopting an exchange from another document/owner.
            $logs = ApiRequestLog::query()->where('request_headers->x-request-id', $operation['request_id'])->lockForUpdate()->get();
            if ($logs->count() !== 1) return null;
            $log = $logs->sole();
            $evidences = \App\Models\NiumApiExchangeEvidence::query()->where('api_request_log_id', $log->id)->lockForUpdate()->get();
            if ($evidences->count() !== 1 || (int) $log->user_id !== (int) $profile->user_id
                || (int) $log->provider_id !== $operation['provider_id'] || $log->request_method !== 'POST'
                || $log->request_url !== $operation['endpoint_path']
                || data_get($log->request_body, 'kyc_document_id') !== $operation['document_id']) return null;
            $evidence = $evidences->sole();
            if ($evidence->response_received !== true || $evidence->capture_version !== 1
                || $evidence->request_method !== 'POST' || $evidence->request_url !== $log->request_url) return null;
            $decoded = [];
            $rawBodies = [];
            foreach (['request', 'response'] as $side) {
                $raw = $evidence->{'raw_'.$side.'_body'};
                if (! is_string($raw) || strlen($raw) !== $evidence->{$side.'_byte_length'}
                    || ! is_string($evidence->{$side.'_body_sha256'})
                    || ! hash_equals($evidence->{$side.'_body_sha256'}, hash('sha256', $raw))) return null;
                $rawBodies[$side] = $raw;
                $headers = $evidence->{$side.'_headers'};
                if (! is_array($headers) || ! is_string($evidence->{$side.'_headers_sha256'})
                    || ! hash_equals($evidence->{$side.'_headers_sha256'}, hash('sha256', json_encode($headers,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))) return null;
            }
            $decoded['request'] = json_decode($rawBodies['request'], true, 40, JSON_THROW_ON_ERROR);
            if (! is_array($decoded['request']) || array_is_list($decoded['request'])) return null;
            $response = app(NiumDocumentUploadOutcomePolicy::class)->inspectResponse(
                $rawBodies['response'], $evidence->response_headers, $evidence->response_content_type);
            if ($response === null) return null;
            $decoded['response'] = $response['json'];
            if (data_get($evidence->request_headers, 'x-request-id') !== [$operation['request_id']]
                || $operation['request_body_sha256'] !== $evidence->request_body_sha256
                || ($decoded['request']['capture_type'] ?? null) !== 'multipart_metadata') return null;
            foreach (['token', 'identity', 'parent_token', 'request_id', 'user_id', 'provider_id', 'profile_id',
                'submission_id', 'revision', 'account_id', 'document_id', 'document_owner_id', 'document_type', 'environment', 'client_fingerprint'] as $field) {
                if (! array_key_exists($field, $operation) || ! array_key_exists($field, $decoded['request']['operation'] ?? [])
                    || $operation[$field] !== $decoded['request']['operation'][$field]) return null;
            }
            $parts = collect($decoded['request']['parts'] ?? []);
            $files = $parts->where('name', 'file')->values();
            $metadata = $parts->where('name', 'metadata')->values();
            if ($parts->count() !== 2 || $files->count() !== 1 || $metadata->count() !== 1
                || data_get($files->first(), 'document_id') !== $operation['document_id']
                || data_get($files->first(), 'file_sha256') !== $operation['file_hash']
                || data_get($files->first(), 'byte_length') !== $operation['file_size']
                || data_get($files->first(), 'contents_included') !== false
                || data_get($metadata->first(), 'body.documentType') !== $this->documentType($document)
                || data_get($metadata->first(), 'body.isVerified') !== true
                || data_get($metadata->first(), 'body.environment') !== $operation['environment']) return null;
            $stream = $this->verifiedFileStream($operation);
            fclose($stream);
            return ['log' => $log, 'evidence' => $evidence, 'response' => $decoded['response'],
                'response_format' => $response['format'], 'raw_response' => $rawBodies['response'],
                'request' => $decoded['request'], 'endpoint_https' => parse_url($url, PHP_URL_SCHEME) === 'https',
                'document' => $document, 'parent' => $parent];
        } catch (\Throwable) {
            return null;
        }
    }

    private function matchesFileBinding(KycDocument $document, array $operation): bool
    {
        $current = ['document_id' => (int) $document->id,
            'document_owner_id' => $document->kyc_related_person_id === null ? null : (int) $document->kyc_related_person_id,
            'document_type' => (string) $document->type, 'document_type_override' => data_get($document->metadata, 'nium_document_type'),
            'storage_disk' => (string) ($document->storage_disk ?: config('services.kyc.documents_disk', 'kyc_private')),
            'file_path' => (string) $document->file_path, 'file_hash' => (string) $document->file_hash,
            'file_size' => (int) $document->file_size, 'mime_type' => (string) $document->mime_type,
            'original_name' => (string) $document->original_name];
        foreach ($current as $key => $value) if (! array_key_exists($key, $operation) || $operation[$key] !== $value) return false;
        return (int) $document->kyc_profile_id === ($operation['profile_id'] ?? null);
    }

    private function persistApprovedFile(KycDocument $document, array $data, array $operation, bool $recovered = false): void
    {
        OwnerFirst::current([$operation['user_id']]);
        $document = KycDocument::query()->whereKey($document->id)->where('kyc_profile_id', $operation['profile_id'])->lockForUpdate()->sole();
        $id = $this->metadataString($document, 'nium_file_id');
        if (! $this->matchesFileBinding($document, $operation) || ($id !== null && $id !== $data['id'])
            || KycDocument::query()->where('metadata->nium_file_id', $data['id'])->whereKeyNot($document->id)->exists()) {
            throw new RuntimeException('The retained upload conflicts with document ownership or an existing file identifier.');
        }
        $metadata = (array) $document->metadata;
        // Never overwrite a newer polled state when only releasing an interrupted dispatch fence.
        $document->update(['metadata' => [...$metadata, 'nium_file_id' => $data['id'],
            'nium_file_state' => $id === null ? $data['state'] : ($metadata['nium_file_state'] ?? $data['state']),
            'nium_uploaded_at' => $metadata['nium_uploaded_at'] ?? now()->toISOString(),
            'nium_last_checked_at' => $metadata['nium_last_checked_at'] ?? now()->toISOString(),
            ...($recovered ? ['nium_file_recovery_requires_verification' => true] : [])]]);
    }

    private function ownedUploadEvidence(ApiRequestLog $log, KycDocument $document, string $id): bool
    {
        $exchange = $this->verifiedUploadExchange($log);
        $path = $this->safeEndpointPath($this->url((string) config('services.nium.file_create_endpoint'), ['clientHashId' => $this->clientId()]));
        $parts = collect($exchange['request']['parts'] ?? []);
        $file = $parts->where('name', 'file')->values();
        $metadata = $parts->where('name', 'metadata')->values();
        return $exchange !== null && $log->request_url === $path && $log->request_method === 'POST'
            && ($exchange['request']['capture_type'] ?? null) === 'multipart_metadata'
            && $file->count() === 1 && $metadata->count() === 1
            && data_get($file->first(), 'document_id') === (int) $document->id
            && data_get($file->first(), 'byte_length') === (int) $document->file_size
            && (data_get($file->first(), 'file_sha256') === null || data_get($file->first(), 'file_sha256') === (string) $document->file_hash)
            && data_get($metadata->first(), 'body.documentType') === $this->documentType($document)
            && data_get($metadata->first(), 'body.isVerified') === true
            && data_get($metadata->first(), 'body.environment') === (app()->environment('production') ? 'production' : 'sandbox')
            && ($exchange['response']['id'] ?? null) === $id;
    }

    private function verifiedUploadExchange(ApiRequestLog $log): ?array
    {
        try {
            $evidence = $log->niumExchangeEvidence;
            if ($log->is_success !== true || $log->response_status < 200 || $log->response_status >= 300
                || $evidence?->response_received !== true || $evidence->capture_version !== 1
                || $evidence->request_method !== $log->request_method || $evidence->request_url !== $log->request_url) return null;
            $result = [];
            foreach (['request', 'response'] as $side) {
                $raw = $evidence->{'raw_'.$side.'_body'};
                if (! is_string($raw) || strlen($raw) !== $evidence->{$side.'_byte_length'}
                    || ! is_string($evidence->{$side.'_body_sha256'}) || ! hash_equals($evidence->{$side.'_body_sha256'}, hash('sha256', $raw))) return null;
                if ($side === 'request' && $raw === '' && $log->request_method === 'GET') {
                    $result[$side] = [];
                    continue;
                }
                $result[$side] = json_decode($raw, true);
                if (! is_array($result[$side]) || array_is_list($result[$side])) return null;
            }
            $headers = $evidence->request_headers;
            $requestId = data_get($log->request_headers, 'x-request-id');
            if (! is_array($headers) || ! is_string($evidence->request_headers_sha256)
                || ! is_string($requestId) || ! Str::isUuid($requestId)
                || ! hash_equals($evidence->request_headers_sha256, hash('sha256', json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))
                || data_get($headers, 'x-request-id.0') !== $requestId) return null;
            return $result;
        } catch (\Throwable) {
            return null; // Corrupt encrypted/JSON evidence cannot release a dispatch fence.
        }
    }

    public function fetchFileDetails(string $fileId, ?User $user = null): array
    {
        return $this->fetchFileDetailsRequest($fileId, $user);
    }

    public function refreshDocumentState(KycDocument $document, ?User $user = null): array
    {
        $fileId = $this->metadataString($document, 'nium_file_id');

        if ($fileId === null) {
            throw new RuntimeException('The KYC document does not have a Nium file id.');
        }

        $details = $this->fetchFileDetailsRequest(
            $fileId,
            $user ?? $document->kycProfile?->user,
            $document,
        );
        $now = now()->toISOString();
        $metadata = [
            ...(array) $document->metadata,
            'nium_file_state' => $details['state'] ?? null,
            'nium_last_checked_at' => $now,
        ];

        if (
            strtoupper((string) ($details['state'] ?? '')) === 'AVAILABLE'
            && $this->metadataString($document, 'nium_available_at') === null
        ) {
            $metadata['nium_available_at'] = $now;
        }

        $document->forceFill(['metadata' => $metadata])->save();

        return $details;
    }

    private function fetchFileDetailsRequest(
        string $fileId,
        ?User $user = null,
        ?KycDocument $document = null,
    ): array {
        $fileId = trim($fileId);

        if ($fileId === '' || ! Str::isUuid($fileId)) {
            throw new RuntimeException('The Nium file id is invalid.');
        }

        $requestId = (string) Str::uuid();
        $url = $this->url(
            (string) config('services.nium.file_details_endpoint'),
            [
                'clientHashId' => $this->clientId(),
                'fileId' => $fileId,
            ],
        );
        $startedAt = microtime(true);
        $requestHeaders = $this->headers($requestId);
        try {
            $response = Http::timeout((int) config('services.nium.timeout', 30))
                ->acceptJson()
                ->withHeaders($requestHeaders)
                ->get($url);
        } catch (ConnectionException $exception) {
            $this->logConnectionFailure(
                method: 'GET',
                url: $url,
                requestId: $requestId,
                durationMs: $this->durationMs($startedAt),
                user: $user,
                document: $document,
                rawRequestBody: '',
                requestContentType: null,
                requestHeaders: $requestHeaders,
            );

            throw $exception;
        }
        $data = $this->decodedResponse($response);

        $this->logResponse(
            method: 'GET',
            url: $url,
            requestId: $requestId,
            fileId: $fileId,
            state: $this->responseString($data, 'state'),
            response: $response,
            durationMs: $this->durationMs($startedAt),
            user: $user,
            document: $document,
            rawRequestBody: '',
            requestContentType: null,
            requestHeaders: $requestHeaders,
        );

        if (! $response->successful()) {
            throw new RuntimeException("Nium file details request failed with HTTP status {$response->status()}.");
        }

        $sanitized = $this->sanitizeDetailsResponse($data);

        if (! hash_equals($fileId, $sanitized['id'])) {
            throw new RuntimeException('Nium file details returned a mismatching file id.');
        }

        return $sanitized;
    }

    private function createMetadata(KycDocument $document, string $fileName, string $fileType): array
    {
        $documentType = $this->documentType($document);

        return [
            'documentType' => $documentType,
            'fileName' => $fileName,
            'fileType' => $fileType,
            'description' => $documentType === 'business_registration_doc'
                ? 'KYB document'
                : 'KYC document',
            'environment' => app()->environment('production') ? 'production' : 'sandbox',
            'isVerified' => in_array(
                strtolower(trim((string) $document->status)),
                ['approved', 'verified'],
                true,
            ),
            'label' => $this->label($document),
        ];
    }

    private function documentType(KycDocument $document): string
    {
        $type = strtolower(trim((string) $document->type));
        $mapped = match ($type) {
            'business_registration', 'certificate_of_incorporation' => 'business_registration_doc',
            'passport_front', 'passport_back', 'passport' => 'passport',
            'national_id_front', 'national_id_back', 'national_id' => 'national_id',
            'drivers_license_front', 'drivers_license_back', 'drivers_license' => 'drivers_license',
            default => null,
        };

        if ($mapped !== null) {
            return $mapped;
        }

        $override = $this->metadataString($document, 'nium_document_type');

        return $this->safeIdentifier($override ?? $type, 'document');
    }

    private function fileName(KycDocument $document, string $path): string
    {
        $candidate = trim((string) $document->original_name);

        if ($candidate === '') {
            $candidate = basename(str_replace('\\', '/', $path));
        }

        $candidate = basename(str_replace('\\', '/', $candidate));
        $candidate = preg_replace('/[\x00-\x1F\x7F]/', '', $candidate) ?? '';
        $candidate = trim($candidate);

        return $candidate !== ''
            ? Str::limit($candidate, 255, '')
            : 'kyc-document-'.$document->getKey();
    }

    private function fileType(KycDocument $document, string $diskName, string $path): string
    {
        $candidate = strtolower(trim((string) $document->mime_type));

        if ($candidate === '') {
            $detected = Storage::disk($diskName)->mimeType($path);
            $candidate = is_string($detected) ? strtolower(trim($detected)) : '';
        }

        return preg_match('#^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$#', $candidate) === 1
            ? Str::limit($candidate, 100, '')
            : 'application/octet-stream';
    }

    private function label(KycDocument $document): string
    {
        $label = Str::slug(str_replace('_', '-', (string) $document->type));

        return $label !== '' ? Str::limit($label, 100, '') : 'document';
    }

    private function sanitizeCreateResponse(array $data): array
    {
        $id = $this->responseString($data, 'id');

        if ($id === null) {
            throw new RuntimeException('Nium file creation response did not include an id.');
        }

        return array_filter([
            'id' => $id,
            'description' => $this->responseString($data, 'description', 500),
            'state' => $this->responseString($data, 'state', 100),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function sanitizeDetailsResponse(array $data): array
    {
        $id = $this->responseString($data, 'id');

        if ($id === null) {
            throw new RuntimeException('Nium file details response did not include an id.');
        }

        $state = $this->responseString($data, 'state', 100);

        if ($state === null) {
            throw new RuntimeException('Nium file details response did not include a state.');
        }

        $size = $data['size'] ?? null;
        $size = is_numeric($size) && (int) $size >= 0 ? (int) $size : null;

        return array_filter([
            'id' => $id,
            'name' => $this->responseString($data, 'name', 255),
            'size' => $size,
            'mimeType' => $this->responseString($data, 'mimeType', 100),
            'state' => $state,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function decodedResponse(Response $response): array
    {
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function responseString(array $data, string $key, int $limit = 255): ?string
    {
        $value = $data[$key] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $value = preg_replace('/[\x00-\x1F\x7F]/', ' ', trim((string) $value)) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return $value !== '' ? Str::limit($value, $limit, '') : null;
    }

    private function metadataString(KycDocument $document, string $key): ?string
    {
        $value = ((array) $document->metadata)[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function safeIdentifier(string $value, string $fallback): string
    {
        $value = trim($value);

        return preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $value) === 1 ? $value : $fallback;
    }

    private function headers(string $requestId): array
    {
        $apiKey = (string) config('services.nium.auth.header_value', '');

        if ($apiKey === '') {
            throw new RuntimeException('Nium API authentication is not configured.');
        }

        return [
            'x-api-key' => $apiKey,
            'x-request-id' => $requestId,
        ];
    }

    private function clientId(): string
    {
        $clientId = trim((string) config('services.nium.client_id', ''));

        if ($clientId === '') {
            throw new RuntimeException('Nium client id is not configured.');
        }

        return $clientId;
    }

    private function url(string $endpoint, array $replacements): string
    {
        $baseUrl = rtrim(trim((string) config('services.nium.file_base_url', '')), '/');
        $parts = parse_url($baseUrl);

        if (
            $baseUrl === ''
            || ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || blank($parts['host'] ?? null)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new RuntimeException('Nium file base URL must be a safe HTTPS URL.');
        }

        $endpoint = trim($endpoint);

        if (
            $endpoint === ''
            || ! str_starts_with($endpoint, '/')
            || str_starts_with($endpoint, '//')
            || preg_match('/[\x00-\x20]/', $endpoint) === 1
            || preg_match('#^https?://#i', $endpoint) === 1
        ) {
            throw new RuntimeException('Nium file endpoint must be a safe relative path.');
        }

        foreach ($replacements as $key => $value) {
            $value = trim((string) $value);

            if ($value === '') {
                throw new RuntimeException("Nium file endpoint replacement [{$key}] is empty.");
            }

            $endpoint = str_replace('{'.$key.'}', rawurlencode($value), $endpoint);
        }

        if (preg_match('/\{[^}]+\}/', $endpoint) === 1) {
            throw new RuntimeException('Nium file endpoint contains an unresolved placeholder.');
        }

        return $baseUrl.$endpoint;
    }

    private function logResponse(
        string $method,
        string $url,
        string $requestId,
        ?string $fileId,
        ?string $state,
        Response $response,
        int $durationMs,
        ?User $user,
        ?KycDocument $document,
        ?string $rawRequestBody,
        ?string $requestContentType,
        array $requestHeaders,
    ): void {
        $provider = IntegrationProvider::query()->where('code', 'nium')->first();

        if ($provider === null) {
            return;
        }

        DB::transaction(function () use ($provider, $user, $method, $url, $requestId, $document, $response, $fileId, $state, $durationMs, $requestContentType, $rawRequestBody, $requestHeaders): void {
            $log = ApiRequestLog::create([
                'provider_id' => $provider->id,
                'user_id' => $user?->id,
                'request_method' => $method,
                'request_url' => $this->safeEndpointPath($url),
                'request_headers' => ['x-request-id' => $requestId],
                'request_body' => array_filter([
                    'kyc_document_id' => $document?->id,
                ], static fn (mixed $value): bool => $value !== null),
                'response_status' => $response->status(),
                'response_headers' => array_filter([
                    'x-request-id' => $response->header('x-request-id'),
                    'content-type' => $response->header('content-type'),
                ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                'response_body' => array_filter([
                    'nium_file_id' => $fileId,
                    'state' => $state,
                ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                'duration_ms' => $durationMs,
                'is_success' => $response->successful(),
            ]);

            $this->evidenceStore->persist(
                log: $log,
                requestMethod: $method,
                requestUrl: $this->safeEndpointPath($url),
                requestContentType: $requestContentType,
                responseContentType: $response->header('content-type'),
                rawRequestBody: $rawRequestBody,
                rawResponseBody: $response->body(),
                requestHeaders: $requestHeaders,
                responseHeaders: $response->headers(),
                responseReceived: true,
            );
        }, 3);
    }

    private function logConnectionFailure(
        string $method,
        string $url,
        string $requestId,
        int $durationMs,
        ?User $user,
        ?KycDocument $document,
        ?string $rawRequestBody,
        ?string $requestContentType,
        array $requestHeaders,
    ): void {
        $provider = IntegrationProvider::query()->where('code', 'nium')->first();

        if ($provider === null) {
            return;
        }

        DB::transaction(function () use ($provider, $user, $method, $url, $requestId, $document, $durationMs, $requestContentType, $rawRequestBody, $requestHeaders): void {
            $log = ApiRequestLog::create([
                'provider_id' => $provider->id,
                'user_id' => $user?->id,
                'request_method' => $method,
                'request_url' => $this->safeEndpointPath($url),
                'request_headers' => ['x-request-id' => $requestId],
                'request_body' => array_filter([
                    'kyc_document_id' => $document?->id,
                ], static fn (mixed $value): bool => $value !== null),
                'response_headers' => [],
                'response_body' => [],
                'duration_ms' => $durationMs,
                'is_success' => null,
            ]);

            $this->evidenceStore->persist(
                log: $log,
                requestMethod: $method,
                requestUrl: $this->safeEndpointPath($url),
                requestContentType: $requestContentType,
                responseContentType: null,
                rawRequestBody: $rawRequestBody,
                rawResponseBody: null,
                requestHeaders: $requestHeaders,
                responseHeaders: [],
                responseReceived: false,
            );
        }, 3);
    }

    private function safeEndpointPath(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');

        return preg_replace('#/client/[^/]+#i', '/client/[REDACTED]', $path) ?: '/';
    }

    private function durationMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
