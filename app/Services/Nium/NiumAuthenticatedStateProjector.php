<?php

namespace App\Services\Nium;

use App\Models\UserProviderAccount;
use Illuminate\Support\Arr;
use RuntimeException;

class NiumAuthenticatedStateProjector
{
    public function __construct(
        private readonly NiumSafeValueProjector $safeValues,
        private readonly ?NiumProviderAccountMetadataOwnership $metadataOwnership = null,
    ) {}

    public function accountUpdates(
        UserProviderAccount $providerAccount,
        array $payload,
        string $source,
    ): array {
        $customerHashId = $this->stringValue($payload, ['customerHashId']);
        $walletHashId = $this->walletHashId($payload);
        $customerExternalReference = strtoupper((string) ($payload['template'] ?? ''))
            === 'CUSTOMER_ENTITY_KYC_STATUS'
                ? null
                : (filled($payload['externalId'] ?? null) ? (string) $payload['externalId'] : null);

        $this->assertIdentifierDoesNotConflict($providerAccount, 'external_customer_id', $customerHashId);
        $this->assertIdentifierDoesNotConflict($providerAccount, 'external_account_id', $walletHashId);
        $this->assertIdentifierDoesNotConflict(
            $providerAccount,
            'external_reference',
            $customerExternalReference,
        );

        $providerStatus = $this->providerStatus($payload, $providerAccount);
        $providerSubStatus = $this->providerSubStatus($payload, $providerAccount);
        $complianceStatus = $this->complianceStatus($payload, $providerAccount);
        $oddStatus = $this->oddStatus($payload, $providerAccount);
        $rfiStatus = $this->rfiStatus($providerStatus, $providerSubStatus, $providerAccount->rfi_status);
        $customerVerifiedAt = $customerHashId !== null
            ? ($providerAccount->customer_id_verified_at ?? now())
            : $providerAccount->customer_id_verified_at;
        $walletVerifiedAt = $walletHashId !== null
            ? ($providerAccount->wallet_id_verified_at ?? now())
            : $providerAccount->wallet_id_verified_at;
        $idsVerified = filled($customerHashId ?: $providerAccount->external_customer_id)
            && filled($walletHashId ?: $providerAccount->external_account_id)
            && $customerVerifiedAt !== null
            && $walletVerifiedAt !== null;
        $internalStatus = $this->internalStatus(
            $providerStatus,
            $providerSubStatus,
            $complianceStatus,
            $idsVerified,
        );

        $entityStates = $this->entityStates($providerAccount, $payload, $source);

        $metadata = ($this->metadataOwnership ?? new NiumProviderAccountMetadataOwnership)->merge(
            (array) $providerAccount->metadata,
            $this->safeValues->accountMetadata(
                $providerStatus,
                $providerSubStatus,
                $source,
                now()->toISOString(),
                $payload['isResubmissionAllowed']
                    ?? Arr::get((array) $providerAccount->metadata, 'is_resubmission_allowed'),
                $entityStates,
            ),
        );

        return [
            'external_customer_id' => $customerHashId ?: $providerAccount->external_customer_id,
            'external_account_id' => $walletHashId ?: $providerAccount->external_account_id,
            'external_reference' => $customerExternalReference ?? $providerAccount->external_reference,
            'status' => $internalStatus,
            'provider_status' => $providerStatus,
            'provider_sub_status' => $providerSubStatus,
            'compliance_status' => $complianceStatus,
            'rfi_status' => $rfiStatus,
            'odd_status' => $oddStatus,
            'customer_id_verified_at' => $customerVerifiedAt,
            'wallet_id_verified_at' => $walletVerifiedAt,
            'provider_ids_verified_at' => $idsVerified
                ? ($providerAccount->provider_ids_verified_at ?? now())
                : null,
            'provider_status_updated_at' => now(),
            'security_conflict_at' => null,
            'security_conflict_reason' => null,
            'reconciliation_status' => 'reconciled',
            'reconciliation_error' => null,
            'reconciled_at' => now(),
            'metadata' => $metadata,
        ];
    }

