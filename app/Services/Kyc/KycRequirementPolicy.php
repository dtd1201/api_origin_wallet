<?php

declare(strict_types=1);

namespace App\Services\Kyc;

use App\Models\KycProfile;
use App\Models\KycRequirement;
use Illuminate\Validation\ValidationException;

/** Internal review requirements only; provider readiness and compliance remain separate gates. */
final class KycRequirementPolicy
{
    public const OPEN = ['required', 'needs_more_info', 'rejected'];
    public const CONTACT_FIELDS = ['metadata.phone', 'metadata.mobile_country_code'];
    public const PROFILE_FIELDS = [
        'legal_name', 'first_name', 'last_name', 'date_of_birth', 'nationality_country_code',
        'residence_country_code', 'business_name', 'business_registration_number', 'tax_id',
        'registered_country_code', 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country_code',
    ];
    public const PERSON_FIELDS = [
        'legal_name', 'first_name', 'last_name', 'date_of_birth', 'nationality_country_code',
        'residence_country_code', 'ownership_percentage', 'address_line1', 'address_line2',
        'city', 'state', 'postal_code', 'country_code', 'metadata.phone', 'metadata.mobile_country_code',
    ];
    public const PERSONAL_DOCUMENT_TYPES = [
        'proof_of_address', 'passport', 'identity_document', 'identity_document_front', 'identity_document_back',
        'passport_front', 'passport_back', 'national_id', 'national_id_front', 'national_id_back',
        'driver_license', 'driver_license_front', 'driver_license_back',
        'authorized_representative_identity_document', 'beneficial_owner_identity_document', 'ubo_identity_document',
    ];
    private const BUSINESS_DOCUMENT_TYPES = [
        'business_registration', 'business_registration_doc', 'certificate_of_incorporation',
        'proof_of_business_address', 'proof_of_business', 'nar1', 'nnc1', 'ownership_structure',
        'ownership_chart', 'corporate_structure', 'account_opening_application_form', 'foreign_trade_attachment',
        'historical_trade_materials', 'agent_identity_document', 'loa',
    ];
    private const DEFAULT_KEYS = [
        'profile_information', 'identity_document_front', 'identity_document_back', 'proof_of_address',
        'selfie_liveness', 'business_registration', 'certificate_of_incorporation', 'proof_of_business_address',
        'ownership_structure', 'account_opening_application_form', 'authorized_representative',
        'authorized_representative_identity_document', 'beneficial_owner', 'beneficial_owner_identity_document',
    ];
    private const HK_PERSON_KEYS = [
        'authorized_representative', 'authorized_representative_identity_document',
        'beneficial_owner', 'beneficial_owner_identity_document',
    ];

