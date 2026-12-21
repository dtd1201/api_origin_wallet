<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Models\{NiumDynamicIntent, User};
use App\Services\Nium\DynamicConfirmation\{DynamicAcquisitionBudget, DynamicConfirmationAttemptService, DynamicPayoutEnvironment, DynamicPayoutGate,
    DynamicProductionAdmissionMode, DynamicRegisteredAccountEvidence, DynamicVerifiedPaymentApplication};
use App\Services\Transfers\TransferEligibilityService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Support\PrimaryProvider;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Navigation/preparation only. No quote issuance, consent, reservation or execution capability. */
final class NiumPaymentFlowResolver
{
    public function __construct(private readonly NiumTransferPolicy $standard,
        private readonly NiumProviderAccountStateService $accounts,
        private readonly TransferEligibilityService $eligibility,
        private readonly NiumBeneficiaryPayoutMethodResolver $methods,
        private readonly NiumDynamicBeneficiaryOptions $beneficiaryOptions,
        private readonly DynamicVerifiedPaymentApplication $verified,
        private readonly NiumDynamicPayoutQuoteService $quotes,
        private readonly DynamicRegisteredAccountEvidence $registration) {}

    public function resolve(User $owner, array $input): array
    {
        OwnerFirst::outside();
        if (($input['source_currency'] ?? 'USD') !== 'USD') {
            throw ValidationException::withMessages(['source_currency' => 'Use the existing USD wallet.']);
        }
        $preference = $input['pipeline'] ?? 'AUTO';
        if (! in_array($preference, ['AUTO', 'STANDARD', 'DYNAMIC_VERIFIED'], true)) {
            throw ValidationException::withMessages(['pipeline' => 'Choose an existing payment pipeline.']);
        }
        $owner = $owner->fresh(['kycProfile', 'profile']);
        abort_unless($owner !== null && $owner->status === 'active', 403);
        $payee = $owner->beneficiaries()->with('provider')->findOrFail($input['beneficiary_id']);
        $provider = PrimaryProvider::resolveForRequest((int) $payee->provider_id);
        abort_unless($provider->code === 'nium', 404);
        $payee->setRelation('user', $owner);
        $method = $this->methods->resolve($payee);
        $base = '/api/user/users/'.$owner->id;
        $result = [
            'contract_version' => 'nium-unified-payment-flow-v1',
            'beneficiary_id' => (int) $payee->id, 'provider_id' => (int) $provider->id,
            'source_currency' => 'USD', 'destination_currency' => $payee->currency,
            'destination_country' => $payee->destinationCountry(), 'payout_method' => $method,
            'payment_flow' => NiumDynamicBeneficiaryOptions::paymentClassification($payee->currency,
                $payee->country_code, $payee->destinationCountry())['flow'],
            'pipeline' => 'UNSUPPORTED', 'readiness' => 'UNAVAILABLE', 'reason_codes' => [],
            'next_action' => 'NONE', 'verified_quote_required' => false,
            'independent_admin_approval_required' => false, 'payment_authorized' => false,
            'confirmable' => false, 'execution_ready' => false, 'financial_authority' => 'NOT_EVALUATED',
            'endpoints' => [],
            'beneficiary_endpoints' => [
                'options' => ['method' => 'GET', 'url' => $base.'/beneficiaries/dynamic-options'],
                'requirements' => ['method' => 'GET', 'url' => $base.'/beneficiaries/requirements'],
                'register' => ['method' => 'POST', 'url' => $base.'/beneficiaries'],
            ],
        ];
        // A saved instruction always wins over a requested new pipeline, including SGD.
        // The caller must recover its outcome rather than start another submission.
        if (isset($input['transfer_id']) || isset($input['client_reference'])) {
            $transfer = $owner->transfers()->useWritePdo()->where('provider_id', $provider->id)
                ->when(isset($input['transfer_id']), fn ($q) => $q->whereKey($input['transfer_id']))
                ->when(isset($input['client_reference']), fn ($q) => $q->where('client_reference', $input['client_reference']))->first();
            if (isset($input['transfer_id'])) abort_unless($transfer !== null, 404);
            if ($transfer !== null) {
                abort_unless((int) $transfer->beneficiary_id === (int) $payee->id, 409);
                return [...$result, 'pipeline' => $transfer->target_currency === 'SGD' ? 'STANDARD_SGD_LOCAL' : 'STANDARD',
                    'readiness' => 'EXISTING_TRANSFER', 'reason_codes' => ['existing_instruction_requires_recovery'],
                    'next_action' => 'VIEW_TRANSFER', 'transfer_id' => (int) $transfer->id,
                    'endpoints' => ['details' => ['method' => 'GET', 'url' => $base.'/transfers/'.$transfer->id]]];
            }
            if (isset($input['client_reference'])) {
                $intent = NiumDynamicIntent::query()->useWritePdo()->where('user_id', $owner->id)->where('provider_id', $provider->id)
                    ->where('reference_sha256', hash('sha256', $input['client_reference']))->first();
                // An attempt without an intent can still have an uncertain outcome.
                $outcome = app(DynamicConfirmationAttemptService::class)->outcome($owner, $input['client_reference']);
                if ($intent !== null || $outcome['outcome'] !== 'UNKNOWN') {
                    if ($intent !== null) abort_unless((int) $intent->beneficiary_id === (int) $payee->id, 409);
                    return [...$result, 'pipeline' => 'DYNAMIC_VERIFIED', 'readiness' => 'CONFIRMATION_OUTCOME_REQUIRED',
                        'reason_codes' => ['existing_confirmation_requires_recovery'], 'next_action' => 'GET_CONFIRMATION_OUTCOME',
                        'endpoints' => ['confirmation_outcome' => ['method' => 'GET',
                            'url' => $base.'/nium/dynamic-payouts/financial-v2/verified/confirmation-outcome',
                            'query' => ['client_reference' => $input['client_reference']]]]];
                }
            }
        }
        if (! in_array($payee->status, ['active', 'approved', 'verified'], true)) {
            return $this->unavailable($result, 'beneficiary_inactive');
        }
        if (! filled($payee->external_beneficiary_id)) {
            return [...$this->unavailable($result, 'beneficiary_registration_required'), 'next_action' => 'REGISTER_BENEFICIARY'];
        }
        try {
            $provider->assertSupportsCapability('transfer');
            $this->eligibility->ensureUserCanCreateForProvider($owner, $provider);
            $account = $this->accounts->assertEligible($owner);
            $wallets = $owner->balances()->where('provider_id', $provider->id)->where('currency', 'USD')
                ->where('external_account_id', $account->external_account_id);
            if (isset($input['balance_id'])) {
                // Scope the lookup to ownership before evaluating wallet binding.
                $wallet = $owner->balances()->findOrFail($input['balance_id']);
                if ($wallet->currency !== 'USD' || (int) $wallet->provider_id !== (int) $provider->id
                    || $wallet->external_account_id !== $account->external_account_id) {
                    return $this->unavailable($result, 'source_wallet_binding_unavailable');
                }
            } else {
                $wallet = $wallets->orderByDesc('as_of')->orderByDesc('id')->first();
            }
            if ($wallet === null || (int) $this->accounts->assertEligibleForWallet($owner, $wallet)->id !== (int) $account->id) {
                return $this->unavailable($result, 'source_wallet_binding_unavailable');
            }
            $result['balance_id'] = (int) $wallet->id;
            $result['provider_account_id'] = (int) $account->id;
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $failure) {
            throw $failure;
        } catch (Throwable) {
            return $this->unavailable($result, 'customer_or_wallet_unavailable');
        }
        $sgd = $payee->country_code === 'SG' && $payee->destinationCountry() === 'SG'
            && $payee->currency === 'SGD' && $method === 'LOCAL';
        if ($payee->currency === 'USD') {
            if ($preference === 'DYNAMIC_VERIFIED') return $this->unavailable($result, 'same_currency_dynamic_unsupported');
            $result = [...$result, 'pipeline' => 'STANDARD', 'independent_admin_approval_required' => true];
            try {
                // Exact existing HK/BH policy, including BH authorization and retained registration.
                $this->standard->assertPaymentSelection($owner, $provider, $payee);
                if (config('wallet.transfer_controls.require_admin_approval', true) !== true
                    || NiumPayoutFxLockContract::decimal(config('wallet.transfer_controls.approval_threshold_amount', 0)) !== '0') {
                    return $this->unavailable($result, 'standard_admin_approval_unavailable');
                }
                return [...$result, 'readiness' => 'CUSTOMER_SUBMIT_REQUIRED', 'next_action' => 'CREATE_STANDARD_TRANSFER',
                    'endpoints' => $this->standardEndpoints($base, false)];
            } catch (Throwable) {
                return $this->unavailable($result, 'standard_payment_admission_unavailable');
            }
        }
        if ($sgd && $preference !== 'DYNAMIC_VERIFIED') {
            $result = [...$result, 'pipeline' => 'STANDARD_SGD_LOCAL', 'independent_admin_approval_required' => true,
                'endpoints' => $this->standardEndpoints($base, true)];
            if (! app(NiumSgdLocalCugScope::class)->canPrepare($payee)) {
                return $this->unavailable($result, 'sgd_local_admission_unavailable');
            }
            $admission = NiumSgdLocalPayoutGate::admission($payee);
            if (! $admission['preparation_allowed']) return $this->unavailable($result, 'sgd_local_preparation_unavailable');
            return [...$result, 'readiness' => 'STANDARD_REVIEW_REQUIRED', 'next_action' => 'REVIEW_STANDARD_SGD',
                'reason_codes' => ['existing_sgd_execution_controls_apply']];
        }
        if ($preference === 'STANDARD') return $this->unavailable($result, 'standard_currency_or_corridor_unsupported');
        if ($payee->country_code !== $payee->destinationCountry()) {
            return $this->unavailable($result, 'dynamic_split_country_unsupported');
        }
        if (! in_array($method, ['LOCAL', 'SWIFT'], true) || $payee->payout_method !== $method) {
            return $this->unavailable($result, 'dynamic_payout_method_unsupported');
        }
        $result = [...$result, 'pipeline' => 'DYNAMIC_VERIFIED', 'verified_quote_required' => true];
        try {
            $scope = $this->verified->admissionScope($owner, [
                'beneficiary_id' => $payee->id, 'balance_id' => $wallet->id, 'provider_account_id' => $account->id,
                'destination_country' => $payee->country_code, 'destination_currency' => $payee->currency, 'payout_rail' => $method,
            ]);
            // GENERAL is the existing population-wide policy. Never create a scoped grant.
            if (DynamicPayoutEnvironment::configured()->identity === 'production') {
                $mode = DynamicProductionAdmissionMode::status();
                if ($mode['configured_mode'] !== 'GENERAL' || $mode['database_mode'] !== 'GENERAL') {
                    return $this->unavailable($result, 'dynamic_general_admission_required');
                }
                DynamicProductionAdmissionMode::current('GENERAL');
            }
            DynamicPayoutGate::assertDispatchEnabled(preparationScope: $scope);
            DynamicPayoutGate::assertSubmissionControls();
            DynamicPayoutGate::assertWalletClear((int) $provider->id, $wallet->external_account_id);
            // This boundary may acquire registration evidence, never price or financial authority.
            $budget = DynamicAcquisitionBudget::start();
            $binding = $this->quotes->preparationLocalBinding($owner, $payee, $wallet, $budget);
            $registered = $this->registration->inspect($payee, $account, $binding);
            if ($registered['reason_codes'] !== []) return $this->unavailable($result, $registered['reason_codes'][0]);
            $options = $this->beneficiaryOptions->options($owner, [
                'destination_country' => $payee->destinationCountry(), 'destination_currency' => $payee->currency,
                'payout_method' => $method, 'beneficiary_type' => $payee->beneficiary_type, 'country_code' => $payee->country_code,
            ]);
            if (($options['registration_eligible'] ?? false) !== true) return $this->unavailable($result, 'beneficiary_requirements_unavailable');
            $budget->check();
            // Reload after all provider I/O. The original selection and registration
            // bytes must still match; this final validation must not refresh evidence.
            $owner = $owner->fresh(['kycProfile', 'profile']);
            if ($owner === null || $owner->status !== 'active') return $this->unavailable($result, 'payment_selection_changed');
            if ($this->verified->admissionScope($owner, [
                'beneficiary_id' => $payee->id, 'balance_id' => $wallet->id, 'provider_account_id' => $account->id,
                'destination_country' => $payee->country_code, 'destination_currency' => $payee->currency, 'payout_rail' => $method,
            ]) !== $scope) return $this->unavailable($result, 'payment_selection_changed');
            $currentPayee = $owner->beneficiaries()->with('provider')->findOrFail($payee->id);
            $currentWallet = $owner->balances()->findOrFail($wallet->id);
            if ($this->quotes->admissionLocalBinding($owner, $currentPayee, $currentWallet) !== $binding) {
                return $this->unavailable($result, 'payment_selection_changed');
            }
            if (DynamicPayoutEnvironment::configured()->identity === 'production') DynamicProductionAdmissionMode::current('GENERAL');
            DynamicPayoutGate::assertDispatchEnabled(preparationScope: $scope);
            DynamicPayoutGate::assertSubmissionControls();
            DynamicPayoutGate::assertWalletClear((int) $provider->id, $currentWallet->external_account_id);
            $budget->check();
            // No price or authority is inferred from these registration requirements.
            return [...$result, 'readiness' => 'VERIFIED_QUOTE_REQUIRED', 'next_action' => 'REQUEST_VERIFIED_QUOTE',
                'contract_version_required' => $method === 'SWIFT' ? DynamicVerifiedPaymentApplication::SWIFT_VERSION : DynamicVerifiedPaymentApplication::VERSION,
                'endpoints' => $this->dynamicEndpoints($base)];
        } catch (Throwable $failure) {
            if ($failure instanceof NiumUnsupportedBeneficiaryCorridor) return $this->unavailable($result, 'beneficiary_corridor_unsupported');
            if ($failure instanceof ValidationException || $failure instanceof NiumBeneficiarySchemaException) {
                return $this->unavailable($result, 'beneficiary_requirements_unavailable');
            }
            $safe = ['dynamic_automatic_dispatch_disabled', 'dynamic_dispatch_requires_reconciliation',
                'dynamic_wallet_has_unresolved_payout', 'dynamic_quote_registration_evidence_unavailable',
                'dynamic_registered_account_payload_changed', 'dynamic_registered_account_customer_scope_unavailable',
                'dynamic_provider_quote_disabled', 'dynamic_customer_capability_evidence_expired',
                'dynamic_customer_corridors_unavailable', 'dynamic_client_corridor_pagination_incomplete'];
            return $this->unavailable($result, in_array($failure->getMessage(), $safe, true)
                ? $failure->getMessage() : 'dynamic_payment_admission_unavailable');
        }
    }

