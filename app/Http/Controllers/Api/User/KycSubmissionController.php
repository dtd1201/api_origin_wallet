<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\KycProfile;
use App\Models\KycDocumentUpload;
use App\Models\KycProfileCorrection;
use App\Models\KycRequirement;
use App\Models\User;
use App\Services\Aml\AmlScreeningService;
use App\Services\Compliance\ComplianceEvidenceService;
use App\Services\Kyc\BusinessRegistryVerificationService;
use App\Services\Kyc\KycRequirementPolicy;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Nium\NiumCurrentBiometricKyc;
use App\Services\Nium\NiumRegionResolver;
use App\Support\KycAuditProjection;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KycSubmissionController extends Controller
{
    private const SG_CORPORATE_BUSINESS_ADDRESS_KEYS = [
        'address_line1',
        'address_line2',
        'city',
        'state',
        'postal_code',
        'country_code',
    ];

    public function show(User $user, NiumCurrentBiometricKyc $currentBiometricKyc): JsonResponse
    {
        $user->load(
            'kycProfile.documents',
            'kycProfile.relatedPersons.documents',
            'kycProfile.companyDirectors.documents',
            'kycProfile.requirements',
            'kycProfile.amlScreenings.matches',
            'kycProfile.reviewedBy',
        );

        return response()->json([
            'kyc_status' => $user->kyc_status,
            'kyc_profile' => app(KycRequirementPolicy::class)->project($user->kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($user->kycProfile),
            'biometric_kyc' => $currentBiometricKyc->forUser($user),
            'applicant_kyc' => app(\App\Services\Nium\NiumHkApprovedKycWorkflow::class)->statusFor($user),
        ]);
    }

    public function uploadDocument(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'max:100'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf,mp4,mov,webm', 'max:20480'],
            'subject_type' => ['nullable', 'string', Rule::in([
                'applicant',
                'business',
                'authorized_representative',
                'beneficial_owner',
                'agent',
            ])],
            'side' => ['nullable', 'string', 'max:20'],
            'issuing_country_code' => ['nullable', 'string', 'size:2'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'issued_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'metadata' => ['sometimes', 'array'],
            'metadata.resubmission_requirement_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $correctionId = data_get($validated, 'metadata.correction_id');
        $correction = null;
        if ($correctionId !== null) {
            $correction = KycProfileCorrection::query()
                ->whereKey($correctionId)
                ->where('status', 'requested')
                ->where('active_slot', 1)
                ->whereHas('kycProfile', fn ($query) => $query->where('user_id', $user->id))
                ->first();
            if (! $correction instanceof KycProfileCorrection) {
                throw ValidationException::withMessages(['metadata.correction_id' => 'The KYC update request is not open for this customer.']);
            }
        }

        $requirementBinding = null;
        if (isset($validated['metadata']['resubmission_requirement_id'])) {
            if ($correction !== null) {
                throw ValidationException::withMessages(['metadata' => 'An upload cannot belong to both a requirement and an Identity Correction.']);
            }
            if (array_diff(array_keys($validated['metadata']), ['resubmission_requirement_id', 'resubmission_requirement_key', 'document_type']) !== []) {
                throw ValidationException::withMessages(['metadata' => 'Requirement uploads cannot supply provider or ownership metadata.']);
            }
            $requirementBinding = OwnerFirst::users([$user->id], function () use ($user, $validated): array {
                $profile = $user->kycProfile()->lockForUpdate()->firstOrFail();
                $profile->load(['documents', 'relatedPersons', 'requirements']);
                $requirement = $profile->requirements->firstWhere('id', (int) $validated['metadata']['resubmission_requirement_id']);
                abort_if($requirement === null, 404);
                $target = $this->openRequirementTarget($profile, $requirement);
                if ($target['kind'] !== 'document' || $validated['type'] !== $target['document_type']) {
                    throw ValidationException::withMessages(['type' => 'Upload the document type requested by the reviewer.']);
                }
                if ((isset($validated['metadata']['document_type']) && $validated['metadata']['document_type'] !== $target['document_type'])
                    || (isset($validated['metadata']['resubmission_requirement_key']) && $validated['metadata']['resubmission_requirement_key'] !== $requirement->key)) {
                    throw ValidationException::withMessages(['metadata' => 'The upload metadata conflicts with this request.']);
                }
                return $this->requirementUploadBinding($user, $profile, $requirement, $target);
            });
            $validated['subject_type'] = $requirementBinding['document_subject_type'];
            $validated['metadata'] = ['resubmission_requirement_id' => $requirementBinding['requirement_id'],
                'related_person_id' => $requirementBinding['related_person_id'], 'document_type' => $requirementBinding['document_type']];
        }

        $file = $request->file('file');
        $disk = (string) config('services.kyc.documents_disk', 'kyc_private');
        $fileHash = hash_file('sha256', $file->getRealPath());
        $extension = $file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin';
        $safeType = Str::slug((string) $validated['type']) ?: 'document';
        $path = sprintf(
            'kyc/%d/documents/%s-%s-%s.%s',
            $user->id,
            $fileHash,
            $safeType,
            (string) Str::uuid(),
            $extension,
        );

        $upload = null;
        if ($correction instanceof KycProfileCorrection || $requirementBinding !== null) {
            $upload = KycDocumentUpload::query()->create([
                'user_id' => $user->id,
                'storage_disk' => $disk,
                'file_path' => $path,
                'file_hash' => $fileHash,
                'mime_type' => (string) $file->getMimeType(),
                'file_size' => (int) $file->getSize(),
                'status' => 'uploading',
                'expires_at' => now()->addDays(max(1, (int) config('services.kyc.correction_upload_retention_days', 7))),
            ]);
        }

        try {
            Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));
            $upload?->update(['status' => 'uploaded']);
        } catch (\Throwable $exception) {
            $upload?->update(['status' => 'failed']);
            throw $exception;
        }

        $document = array_filter([
            'type' => $validated['type'],
            'file_url' => route('kyc-documents.show', [
                'user' => $user,
                'artifactHash' => $fileHash,
            ]),
            'storage_disk' => $disk,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
            'file_hash' => $fileHash,
            'side' => $validated['side'] ?? null,
            'document_number' => $validated['document_number'] ?? null,
            'issuing_country_code' => isset($validated['issuing_country_code'])
                ? strtoupper((string) $validated['issuing_country_code'])
                : null,
            'issued_at' => $validated['issued_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
            'metadata' => array_filter([
                ...($validated['metadata'] ?? []),
                'subject_type' => $validated['subject_type'] ?? null,
                'uploaded_at' => now()->toISOString(),
            ], static fn ($value) => $value !== null && $value !== ''),
        ], static fn ($value) => $value !== null && $value !== '');

        if ($requirementBinding !== null) {
            $document['metadata']['requirement_upload_receipt'] = Crypt::encryptString(json_encode([
                'purpose' => 'kyc_requirement_upload', 'binding' => $requirementBinding,
                'artifact' => app(KycRequirementPolicy::class)->fingerprint($document),
                'expires_at' => $upload->expires_at->getTimestamp(),
            ], JSON_THROW_ON_ERROR));
        }

        return response()->json([
            'message' => 'KYC document uploaded successfully.',
            'document' => $document,
        ], 201);
    }

    public function showDocument(Request $request, User $user, string $artifactHash): StreamedResponse
    {
        $authenticatedUser = $request->user();

        if (! $authenticatedUser instanceof User) {
            abort(401);
        }

        $authenticatedUser->loadMissing('roles');

        if ($authenticatedUser->id !== $user->id
            && (! $authenticatedUser->isAdmin() || ! $authenticatedUser->hasPermission('kyc.view'))) {
            abort(403);
        }

        $document = $user->kycProfile?->documents()
            ->where('file_hash', $artifactHash)
            ->first();

        if ($document === null && $user->kycProfile !== null) {
            $document = \App\Models\KycCompanyDirectorDocument::query()
                ->where('file_hash', $artifactHash)
                ->whereHas(
                    'companyDirector',
                    fn ($query) => $query->where('kyc_profile_id', $user->kycProfile->id),
                )
                ->first();
        }

        $disk = (string) ($document?->storage_disk ?: config('services.kyc.documents_disk', 'kyc_private'));
        $path = (string) ($document?->file_path ?: $this->uploadedDocumentPath($disk, $user, $artifactHash));

        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            abort(404);
        }

        return Storage::disk($disk)->response(
            $path,
            $document?->original_name ?: basename($path),
            [
                'Content-Type' => $document?->mime_type ?: (Storage::disk($disk)->mimeType($path) ?: 'application/octet-stream'),
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function submit(
        Request $request,
        User $user,
        AmlScreeningService $amlScreeningService,
        BusinessRegistryVerificationService $businessRegistryVerificationService,
        NiumRegionResolver $regionResolver,
    ): JsonResponse {
        $request->validate([
            'applicant_kyc_method' => ['prohibited'],
            'approved_applicant_kyc_method' => ['prohibited'],
            'metadata.approved_applicant_kyc_method' => ['prohibited'],
            'metadata.applicant_kyc_method' => ['prohibited'],
        ]);
        $this->validateNiumRegionInput($request, $regionResolver);
        $validated = $request->validate($this->rules($request, $user, $regionResolver));
        $this->validatePassportNamePairs($validated);
        if ($user->kycProfile === null && ($validated['applicant_type'] ?? null) === 'business'
            && strtoupper((string) data_get($validated, 'metadata.nium_region')) === 'HK'
            && strtolower((string) data_get($validated, 'metadata.nium_kyc_type')) === 'full') {
            $people = collect($validated['related_persons'] ?? []);
            $applicants = $people->filter(fn ($person): bool => ($person['relationship_type'] ?? '') === 'applicant'
                && (float) ($person['ownership_percentage'] ?? 0) > 0);
            if ($applicants->isEmpty()) $applicants = $people->filter(fn ($person): bool =>
                ($person['relationship_type'] ?? '') === 'beneficial_owner' && (float) ($person['ownership_percentage'] ?? 0) > 0);
            if ($applicants->count() !== 1) {
                throw ValidationException::withMessages(['related_persons' => 'An unambiguous Applicant is required for the approved HK Manual KYC contract.']);
            }
            $addresses = collect($applicants->sole()['documents'] ?? [])->filter(fn ($document): bool =>
                ($document['type'] ?? '') === 'proof_of_address'
                && data_get($document, 'metadata.nium_document_type', 'proof_of_address') === 'proof_of_address'
                && filled($document['file_url'] ?? null));
            if ($addresses->count() !== 1) {
                throw ValidationException::withMessages(['related_persons' => 'Upload one residential Proof of Address for the exact Applicant. Business Address Proof cannot substitute.']);
            }
        }


        if ($request->input('applicant_type') === 'business'
            && strtoupper((string) data_get($request->all(), 'metadata.nium_region')) === 'HK') {
            $ubos = collect($validated['related_persons'] ?? [])
                ->filter(fn (array $person): bool => in_array(strtolower((string) ($person['relationship_type'] ?? '')), ['beneficial_owner', 'ubo'], true));
            if ($ubos->contains(fn (array $person): bool => ! is_numeric($person['ownership_percentage'] ?? null)
                || (float) $person['ownership_percentage'] <= 0
                || (float) $person['ownership_percentage'] > 100)) {
                throw ValidationException::withMessages(['related_persons' => 'Each beneficial owner ownership percentage must be greater than 0 and no more than 100%.']);
            }
            $ownershipTotal = $ubos->sum(fn (array $person): float => (float) ($person['ownership_percentage'] ?? 0));
            if ($ownershipTotal > 100) {
                throw ValidationException::withMessages(['related_persons' => 'Total beneficial owner ownership cannot exceed 100%.']);
            }
        }

        if ($request->exists('metadata')) {
            $validated['metadata'] = (array) $request->input('metadata');

            if (
                array_key_exists('nium_region', $validated['metadata'])
                && $validated['metadata']['nium_region'] !== null
            ) {
                $validated['metadata']['nium_region'] = $regionResolver->resolve(
                    $validated['metadata']['nium_region'],
                    null,
                    null,
                    null,
                );
            }
        } else {
            $existingMetadata = $user->kycProfile()->first()?->metadata;

            if ($existingMetadata !== null) {
                $validated['metadata'] = (array) $existingMetadata;
            }
        }

        $validated = $this->enrichHkCorporateFullContract($request, $validated);

        // Bank code and branch code are retained internally for the KYC profile,
        // but are not part of the Nium customer_create payload.
        if (($validated['applicant_type'] ?? null) === 'business'
            && strtoupper((string) data_get($validated, 'metadata.nium_region')) === 'HK') {
            $metadata = (array) ($validated['metadata'] ?? []);

            if (array_key_exists('bankCode', $validated)) {
                data_set($metadata, 'nium_v5_fields.bankCode', $validated['bankCode']);
            }

            if (array_key_exists('branchCode', $validated)) {
                data_set($metadata, 'nium_v5_fields.branchCode', $validated['branchCode']);
            }

            $validated['metadata'] = $metadata;

            unset($validated['bankCode'], $validated['branchCode']);
        }

        $validated = $this->attachBusinessRegistryVerification($validated, $businessRegistryVerificationService);

        $kycProfile = OwnerFirst::users([$user->id], function () use ($user, $validated, $amlScreeningService): KycProfile {
            $existingProfile = $user->kycProfile()->lockForUpdate()->first();
            if ($existingProfile !== null) app(ComplianceEvidenceService::class)->assertCorrectionAllowed($existingProfile);
            if ($existingProfile !== null && app(KycRequirementPolicy::class)->hasActiveAdminRequest($existingProfile)) {
                throw ValidationException::withMessages(['requirements' => 'Submit the requested corrections individually before replacing the KYC application.']);
            }
            $existingDocuments = $existingProfile?->documents()->get() ?? collect();
            $existingCompanyDirectors = $existingProfile?->companyDirectors()->get() ?? collect();
            $payload = Arr::only($validated, $this->profileFields());
            $payload = $this->preservePassportNameMarker($payload, $existingProfile);
            $payload['status'] = 'submitted';
            $payload['submitted_at'] = now();
            $payload['reviewed_by_user_id'] = null;
            $payload['reviewed_at'] = null;
            $payload['review_note'] = null;
            $payload['rejection_reason'] = null;

            $kycProfile = $user->kycProfile()->updateOrCreate(
                ['user_id' => $user->id],
                $payload,
            );

            $kycProfile->documents()->delete();
            $existingRelatedPersons = $kycProfile->relatedPersons()->get();
            $kycProfile->relatedPersons()->delete();
            $kycProfile->requirements()->delete();

            foreach ($validated['documents'] ?? [] as $document) {
                $document = $this->preserveNiumDocumentMetadata(
                    $document,
                    $existingDocuments,
                    null
                );

                $document = $this->normalizeCorporateDocumentNumber(
                    $document,
                    $validated
                );

                $kycProfile->documents()->create([
                    ...Arr::only($document, $this->documentFields()),
                    'status' => 'submitted',
                ]);
            }

            foreach ($validated['related_persons'] ?? [] as $index => $relatedPerson) {
                $relatedPersonDocuments = $relatedPerson['documents'] ?? [];
                $relatedPerson = $this->normalizeNiumCorporateRelatedPerson($relatedPerson,
                    strtoupper((string) data_get($validated, 'metadata.nium_region')) === 'HK'
                        && strtolower((string) data_get($validated, 'metadata.nium_kyc_type')) === 'full');
                $existingRelatedPerson = $this->matchExistingRelatedPerson(
                    $existingRelatedPersons,
                    $relatedPerson,
                    $index,
                );
                $relatedPerson = $this->preservePassportNames($relatedPerson, $existingRelatedPerson);
                $createdRelatedPerson = $kycProfile->relatedPersons()->create([
                    ...Arr::only($relatedPerson, $this->relatedPersonFields()),
                    'status' => 'submitted',
                ]);

                foreach ($relatedPersonDocuments as $document) {
                    $document = $this->preserveNiumDocumentMetadata(
                        $document,
                        $existingDocuments,
                        (string) $relatedPerson['relationship_type'],
                    );
                    $kycProfile->documents()->create([
                        ...Arr::only($document, $this->documentFields()),
                        'kyc_related_person_id' => $createdRelatedPerson->id,
                        'status' => 'submitted',
                    ]);
                }
            }

            if (array_key_exists('company_directors', $validated)) {
                $kycProfile->companyDirectors()->delete();

                foreach ($validated['company_directors'] as $index => $director) {
                    $directorDocuments = $director['documents'] ?? [];
                    $existingDirector = $this->matchExistingCompanyDirector(
                        $existingCompanyDirectors,
                        $director,
                        $index,
                    );
                    $director = $this->preservePassportNames($director, $existingDirector);

                    $createdDirector = $kycProfile->companyDirectors()->create(
                        Arr::only($director, $this->companyDirectorFields())
                    );

                    foreach ($directorDocuments as $document) {
                        $createdDirector->documents()->create([
                            ...Arr::only($document, $this->documentFields()),
                            'status' => 'submitted',
                        ]);
                    }
                }
            }

            foreach ($this->buildRequirements($validated) as $requirement) {
                $kycProfile->requirements()->create($requirement);
            }

            $amlScreeningService->prepareProfile($kycProfile->fresh(['user', 'relatedPersons']));

            $user->update([
                'status' => 'pending',
                'kyc_status' => 'pending',
            ]);

            return $kycProfile->fresh(['documents', 'relatedPersons.documents', 'companyDirectors.documents', 'requirements', 'amlScreenings.matches', 'reviewedBy']);
        });

        return response()->json([
            'message' => 'KYC profile submitted and is pending internal review.',
            'kyc_status' => $user->fresh()->kyc_status,
            'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
        ], 202);
    }

    private function normalizeCorporateDocumentNumber(
        array $document,
        array $validated
    ): array {
        if (($validated['applicant_type'] ?? null) !== 'business') {
            return $document;
        }

        $brn = trim((string) ($validated['business_registration_number'] ?? ''));

        if ($brn === '') {
            return $document;
        }

        $type = strtolower((string) ($document['type'] ?? ''));

        switch ($type) {

            case 'business_registration':
            case 'certificate_of_incorporation':
                $document['document_number'] = $brn;
                break;

            case 'nnc1':
                $document['document_number'] = 'NNC1-'.$brn;
                break;

            case 'nar1':
                $document['document_number'] = 'NAR1-'.$brn;
                break;
        }

        return $document;
    }

    private function normalizeNiumCorporateRelatedPerson(array $person, bool $preserveSubmittedPositions = false): array
    {
        // Preserve supplied HK Full roles instead of inventing additional business positions.
        if ($preserveSubmittedPositions && array_key_exists('positions', (array) ($person['metadata'] ?? []))) {
            return $person;
        }

        $relationship = strtolower((string) ($person['relationship_type'] ?? ''));

        $metadata = (array) ($person['metadata'] ?? []);

        if ($relationship === 'authorized_representative') {
            $metadata['positions'] = [
                'REPRESENTATIVE',
                'DIRECTOR',
                'UBO',
                'SHAREHOLDER',
            ];
        }

        if ($relationship === 'beneficial_owner') {
            $metadata['positions'] = [
                'DIRECTOR',
                'UBO',
                'SHAREHOLDER',
            ];
        }

        $person['metadata'] = $metadata;

        return $person;
    }

    public function resubmitRequirement(
        Request $request,
        User $user,
        KycRequirement $requirement,
        ComplianceEvidenceService $complianceEvidenceService,
    ): JsonResponse {
        /** @var KycProfile $kycProfile */
        $kycProfile = $user->kycProfile()
            ->with(['documents', 'relatedPersons.documents', 'requirements', 'amlScreenings.matches', 'reviewedBy'])
            ->firstOrFail();

        abort_if($requirement->kyc_profile_id !== $kycProfile->id, 404);

        $validated = $request->validate([
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'profile' => ['sometimes', 'array'],
            'profile.applicant_type' => ['sometimes', 'string', Rule::in(['individual', 'business'])],
            'profile.legal_name' => ['sometimes', 'string', 'max:255'],
            'profile.first_name' => ['sometimes', 'string', 'max:255'],
            'profile.last_name' => ['sometimes', 'string', 'max:255'],
            'profile.date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'profile.nationality_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'profile.residence_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'profile.business_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'profile.business_registration_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'profile.tax_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'profile.registered_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'profile.address_line1' => ['sometimes', 'string', 'max:255'],
            'profile.address_line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'profile.city' => ['sometimes', 'string', 'max:100'],
            'profile.state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'profile.postal_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'profile.country_code' => ['sometimes', 'string', 'size:2'],
            'profile.metadata' => ['sometimes', 'array'],
            'related_person' => ['sometimes', 'array'],
            'related_person.relationship_type' => ['sometimes', 'string', 'max:50'],
            'related_person.legal_name' => ['sometimes', 'string', 'max:255'],
            'related_person.first_name' => ['sometimes', 'string', 'max:255'],
            'related_person.last_name' => ['sometimes', 'string', 'max:255'],
            'related_person.date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'related_person.nationality_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'related_person.residence_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'related_person.ownership_percentage' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'related_person.address_line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'related_person.address_line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'related_person.city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'related_person.state' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],
            'related_person.postal_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'related_person.country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'related_person.metadata' => ['sometimes', 'array'],
            'document' => ['sometimes', 'array'],
            'document.type' => ['required_with:document', 'string', 'max:50'],
            'document.file_url' => ['required_with:document', 'url', 'max:2048'],
            'document.storage_disk' => ['nullable', 'string', 'max:50'],
            'document.file_path' => ['nullable', 'string', 'max:2048'],
            'document.original_name' => ['nullable', 'string', 'max:255'],
            'document.mime_type' => ['nullable', 'string', 'max:100'],
            'document.file_size' => ['nullable', 'integer', 'min:0'],
            'document.file_hash' => ['nullable', 'string', 'max:255'],
            'document.side' => ['nullable', 'string', 'max:20'],
            'document.document_number' => ['nullable', 'string', 'max:100'],
            'document.issuing_country_code' => ['nullable', 'string', 'size:2'],
            'document.issued_at' => ['nullable', 'date'],
            'document.expires_at' => ['nullable', 'date', 'after:today'],
            'document.metadata' => ['sometimes', 'array'],
            'metadata' => ['sometimes', 'array'],
        ]);
        $this->validatePassportNamePairs($validated);

        $unexpected = array_diff(array_keys($request->all()), ['note', 'profile', 'related_person', 'document', 'metadata']);
        if ($unexpected !== [] || array_diff(array_keys($request->input('metadata', [])), ['source', 'requirement_key']) !== []) {
            throw ValidationException::withMessages(['metadata' => 'Customer input cannot change correction target metadata.']);
        }

        $kycProfile = OwnerFirst::users([$user->id], function () use ($request, $user, $requirement, $validated, $complianceEvidenceService): KycProfile {
            $kycProfile = $user->kycProfile()->lockForUpdate()->firstOrFail();
            $kycProfile->load(['documents', 'relatedPersons', 'requirements']);
            $requirement = $kycProfile->requirements()->whereKey($requirement->id)->lockForUpdate()->firstOrFail();
            $policy = app(KycRequirementPolicy::class);
            $target = $this->openRequirementTarget($kycProfile, $requirement);
            $complianceEvidenceService->assertCorrectionAllowed($kycProfile, contactRequirement: $requirement);
            $oldStatus = $kycProfile->status;
            $oldData = KycAuditProjection::profile($kycProfile, $oldStatus, ['requirements.'.$requirement->id]);
            $expectedPayload = $target['kind'] === 'document' ? 'document' : $target['kind'];
            foreach (['profile', 'related_person', 'document'] as $section) {
                if ($section !== $expectedPayload && $request->exists($section)) {
                    throw ValidationException::withMessages([$section => 'This payload is outside the requested correction scope.']);
                }
            }
            $payload = $validated[$expectedPayload] ?? [];
            if ($payload === []) {
                throw ValidationException::withMessages([$expectedPayload => 'Submit the requested correction.']);
            }
            $resubmittedDocument = null;
            if ($target['kind'] === 'document') {
                if (array_diff(array_keys($request->input('document', [])), $this->documentFields()) !== []) {
                    throw ValidationException::withMessages(['document' => 'Unsupported document fields.']);
                }
                $payload = $this->verifyRequirementDocument($user, $kycProfile, $requirement, $target, $payload);
                $metadata = $payload['metadata'] ?? [];
                unset($metadata['requirement_upload_receipt']);
                $resubmittedDocument = $kycProfile->documents()->create([
                    ...Arr::only($payload, $this->documentFields()),
                    'type' => $target['document_type'], 'kyc_related_person_id' => $target['related_person_id'],
                    'status' => 'submitted',
                    'metadata' => [...$metadata, 'resubmission_requirement_id' => $requirement->id,
                        'resubmission_requirement_key' => $requirement->key,
                        'previous_document_id' => $target['previous_document_id'], 'resubmitted_at' => now()->toISOString()],
                ]);
            } else {
                $raw = $request->input($expectedPayload, []);
                $paths = array_keys(Arr::dot($raw));
                if ($paths === [] || array_diff($paths, $target['requested_fields']) !== []) {
                    throw ValidationException::withMessages([$expectedPayload => 'Only the requested fields may be submitted.']);
                }
                if ($target['strict_fields'] && array_diff($target['requested_fields'], $paths) !== []) {
                    throw ValidationException::withMessages([$expectedPayload => 'All requested fields must be supplied.']);
                }
                if (collect(Arr::dot($payload))->every(fn ($value): bool => $value === null || $value === '' || $value === [])) {
                    throw ValidationException::withMessages([$expectedPayload => 'The requested information must not be empty.']);
                }
                if ($target['kind'] === 'related_person') {
                    $person = $kycProfile->relatedPersons()->whereKey($target['related_person_id'])->firstOrFail();
                    $metadata = (array) ($person->metadata ?? []);
                    $incoming = (array) ($payload['metadata'] ?? []);
                    $rules = [];
                    foreach (KycRequirementPolicy::CONTACT_FIELDS as $path) {
                        if (in_array($path, $paths, true)) {
                            $rules[$path] = ['required', 'string', $path === 'metadata.phone'
                                ? 'regex:/^\\+[1-9][0-9]{6,14}$/D' : 'regex:/^\\+?[1-9][0-9]{0,2}$/D'];
                        }
                    }
                    Validator::make($payload, $rules)->validate();
                    if (isset($incoming['mobile_country_code'])) {
                        $incoming['mobile_country_code'] = ltrim($incoming['mobile_country_code'], '+');
                    }
                    $merged = [...$metadata, ...$incoming];
                    if ($incoming !== [] && filled($merged['phone'] ?? null) && filled($merged['mobile_country_code'] ?? null)
                        && ! str_starts_with((string) $merged['phone'], '+'.$merged['mobile_country_code'])) {
                        throw ValidationException::withMessages(['related_person.metadata.phone' => 'The phone must include the supplied mobile country code.']);
                    }
                    unset($payload['metadata']);
                    $person->update([...$payload, 'metadata' => $merged, 'status' => 'submitted']);
                } else {
                    $kycProfile->update($payload);
                }
            }

            $metadata = (array) ($requirement->metadata ?? []);
            $legacySubject = [];
            if ($kycProfile->applicant_type === 'business'
                && strtoupper((string) data_get($kycProfile->metadata, 'nium_region', $kycProfile->registered_country_code ?? $kycProfile->country_code)) === 'HK'
                && ! array_key_exists('request_target', $metadata)) {
                $legacySubject = ['subject_type' => $target['subject_type'], 'subject_id' => $target['subject_id']];
                $metadata = [...$metadata, 'request_target' => $target,
                    'document_type' => $target['document_type'], 'related_person_id' => $target['related_person_id']];
            }
            $requirement->update(['status' => 'submitted', ...$legacySubject, 'metadata' => [...$metadata,
                'resubmitted_at' => now()->toISOString(), 'resubmission_note' => $validated['note'] ?? null,
                'resubmission_count' => ((int) ($metadata['resubmission_count'] ?? 0)) + 1,
                'resubmitted_document_id' => $resubmittedDocument?->id,
                'resubmitted_profile_fields' => $target['kind'] === 'profile' ? array_keys($payload) : [],
                'resubmitted_related_person_fields' => $target['kind'] === 'related_person' ? $paths : [],
            ]]);
            $kycProfile->load(['documents', 'relatedPersons', 'requirements']);
            $evaluation = $policy->evaluate($kycProfile);
            if ($target['related_person_id'] !== null) {
                $personBlocked = collect($evaluation['requirements'])->contains(fn ($row): bool => $row['blocking']
                    && ($row['target']['related_person_id'] ?? null) === $target['related_person_id']);
                $kycProfile->relatedPersons()->whereKey($target['related_person_id'])->update([
                    'status' => $personBlocked ? 'needs_more_info' : 'submitted',
                ]);
            }
            $hasOpenRequirements = $evaluation['has_blockers'];
            $kycProfile->update([
                'status' => $hasOpenRequirements ? 'needs_more_info' : 'submitted',
                'submitted_at' => $hasOpenRequirements ? $kycProfile->submitted_at : now(),
                'reviewed_by_user_id' => null, 'reviewed_at' => null,
            ]);
            $user->update(['status' => 'pending', 'kyc_status' => $hasOpenRequirements ? 'needs_more_info' : 'pending']);
            $complianceEvidenceService->invalidateNiumSubmission(
                profile: $kycProfile->fresh(), reason: 'kyc_requirement_resubmitted', actorUserId: $user->id,
                ipAddress: $request->ip(), userAgent: $request->userAgent(),
            );
            AuditLog::query()->create([
                'user_id' => $user->id, 'action' => 'kyc.requirement_resubmitted', 'entity_type' => 'kyc_requirement',
                'entity_id' => (string) $requirement->id, 'old_data' => $oldData,
                'new_data' => KycAuditProjection::profile(
                    $kycProfile->fresh(['documents', 'relatedPersons', 'requirements']), $oldStatus,
                    ['status', 'requirements.'.$requirement->id.'.status',
                        $resubmittedDocument ? 'documents.'.$resubmittedDocument->id : null],
                ),
                'ip_address' => $request->ip(), 'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);
            return $kycProfile->fresh(['documents', 'relatedPersons.documents', 'companyDirectors.documents',
                'requirements', 'amlScreenings.matches', 'reviewedBy']);
        });

        return response()->json([
            'message' => 'KYC requirement resubmitted.', 'kyc_status' => $user->fresh()->kyc_status,
            'kyc_profile' => app(KycRequirementPolicy::class)->project($kycProfile),
            'kyc_submission' => app(KycRequirementPolicy::class)->project($kycProfile),
        ], 202);
    }

    private function openRequirementTarget(KycProfile $profile, KycRequirement $requirement): array
    {
        $policy = app(KycRequirementPolicy::class);
        $evaluation = $policy->evaluate($profile);
        if (! in_array($requirement->status, KycRequirementPolicy::OPEN, true)
            || ! ($evaluation['requirements'][(int) $requirement->id]['actionable'] ?? false)) {
            throw ValidationException::withMessages(['requirement' => 'This correction is closed, not applicable, or needs an Admin-confirmed target.']);
        }
        return $policy->target($profile, $requirement);
    }

    private function requirementUploadBinding(User $user, KycProfile $profile, KycRequirement $requirement, array $target): array
    {
        $person = $profile->relatedPersons->firstWhere('id', $target['related_person_id']);
        $role = strtolower((string) $person?->relationship_type);
        $subjectType = $target['related_person_id'] === null ? 'business' : match ($role) {
            'director', 'authorized_representative' => 'authorized_representative',
            'ubo', 'beneficial_owner' => 'beneficial_owner',
            'applicant', 'agent' => $role,
            default => null,
        };
        return [
            'user_id' => (int) $user->id, 'profile_id' => (int) $profile->id, 'requirement_id' => (int) $requirement->id,
            'related_person_id' => $target['related_person_id'], 'document_type' => $target['document_type'],
            'document_subject_type' => $subjectType,
            'target' => app(KycRequirementPolicy::class)->fingerprint($target),
            'request_version' => data_get($requirement->metadata, 'request_version') ?? $requirement->updated_at?->toISOString(),
        ];
    }

    private function verifyRequirementDocument(User $user, KycProfile $profile, KycRequirement $requirement, array $target, array $document): array
    {
        $receipt = data_get($document, 'metadata.requirement_upload_receipt');
        try {
            $proof = json_decode(Crypt::decryptString((string) $receipt), true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['document' => 'Upload a fresh document for this exact request.']);
        }
        unset($document['metadata']['requirement_upload_receipt']);
        $policy = app(KycRequirementPolicy::class);
        if (($proof['purpose'] ?? null) !== 'kyc_requirement_upload'
            || ! is_int($proof['expires_at'] ?? null) || $proof['expires_at'] <= now()->getTimestamp()
            || $policy->fingerprint((array) ($proof['binding'] ?? [])) !== $policy->fingerprint($this->requirementUploadBinding($user, $profile, $requirement, $target))
            || ($proof['artifact'] ?? null) !== $policy->fingerprint($document)
            || $document['type'] !== $target['document_type']) {
            throw ValidationException::withMessages(['document' => 'The upload does not match this correction target or request version.']);
        }
        $disk = (string) ($document['storage_disk'] ?? '');
        $path = (string) ($document['file_path'] ?? '');
        $upload = KycDocumentUpload::query()->where('storage_disk', $disk)->where('file_path', $path)->lockForUpdate()->first();
        if ($disk !== (string) config('services.kyc.documents_disk', 'kyc_private')
            || ! str_starts_with($path, "kyc/{$user->id}/documents/") || str_contains($path, '..') || str_contains($path, chr(92))
            || $upload === null || (int) $upload->user_id !== (int) $user->id
            || $upload->kyc_profile_correction_id !== null || $upload->status !== 'uploaded'
            || $upload->deleted_at !== null || $upload->expires_at === null || ! $upload->expires_at->isFuture()) {
            throw ValidationException::withMessages(['document' => 'The upload is expired, consumed, or does not belong to this customer.']);
        }
        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            throw ValidationException::withMessages(['document' => 'The uploaded artifact is missing.']);
        }
        $contents = $storage->get($path);
        $mime = $storage->mimeType($path);
        $allowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
        if ($target['document_type'] === 'selfie_liveness') {
            $allowed = [...$allowed, 'video/mp4', 'video/quicktime', 'video/webm'];
        }
        $hash = hash('sha256', $contents);
        if (! in_array($mime, $allowed, true) || $mime !== $upload->mime_type || $mime !== ($document['mime_type'] ?? null)
            || ! hash_equals($hash, (string) $upload->file_hash) || ! hash_equals($hash, (string) ($document['file_hash'] ?? ''))
            || strlen($contents) !== (int) $upload->file_size || strlen($contents) !== ($document['file_size'] ?? null)) {
            throw ValidationException::withMessages(['document' => 'The uploaded artifact failed integrity or content-type verification.']);
        }
        $upload->update(['status' => 'referenced', 'referenced_at' => now(), 'expires_at' => null]);
        return $document;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attachBusinessRegistryVerification(
        array $validated,
        BusinessRegistryVerificationService $businessRegistryVerificationService,
    ): array {
        if (($validated['applicant_type'] ?? null) !== 'business') {
            return $validated;
        }

        $verification = $businessRegistryVerificationService->verify(
            countryCode: (string) ($validated['registered_country_code'] ?? $validated['country_code'] ?? ''),
            businessRegistrationNumber: $validated['business_registration_number'] ?? null,
            taxId: $validated['tax_id'] ?? null,
            businessName: $validated['business_name'] ?? null,
        );

        if (($verification['status'] ?? null) === 'invalid') {
            throw ValidationException::withMessages([
                'business_registration_number' => $verification['message'] ?? 'Business registry verification failed.',
            ]);
        }

        $validated['metadata'] = [
            ...($validated['metadata'] ?? []),
            'business_registry_verification' => $verification,
        ];

        return $validated;
    }

    private function uploadedDocumentPath(string $disk, User $user, string $artifactHash): ?string
    {
        foreach (Storage::disk($disk)->files("kyc/{$user->id}/documents") as $path) {
            if (str_starts_with(basename($path), $artifactHash.'-')) {
                return $path;
            }
        }

        return null;
    }

    private function preservePassportNames(array $payload, ?object $existing): array
    {
        if ($existing === null) {
            return $payload;
        }

        foreach (['first_name', 'last_name'] as $field) {
            if (! array_key_exists($field, $payload) && filled($existing->{$field})) {
                $payload[$field] = $existing->{$field};
            }
        }

        return $this->preservePassportNameMarker($payload, $existing);
    }

    private function preservePassportNameMarker(array $payload, ?object $existing): array
    {
        if ((int) (($existing?->metadata ?? [])['passport_name_fields_version'] ?? 0) < 1) {
            return $payload;
        }

        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        if ((int) ($metadata['passport_name_fields_version'] ?? 0) < 1) {
            $metadata['passport_name_fields_version'] = 1;
            $payload['metadata'] = $metadata;
        }

        return $payload;
    }

    private function matchExistingRelatedPerson($existingPeople, array $payload, int|string $index): ?object
    {
        if (isset($payload['id'])) {
            return $existingPeople->firstWhere('id', (int) $payload['id']);
        }

        $matches = $existingPeople->filter(fn ($existing): bool =>
            strtolower((string) $existing->relationship_type) === strtolower((string) ($payload['relationship_type'] ?? ''))
            && (string) $existing->legal_name === (string) ($payload['legal_name'] ?? '')
        );

        if ($matches->count() > 1) {
            throw ValidationException::withMessages([
                "related_persons.{$index}.id" => 'Multiple existing related persons match this relationship and legal name. Refresh the profile and submit a record ID.',
            ]);
        }

        return $matches->first();
    }

    private function matchExistingCompanyDirector($existingDirectors, array $payload, int|string $index): ?object
    {
        if (isset($payload['id'])) {
            return $existingDirectors->firstWhere('id', (int) $payload['id']);
        }

        $matches = $existingDirectors->filter(fn ($existing): bool =>
            (string) $existing->legal_name === (string) ($payload['legal_name'] ?? '')
        );

        if ($matches->count() > 1) {
            throw ValidationException::withMessages([
                "company_directors.{$index}.id" => 'Multiple existing company directors match this legal name. Refresh the profile and submit a record ID.',
            ]);
        }

        return $matches->first();
    }

    /** @param array<string, mixed> $payload */
    private function validatePassportNamePairs(array $payload): void
    {
        $subjects = [
            '' => $payload,
            'profile.' => is_array($payload['profile'] ?? null) ? $payload['profile'] : null,
            'related_person.' => is_array($payload['related_person'] ?? null) ? $payload['related_person'] : null,
        ];

        foreach (['related_persons', 'company_directors'] as $collection) {
            foreach (($payload[$collection] ?? []) as $index => $person) {
                if (is_array($person)) {
                    $subjects["{$collection}.{$index}."] = $person;
                }
            }
        }

        foreach ($subjects as $prefix => $subject) {
            if (! is_array($subject)) {
                continue;
            }

            $hasFirstName = filled($subject['first_name'] ?? null);
            $hasLastName = filled($subject['last_name'] ?? null);

            if ($hasFirstName !== $hasLastName) {
                $missingField = $hasFirstName ? 'last_name' : 'first_name';
                throw ValidationException::withMessages([
                    $prefix.$missingField => 'First Name (Given Names) and Last Name (Surname / Family Name) must be provided together.',
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(
        Request $request,
        User $user,
        NiumRegionResolver $regionResolver,
    ): array {
        $submittedMetadata = $request->input('metadata');
        $effectiveMetadata = $request->exists('metadata')
            ? (is_array($submittedMetadata) ? $submittedMetadata : [])
            : (array) ($user->kycProfile()->first()?->metadata ?? []);
        $requestedRegion = $regionResolver->resolveForValidation(
            $effectiveMetadata['nium_region'] ?? null,
            $request->input('registered_country_code'),
            $request->input('residence_country_code'),
            $request->input('country_code'),
        );
        $isSgCorporate = $request->input('applicant_type') === 'business'
            && $requestedRegion === 'SG';
        $isHkCorporate = $request->input('applicant_type') === 'business'
            && $requestedRegion === 'HK';
        $isHkCorporateFull = $isHkCorporate
            && strtolower((string) $request->input('metadata.nium_kyc_type')) === 'full';
        $requiresPassportNames = (int) $request->input('metadata.passport_name_fields_version', 0) >= 1;
        $relationship = $request->input(
            'metadata.nium_v5_fields.addresses.isBusinessAddressSameAsRegisteredAddress',
        );
        $businessAddressRule = match ($relationship) {
            true => ['sometimes', $this->sgCorporateBusinessAddressRule(true)],
            false => ['required', $this->sgCorporateBusinessAddressRule(false)],
            default => ['sometimes'],
        };
        $businessAddressFieldRule = static fn (array $rules): array => $relationship === false
            ? ['required', ...$rules]
            : ['sometimes', 'nullable', ...$rules];

        return [
            'applicant_type' => ['required', 'string', Rule::in(['individual', 'business'])],
            'legal_name' => ['required', 'string', 'max:255'],
            'first_name' => [Rule::requiredIf($requiresPassportNames && $request->input('applicant_type') === 'individual'), 'nullable', 'string', 'max:255'],
            'last_name' => [Rule::requiredIf($requiresPassportNames && $request->input('applicant_type') === 'individual'), 'nullable', 'string', 'max:255'],
            'date_of_birth' => ['required_if:applicant_type,individual', 'nullable', 'date', 'before:today'],
            'nationality_country_code' => ['nullable', 'string', 'size:2'],
            'residence_country_code' => ['nullable', 'string', 'size:2'],
            'business_name' => ['required_if:applicant_type,business', 'nullable', 'string', 'max:255'],
            'business_registration_number' => $isHkCorporate
                ? ['required', 'string', 'regex:/^\d{8}$/']
                : ['nullable', 'string', 'max:100'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'registered_country_code' => ['required_if:applicant_type,business', 'nullable', 'string', 'size:2'],
            'bankCode' => ['sometimes', 'nullable', 'string', 'max:50'],
            'branchCode' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address_line1' => ['required', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'country_code' => ['required', 'string', 'size:2'],
            'documents' => ['sometimes', 'array'],
            'documents.*.type' => ['required_with:documents', 'string', 'max:50'],
            'documents.*.file_url' => ['required_with:documents', 'url', 'max:2048'],
            'documents.*.storage_disk' => ['nullable', 'string', 'max:50'],
            'documents.*.file_path' => ['nullable', 'string', 'max:2048'],
            'documents.*.original_name' => ['nullable', 'string', 'max:255'],
            'documents.*.mime_type' => ['nullable', 'string', 'max:100'],
            'documents.*.file_size' => ['nullable', 'integer', 'min:0'],
            'documents.*.file_hash' => ['nullable', 'string', 'max:255'],
            'documents.*.side' => ['nullable', 'string', 'max:20'],
            'documents.*.document_number' => ['nullable', 'string', 'max:100'],
            'documents.*.issuing_country_code' => ['nullable', 'string', 'size:2'],
            'documents.*.issued_at' => ['nullable', 'date'],
            'documents.*.expires_at' => ['nullable', 'date', 'after:today'],
            'documents.*.metadata' => ['sometimes', 'array'],
            'company_directors' => ['exclude_unless:applicant_type,business', 'sometimes', 'array', 'max:20'],
            'company_directors.*.id' => ['sometimes', 'integer', 'min:1'],
            'company_directors.*.legal_name' => ['required_with:company_directors', 'string', 'max:255'],
            'company_directors.*.first_name' => [Rule::requiredIf($requiresPassportNames), 'nullable', 'string', 'max:255'],
            'company_directors.*.last_name' => [Rule::requiredIf($requiresPassportNames), 'nullable', 'string', 'max:255'],
            'company_directors.*.date_of_birth' => ['nullable', 'date', 'before:today'],
            'company_directors.*.nationality_country_code' => ['nullable', 'string', 'size:2'],
            'company_directors.*.residence_country_code' => ['nullable', 'string', 'size:2'],
            'company_directors.*.position' => ['nullable', 'string', 'max:100'],
            'company_directors.*.address_line1' => ['nullable', 'string', 'max:255'],
            'company_directors.*.address_line2' => ['nullable', 'string', 'max:255'],
            'company_directors.*.city' => ['nullable', 'string', 'max:100'],
            'company_directors.*.state' => ['nullable', 'string', 'max:100'],
            'company_directors.*.postal_code' => ['nullable', 'string', 'max:30'],
            'company_directors.*.country_code' => ['nullable', 'string', 'size:2'],
            'company_directors.*.metadata' => ['sometimes', 'array'],
            'company_directors.*.documents' => ['sometimes', 'array'],
            'company_directors.*.documents.*.type' => ['required_with:company_directors.*.documents', 'string', 'max:100'],
            'company_directors.*.documents.*.file_url' => ['required_with:company_directors.*.documents', 'url', 'max:2048'],
            'company_directors.*.documents.*.storage_disk' => ['nullable', 'string', 'max:50'],
            'company_directors.*.documents.*.file_path' => ['nullable', 'string', 'max:2048'],
            'company_directors.*.documents.*.original_name' => ['nullable', 'string', 'max:255'],
            'company_directors.*.documents.*.mime_type' => ['nullable', 'string', 'max:100'],
            'company_directors.*.documents.*.file_size' => ['nullable', 'integer', 'min:0'],
            'company_directors.*.documents.*.file_hash' => ['nullable', 'string', 'max:255'],
            'company_directors.*.documents.*.side' => ['nullable', 'string', 'max:20'],
            'company_directors.*.documents.*.document_number' => ['nullable', 'string', 'max:100'],
            'company_directors.*.documents.*.issuing_country_code' => ['nullable', 'string', 'size:2'],
            'company_directors.*.documents.*.issued_at' => ['nullable', 'date'],
            'company_directors.*.documents.*.expires_at' => ['nullable', 'date', 'after:today'],
            'company_directors.*.documents.*.metadata' => ['sometimes', 'array'],

            'related_persons' => ['sometimes', 'array'],
            'related_persons.*.id' => ['sometimes', 'integer', 'min:1'],
            'related_persons.*.relationship_type' => ['required_with:related_persons', 'string', 'max:50'],
            'related_persons.*.legal_name' => ['required_with:related_persons', 'string', 'max:255'],
            'related_persons.*.first_name' => [Rule::requiredIf($requiresPassportNames), 'nullable', 'string', 'max:255'],
            'related_persons.*.last_name' => [Rule::requiredIf($requiresPassportNames), 'nullable', 'string', 'max:255'],
            'related_persons.*.date_of_birth' => ['nullable', 'date', 'before:today'],
            'related_persons.*.nationality_country_code' => ['nullable', 'string', 'size:2'],
            'related_persons.*.residence_country_code' => ['nullable', 'string', 'size:2'],
            'related_persons.*.ownership_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'related_persons.*.address_line1' => ['nullable', 'string', 'max:255'],
            'related_persons.*.address_line2' => ['nullable', 'string', 'max:255'],
            'related_persons.*.city' => ['nullable', 'string', 'max:100'],
            'related_persons.*.state' => [
                'nullable',
                'string',
                'max:100',
            ],
            'related_persons.*.postal_code' => ['nullable', 'string', 'max:30'],
            'related_persons.*.country_code' => ['nullable', 'string', 'size:2'],
            'related_persons.*.metadata' => ['sometimes', 'array'],
            'related_persons.*.documents' => ['sometimes', 'array'],
            'related_persons.*.documents.*.type' => ['required_with:related_persons.*.documents', 'string', 'max:50'],
            'related_persons.*.documents.*.file_url' => ['required_with:related_persons.*.documents', 'url', 'max:2048'],
            'related_persons.*.documents.*.storage_disk' => ['nullable', 'string', 'max:50'],
            'related_persons.*.documents.*.file_path' => ['nullable', 'string', 'max:2048'],
            'related_persons.*.documents.*.original_name' => ['nullable', 'string', 'max:255'],
            'related_persons.*.documents.*.mime_type' => ['nullable', 'string', 'max:100'],
            'related_persons.*.documents.*.file_size' => ['nullable', 'integer', 'min:0'],
            'related_persons.*.documents.*.file_hash' => ['nullable', 'string', 'max:255'],
            'related_persons.*.documents.*.side' => ['nullable', 'string', 'max:20'],
            'related_persons.*.documents.*.document_number' => ['nullable', 'string', 'max:100'],
            'related_persons.*.documents.*.issuing_country_code' => ['nullable', 'string', 'size:2'],
            'related_persons.*.documents.*.issued_at' => ['nullable', 'date'],
            'related_persons.*.documents.*.expires_at' => ['nullable', 'date', 'after:today'],
            'related_persons.*.documents.*.metadata' => ['sometimes', 'array'],
            'metadata' => ['sometimes', 'array'],
            ...($isHkCorporate ? [
                'metadata.business_website' => ['required', 'string', 'max:255', static function (string $attribute, mixed $value, Closure $fail): void {
                    $parts = parse_url(trim((string) $value));
                    if (filter_var(trim((string) $value), FILTER_VALIDATE_URL) === false
                        || ! is_array($parts)
                        || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                        || empty($parts['host'])) {
                        $fail('The business website must be an absolute HTTP or HTTPS URL with a hostname.');
                    }
                }],
                'metadata.business_activity' => ['required', 'string', 'max:255', static function (string $attribute, mixed $value, Closure $fail): void {
                    if (trim((string) $value) === '') $fail('Business activity cannot be blank.');
                }],
                'metadata.nium_region' => ['required', 'in:HK'],
                'metadata.nium_kyc_type' => ['required', 'in:full'],
                'documents.*.document_number' => [
                    'nullable',
                    'string',
                    'max:100',
                    static function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                        preg_match('/^documents\.(\d+)\.document_number$/', $attribute, $matches);
                        $type = $request->input('documents.'.($matches[1] ?? '').'.type');

                        if (in_array($type, ['business_registration', 'certificate_of_incorporation'], true)) {
                            if (! is_string($value) || trim($value) === '') {
                                $fail('The business registration document identification number is required.');
                            } elseif ($value !== $request->input('business_registration_number')) {
                                $fail('The business registration document identification number must match business_registration_number.');
                            }
                        }
                    },
                ],
            ] : []),
            ...($isHkCorporateFull ? [
                'metadata.nium_v5_fields' => ['required', 'array'],
                'metadata.nium_v5_fields.tradeName' => ['required', 'string', 'max:255'],
                'metadata.nium_v5_fields.addresses' => ['required', 'array'],
                'metadata.nium_v5_fields.addresses.isBusinessAddressSameAsRegisteredAddress' => ['required', 'boolean:strict'],
                'metadata.nium_v5_fields.applicantDeclaration' => ['required', 'accepted'],
                'metadata.nium_v5_fields.applicantDeclarationTimeStamp' => ['required', 'date_format:Y-m-d H:i:s'],
                'metadata.nium_v5_fields.isMultiLayeredCompany' => ['required', 'boolean:strict'],
                'metadata.nium_v5_fields.bankAccountDetails' => ['required', 'array'],
                'metadata.nium_v5_fields.bankAccountDetails.accountName' => ['required', 'string'],
                'metadata.nium_v5_fields.bankAccountDetails.accountNumber' => ['required', 'string'],
                'metadata.nium_v5_fields.bankAccountDetails.bankCountry' => ['required', 'string', 'size:2'],
                'metadata.nium_v5_fields.bankAccountDetails.bankName' => ['required', 'string'],
                'metadata.nium_v5_fields.bankAccountDetails.currency' => ['required', 'string', 'size:3'],
                'metadata.nium_v5_fields.bankAccountDetails.routingCodes' => ['required', 'array', 'min:1'],
                'metadata.nium_v5_fields.bankAccountDetails.routingCodes.*.type' => ['required', 'string'],
                'metadata.nium_v5_fields.bankAccountDetails.routingCodes.*.value' => ['required', 'string'],
                'metadata.nium_v5_fields.deviceDescriptor' => ['required', 'string', 'max:255'],
                'metadata.nium_v5_fields.deviceDetails' => ['prohibited'],
                'metadata.nium_v5_fields.natureOfBusiness.industryCodes' => ['required', 'array', 'min:1'],
                'metadata.nium_v5_fields.natureOfBusiness.industryCodes.*' => ['required', 'string'],
                'metadata.nium_v5_fields.natureOfBusiness.operatingCountries' => ['required', 'array', 'min:1'],
                'metadata.nium_v5_fields.natureOfBusiness.operatingCountries.*' => ['required', 'string', 'size:2'],
                'metadata.nium_v5_fields.expectedAccountUsage' => ['required', 'array'],
                'metadata.nium_v5_fields.expectedAccountUsage.intendedUses' => ['required', 'array', 'min:1'],
                'metadata.nium_v5_fields.expectedAccountUsage.intendedUses.*' => ['required', 'string'],
                'metadata.nium_v5_fields.expectedAccountUsage.credit' => ['required', 'array'],
                'metadata.nium_v5_fields.expectedAccountUsage.debit' => ['required', 'array'],
                ...collect(['credit', 'debit'])->flatMap(fn (string $direction): array => [
                    "metadata.nium_v5_fields.expectedAccountUsage.{$direction}.averageTransactionValue" => ['required', 'string'],
                    "metadata.nium_v5_fields.expectedAccountUsage.{$direction}.monthlyTransactionVolume" => ['required', 'string'],
                    "metadata.nium_v5_fields.expectedAccountUsage.{$direction}.monthlyTransactions" => ['required', 'string'],
                    "metadata.nium_v5_fields.expectedAccountUsage.{$direction}.topTransactionCountries" => ['required', 'array', 'min:1'],
                    "metadata.nium_v5_fields.expectedAccountUsage.{$direction}.topTransactionCountries.*" => ['required', 'string', 'size:2'],
                ])->all(),
                'metadata.nium_v5_fields.sizeOfBusiness.annualTurnover' => ['required', 'string'],
                'metadata.nium_v5_fields.sizeOfBusiness.totalEmployees' => ['required', 'string'],
                'related_persons.0.metadata.positions' => ['required', 'array', 'min:1'],
                'related_persons.0.metadata.positions.*' => ['required', 'string'],
            ] : []),
            ...($isSgCorporate ? [
                'metadata.nium_v5_fields' => ['required', 'array'],
                'metadata.nium_v5_fields.addresses' => ['required', 'array', 'min:1'],
                'metadata.nium_v5_fields.addresses.isBusinessAddressSameAsRegisteredAddress' => [
                    'required',
                    'boolean:strict',
                ],
                'metadata.nium_v5_fields.addresses.businessAddress' => $businessAddressRule,
                'metadata.nium_v5_fields.addresses.businessAddress.address_line1' => $businessAddressFieldRule([
                    'string',
                    'max:255',
                ]),
                'metadata.nium_v5_fields.addresses.businessAddress.address_line2' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:255',
                ],
                'metadata.nium_v5_fields.addresses.businessAddress.city' => $businessAddressFieldRule([
                    'string',
                    'max:100',
                ]),
                'metadata.nium_v5_fields.addresses.businessAddress.state' => $businessAddressFieldRule([
                    'string',
                    'max:100',
                ]),
                'metadata.nium_v5_fields.addresses.businessAddress.postal_code' => $businessAddressFieldRule([
                    'string',
                    'max:30',
                ]),
                'metadata.nium_v5_fields.addresses.businessAddress.country_code' => $businessAddressFieldRule([
                    'string',
                    'size:2',
                    'regex:/^[A-Za-z]{2}$/',
                ]),
            ] : []),
        ];
    }

    private function validateNiumRegionInput(
        Request $request,
        NiumRegionResolver $regionResolver,
    ): void {
        [$supplied, $value] = $this->submittedNiumRegion($request);

        if (
            $supplied
            && $value !== null
            && ! $regionResolver->isSupportedExplicitRegion($value)
        ) {
            throw ValidationException::withMessages([
                'metadata.nium_region' => 'The selected Nium region is invalid.',
            ]);
        }
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function submittedNiumRegion(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);
        $metadata = is_array($decoded) ? ($decoded['metadata'] ?? null) : null;

        if (is_array($metadata) && array_key_exists('nium_region', $metadata)) {
            return [true, $metadata['nium_region']];
        }

        $metadata = $request->input('metadata');

        return is_array($metadata) && array_key_exists('nium_region', $metadata)
            ? [true, $metadata['nium_region']]
            : [false, null];
    }

    private function sgCorporateBusinessAddressRule(bool $relationship): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($relationship): void {
            if ($relationship) {
                if ($value === null || $value === []) {
                    return;
                }

                if (
                    ! is_array($value)
                    || array_is_list($value)
                    || array_diff(array_keys($value), self::SG_CORPORATE_BUSINESS_ADDRESS_KEYS) !== []
                ) {
                    $fail('The SG corporate business address conflicts with the declared address relationship.');

                    return;
                }

                if (
                    array_keys($value) === ['address_line2']
                    && (
                        $value['address_line2'] === null
                        || (
                            is_string($value['address_line2'])
                            && trim($value['address_line2']) === ''
                        )
                    )
                ) {
                    return;
                }

                $fail('The SG corporate business address conflicts with the declared address relationship.');

                return;
            }

            if (
                ! is_array($value)
                || $value === []
                || array_is_list($value)
                || array_diff(array_keys($value), self::SG_CORPORATE_BUSINESS_ADDRESS_KEYS) !== []
            ) {
                $fail('The SG corporate business address is invalid.');

                return;
            }

            foreach (['address_line1', 'city', 'state', 'postal_code', 'country_code'] as $field) {
                if (! is_string($value[$field] ?? null) || trim($value[$field]) === '') {
                    $fail('The SG corporate business address is invalid.');

                    return;
                }
            }

            if (
                array_key_exists('address_line2', $value)
                && $value['address_line2'] !== null
                && ! is_string($value['address_line2'])
            ) {
                $fail('The SG corporate business address is invalid.');

                return;
            }

            if (preg_match('/^[A-Za-z]{2}$/', $value['country_code']) !== 1) {
                $fail('The SG corporate business address is invalid.');
            }
        };
    }

    /**
     * @return list<string>
     */
    private function profileFields(): array
    {
        return [
            'applicant_type',
            'legal_name',
            'first_name',
            'last_name',
            'date_of_birth',
            'nationality_country_code',
            'residence_country_code',
            'business_name',
            'business_registration_number',
            'tax_id',
            'registered_country_code',
            'address_line1',
            'address_line2',
            'city',
            'state',
            'postal_code',
            'country_code',
            'metadata',
        ];
    }

    /** Server owns IP/session identity; the browser contributes only a bounded display descriptor. */
    private function enrichHkCorporateFullContract(Request $request, array $validated): array
    {
        if (($validated['applicant_type'] ?? null) !== 'business'
            || strtoupper((string) data_get($validated, 'metadata.nium_region')) !== 'HK') {
            return $validated;
        }

        $ipAddress = (string) $request->ip();
        if (filter_var(
            $ipAddress,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false) {
            throw ValidationException::withMessages(['device' => 'HK Corporate Full onboarding requires a trusted public IPv4 address.']);
        }

        $documents = collect($validated['documents'] ?? []);
        $filing = $documents->first(fn (array $document): bool => in_array(strtolower((string) ($document['type'] ?? '')), ['nar1', 'nnc1'], true));
        if (! is_array($filing)
            || empty($filing['issued_at'])
            || data_get($filing, 'metadata.is_most_recent_filing') !== true) {
            throw ValidationException::withMessages(['documents' => 'HK private companies require a dated latest NAR1 or NNC1 filing.']);
        }

        $registration = $documents->first(fn (array $document): bool => strtolower((string) ($document['type'] ?? '')) === 'business_registration');
        if (! is_array($registration) || empty($registration['issued_at'])) {
            throw ValidationException::withMessages(['documents' => 'The business registration document issue date is required.']);
        }
        if (! $documents->contains(fn (array $document): bool => strtolower((string) ($document['type'] ?? '')) === 'certificate_of_incorporation')) {
            throw ValidationException::withMessages(['documents' => 'A Certificate of Incorporation is required.']);
        }

        if (data_get($validated, 'metadata.nium_v5_fields.isMultiLayeredCompany') === true
            && ! $documents->contains(fn (array $document): bool => in_array(strtolower((string) ($document['type'] ?? '')), ['ownership_structure', 'corporate_structure', 'ownership_chart'], true))) {
            throw ValidationException::withMessages(['documents' => 'A corporate structure document is required for a multilayered company.']);
        }

        $descriptor = trim((string) data_get($validated, 'metadata.nium_v5_fields.deviceDescriptor'));
        data_forget($validated, 'metadata.nium_v5_fields.deviceDescriptor');
        data_set($validated, 'metadata.nium_v5_fields.deviceDetails', [
            'ipCountryCode' => strtoupper((string) $validated['registered_country_code']),
            'deviceInfo' => $descriptor,
            'ipAddress' => $ipAddress,
            'sessionId' => (string) Str::uuid(),
        ]);

        return $validated;
    }

    private function preserveNiumDocumentMetadata(array $document, $existingDocuments, ?string $relationshipType): array
    {
        $clientMetadata = collect((array) ($document['metadata'] ?? []))
            ->reject(fn (mixed $value, mixed $key): bool => is_string($key)
                && str_starts_with(strtolower($key), 'nium_')
                && strtolower($key) !== 'nium_document_type')
            ->all();
        $document['metadata'] = $clientMetadata;
        $hash = trim((string) ($document['file_hash'] ?? ''));
        if ($hash === '') {
            return $document;
        }

        $existing = $existingDocuments->first(function ($candidate) use ($document, $hash, $relationshipType): bool {
            $candidateRelationship = $candidate->relatedPerson?->relationship_type;

            return hash_equals((string) $candidate->file_hash, $hash)
                && strtolower((string) $candidate->type) === strtolower((string) ($document['type'] ?? ''))
                && ($relationshipType === null ? $candidate->kyc_related_person_id === null : $candidateRelationship === $relationshipType);
        });

        if ($existing === null) {
            return $document;
        }

        $serverMetadata = Arr::only((array) $existing->metadata, [
            'nium_file_id',
            'nium_file_state',
            'nium_document_type',
            'nium_uploaded_at',
            'nium_available_at',
            'nium_last_checked_at',
        ]);
        $document['metadata'] = [...$clientMetadata, ...$serverMetadata];

        return $document;
    }

    /**
     * @return list<string>
     */
    private function documentFields(): array
    {
        return [
            'type',
            'file_url',
            'storage_disk',
            'file_path',
            'original_name',
            'mime_type',
            'file_size',
            'file_hash',
            'side',
            'document_number',
            'issuing_country_code',
            'issued_at',
            'expires_at',
            'metadata',
        ];
    }

    /**
     * @return list<string>
     */
    private function companyDirectorFields(): array
    {
        return [
            'legal_name',
            'first_name',
            'last_name',
            'date_of_birth',
            'nationality_country_code',
            'residence_country_code',
            'position',
            'address_line1',
            'address_line2',
            'city',
            'state',
            'postal_code',
            'country_code',
            'metadata',
        ];
    }

    /**
     * @return list<string>
     */
    private function relatedPersonFields(): array
    {
        return [
            'relationship_type',
            'legal_name',
            'first_name',
            'last_name',
            'date_of_birth',
            'nationality_country_code',
            'residence_country_code',
            'ownership_percentage',
            'address_line1',
            'address_line2',
            'city',
            'state',
            'postal_code',
            'country_code',
            'metadata',
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return list<array<string, mixed>>
     */
    private function buildRequirements(array $validated): array
    {
        $profileDocumentTypes = collect($validated['documents'] ?? [])
            ->pluck('type')
            ->map(fn (string $type) => strtolower($type));
        $relatedDocumentTypes = collect($validated['related_persons'] ?? [])
            ->flatMap(fn (array $person) => collect($person['documents'] ?? [])->pluck('type'))
            ->map(fn (string $type) => strtolower($type));
        $documentTypes = $profileDocumentTypes->merge($relatedDocumentTypes);
        $relatedPersons = collect($validated['related_persons'] ?? []);
        $relationshipTypes = collect($validated['related_persons'] ?? [])
            ->pluck('relationship_type')
            ->map(fn (string $type) => strtolower($type));
        $isBusiness = $validated['applicant_type'] === 'business';
        $hasRelatedPersonDocument = fn (array $relationships): bool => $relatedPersons->contains(function (array $person) use ($relationships): bool {
            $relationshipType = strtolower((string) ($person['relationship_type'] ?? ''));

            return in_array($relationshipType, $relationships, true)
                && collect($person['documents'] ?? [])->pluck('type')->filter()->isNotEmpty();
        });

        $requirements = [
            $this->requirement(
                key: 'profile_information',
                label: 'Profile information',
                category: 'profile',
                type: 'form',
                satisfied: true,
            ),
            $this->requirement(
                key: 'identity_document_front',
                label: 'Identity document front',
                category: 'document',
                type: 'document',
                satisfied: $documentTypes->intersect(['identity_document', 'identity_document_front', 'passport_front', 'national_id_front', 'driver_license_front'])->isNotEmpty(),
            ),
            $this->requirement(
                key: 'identity_document_back',
                label: 'Identity document back',
                category: 'document',
                type: 'document',
                satisfied: $documentTypes->intersect(['identity_document', 'identity_document_back', 'passport_back', 'national_id_back', 'driver_license_back'])->isNotEmpty(),
            ),
            $this->requirement(
                key: 'proof_of_address',
                label: 'Proof of address',
                category: 'document',
                type: 'document',
                satisfied: $documentTypes->intersect(['proof_of_address', 'proof_of_business_address'])->isNotEmpty(),
            ),
            $this->requirement(
                key: 'selfie_liveness',
                label: 'Selfie and liveness check',
                category: 'biometric',
                type: 'document',
                satisfied: $documentTypes->contains('selfie_liveness'),
            ),
        ];

        if ($isBusiness) {
            $requirements[] = $this->requirement(
                key: 'business_registration',
                label: 'Business registration document',
                category: 'business',
                type: 'document',
                satisfied: $profileDocumentTypes->contains('business_registration'),
            );
            $requirements[] = $this->requirement(
                key: 'certificate_of_incorporation',
                label: 'Certificate of incorporation',
                category: 'business',
                type: 'document',
                satisfied: $profileDocumentTypes->contains('certificate_of_incorporation'),
            );
            $requirements[] = $this->requirement(
                key: 'proof_of_business_address',
                label: 'Proof of business address',
                category: 'business',
                type: 'document',
                satisfied: $profileDocumentTypes->contains('proof_of_business_address'),
            );
            $requirements[] = $this->requirement(
                key: 'ownership_structure',
                label: 'Ownership structure or shareholder register',
                category: 'business',
                type: 'document',
                satisfied: $profileDocumentTypes->intersect(['ownership_structure', 'ownership_chart', 'corporate_structure'])->isNotEmpty(),
            );
            $requirements[] = $this->requirement(
                key: 'account_opening_application_form',
                label: 'Hand-held account opening application form',
                category: 'business',
                type: 'document',
                satisfied: $profileDocumentTypes->contains('account_opening_application_form'),
            );
            $requirements[] = $this->requirement(
                key: 'authorized_representative',
                label: 'Authorized representative',
                category: 'person',
                type: 'related_person',
                satisfied: $relationshipTypes->intersect(['authorized_representative', 'director'])->isNotEmpty(),
            );
            $requirements[] = $this->requirement(
                key: 'authorized_representative_identity_document',
                label: 'Authorized representative ID document',
                category: 'person',
                type: 'document',
                satisfied: $hasRelatedPersonDocument(['authorized_representative', 'director'])
                    || $relatedDocumentTypes->contains('authorized_representative_identity_document'),
            );
            $requirements[] = $this->requirement(
                key: 'beneficial_owner',
                label: 'Beneficial owner',
                category: 'person',
                type: 'related_person',
                satisfied: $relationshipTypes->intersect(['beneficial_owner', 'ubo'])->isNotEmpty(),
            );
            $requirements[] = $this->requirement(
                key: 'beneficial_owner_identity_document',
                label: 'UBO ID document',
                category: 'person',
                type: 'document',
                satisfied: $hasRelatedPersonDocument(['beneficial_owner', 'ubo'])
                    || $relatedDocumentTypes->intersect(['beneficial_owner_identity_document', 'ubo_identity_document'])->isNotEmpty(),
            );
        }

        return $requirements;
    }

    /**
     * @return array<string, mixed>
     */
    private function requirement(
        string $key,
        string $label,
        string $category,
        string $type,
        bool $satisfied,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'category' => $category,
            'status' => $satisfied ? 'submitted' : 'required',
            'requirement_type' => $type,
        ];
    }
}