    /** Shared projection for authenticated retrievals and verified notifications.
     * Notifications have no documented provider ordering token. They may enrich an
     * identical observation, but may never replace an existing current observation.
     */
    public function entityStates(UserProviderAccount $account, array $payload, string $source): array
    {
        $states = (array) Arr::get((array) $account->metadata, 'nium_entity_kyc_states', []);
        $notification = str_starts_with($source, 'nium_webhook_notification:');
        $entities = $this->nestedEntities($payload);
        if (array_key_exists('kycStatus', $payload)) {
            $entities[] = $payload;
        }

        foreach ($entities as $entity) {
            if (! array_key_exists('kycStatus', $entity) && ! filled($entity['referenceId'] ?? null)) {
                continue;
            }
            $incoming = array_filter([
                'kyc_status' => $this->safeValues->kycStatus($entity['kycStatus'] ?? null),
                'kyc_mode' => $this->safeValues->kycMode($entity['kycMode'] ?? null),
                'entity_type' => $this->safeValues->entityType($entity['entityType'] ?? null),
                'external_id' => $this->entityIdentifier($entity['externalId'] ?? null),
                'provider_reference_id' => $this->entityIdentifier($entity['referenceId'] ?? null),
            ], static fn ($value) => $value !== null && $value !== '');
            $type = $incoming['entity_type'] ?? null;
            $external = $incoming['external_id'] ?? null;
            $reference = $incoming['provider_reference_id'] ?? null;
            if ($type === null || ($external === null && $reference === null)) {
                throw new RuntimeException('Nium entity evidence has incomplete identity.');
            }

            $matches = [];
            foreach ($states as $key => $state) {
                if (! is_array($state) || ($state['entity_type'] ?? null) !== $type) {
                    continue;
                }
                $sameExternal = $external !== null && ($state['external_id'] ?? null) === $external;
                $sameReference = $reference !== null && (($state['provider_reference_id'] ?? null) === $reference
                    || (! filled($state['provider_reference_id'] ?? null)
                        && $key === 'ref_'.$this->safeValues->fingerprint($reference)));
                if ($type === 'applicant' && $external !== null && filled($state['external_id'] ?? null) && ! $sameExternal) {
                    throw new RuntimeException('Nium Applicant external identity conflicts with verified entity state.');
                }
                if ($sameReference && $external !== null && filled($state['external_id'] ?? null) && ! $sameExternal) {
                    // A shared reference does not establish identity; keep separate entities.
                    continue;
                }
                if ($sameExternal || ($sameReference && ($external === null || ! filled($state['external_id'] ?? null)))) {
                    $matches[$key] = $state;
                }
            }
            if (count($matches) > 1) {
                if ($notification || $external === null || $reference === null
                    || ! isset($incoming['kyc_mode'], $incoming['kyc_status'])
                    || collect($matches)->contains(fn ($state) => ($state['external_id'] ?? null) !== $external)) {
                    throw new RuntimeException('Nium current entity evidence is ambiguous.');
                }
                // A complete retrieval identifies the current entity without choosing
                // a historical submission. Retire only superseded entity observations.
                foreach (array_keys($matches) as $oldKey) {
                    unset($states[$oldKey]);
                }
                $matches = [];
            }
            $key = array_key_first($matches);
            $previous = $key === null ? [] : $matches[$key];
            if ($notification && $previous !== []) {
                foreach (['external_id', 'provider_reference_id', 'kyc_mode', 'kyc_status'] as $field) {
                    if (isset($incoming[$field], $previous[$field]) && $incoming[$field] !== $previous[$field]) {
                        // A delayed or conflicting notification cannot regress a retrieval.
                        continue 2;
                    }
                }
            }
            if ($key === null) {
                // Preserve legacy reference keys unless another identity already owns one.
                $key = 'ref_'.$this->safeValues->fingerprint($reference ?? $external);
                if (isset($states[$key])) {
                    $key = 'ref_'.$this->safeValues->fingerprint(json_encode([$type, $external, $reference]));
                    if (isset($states[$key])) {
                        throw new RuntimeException('Nium entity metadata key conflicts with another identity.');
                    }
                }
            }
            $next = array_replace($previous, $incoming);
            // A missing optional identifier/mode never erases verified identity.
            if ($notification && $next === $previous) {
                continue;
            }
            // Retrievals refresh the observation even if the status is unchanged,
            // so an overlapping older response cannot pass the snapshot guard.
            $states[$key] = [...$next, 'source' => $notification && $previous !== []
                ? ($previous['source'] ?? $source) : $source, 'updated_at' => now()->toISOString(),
                // Local compare-and-swap revision; never a provider session/correlation ID.
                'local_observation_revision' => $notification
                    ? ($previous['local_observation_revision'] ?? bin2hex(random_bytes(16)))
                    : bin2hex(random_bytes(16)),
            ];
        }

        return $states;
    }

