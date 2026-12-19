<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\BeneficiaryResource;
use App\Models\Beneficiary;
use App\Models\IntegrationProvider;
use App\Models\User;
use App\Services\Integrations\ProviderBeneficiaryManager;
use App\Services\Integrations\BeneficiaryOperationConflict;
use App\Services\Integrations\BeneficiaryCreateIntentStatus;
use App\Models\BeneficiaryOperation;
use App\Services\Nium\NiumBeneficiaryPayoutMethodResolver;
use App\Services\Nium\NiumBeneficiaryService;
use App\Services\Nium\NiumDynamicBeneficiaryOptions;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEligibility;
use App\Services\Nium\NiumBeneficiaryWriteException;
use App\Services\Nium\NiumUnsupportedBeneficiaryCorridor;
use App\Support\BeneficiaryEditFields;
use App\Support\PrimaryProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class BeneficiaryController extends Controller
{
    public function dynamicOptions(Request $request, User $user, NiumDynamicBeneficiaryOptions $options,
        DynamicPayoutEligibility $eligibility): JsonResponse
    {
        abort_unless((int) $request->user()?->id === (int) $user->id, 403);
        $input = $request->validate([
            'provider_account_id' => ['sometimes', 'integer', 'min:1'],
            'destination_country' => ['required_with:destination_currency,payout_method,beneficiary_type', 'regex:/^[A-Z]{2}$/D'],
            'destination_currency' => ['required_with:payout_method,beneficiary_type', 'regex:/^[A-Z]{3}$/D'],
            'payout_method' => ['required_with:beneficiary_type', 'in:LOCAL,SWIFT'],
            'beneficiary_type' => ['sometimes', 'in:individual,personal,business,company,corporate'],
            'country_code' => ['required_with:beneficiary_type', 'regex:/^[A-Z]{2}$/D'],
        ]);
        if (isset($input['provider_account_id'])) {
            abort_unless($user->providerAccounts()->whereKey($input['provider_account_id'])->exists(), 404);
        }
        try {
            if (isset($input['provider_account_id'])
                && (int) $eligibility->capabilityScope($user)['provider_account_id'] !== (int) $input['provider_account_id']) {
                return response()->json(['code' => 'dynamic_entitlement_unavailable', 'payment_authorized' => false], 422);
            }
            return response()->json($options->options($user, $input));
        } catch (NiumUnsupportedBeneficiaryCorridor) {
            return response()->json(['code' => 'beneficiary_corridor_unsupported', 'payment_authorized' => false], 422);
        } catch (ValidationException|\App\Services\Nium\NiumBeneficiarySchemaException) {
            return response()->json(['code' => 'beneficiary_schema_unavailable', 'payment_authorized' => false], 502);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return response()->json(['code' => 'dynamic_provider_unavailable', 'payment_authorized' => false], 502);
        } catch (\Throwable $failure) {
            // Only fixed classifications cross the API boundary; never provider payloads/IDs or exception text.
            $code = match ($failure->getMessage()) {
                'dynamic_customer_corridor_response_contract_unavailable' => 'dynamic_provider_response_malformed',
                'dynamic_customer_corridors_unavailable' => 'dynamic_provider_unavailable',
                'Nium supported-corridor lookup failed.', 'Nium customer corridors unavailable.' => 'dynamic_provider_unavailable',
                'dynamic_client_corridor_pagination_incomplete', 'dynamic_client_corridor_response_contract_unavailable'
                    => 'dynamic_client_evidence_unavailable',
                'dynamic_customer_capability_evidence_expired' => 'dynamic_capability_evidence_expired',
                default => 'dynamic_entitlement_unavailable',
            };
            return response()->json(['code' => $code, 'payment_authorized' => false], $code === 'dynamic_entitlement_unavailable' ? 422 : 502);
        }
    }

    public function index(User $user): JsonResponse
    {
        return response()->json(
            BeneficiaryResource::collection($user->beneficiaries()->latest('id')->get())->resolve()
        );
    }

    public function show(User $user, Beneficiary $beneficiary): JsonResponse
    {
        abort_unless($beneficiary->user_id === $user->id, 404);

        return response()->json((new BeneficiaryResource($beneficiary))->resolve());
    }

    public function requirements(Request $request, User $user, NiumBeneficiaryService $service): JsonResponse
    {
        $validated = $request->validate([
            'provider_id' => ['required', 'exists:integration_providers,id'],
            'beneficiary_type' => ['required', 'string', 'max:20'],
            'country_code' => ['required', 'string', 'size:2'],
            'bank_country_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'currency' => ['required', 'string', 'size:3'],
            'payout_method' => ['required', 'string', 'max:50'],
        ]);
        $provider = PrimaryProvider::resolveForRequest((int) $validated['provider_id']);
        abort_unless($provider->code === 'nium', 422, 'Beneficiary requirements are available for Nium only.');
        $beneficiary = new Beneficiary([
            ...$validated,
            'user_id' => $user->id,
            'raw_data' => ['nium' => ['payoutMethod' => $validated['payout_method']]],
        ]);
        $beneficiary->setRelation('user', $user);

        try {
            $provider->assertSupportsCapability('beneficiary');
            [, $schema] = $service->requirements($beneficiary, standard: true);

            return response()->json([
                'dimensions' => $schema->dimensions,
                'routing_code_types' => $schema->routingCodeTypes,
                'fields' => $schema->fields,
            ]);
        } catch (NiumUnsupportedBeneficiaryCorridor) {
            return response()->json(['code' => 'beneficiary_corridor_unsupported', 'message' => 'This beneficiary country, currency, account type and payout method combination is not supported.'], 422);
        } catch (ValidationException) {
            return response()->json(['code' => 'beneficiary_schema_unavailable', 'message' => 'NIUM validation requirements could not be verified. Retry; if this continues, contact support before saving.'], 502);
        } catch (\Throwable) {
            return response()->json(['code' => 'beneficiary_requirements_unavailable', 'message' => 'Beneficiary requirements are unavailable. Retry; if this continues, contact support.'], 502);
        }
    }

    public function payoutMethods(Request $request, User $user, NiumBeneficiaryService $service): JsonResponse
    {
        $validated = $request->validate([
            'provider_id' => ['required', 'exists:integration_providers,id'],
            'beneficiary_type' => ['required', 'in:individual,personal,business,company,corporate'],
            'country_code' => ['required', 'string', 'size:2'],
            'bank_country_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'currency' => ['required', 'string', 'size:3'],
        ]);
        $provider = PrimaryProvider::resolveForRequest((int) $validated['provider_id']);
        abort_unless($provider->code === 'nium', 422, 'Payout method discovery is available for Nium only.');
        $beneficiary = new Beneficiary([...$validated, 'user_id' => $user->id]);
        $beneficiary->setRelation('user', $user);

        try {
            $provider->assertSupportsCapability('beneficiary');

            return response()->json([
                ...$validated, 'provider_id' => $provider->id,
                'destination_country_code' => $beneficiary->destinationCountry(),
                'payout_methods' => $service->payoutMethods($beneficiary, standard: true),
            ]);
        } catch (NiumUnsupportedBeneficiaryCorridor) {
            return response()->json(['code' => 'beneficiary_corridor_unsupported', 'message' => 'No supported bank payout method is available for this country, currency and beneficiary type.'], 422);
        } catch (\Throwable) {
            return response()->json(['code' => 'beneficiary_corridors_unavailable', 'message' => 'Supported payout methods could not be verified. Retry before continuing.'], 502);
        }
    }

    public function store(Request $request, User $user, ProviderBeneficiaryManager $manager): JsonResponse
    {
        $validated = $request->validate([
            'client_request_id' => ['sometimes', 'uuid'],
            'provider_id' => ['sometimes', 'nullable', 'exists:integration_providers,id'],
            'external_beneficiary_id' => ['prohibited'],
            'beneficiary_type' => ['required', 'string', 'max:20'],
            'full_name' => ['required', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'country_code' => ['required', 'string', 'size:2'],
            'bank_country_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'currency' => ['required', 'string', 'size:3'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_code' => ['nullable', 'string', 'max:100'],
            'branch_code' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'iban' => ['nullable', 'string', 'max:100'],
            'swift_bic' => ['nullable', 'string', 'max:50'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'raw_data' => ['nullable', 'array'],
            'raw_data.nium' => ['sometimes', 'array'],
            'raw_data.nium.request' => ['prohibited'],
            'raw_data.nium.verify_before_create' => ['sometimes', 'boolean'],
            'raw_data.nium.payoutMethod' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.bankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.additionalFields' => ['sometimes', 'array'],
            'raw_data.nium.additionalFields.*' => ['nullable', 'string', 'max:1000'],
            'raw_data.nium.beneficiaryBankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.beneficiaryContactCountryCode' => ['sometimes', 'nullable', 'string', 'max:10'],
            'raw_data.nium.remitterBeneficiaryRelationship' => ['sometimes', 'nullable', 'string', 'max:100'],
            'raw_data.nium.bankCodeType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.branchCodeType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.routingInfo' => ['sometimes', 'array', 'max:2'],
            'raw_data.nium.routingInfo.*' => ['required', 'array:type,value'],
            'raw_data.nium.routingInfo.*.type' => ['required', 'string', 'max:50'],
            'raw_data.nium.routingInfo.*.value' => ['required', 'string', 'max:100'],
            'raw_data.nium.account_verification' => ['sometimes', 'array'],
            'raw_data.nium.account_verification.request' => ['prohibited'],
            'raw_data.nium.account_verification.payoutMethod' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.bankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.proxyType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.proxyValue' => ['sometimes', 'nullable', 'string', 'max:255'],
            'raw_data.nium.account_verification.routingInfo' => ['sometimes', 'array'],
        ]);

        try {
            $provider = PrimaryProvider::resolveForRequest(isset($validated['provider_id']) ? (int) $validated['provider_id'] : null);
            $validated['provider_id'] = $provider->id;

            $clientRequestId = $validated['client_request_id'] ?? null;
            if ($provider->code === 'nium' && $clientRequestId === null) {
                throw ValidationException::withMessages(['client_request_id' => 'A stable creation request identifier is required. Refresh the beneficiary form before saving.']);
            }
            unset($validated['client_request_id']);
            $beneficiary = $manager->createForUser($provider, $user, $validated, $provider->code === 'nium' ? $clientRequestId : null);
        } catch (Throwable $exception) {
            if ($exception instanceof BeneficiaryCreateIntentStatus) {
                return response()->json(['message' => $exception->getMessage(), 'retryable' => false,
                    'code' => $exception->payloadConflict ? 'beneficiary_create_intent_mismatch' : 'beneficiary_create_intent_status',
                    'operation_id' => $exception->operationId, 'operation_state' => $exception->state,
                    'creation_intent_can_reset' => $exception->canReplace], 409);
            }
            if ($exception instanceof ValidationException) {
                if (isset($clientRequestId, $provider)) {
                    $operation = BeneficiaryOperation::query()->where('user_id', $user->id)->where('provider_id', $provider->id)
                        ->where('client_request_id', strtolower($clientRequestId))->first();
                    if ($operation?->state === 'rejected' && empty($operation->dispatch_steps)) {
                        return response()->json(['message' => $exception->getMessage(), 'errors' => $exception->errors(),
                            'creation_intent_can_reset' => true], 422);
                    }
                }
                throw $exception;
            }

            $response = $this->providerFailureResponse($exception, 'create', $user->id);
            if (isset($clientRequestId, $provider)) {
                $operation = BeneficiaryOperation::query()->where('user_id', $user->id)->where('provider_id', $provider->id)
                    ->where('client_request_id', strtolower($clientRequestId))->first();
                $data = $response->getData(true);
                $data['message'] = 'Unable to create this beneficiary. This request was not retried automatically.';
                $data['creation_intent_can_reset'] = $operation?->state === 'rejected' && empty($operation->dispatch_steps);
                $response->setData($data);
            }
            return $response;
        }

        return response()->json((new BeneficiaryResource($beneficiary))->resolve(), $beneficiary->creationIntentReplay ? 200 : 201);
    }

    public function update(
        Request $request,
        User $user,
        Beneficiary $beneficiary,
        ProviderBeneficiaryManager $manager,
        NiumBeneficiaryPayoutMethodResolver $payoutMethods,
    ): JsonResponse {
        abort_unless($beneficiary->user_id === $user->id, 404);

        $validated = $request->validate([
            'provider_id' => ['sometimes', 'required', 'exists:integration_providers,id', 'in:'.$beneficiary->provider_id],
            'beneficiary_type' => ['sometimes', 'string', 'max:20'],
            'full_name' => ['sometimes', 'string', 'max:255'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'bank_country_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bank_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'branch_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'account_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'iban' => ['sometimes', 'nullable', 'string', 'max:100'],
            'swift_bic' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'raw_data' => ['sometimes', 'nullable', 'array'],
            'raw_data.nium' => ['sometimes', 'array'],
            'raw_data.nium.request' => ['prohibited'],
            'raw_data.nium.verify_before_create' => ['sometimes', 'boolean'],
            'raw_data.nium.payoutMethod' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.bankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.additionalFields' => ['sometimes', 'array'],
            'raw_data.nium.additionalFields.*' => ['nullable', 'string', 'max:1000'],
            'raw_data.nium.beneficiaryBankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.beneficiaryContactCountryCode' => ['sometimes', 'nullable', 'string', 'max:10'],
            'raw_data.nium.remitterBeneficiaryRelationship' => ['sometimes', 'nullable', 'string', 'max:100'],
            'raw_data.nium.bankCodeType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.branchCodeType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.routingInfo' => ['sometimes', 'array', 'max:2'],
            'raw_data.nium.routingInfo.*' => ['required', 'array:type,value'],
            'raw_data.nium.routingInfo.*.type' => ['required', 'string', 'max:50'],
            'raw_data.nium.routingInfo.*.value' => ['required', 'string', 'max:100'],
            'raw_data.nium.account_verification' => ['sometimes', 'array'],
            'raw_data.nium.account_verification.request' => ['prohibited'],
            'raw_data.nium.account_verification.payoutMethod' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.bankAccountType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.proxyType' => ['sometimes', 'nullable', 'string', 'max:50'],
            'raw_data.nium.account_verification.proxyValue' => ['sometimes', 'nullable', 'string', 'max:255'],
            'raw_data.nium.account_verification.routingInfo' => ['sometimes', 'array'],
        ]);

        try {
            $provider = IntegrationProvider::query()->findOrFail($beneficiary->provider_id);
            $beneficiary = $manager->updateForUser($provider, $beneficiary, function (Beneficiary $beneficiary) use ($validated, $provider, $payoutMethods): void {
                $replacesRouting = is_array(data_get($validated, 'raw_data.nium.routingInfo'));
                if ($provider->code === 'nium') {
                    $validated['raw_data'] = BeneficiaryEditFields::mergeUpdate(
                        $beneficiary, (array) ($validated['raw_data'] ?? []), $payoutMethods->resolve($beneficiary),
                    );
                }
                if ($provider->code === 'nium' && filled($beneficiary->external_beneficiary_id)) {
                    $this->assertRegisteredCorridorUnchanged($beneficiary, $validated, $payoutMethods);
                }
                if ($provider->code === 'nium' && $replacesRouting) {
                    // A full typed routing replacement also clears obsolete legacy columns.
                    $validated += ['bank_code' => null, 'branch_code' => null, 'swift_bic' => null];
                }
                $beneficiary->fill($validated);
            }, $validated);
        } catch (Throwable $exception) {
            if ($exception instanceof ValidationException) throw $exception;
            return $this->providerFailureResponse($exception, 'update', $user->id, $beneficiary->id);
        }

        return response()->json((new BeneficiaryResource($beneficiary))->resolve());
    }

    public function destroy(User $user, Beneficiary $beneficiary, ProviderBeneficiaryManager $manager): JsonResponse
    {
        abort_unless($beneficiary->user_id === $user->id, 404);

        try {
            $provider = IntegrationProvider::query()->findOrFail($beneficiary->provider_id);
            $provider->assertSupportsCapability('beneficiary');
            $manager->deleteBeneficiary($provider, $beneficiary);
        } catch (Throwable $exception) {
            return $this->providerFailureResponse($exception, 'delete', $user->id, $beneficiary->id);
        }

        return response()->json(status: 204);
    }

    private function assertRegisteredCorridorUnchanged(Beneficiary $beneficiary, array $changes, NiumBeneficiaryPayoutMethodResolver $methods): void
    {
        $errors = [];
        $message = 'A registered NIUM beneficiary cannot change beneficiary or bank country, currency, legal type, provider or payout method. Add a new beneficiary separately for different payment details.';
        foreach (['provider_id', 'beneficiary_type', 'country_code', 'currency'] as $field) {
            if (array_key_exists($field, $changes)
                && strtoupper((string) $changes[$field]) !== strtoupper((string) $beneficiary->{$field})) {
                $errors[$field] = $message;
            }
        }
        // Preserve both the selected destination and whether bank country was
        // actually recorded. A legacy null is not permission to rewrite history.
        if (array_key_exists('bank_country_code', $changes)
            && $changes['bank_country_code'] !== $beneficiary->bank_country_code) {
            $errors['bank_country_code'] = $message;
        }
        $saved = $methods->resolve($beneficiary);
        if ($saved === null) {
            $errors['raw_data.nium.payoutMethod'] = 'The registered NIUM payout method could not be verified. Contact support before editing these payment details.';
        } elseif (array_key_exists('raw_data', $changes)) {
            // These are the same precedence and default used by the provider payload builder.
            $next = data_get($changes, 'raw_data.nium.payoutMethod')
                ?? data_get($changes, 'raw_data.nium.payout_method') ?? 'SWIFT';
            foreach ([$next, data_get($changes, 'raw_data.nium.payout_method', $next)] as $method) {
                if (! filled($saved) || strtoupper((string) $method) !== strtoupper((string) $saved)) {
                    $errors['raw_data.nium.payoutMethod'] = $message;
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function providerFailureResponse(
        Throwable $exception,
        string $operation,
        int $userId,
        ?int $beneficiaryId = null,
    ): JsonResponse {
        Log::warning('Customer beneficiary provider operation failed.', [
            'operation' => $operation,
            'user_id' => $userId,
            'beneficiary_id' => $beneficiaryId,
            'exception' => $exception::class,
            ...($exception instanceof NiumBeneficiaryWriteException
                ? ['provider_diagnostic' => $exception->safeDiagnostic]
                : []),
        ]);

        return response()->json([
            'message' => "Unable to {$operation} beneficiary with the selected provider. The operation requires review before another provider attempt.",
            'retryable' => false,
            'code' => $exception instanceof BeneficiaryOperationConflict ? 'beneficiary_operation_unresolved' : 'beneficiary_operation_failed',
        ], $exception instanceof BeneficiaryOperationConflict ? 409 : 422);
    }
}