    private function unavailable(array $result, string $reason): array
    {
        return [...$result, 'readiness' => 'UNAVAILABLE', 'reason_codes' => [$reason], 'next_action' => 'NONE'];
    }

    private function standardEndpoints(string $base, bool $sgd): array
    {
        return [
            ...($sgd ? ['review' => ['method' => 'POST', 'url' => $base.'/transfers/review']] : []),
            'create' => ['method' => 'POST', 'url' => $base.'/transfers'],
            ...($sgd ? [] : ['submit' => ['method' => 'POST', 'url' => $base.'/transfers/{transfer_id}/submit']]),
            'details' => ['method' => 'GET', 'url' => $base.'/transfers/{transfer_id}'],
            'activity' => ['method' => 'GET', 'url' => $base.'/transaction-activity'],
        ];
    }

    private function dynamicEndpoints(string $base): array
    {
        $verified = $base.'/nium/dynamic-payouts/financial-v2/verified';
        return ['quote' => ['method' => 'POST', 'url' => $verified.'/quotes'],
            'review' => ['method' => 'POST', 'url' => $verified.'/reviews'],
            'confirm' => ['method' => 'POST', 'url' => $verified.'/confirm'],
            'confirmation_outcome' => ['method' => 'GET', 'url' => $verified.'/confirmation-outcome'],
            'details' => ['method' => 'GET', 'url' => $base.'/nium/dynamic-payouts/{intent_id}'],
            'activity' => ['method' => 'GET', 'url' => $base.'/transaction-activity']];
    }
}