    private function entityIdentifier(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || strlen($value) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/', trim($value)) !== 1) {
            throw new RuntimeException('Nium entity evidence contains an invalid identifier.');
        }

        return trim($value);
    }

    private function nestedEntities(array $payload): array
    {
        $entities = [];
        if (is_array($payload['applicant'] ?? null)) {
            $entities[] = $this->structuralEntity($payload['applicant'], 'applicant');
        }
        foreach ((array) Arr::get($payload, 'stakeholders.individual', []) as $entity) {
            if (is_array($entity)) {
                $entities[] = $this->structuralEntity($entity, 'individual_stakeholder');
            }
        }
        foreach ((array) Arr::get($payload, 'stakeholders.corporate', []) as $entity) {
            if (is_array($entity)) {
                $entities[] = $this->structuralEntity($entity, 'corporate');
            }
        }

        return $entities;
    }

    private function structuralEntity(array $entity, string $type): array
    {
        if (array_key_exists('entityType', $entity)
            && (! is_string($entity['entityType']) || strtolower(trim($entity['entityType'])) !== $type)) {
            throw new RuntimeException('Nium nested entity type conflicts with its structural identity.');
        }

        return [...$entity, 'entityType' => $type];
    }

    public function submissionUpdates(
        UserProviderAccount $providerAccount,
        array $existingMetadata = [],
    ): array
    {
        $status = match ($providerAccount->status) {
            'active' => 'approved',
            'rejected', 'blocked' => 'rejected',
            'failed' => 'failed',
            default => 'submitted',
        };

        return [
            'provider_account_id' => $providerAccount->id,
            'status' => $status,
            'approved_at' => $status === 'approved' ? now() : null,
            'rejected_at' => $status === 'rejected' ? now() : null,
            'failure_reason' => $status === 'failed'
                ? 'Nium onboarding returned an error state.'
                : null,
            'metadata' => array_replace(
                array_intersect_key($existingMetadata, array_flip([
                    'approved_applicant_kyc_method',
                    'approved_applicant_kyc_profile_id',
                    'applicant_kyc_workflow',
                ])),
                $this->safeValues->submissionMetadata(
                $providerAccount->provider_status,
                $providerAccount->provider_sub_status,
                $providerAccount->compliance_status,
                $providerAccount->rfi_status,
                    $providerAccount->odd_status,
                ),
            ),
        ];
    }

    public function auditState(UserProviderAccount $providerAccount): array
    {
        return $this->safeValues->auditState([
            'external_customer_id' => $providerAccount->external_customer_id,
            'external_account_id' => $providerAccount->external_account_id,
            'external_reference' => $providerAccount->external_reference,
            'status' => $providerAccount->status,
            'provider_status' => $providerAccount->provider_status,
            'provider_sub_status' => $providerAccount->provider_sub_status,
            'compliance_status' => $providerAccount->compliance_status,
            'rfi_status' => $providerAccount->rfi_status,
            'odd_status' => $providerAccount->odd_status,
            'customer_id_verified_at' => $providerAccount->customer_id_verified_at,
            'wallet_id_verified_at' => $providerAccount->wallet_id_verified_at,
            'provider_ids_verified_at' => $providerAccount->provider_ids_verified_at,
            'security_conflict_at' => $providerAccount->security_conflict_at,
            'reconciliation_status' => $providerAccount->reconciliation_status,
            'integration_status' => Arr::get(
                (array) $providerAccount->metadata,
                'integration_status',
            ),
        ]);
    }

    private function internalStatus(
        ?string $status,
        ?string $subStatus,
        ?string $complianceStatus,
        bool $idsVerified,
    ): string {
        if (in_array($status, ['closed', 'terminated', 'suspended', 'blocked'], true)) {
            return 'blocked';
        }

        if (in_array($status, ['rejected', 'failed'], true)) {
            return 'rejected';
        }

        if ($status === 'error' || $complianceStatus === 'failed') {
            return 'failed';
        }

        if ($status === 'clear' && $subStatus === null && $idsVerified) {
            return 'active';
        }

        return in_array($subStatus, ['under_review', 'rfi_requested', 'awaiting_kyc'], true)
            ? 'under_review'
            : 'submitted';
    }

    private function rfiStatus(?string $status, ?string $subStatus, ?string $current): ?string
    {
        if ($subStatus === 'rfi_requested') {
            return 'requested';
        }

        if ($status === 'clear' && $subStatus === null && in_array($current, ['requested', 'responded'], true)) {
            return 'cleared';
        }

        return $this->safeValues->rfiStatus($current);
    }

    private function walletHashId(array $payload): ?string
    {
        $wallet = $this->stringValue($payload, ['walletHashId']);

        if ($wallet !== null) {
            return $wallet;
        }

        $wallets = (array) ($payload['wallets'] ?? []);
        $wallet = Arr::get($wallets, '0.walletHashId');

        if (filled($wallet)) {
            return (string) $wallet;
        }

        $walletHashIds = (array) ($payload['walletHashIds'] ?? []);

        return filled($walletHashIds[0] ?? null) ? (string) $walletHashIds[0] : null;
    }

    private function assertIdentifierDoesNotConflict(
        UserProviderAccount $account,
        string $field,
        ?string $incoming,
    ): void {
        if (
            $incoming !== null
            && filled($account->{$field})
            && ! hash_equals((string) $account->{$field}, $incoming)
        ) {
            throw new NiumProviderIdConflictException(
                $field,
                $this->safeValues->fingerprint((string) $account->{$field}) ?? 'missing',
                $this->safeValues->fingerprint($incoming) ?? 'missing',
            );
        }
    }

    private function stringValue(array $payload, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = Arr::get($payload, $path);

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    private function providerStatus(array $payload, UserProviderAccount $account): ?string
    {
        $incoming = $this->stringValue($payload, ['status']);

        return $this->safeValues->providerStatus($incoming ?? $account->provider_status);
    }

    private function providerSubStatus(array $payload, UserProviderAccount $account): ?string
    {
        if (array_key_exists('subStatus', $payload)) {
            return $this->safeValues->providerSubStatus(
                $this->stringValue($payload, ['subStatus']),
            );
        }

        return $this->safeValues->providerSubStatus($account->provider_sub_status);
    }

    private function complianceStatus(array $payload, UserProviderAccount $account): ?string
    {
        $incoming = $this->stringValue($payload, ['complianceStatus']);

        return $this->safeValues->complianceStatus($incoming ?? $account->compliance_status);
    }

    private function oddStatus(array $payload, UserProviderAccount $account): ?string
    {
        $incoming = $this->stringValue($payload, ['oddStatus']);

        return $this->safeValues->oddStatus($incoming ?? $account->odd_status);
    }
}
