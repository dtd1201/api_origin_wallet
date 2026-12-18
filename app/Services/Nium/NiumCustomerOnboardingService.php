<?php

namespace App\Services\Nium;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\IntegrationProvider;
use App\Models\KycProviderSubmission;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Integrations\Contracts\OnboardingProvider;
use App\Services\Integrations\DataObjects\ProviderOnboardingResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use App\Services\Compliance\ComplianceEvidenceService;

class NiumCustomerOnboardingService implements OnboardingProvider
{
    public function __construct(
        private readonly NiumService $niumService,
        private readonly NiumCustomerPayloadFactory $payloadFactory,
        private readonly NiumCustomerDocumentPreparationService $documentPreparationService,
        private readonly NiumProviderAccountStateService $stateService,
        private readonly NiumCustomerErrorMapper $errorMapper,
        private readonly NiumKycDataValidator $kycDataValidator,
    ) {}

    public function syncUser(IntegrationProvider $provider, User $user, ?string $approvalRevision = null): UserProviderAccount
    {
        OwnerFirst::outside();
        return $this->synchronizeUser($provider, $user, $approvalRevision)['account'];
    }

    /**
     * @return array{account: UserProviderAccount, pending_document_count: int, lookup_condition?: string}
     */
    private function synchronizeUser(IntegrationProvider $provider, User $user, ?string $approvalRevision = null): array
    {
        $evidence = app(ComplianceEvidenceService::class);
        $approvalRevision ??= data_get($user->kycProfile?->metadata, 'kyc_approval_revision')
            ?? $evidence->approvalRevision($user, $provider);
        $user = $user->fresh()->load('kycProfile.documents', 'kycProfile.relatedPersons.documents');
        $this->kycDataValidator->assertSource($user);
        $this->payloadFactory->validateRequiredSourceData($user);
        $providerAccount = $this->provisionProviderAccount($provider, $user);

        try {
            $account = $providerAccount->fresh();

            if (filled($account->external_customer_id)) {
                return [
                    'account' => $this->retrieveCustomer($account, $user),
                    'pending_document_count' => 0,
                ];
            }

            $preparation = $evidence->performOperation($user, $provider, $approvalRevision,
                'document_preparation', 'onboarding:'.Str::uuid(), fn (array $operation) => $this->documentPreparationService->prepare($user, $operation));

            if (! $preparation['ready']) {
                return [
                    'account' => $account->fresh(),
                    'pending_document_count' => $preparation['pending_document_count'],
                ];
            }

            $lookup = $this->findByExternalReference($account, $user);

            if ($lookup['ambiguous']) {
                $account = OwnerFirst::account($account, function () use ($account): UserProviderAccount {
                    $current = UserProviderAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                    // An inconclusive read must never overwrite a concurrent customer-write fence.
                    if (Arr::get((array) $current->metadata, 'is_resubmission_allowed') === false
                        || in_array($current->reconciliation_error, [
                            NiumProviderAccountStateService::CUSTOMER_CREATE_SUBMITTING,
                            NiumProviderAccountStateService::CUSTOMER_CREATE_UNKNOWN,
                            NiumProviderAccountStateService::CUSTOMER_CREATE_FAILED,
                        ], true)) return $current;
                    return $this->stateService->markReconciliationFailure(
                        $current, 'external_id_lookup_ambiguous', 'nium_v5_customer_list_response',
                    );
                });
                return [
                    'account' => $account,
                    'pending_document_count' => 0,
                    // Keep the global reconciliation error/audit contract; carry this lookup's
                    // classification to the workflow instead of inferring it from stored state.
                    'lookup_condition' => 'customer_lookup_unconfirmed',
                ];
            }

            if ($lookup['customer'] !== null) {
                $account = $this->applyResolvedCustomer($account, $lookup['customer'], 'nium_v5_customer_list_response');
            } elseif (Arr::get((array) $account->metadata, 'is_resubmission_allowed') === false) {
                $account = $account->fresh();
            } else {
                $account = $this->stateService->claimCustomerCreate($account, $approvalRevision);

                if ($account === null) {
                    return [
                        'account' => $providerAccount->fresh(),
                        'pending_document_count' => 0,
                    ];
                }

                try {
                    $account = $this->createCustomer($account, $user);
                } catch (ConnectionException|NiumEvidencePersistenceException $exception) {
                    $this->stateService->markWriteOutcomeUnknown($account);

                    throw $exception;
                }
            }

            return [
                'account' => $account,
                'pending_document_count' => 0,
            ];
        } catch (NiumProviderIdConflictException) {
            return [
                'account' => $providerAccount->fresh(),
                'pending_document_count' => 0,
            ];
        } catch (Throwable $exception) {
            $account = $providerAccount->fresh();

            if (
                Arr::get((array) $account->metadata, 'is_resubmission_allowed') !== false
                && ! in_array($account->reconciliation_error, [
                    NiumProviderAccountStateService::CUSTOMER_CREATE_FAILED,
                    NiumProviderAccountStateService::CUSTOMER_CREATE_SUBMITTING,
                    NiumProviderAccountStateService::CUSTOMER_CREATE_UNKNOWN,
                ], true)
            ) {
                $this->stateService->markReconciliationFailure(
                    $account,
                    $this->errorMapper->codeFromThrowable($exception) ?? 'customer_sync_failed',
                    'nium_v5_customer_sync',
                );
            }

            throw $exception;
        }
    }