    /** Resolve every target through profile-owned relations, including legacy document requests. */
    public function normalizeTarget(KycProfile $profile, array $input): array
    {
        $profile->loadMissing(['documents', 'relatedPersons']);
        $metadata = (array) ($input['metadata'] ?? []);
        $hkBusiness = $profile->applicant_type === 'business'
            && strtoupper((string) data_get($profile->metadata, 'nium_region', $profile->registered_country_code ?? $profile->country_code)) === 'HK';
        $subject = $input['subject_type'] ?? null;
        $id = $input['subject_id'] ?? null;
        $type = $input['requirement_type'] ?? null;
        if (($subject !== null && ! is_string($subject))
            || ($id !== null && (! is_scalar($id) || ! ctype_digit((string) $id) || (int) $id < 1))
            || (isset($metadata['document_type']) && ! is_string($metadata['document_type']))
            || (isset($metadata['related_person_id']) && (! is_scalar($metadata['related_person_id'])
                || ! ctype_digit((string) $metadata['related_person_id']) || (int) $metadata['related_person_id'] < 1))) {
            $this->invalid('The correction target has malformed owner or document fields.');
        }
        $category = $input['category'] ?? null;
        $categories = match ($type) {
            'document' => ['document', 'related_person_document', 'person', 'business', 'biometric'],
            'related_person' => ['related_person', 'person'],
            default => ['profile'],
        };
        if (! in_array($category, $categories, true)) {
            $this->invalid('The category conflicts with the requested correction type.');
        }
        $target = [
            'kind' => $type === 'document' ? 'document' : ($type === 'related_person' ? 'related_person' : 'profile'),
            'subject_type' => $subject, 'subject_id' => $id === null ? null : (int) $id,
            'related_person_id' => null, 'document_type' => null, 'previous_document_id' => null,
            'requested_fields' => [], 'strict_fields' => false,
        ];

        if ($hkBusiness && $type === 'document' && $subject === null && $id === null) {
            // Legacy keys are evidence of type only, never evidence of a person's identity.
            $documentType = $metadata['document_type'] ?? ($input['key'] ?? '');
            $supportedTypes = [...self::PERSONAL_DOCUMENT_TYPES, ...self::BUSINESS_DOCUMENT_TYPES, 'selfie_liveness'];
            if (! is_string($documentType) || ! in_array($documentType, $supportedTypes, true)) {
                $this->invalid('Admin must confirm the exact document type and subject.');
            }
            $metadata['document_type'] = $documentType;
            if (isset($metadata['related_person_id'])) {
                $subject = 'related_person';
                $id = (int) $metadata['related_person_id'];
            } elseif (in_array($documentType, self::BUSINESS_DOCUMENT_TYPES, true) && $profile->applicant_type === 'business') {
                $graph = $this->supersessionGraph($profile);
                if ($graph['state'] === 'invalid') $this->invalid('The document history requires Admin review.');
                $documents = $profile->documents->filter(fn ($document): bool =>
                    $document->kyc_related_person_id === null && strtolower((string) $document->type) === $documentType
                    && isset($graph['effective'][$document->id]));
                if ($documents->count() > 1) $this->invalid('Select the exact existing company document.');
                $subject = $documents->isEmpty() ? 'profile' : 'document';
                $id = $documents->isEmpty() ? (int) $profile->id : (int) $documents->sole()->id;
            } else {
                $graph = $this->supersessionGraph($profile);
                if ($graph['state'] === 'invalid') $this->invalid('The document history requires Admin review.');
                $documents = $profile->documents->filter(fn ($document): bool =>
                    strtolower((string) $document->type) === $documentType
                    && isset($graph['effective'][$document->id]));
                // A personal business document without a person binding is not residential evidence.
                if ($documents->count() !== 1 || ($profile->applicant_type === 'business'
                    && $documents->sole()->kyc_related_person_id === null)) {
                    $this->invalid('Admin must confirm the exact correction target.');
                }
                $subject = 'document';
                $id = (int) $documents->sole()->id;
            }
            $target['subject_type'] = $subject;
            $target['subject_id'] = (int) $id;
        }

        if ($type === 'document') {
            if (array_key_exists('requested_fields', $metadata)) {
                $this->invalid('Document requests cannot also request information fields.');
            }
            if ($subject === 'document') {
                $document = $profile->documents->firstWhere('id', (int) $id);
                if ($document === null) {
                    $this->invalid('The document does not belong to this KYC profile.');
                }
                $target['document_type'] = strtolower((string) $document->type);
                $target['related_person_id'] = $document->kyc_related_person_id === null ? null : (int) $document->kyc_related_person_id;
                $target['previous_document_id'] = (int) $document->id;
            } elseif ($subject === 'related_person') {
                $target['related_person_id'] = (int) $id;
                $target['document_type'] = strtolower((string) ($metadata['document_type'] ?? ''));
                if (! in_array($target['document_type'], self::PERSONAL_DOCUMENT_TYPES, true)) {
                    $this->invalid('Select a supported personal document type.');
                }
            } elseif ($subject === 'profile' && (int) $id === (int) $profile->id
                && $hkBusiness
                && in_array($metadata['document_type'] ?? '', self::BUSINESS_DOCUMENT_TYPES, true)) {
                $target['document_type'] = $metadata['document_type'];
            } else {
                $this->invalid('A document request needs an existing document, an exact related person or a company document target.');
            }
            if ($target['related_person_id'] !== null
                && $profile->relatedPersons->firstWhere('id', $target['related_person_id']) === null) {
                $this->invalid('The related person does not belong to this KYC profile.');
            }
            if ($hkBusiness
                && in_array($target['document_type'], self::PERSONAL_DOCUMENT_TYPES, true)
                && $target['related_person_id'] === null) {
                $this->invalid('Personal documents require an exact related person.');
            }
            $supported = [...self::PERSONAL_DOCUMENT_TYPES, ...self::BUSINESS_DOCUMENT_TYPES, 'selfie_liveness'];
            if (! in_array($target['document_type'], $supported, true)) {
                $this->invalid('This document type is not supported for resubmission.');
            }
            foreach (['related_person_id', 'document_type'] as $field) {
                if (array_key_exists($field, $metadata)
                    && (string) ($metadata[$field] ?? '') !== (string) ($target[$field] ?? '')) {
                    $this->invalid('Document owner or type conflicts with the selected target.');
                }
            }
            // A reopened request may replace its latest submitted evidence while keeping the original subject/key.
            $previousId = data_get($metadata, 'request_target.previous_document_id');
            if ($previousId !== null) {
                if (! is_scalar($previousId) || ! ctype_digit((string) $previousId) || (int) $previousId < 1) {
                    $this->invalid('The recorded predecessor is invalid.');
                }
                $previous = $profile->documents->firstWhere('id', (int) $previousId);
                if ($previous === null || (string) $previous->kyc_related_person_id !== (string) $target['related_person_id']
                    || strtolower((string) $previous->type) !== $target['document_type']) {
                    $this->invalid('The recorded predecessor does not match the requested document owner and type.');
                }
                $target['previous_document_id'] = (int) $previousId;
            }
        } elseif ($type === 'related_person' && $subject === 'related_person') {
            if ($profile->relatedPersons->firstWhere('id', (int) $id) === null) {
                $this->invalid('The related person does not belong to this KYC profile.');
            }
            $target['related_person_id'] = (int) $id;
            if (isset($metadata['related_person_id']) && (int) $metadata['related_person_id'] !== (int) $id) {
                $this->invalid('The related person metadata conflicts with the selected target.');
            }
            $target['requested_fields'] = $this->fields($metadata, self::PERSON_FIELDS);
            $target['strict_fields'] = array_key_exists('requested_fields', $metadata);
        } elseif (in_array($type, ['form', 'profile'], true)
            && (($subject === 'profile' && (int) $id === (int) $profile->id)
                || ($subject === null && ($input['key'] ?? '') === 'profile_information'))) {
            $target['subject_type'] = 'profile';
            $target['subject_id'] = (int) $profile->id;
            $target['requested_fields'] = $this->fields($metadata, self::PROFILE_FIELDS);
            $target['strict_fields'] = array_key_exists('requested_fields', $metadata);
        } else {
            $this->invalid('Select a supported, profile-owned correction target.');
        }

        return $target;
    }

    public function target(KycProfile $profile, KycRequirement $requirement): ?array
    {
        try {
            $target = $this->normalizeTarget($profile, $requirement->toArray());
            $recorded = data_get($requirement->metadata, 'request_target');
            if ($recorded !== null && (! is_array($recorded) || $this->fingerprint($recorded) !== $this->fingerprint($target))) {
                return null;
            }
            return $target;
        } catch (ValidationException) {
            return null;
        }
    }

    public function isAdminRequest(KycRequirement $requirement): bool
    {
        return filled(data_get($requirement->metadata, 'requested_by_user_id'))
            || filled(data_get($requirement->metadata, 'request_version'))
            || filled(data_get($requirement->metadata, 'resubmitted_at'))
            || in_array($requirement->status, ['needs_more_info', 'rejected'], true);
    }

    public function hasActiveAdminRequest(KycProfile $profile): bool
    {
        $profile->loadMissing('requirements');
        return $profile->requirements->contains(fn ($requirement): bool => $this->isAdminRequest($requirement)
            && ! in_array($requirement->status, ['approved', 'verified'], true));
    }

    /** Pure evaluation once profile relations are loaded; projections never change stored statuses. */
    public function evaluate(KycProfile $profile): array
    {
        $profile->loadMissing(['requirements', 'documents', 'relatedPersons']);
        $hk = $profile->applicant_type === 'business'
            && strtoupper((string) data_get($profile->metadata, 'nium_region')) === 'HK'
            && strtolower((string) data_get($profile->metadata, 'nium_kyc_type')) === 'full';
        $structure = data_get($profile->metadata, 'nium_v5_fields.isMultiLayeredCompany');
        $blockers = [];
        if ($hk) {
            if (! is_bool($structure)) {
                $blockers[] = 'Company structure must be confirmed before approval.';
            }
            $registration = $profile->documents->contains(fn ($document): bool => $document->kyc_related_person_id === null
                && in_array($document->status, ['submitted', 'approved', 'verified'], true)
                && in_array(strtolower((string) $document->type), ['business_registration', 'certificate_of_incorporation'], true));
            if (! $registration) {
                $blockers[] = 'A submitted business registration document is required.';
            }
        }
        $rows = [];
        foreach ($profile->requirements as $requirement) {
            $explicit = $this->isAdminRequest($requirement);
            $known = in_array($requirement->key, self::DEFAULT_KEYS, true);
            $target = $this->target($profile, $requirement);
            $applicable = ! $hk || $explicit || ! $known
                || in_array($requirement->key, self::HK_PERSON_KEYS, true)
                || ($requirement->key === 'ownership_structure' && $structure !== false);
            $open = in_array($requirement->status, self::OPEN, true);
            $unknownStatus = ! in_array($requirement->status, [...self::OPEN, 'submitted', 'under_review', 'approved', 'verified'], true);
            $applicable = $applicable || $unknownStatus;
            $ambiguous = (! $known && ! $explicit) || (($explicit || ! $known) && $target === null);
            $closed = in_array($requirement->status, ['approved', 'verified'], true);
            $blocking = $applicable && ($open || $unknownStatus || ($ambiguous && ! $closed));
            $reason = ! $applicable ? 'Default requirement does not apply to this HK Corporate Full profile.'
                : ($ambiguous && ! $closed ? 'Admin must confirm the exact correction target.'
                    : ($blocking ? 'This applicable requirement is unresolved.' : 'Ready for review or already reviewed.'));
            if ($blocking) {
                $blockers[] = $requirement->label.': '.$reason;
            }
            $rows[(int) $requirement->id] = [
                'applicable' => $applicable, 'blocking' => $blocking,
                'actionable' => $applicable && $open && $target !== null,
                'retargetable' => ! $closed && $target === null,
                'reason' => $reason, 'target' => $target,
            ];
        }
        return ['has_blockers' => $blockers !== [], 'can_approve' => $blockers === [], 'blockers' => $blockers, 'requirements' => $rows];
    }