    public function beginOnboarding(
        IntegrationProvider $provider,
        User $user,
        ?UserProviderAccount $existingProviderAccount = null,
        ?string $approvalRevision = null,
    ): ProviderOnboardingResult {
        OwnerFirst::outside();
        $synchronization = $this->synchronizeUser($provider, $user, $approvalRevision);

        return $this->result(
            $provider,
            $synchronization['account'],
            $synchronization['pending_document_count'],
            $synchronization['lookup_condition'] ?? null,
        );
    }

    public function completeOnboarding(
        IntegrationProvider $provider,
        User $user,
        UserProviderAccount $providerAccount,
        array $payload,
    ): ProviderOnboardingResult {
        OwnerFirst::outside();
        $reservedFields = [
            'status',
            'subStatus',
            'sub_status',
            'external_customer_id',
            'external_account_id',
            'customerHashId',
            'walletHashId',
            'walletHashIds',
        ];

        $supplied = array_values(array_intersect($reservedFields, array_keys($payload)));

        if ($supplied !== []) {
            throw new RuntimeException('Nium status and provider identifiers can only be updated from authenticated Nium responses.');
        }

        if (! filled($providerAccount->external_customer_id)) {
            throw new RuntimeException('No authenticated Nium customer exists to complete. Start onboarding first.');
        }

        return $this->result($provider, $this->retrieveCustomer($providerAccount, $user));
    }

    private function createCustomer(UserProviderAccount $providerAccount, User $user): UserProviderAccount
    {
        $evidence = app(ComplianceEvidenceService::class);
        $ticket = $providerAccount->getRelation('kycOperationReservation');
        $externalReference = (string) $providerAccount->external_reference;

        try {
            $payload = $this->payloadFactory->build($user, $externalReference);
            $this->kycDataValidator->assertPayload($payload);
        } catch (Throwable $exception) {
            OwnerFirst::users([$providerAccount->user_id], function () use ($evidence, $ticket, $providerAccount): void {
                $evidence->finishOperation($ticket, 'not_dispatched');
                $this->stateService->markCustomerCreateRejected($providerAccount);
            });
            throw $exception;
        }
        $evidence->dispatchOperation($ticket);
        try {
            $response = $this->niumService->post(
            path: $this->niumService->path(
                (string) config('services.nium.customer_create_endpoint'),
                ['client' => $this->niumService->clientId()],
            ),
            payload: $payload,
            user: $user,
            operation: 'customer_create',
            externalReference: $externalReference,
            );
        } catch (Throwable $exception) {
            $evidence->finishOperation($ticket, 'unknown');
            $this->stateService->markWriteOutcomeUnknown($providerAccount);
            throw $exception;
        }

        if ($this->errorMapper->isDuplicateExternalId($response)) {
            $lookup = $this->findByExternalReference($providerAccount, $user);

            if ($lookup['ambiguous'] || $lookup['customer'] === null) {
                $evidence->finishOperation($ticket, 'unknown');
                return $this->stateService->markWriteOutcomeUnknown($providerAccount);
            }

            $resolved = $this->applyResolvedCustomer(
                $providerAccount,
                $lookup['customer'],
                'nium_v5_duplicate_external_id_recovery',
            );
            $evidence->finishOperation($ticket, 'completed');
            return $resolved;
        }

        if (! $response->successful()) {
            OwnerFirst::users([$providerAccount->user_id], function () use ($evidence, $ticket, $providerAccount, $response): void {
                $definitiveRejection = $response->status() >= 400 && $response->status() < 500
                    && ! in_array($response->status(), [408, 429], true);
                $evidence->finishOperation($ticket, $definitiveRejection ? 'completed' : 'unknown');
                if ($definitiveRejection) {
                    $this->stateService->markCustomerCreateRejected($providerAccount);
                } else {
                    $this->stateService->markWriteOutcomeUnknown($providerAccount);
                }
            });
        }

        $data = $this->successfulResponse($response, 'Nium V5 customer creation failed.');

        if (! filled($data['customerHashId'] ?? null) || ! $this->hasWallet($data)) {
            $evidence->finishOperation($ticket, 'unknown');
            $this->stateService->markWriteOutcomeUnknown($providerAccount);

            throw new RuntimeException('Nium V5 customer response did not include customerHashId and walletHashId.');
        }

        $resolved = $this->stateService->applyAuthenticatedState(
            $providerAccount->fresh(),
            $data,
            'nium_v5_customer_create_response',
        );
        $evidence->finishOperation($ticket, 'completed');
        return $resolved;
    }