    public function project(?KycProfile $profile): ?array
    {
        if ($profile === null) {
            return null;
        }
        $policy = $this->evaluate($profile);
        $data = $profile->toArray();
        $data['requirements'] = $profile->requirements->map(function ($requirement) use ($policy): array {
            return [...$requirement->toArray(), 'applicability' => $policy['requirements'][(int) $requirement->id]];
        })->all();
        unset($policy['requirements']);
        $data['requirement_policy'] = $policy;
        return $data;
    }

    public function fingerprint(array $value): string
    {
        $normalize = function (array $item) use (&$normalize): array {
            if (! array_is_list($item)) {
                ksort($item);
            }
            foreach ($item as $key => $nested) {
                if (is_array($nested)) {
                    $item[$key] = $normalize($nested);
                }
            }
            return $item;
        };
        return hash('sha256', json_encode($normalize($value), JSON_THROW_ON_ERROR));
    }

    /** One pure graph projection for readiness, review and Nium selection. Never changes history. */
    public function supersessionGraph(KycProfile $profile): array
    {
        $profile->loadMissing(['documents', 'relatedPersons']);
        $documents = $profile->documents->keyBy('id');
        $parents = $children = [];
        $invalid = static fn (string $reason): array => ['state' => 'invalid', 'reason' => $reason,
            'superseded' => [], 'historical' => [], 'effective' => []];
        foreach ($documents as $document) {
            if ((int) $document->kyc_profile_id !== (int) $profile->id
                || ($document->kyc_related_person_id !== null
                    && ! $profile->relatedPersons->contains(fn ($person): bool => (int) $person->id === (int) $document->kyc_related_person_id
                        && (int) $person->kyc_profile_id === (int) $profile->id))) {
                return $invalid('Document profile or personal owner is invalid.');
            }
            $previousId = data_get($document->metadata, 'previous_document_id');
            if ($previousId === null) continue;
            if ((! is_int($previousId) && ! is_string($previousId)) || ! ctype_digit((string) $previousId) || (int) $previousId < 1) {
                return $invalid('Malformed predecessor binding.');
            }
            $previous = $documents->get((int) $previousId);
            if ($previous === null || (int) $previous->id === (int) $document->id
                || (string) $previous->kyc_related_person_id !== (string) $document->kyc_related_person_id
                || trim((string) $document->type) === ''
                || strtolower(trim((string) $previous->type)) !== strtolower(trim((string) $document->type))) {
                return $invalid('Missing, foreign, self-referencing or conflicting predecessor.');
            }
            $parents[(int) $document->id] = (int) $previousId;
            $children[(int) $previousId][] = (int) $document->id;
        }
        foreach ($children as $successors) {
            if (count(array_filter($successors, fn ($id): bool => strtolower((string) $documents->get($id)->status) !== 'rejected')) > 1) {
                return $invalid('Conflicting active successors.');
            }
        }
        foreach ($documents as $document) {
            $seen = [];
            $id = (int) $document->id;
            while (isset($parents[$id])) {
                if (isset($seen[$id])) return $invalid('Cyclic supersession graph.');
                $seen[$id] = true;
                $id = $parents[$id];
            }
        }
        $historical = array_fill_keys(array_values($parents), true);
        $effective = $superseded = [];
        foreach ($documents as $document) {
            if (isset($historical[$document->id])) continue;
            $effective[(int) $document->id] = true;
            if (! in_array(strtolower((string) $document->status), ['approved', 'verified'], true)) continue;
            $id = (int) $document->id;
            while (isset($parents[$id])) {
                $id = $parents[$id];
                $superseded[$id] = true;
            }
        }
        return ['state' => $parents === [] ? 'absent' : 'valid', 'reason' => null,
            'superseded' => $superseded, 'historical' => $historical, 'effective' => $effective];
    }

    private function fields(array $metadata, array $allowed): array
    {
        $fields = $metadata['requested_fields'] ?? $allowed;
        if (! is_array($fields) || ! array_is_list($fields) || $fields === []
            || array_filter($fields, fn ($field): bool => ! is_string($field) || ! in_array($field, $allowed, true)) !== []) {
            $this->invalid('Requested fields must be a non-empty list of supported fields.');
        }
        $fields = array_values(array_unique($fields));
        sort($fields);
        return $fields;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['target' => $message]);
    }
}