    public function retrieveCustomer(
        UserProviderAccount $providerAccount,
        ?User $user = null,
        ?string $verifiedCustomerHashId = null,
        ?string $requestId = null,
        ?array &$retrievedPayload = null,
    ): UserProviderAccount {
        OwnerFirst::outside();
        $customerHashId = $verifiedCustomerHashId ?: $providerAccount->external_customer_id;
        // Compare under the owner/account lock before applying the response. Request
        // completion order is not provider event order, and Submit may run in flight.
        $kycSnapshot = NiumProviderAccountStateService::kycMetadataSnapshot($providerAccount->fresh());
        $response = $this->niumService->get(
            path: $this->niumService->path(
                (string) config('services.nium.customer_get_endpoint'),
                [
                    'client' => $this->niumService->clientId(),
                    'customer' => $customerHashId,
                ],
            ),
            user: $user ?? $providerAccount->user,
        );
        $data = $this->successfulResponse($response, 'Nium V5 customer retrieval failed.');
        $retrievedPayload = $data;

        return $this->stateService->applyAuthenticatedState(
            $providerAccount,
            $data,
            'nium_v5_customer_get_response',
            requestId: $requestId,
            expectedKycMetadata: $kycSnapshot,
        );
    }

    private function findByExternalReference(UserProviderAccount $providerAccount, User $user): array
    {
        $externalReference = (string) $providerAccount->external_reference;
        if ($externalReference === '') throw new NiumCustomerLookupUnconfirmedException;
        try {
            $response = $this->niumService->get(
                path: $this->niumService->path(
                    (string) config('services.nium.customer_list_endpoint'),
                    ['client' => $this->niumService->clientId()],
                ),
                query: ['externalId' => $externalReference],
                user: $user,
            );
        } catch (ConnectionException|NiumEvidencePersistenceException) {
            throw new NiumCustomerLookupUnconfirmedException;
        }
        if ($response->status() !== 200) throw new NiumCustomerLookupUnconfirmedException;
        try {
            // Preserve JSON object/list types: {} must never become an empty customers list.
            $envelope = json_decode($response->body(), false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new NiumCustomerLookupUnconfirmedException;
        }
        if (! $envelope instanceof \stdClass || ! property_exists($envelope, 'customers')
            || ! is_array($envelope->customers) || ! array_is_list($envelope->customers)) {
            throw new NiumCustomerLookupUnconfirmedException;
        }
        $customers = $envelope->customers;
        foreach ($customers as $customer) {
            if (! $customer instanceof \stdClass || ! is_string($customer->externalId ?? null)
                || trim($customer->externalId) === '') {
                throw new NiumCustomerLookupUnconfirmedException;
            }
        }
        $keys = array_keys(get_object_vars($envelope));
        sort($keys);
        $legacy = $keys === ['customers'];
        // Only the observed EMPTY paginated contract is verified. Non-empty paginated
        // results cannot establish uniqueness; no traversal or non-empty contract is inferred.
        $confirmedEmptyPage = false;
        if ($keys === ['customers', 'pagination'] && $customers === [] && $envelope->pagination instanceof \stdClass) {
            $pagination = get_object_vars($envelope->pagination);
            $paginationKeys = array_keys($pagination);
            sort($paginationKeys);
            $confirmedEmptyPage = $paginationKeys === ['currentCursor', 'nextCursor', 'totalPages', 'totalRecords']
                && $pagination['totalRecords'] === 0 && $pagination['totalPages'] === 0
                && $pagination['currentCursor'] === null && $pagination['nextCursor'] === null;
        }
        if (! $legacy && ! $confirmedEmptyPage) {
            return ['customer' => null, 'ambiguous' => true];
        }
        // The existing identifier projector consumes associative provider payloads. Convert
        // only after validating the original JSON types and the complete accepted envelope.
        $customers = $response->json('customers');
        $matches = array_values(array_filter(
            $customers,
            static fn ($customer): bool => is_array($customer)
                && isset($customer['externalId'])
                && hash_equals($externalReference, (string) $customer['externalId']),
        ));

        return [
            'customer' => count($matches) === 1 ? $matches[0] : null,
            'ambiguous' => count($matches) > 1 || (count($customers) > 0 && count($matches) === 0),
        ];
    }

    private function provisionProviderAccount(IntegrationProvider $provider, User $user): UserProviderAccount
    {
        return OwnerFirst::users([$user->id], function () use ($provider, $user): UserProviderAccount {
            UserProviderAccount::query()->insertOrIgnore([
                'user_id' => $user->id,
                'provider_id' => $provider->id,
                'status' => 'pending',
                'metadata' => json_encode(['integration_status' => 'awaiting_nium_v5_submission']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $account = UserProviderAccount::query()
                ->where('user_id', $user->id)
                ->where('provider_id', $provider->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! filled($account->external_reference)) {
                // A local correlation ID is not an authenticated provider response.
                // Keep approval, provider facts and submission timestamps unchanged
                // until onboarding actually supplies provider evidence.
                $account->update(['external_reference' => (string) Str::uuid()]);
                KycProviderSubmission::query()
                    ->where('user_id', $user->id)
                    ->where('provider_id', $provider->id)
                    ->first()?->update(['provider_account_id' => $account->id]);
            }

            return $account;
        }, 3);
    }

    private function applyResolvedCustomer(UserProviderAccount $account, array $customer, string $source): UserProviderAccount
    {
        $resolved = $this->stateService->applyAuthenticatedState($account, $customer, $source);

        if (! filled($resolved->external_customer_id) || ! filled($resolved->external_account_id)) {
            return $this->stateService->markReconciliationFailure(
                $resolved,
                'resolved_customer_missing_verified_wallet',
                $source,
            );
        }

        return $resolved;
    }

    private function successfulResponse(Response $response, string $fallback): array
    {
        $data = $response->json() ?? [];

        if ($response->successful() && is_array($data)) {
            return $data;
        }

        throw NiumProviderRequestException::fromResponse($response, $fallback);
    }

    private function hasWallet(array $data): bool
    {
        return filled($data['walletHashId'] ?? null)
            || filled(Arr::get($data, 'wallets.0.walletHashId'))
            || filled(Arr::get($data, 'walletHashIds.0'));
    }

    private function result(
        IntegrationProvider $provider,
        UserProviderAccount $providerAccount,
        int $pendingDocumentCount = 0,
        ?string $lookupCondition = null,
    ): ProviderOnboardingResult {
        $status = (string) $providerAccount->status;
        $awaitingDocuments = $pendingDocumentCount > 0;
        $nextAction = match (true) {
            $awaitingDocuments => 'wait_for_document_processing',
            $providerAccount->reconciliation_error === NiumProviderAccountStateService::CUSTOMER_CREATE_SUBMITTING => 'wait_for_customer_creation',
            $status === 'active' => 'provider_onboarding_completed',
            in_array($status, ['rejected', 'failed', 'blocked'], true) => 'contact_support',
            default => $providerAccount->rfi_status === 'requested' ? 'respond_to_rfi' : 'wait_for_provider_review',
        };

        return new ProviderOnboardingResult(
            providerAccount: $providerAccount->fresh('provider'),
            status: $status,
            nextAction: $nextAction,
            message: $awaitingDocuments
                ? 'Nium customer onboarding is waiting for KYC document processing. Retry onboarding shortly.'
                : match ($status) {
                    'active' => 'Nium customer onboarding is clear and the wallet is ready.',
                    'rejected' => 'Nium customer onboarding was rejected.',
                    'failed' => 'Nium customer onboarding failed.',
                    'blocked' => 'Nium customer account is not eligible.',
                    default => $providerAccount->rfi_status === 'requested'
                        ? 'Nium requires additional information before the account can be activated.'
                        : 'Nium customer onboarding is in progress.',
                },
            metadata: [
                'provider_code' => $provider->code,
                'provider_account_status' => $providerAccount->status,
                'provider_status' => $providerAccount->provider_status,
                'provider_sub_status' => $providerAccount->provider_sub_status,
                'compliance_status' => $providerAccount->compliance_status,
                'rfi_status' => $providerAccount->rfi_status,
                'pending_document_count' => $awaitingDocuments
                    ? $pendingDocumentCount
                    : null,
                ...($lookupCondition === 'customer_lookup_unconfirmed'
                    ? ['lookup_condition' => 'customer_lookup_unconfirmed'] : []),
            ],
        );
    }
}
