<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Nium\DynamicConfirmation\{DynamicAcquisitionBudget, DynamicEvidenceValidityPolicy, DynamicEvidenceKind};
use App\Domain\Nium\DynamicMultiCurrency\Financial\Decimal;
use App\Domain\Nium\DynamicMultiCurrency\Financial\FinalizedUsdPayoutPreparation;
use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutAmountMode;
use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutRateQuote;
use App\Models\ApiRequestLog;
use App\Models\Balance;
use App\Models\Beneficiary;
use App\Models\NiumDynamicIntent;
use App\Models\NiumDynamicPayoutQuote;
use App\Models\User;
use App\Services\Nium\DynamicConfirmation\DynamicAccountEligibility;
use App\Services\Nium\DynamicConfirmation\DynamicTransferConfirmationService;
use App\Services\Nium\DynamicConfirmation\DynamicReceivingAccountBinding;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEnvironment;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEligibility;
use App\Services\Nium\DynamicConfirmation\DynamicCorridorDiscovery;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutFinancialAuthorization;
use App\Services\Nium\DynamicConfirmation\DynamicRegisteredAccountEvidence;
use App\Services\Nium\DynamicConfirmation\DynamicFinancialV2BeneficiaryObservation;
use App\Services\Nium\DynamicConfirmation\DynamicFinancialEvidenceDiagnostics as EvidenceDiagnostics;
use App\Services\Nium\DynamicConfirmation\DynamicReservationLedger;
use App\Services\Nium\DynamicConfirmation\DynamicProviderBalance;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutWalletSnapshot;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** New fee acquisition fails closed; archived reference quotes retain their validated lifecycle. */
final class NiumDynamicPayoutQuoteService
{
    public function __construct(private readonly NiumService $nium,
        private readonly DynamicPayoutEligibility $eligibility,
        private readonly NiumBeneficiaryPayoutMethodResolver $registration,
        private readonly NiumProviderAccountStateService $accounts,
        private readonly DynamicPayoutFinancialAuthorization $financial,
        private readonly DynamicRegisteredAccountEvidence $registeredAccount,
        private readonly DynamicPayoutWalletSnapshot $wallets,
        private readonly DynamicCorridorDiscovery $corridors,
        private readonly NiumDynamicFeeEvidenceService $fees) {}

    /** Authenticated customer listing permits fee observation, never financial authority. */
    public function availability(User $user, Beneficiary $beneficiary, Balance $wallet, ?DynamicAcquisitionBudget $budget = null): array
    {
        $this->outsideTransaction();
        $budget ??= DynamicAcquisitionBudget::start();
        $budget->check();
        $this->quotePath();
        $this->assertQuoteDestination($beneficiary->currency);
        $binding = $this->binding($user, $beneficiary, $wallet, requirePricing: false, refreshCustomerBinding: true, budget: $budget);
        $registered = $this->registeredAccount->inspect($beneficiary, $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
        if ($registered['payload_matches'] && ! $registered['customer_scope_confirmed']) {
            throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable');
        }
        if (isset($binding['beneficiary_customer_binding_sha256'])) {
            $details = $this->registeredAccount->bindingObservation($beneficiary, $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
            if ($details !== null) $budget = $budget->boundedBy(new \DateTimeImmutable($details['expires_at']));
        }
        $catalogue = $this->corridors->listing($user, $beneficiary, $binding,
            fn () => $this->eligibility->assertDiscoveryScope($binding, $user, $beneficiary), $budget);
        if ($catalogue['status'] !== 'LISTED') throw new RuntimeException('dynamic_client_corridor_not_listed');
        $listing = $this->eligibility->discover($user, $beneficiary, $binding, $budget);
        if ($listing['status'] !== 'LISTED') {
            throw new RuntimeException('dynamic_customer_corridor_not_permitted');
        }

        return $binding;
    }

    /** Discovery can expose unpriced or non-executable tuples without authorizing them. */
    public function discovery(User $user, Beneficiary $beneficiary, Balance $wallet): array
    {
        $budget = DynamicAcquisitionBudget::start();
        $this->outsideTransaction();
        $this->quotePath();
        $account = $this->accounts->assertEligibleForWallet($user, $wallet);
        if ($beneficiary->user_id !== $user->id || $beneficiary->provider_id !== $account->provider_id
            || $user->status !== 'active' || ! in_array($user->kyc_status, ['verified', 'approved'], true)
            || ! in_array($user->kycProfile?->status, ['verified', 'approved'], true)
            || ! in_array($user->kycProfile?->applicant_type, ['individual', 'business'], true)
            || ! in_array($beneficiary->beneficiary_type, ['individual', 'business'], true)
            || ! DynamicAccountEligibility::permitsAuxiliaryObservations($account->compliance_status, $account->odd_status)
            || ! DynamicTransferConfirmationService::permitsRfi($account) || $account->reconciliation_status !== 'reconciled') {
            throw new RuntimeException('dynamic_quote_local_eligibility_changed');
        }
        $binding = ['version' => 'nium-dynamic-discovery-v2', ...DynamicReceivingAccountBinding::countries($beneficiary), 'owner' => (string) $user->id,
            'provider_account_id' => $account->id, 'balance_id' => $wallet->id, 'beneficiary_id' => $beneficiary->id,
            'base_url' => DynamicPayoutEnvironment::configured()->origin, 'client' => $this->nium->clientId(),
            'customer' => $account->external_customer_id, 'wallet' => $wallet->external_account_id,
            'destination_country' => $beneficiary->destinationCountry(), 'destination_currency' => $beneficiary->currency,
            'payout_method' => $beneficiary->payout_method,
            'customer_verified_at' => $account->customer_id_verified_at->toISOString(),
            'wallet_verified_at' => $account->wallet_id_verified_at->toISOString()];
        $registrationReasons = [];
        try {
            $binding = $this->binding($user, $beneficiary, $wallet, requirePricing: false, refreshCustomerBinding: true, budget: $budget);
        } catch (RuntimeException $exception) {
            if (! in_array($exception->getMessage(), ['dynamic_quote_registration_evidence_unavailable',
                'dynamic_registered_account_customer_scope_unavailable', 'dynamic_registered_account_payload_changed'], true)) throw $exception;
            $registrationReasons[] = $exception->getMessage();
        }

        $listing = $this->eligibility->discover($user, $beneficiary, $binding, $budget);
        try {
            $catalogue = $this->corridors->listing($user, $beneficiary, $binding,
                fn () => $this->eligibility->assertDiscoveryScope($binding, $user, $beneficiary), $budget);
        } catch (RuntimeException $exception) {
            $allowed = ['dynamic_client_corridors_unavailable', 'dynamic_client_corridor_response_contract_unavailable',
                'dynamic_client_corridor_pagination_incomplete', 'dynamic_eligibility_scope_changed'];
            $catalogue = ['status' => 'UNAVAILABLE', 'eligible' => false,
                'reason_codes' => [in_array($exception->getMessage(), $allowed, true)
                    ? $exception->getMessage() : 'dynamic_client_corridors_unavailable']];
        }

        return ['binding' => $binding, 'provider_listing' => $listing, 'client_catalogue' => $catalogue,
            'registration_reason_codes' => $registrationReasons];
    }

    public function create(User $user, Beneficiary $beneficiary, Balance $wallet,
        PayoutAmountMode $mode, string $enteredAmount, ?NiumDynamicQuoteDiagnostics $diagnostics = null): NiumDynamicPayoutQuote
    {
        $budget = DynamicAcquisitionBudget::start();
        $diagnostics?->stage('eligibility');
        $this->assertQuoteDestination($beneficiary->currency);
        $amount = new Decimal($enteredAmount);
        if ($amount->isZero()) throw new RuntimeException('dynamic_quote_local_eligibility_changed');
        $binding = $this->availability($user, $beneficiary, $wallet, $budget);
        if (isset($binding['beneficiary_customer_binding_sha256'])) {
            $details = $this->registeredAccount->bindingObservation($beneficiary, $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
            if ($details !== null) $budget = $budget->boundedBy(new \DateTimeImmutable($details['expires_at']));
        }
        $binding['amount_mode'] = $mode->value;
        $binding['entered_amount'] = $amount->value;
        $diagnostics?->stage('fee_transport');
        $observation = $this->fees->observe($user, $beneficiary, $binding, $budget);
        // No retained fee dialect can prove a transaction's complete payable price.
        // Do not subtract a documentary fee, acquire a mis-sized FX quote, refresh
        // funds or persist a price/consent until that contract is established.
        (new \App\Services\Nium\FeeEvidence\DynamicFeeCalculation)->calculate($observation, $beneficiary->currency);
    }

    /**
     * D51 internal acquisition boundary, outside financial admission. Returned
     * observations are NOT a review, stored authority or executable capability.
     * Customer routes may expose a safe reference with confirmation denied.
     */
    public function acquireFinancialV2Reference(User $user, Beneficiary $beneficiary, Balance $wallet,
        PayoutAmountMode $mode, string $enteredAmount,
        \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction $instruction, bool $requireFxOnly = false,
        ?\App\Services\Nium\DynamicConfirmation\DynamicProductionAdmission $admission = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget = ($budget ?? DynamicAcquisitionBudget::start())->requiring(fn () => $admission?->assertCurrent());
        if ($admission !== null && ($expiry = $admission->expiry()) !== null) $budget = $budget->boundedBy($expiry);
        $budget->check();
        $this->outsideTransaction();
        if (DynamicPayoutEnvironment::configured()->identity === 'production') {
            if ($admission === null) throw new RuntimeException('dynamic_live_admission_denied');
            $admission->assertSelection($user, $beneficiary, $wallet);
        }
        if (! in_array($beneficiary->payout_method, ['LOCAL', 'SWIFT'], true)) throw new RuntimeException('dynamic_authority_rail_semantics_unsupported');
        $amount = new Decimal($enteredAmount);
        if ($amount->isZero() || ! $amount->fitsScale(8)) {
            throw new RuntimeException('dynamic_quote_amount_precision_unavailable');
        }
        $observation = null;
        if ($requireFxOnly) {
            $this->quotePath();
            $this->assertQuoteDestination($beneficiary->currency);
            $binding = EvidenceDiagnostics::stage('beneficiary', function () use ($user, $beneficiary, $wallet, $budget, &$observation) {
                return $this->binding($user, $beneficiary, $wallet,
                    requirePricing: false, captureFinancialV2: true, capture: $observation, budget: $budget);
            });
            $catalogue = $observation->withinCredentialScope(fn () => $this->corridors->listing($user, $beneficiary, $binding,
                fn () => $this->eligibility->assertDiscoveryScope($binding, $user, $beneficiary), $budget));
            if ($catalogue['status'] !== 'LISTED') throw new RuntimeException('dynamic_client_corridor_not_listed');
            $budget = $budget->boundedBy(new \DateTimeImmutable($catalogue['expires_at']));
            $registration = $observation->registration();
            if (($details = $observation->details()) !== null) $budget = $budget->boundedBy(new \DateTimeImmutable($details['expires_at']));
            $listing = EvidenceDiagnostics::stage('corridors', fn () => $observation->withinCredentialScope(
                fn () => $this->eligibility->discover($user, $beneficiary, $binding, $budget)));
            if ($listing['status'] !== 'LISTED') throw new RuntimeException('dynamic_customer_corridor_not_permitted');
        } else {
            $binding = $this->availability($user, $beneficiary, $wallet, $budget);
            if (isset($binding['beneficiary_customer_binding_sha256'])) {
                $details = $this->registeredAccount->bindingObservation($beneficiary, $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
                if ($details !== null) $budget = $budget->boundedBy(new \DateTimeImmutable($details['expires_at']));
            }
            $registration = $this->registeredAccount->inspect($beneficiary,
                $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
        }
        if (! $registration['payload_matches']) throw new RuntimeException('dynamic_registered_account_payload_changed');
        if (! $registration['customer_scope_confirmed']) throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable');
        $deadline = ($observation?->details())['expires_at'] ?? null;
        if ($deadline !== null) EvidenceDiagnostics::deadline('fees', new \DateTimeImmutable($deadline));
        $fee = $requireFxOnly ? EvidenceDiagnostics::stage('fees', fn () => $observation->withinCredentialScope(
            fn () => $this->fees->observe($user, $beneficiary, $binding, $budget)))
            : $this->fees->observe($user, $beneficiary, $binding, $budget);
        if ($requireFxOnly) {
            $feeDeadline = DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::Fees, new \DateTimeImmutable($fee['observed_at']));
            $deadline = $deadline === null ? $feeDeadline : min($feeDeadline, new \DateTimeImmutable($deadline));
            $budget = $budget->boundedBy($deadline);
            EvidenceDiagnostics::deadline('quote', $deadline);
        }
        if (! in_array($fee['common_plan']['status'], ['COMMON_CONFIGURATION_SELECTED', 'FX_ONLY_ZERO_SEPARATE_FEES'], true)) {
            throw new RuntimeException($fee['common_plan']['reason_codes'][0]);
        }
        // SOURCE_AMOUNT is the total funding budget. A rate quote needs principal.
        // Do not pass the budget as principal, or subtract a merely observed row.
        if (($requireFxOnly || $beneficiary->payout_method === 'SWIFT' || $mode === PayoutAmountMode::Source)
            && $fee['common_plan']['status'] !== 'FX_ONLY_ZERO_SEPARATE_FEES') {
            throw new RuntimeException($requireFxOnly ? 'dynamic_fee_rule_semantics_unverified' : 'dynamic_source_budget_fee_unresolved');
        }
        $request = new \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutQuoteRequest(
            $binding['customer'], 'USD', $beneficiary->currency, $mode, $amount->value);
        if ($admission !== null) $admission->assertQuote($request, $user);
        [$parsed, $response, $observedAt] = $requireFxOnly ? EvidenceDiagnostics::stage('quote',
            fn () => $observation->withinCredentialScope(fn () => $this->referenceExchange($user, $beneficiary, $binding, $request, $admission, $budget)))
            : $this->referenceExchange($user, $beneficiary, $binding, $request, $admission, $budget);
        if ($requireFxOnly) EvidenceDiagnostics::deadline('quote', min($deadline, $parsed['expiresAt']));

        return ['version' => 'nium-financial-v2-reference-acquisition-v1', 'status' => 'QUOTE_REFERENCE_ONLY',
            'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED',
            'binding' => $binding, 'amount_mode' => $mode->value, 'input_amount' => $amount->value,
            'instruction_sha256' => hash('sha256', json_encode($instruction->snapshot(), JSON_THROW_ON_ERROR)),
            'request_sha256' => hash('sha256', $request->json()), 'response_sha256' => hash('sha256', $response->body()),
            'observed_at' => $observedAt, 'received_at' => now()->toISOString(), 'fee_observation' => $fee,
            'quote' => ['id' => $parsed['id'], 'rate' => $parsed['providerValues']['netExchangeRate'],
                'source_reference_amount' => $parsed['providerValues']['sourceAmount'],
                'destination_reference_amount' => $parsed['providerValues']['destinationAmount'],
                'provider_values' => $parsed['providerValues'],
                'expires_at' => $parsed['expiresAt']->format('Y-m-d\TH:i:s.u\Z')],
            'principal_usd' => null, 'total_usd_debit' => null, 'financial_valid_until' => null,
            'reason_codes' => $fee['common_plan']['reason_codes'],
            ...($requireFxOnly ? ['quote_body' => $response->body(), 'quote_request' => $request,
                'registration' => $registration, 'beneficiary_observation' => $observation] : [])];
    }

    /** Pure rate reference: source input is principal, NEVER a verified total wallet budget. */
    public function acquireQuoteOnly(User $user, Beneficiary $beneficiary, Balance $wallet,
        PayoutAmountMode $mode, string $enteredAmount, ?\App\Services\Nium\DynamicConfirmation\DynamicProductionAdmission $admission = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget = ($budget ?? DynamicAcquisitionBudget::start())->requiring(fn () => $admission?->assertCurrent());
        if ($admission !== null && ($expiry = $admission->expiry()) !== null) $budget = $budget->boundedBy($expiry);
        $budget->check();
        $this->outsideTransaction();
        if (DynamicPayoutEnvironment::configured()->identity === 'production') {
            if ($admission === null) throw new RuntimeException('dynamic_live_admission_denied');
            $admission->assertSelection($user, $beneficiary, $wallet);
        }
        if (! in_array($beneficiary->payout_method, ['LOCAL', 'SWIFT'], true)) throw new RuntimeException('dynamic_authority_rail_semantics_unsupported');
        $amount = new Decimal($enteredAmount);
        if ($amount->isZero() || ! $amount->fitsScale(8)) throw new RuntimeException('dynamic_quote_amount_precision_unavailable');
        $binding = $this->availability($user, $beneficiary, $wallet, $budget);
        if (isset($binding['beneficiary_customer_binding_sha256'])) {
            $details = $this->registeredAccount->bindingObservation($beneficiary, $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
            if ($details !== null) $budget = $budget->boundedBy(new \DateTimeImmutable($details['expires_at']));
        }
        $registration = $this->registeredAccount->inspect($beneficiary,
            $this->accounts->assertEligibleForWallet($user, $wallet), $binding);
        if (! $registration['payload_matches']) throw new RuntimeException('dynamic_registered_account_payload_changed');
        if (! $registration['customer_scope_confirmed']) throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable');
        // Select the authenticated exact tuple; payout schema modes and payable fees
        // are separate contracts and cannot prohibit a non-settling rate reference.
        $listing = $this->eligibility->discover($user, $beneficiary, $binding, $budget);
        if (! is_string($registration['legal_entity'] ?? null)) throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        DynamicPayoutEligibility::select(['data' => $listing['matches']], $beneficiary->destinationCountry(),
            $beneficiary->currency, $registration['legal_entity'], $beneficiary->payout_method);
        $request = new \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutQuoteRequest(
            $binding['customer'], 'USD', $beneficiary->currency, $mode, $amount->value);
        if ($admission !== null) $admission->assertQuote($request, $user);
        [$parsed] = $this->referenceExchange($user, $beneficiary, $binding, $request, $admission, $budget);
        return ['id' => $parsed['id'], 'source_amount' => $parsed['providerValues']['sourceAmount'],
            'destination_amount' => $parsed['providerValues']['destinationAmount'],
            'rate' => $parsed['providerValues']['netExchangeRate'],
            'expires_at' => $parsed['expiresAt']->format('Y-m-d\TH:i:s.u\Z')];
    }

    private function referenceExchange(User $user, Beneficiary $beneficiary, array $binding,
        \App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutQuoteRequest $request,
        ?\App\Services\Nium\DynamicConfirmation\DynamicProductionAdmission $admission, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget ??= DynamicAcquisitionBudget::start();
        $budget->check();
        $path = $this->quotePath($binding['base_url']);
        $dispatched = false;
        $assertScope = function () use ($binding, $user, $beneficiary, $admission, $budget): void {
            $budget->check();
            $this->outsideTransaction();
            DynamicPayoutEnvironment::configured()->assertBinding($binding['base_url']);
            if (DynamicPayoutEnvironment::configured()->identity === 'production') {
                if ($admission === null) throw new RuntimeException('dynamic_live_admission_denied');
                $admission->assertCurrent();
            }
            if ($this->nium->clientId() !== $binding['client']) {
                throw new RuntimeException('dynamic_quote_binding_changed');
            }
            $this->eligibility->assertDiscoveryScope($binding, $user, $beneficiary);
        };
        $observedAt = now()->toISOString();
        try {
            $response = $this->nium->postDynamicReferenceQuote($path, $request, $user, (string) $beneficiary->id,
                function (\Illuminate\Http\Client\Request $outgoing) use ($assertScope, $binding, $path, $request, &$dispatched): void {
                    $assertScope();
                    if ($dispatched || $outgoing->method() !== 'POST' || $outgoing->url() !== $binding['base_url'].$path
                        || $outgoing->body() !== $request->json()) throw new RuntimeException('dynamic_quote_binding_changed');
                    $dispatched = true;
                }, $admission);
        } catch (\Illuminate\Http\Client\ConnectionException $exception) {
            throw new RuntimeException('dynamic_provider_quote_unavailable', 0, $exception);
        }
        $assertScope();
        if (! $dispatched || ! $response->successful()) throw new RuntimeException('dynamic_provider_quote_unavailable');
        $parsed = PayoutRateQuote::referenceFromJson($response->body(), $request);
        if ($parsed['expiresAt'] <= now()->toDateTimeImmutable()) throw new RuntimeException('dynamic_quote_expired');

        return [$parsed, $response, $observedAt];
    }

    /** Revalidate stored provider references without ever turning them into a signed review. */
    public function assertCurrent(NiumDynamicPayoutQuote $stored, User $user, Beneficiary $beneficiary, Balance $wallet,
        ?NiumDynamicIntent $consumingIntent = null): void
    {
        $this->quotePath($stored->binding['base_url']);
        $binding = $this->binding($user, $beneficiary, $wallet,
            withCountries: isset($stored->binding['country_binding_version']));
        $original = $stored->binding;
        unset($original['amount_mode'], $original['entered_amount']);
        ksort($original, SORT_STRING);
        if ($stored->user_id !== $user->id || $stored->beneficiary_id !== $beneficiary->id
            || $stored->balance_id !== $wallet->id || $binding !== $original
            || (string) $stored->provider_id !== (string) $beneficiary->provider_id
            || (string) $stored->provider_account_id !== (string) $binding['provider_account_id']) {
            throw new RuntimeException('dynamic_quote_binding_changed');
        }
        if ($stored->expires_at <= now()) {
            throw new RuntimeException('dynamic_quote_expired');
        }
        $quote = $this->parsed($stored);
        if ($quote['id'] !== $stored->quote_id || $quote['expiresAt'] != $stored->expires_at) {
            throw new RuntimeException('dynamic_quote_binding_changed');
        }
        if ($consumingIntent === null) {
            $this->assertUnused((int) $stored->provider_id, $stored->binding, $stored->quote_id);
            $this->assertFunds($wallet, FinalizedUsdPayoutPreparation::plannedDebitForPrincipal($quote['sourceAmount'])->amount->value);
        } else {
            $environment = $this->quoteEnvironment($stored->binding['base_url']);
            $context = $consumingIntent->confirmed_terms['context'] ?? [];
            $corridor = $context['corridor'] ?? [];
            $identity = $corridor['environment'] ?? '';
            $environment->assertBinding($context['provider_origin'] ?? match ($identity) {
                'production' => 'https://gateway.nium.com',
                'sandbox' => 'https://gatewaysandbox.nium.com',
                default => throw new RuntimeException('dynamic_provider_scope_unverified'),
            }, $identity);
            $key = NiumDynamicIntent::quoteConsumptionKey((int) $stored->provider_id, $environment->identity,
                $stored->binding['client'], $stored->binding['customer'], $stored->quote_id);
            if (! $consumingIntent->exists || $consumingIntent->user_id !== $user->id
                || (string) $consumingIntent->provider_id !== (string) $stored->provider_id
                || (string) $consumingIntent->provider_account_id !== (string) $stored->provider_account_id
                || (string) $consumingIntent->balance_id !== (string) $wallet->id
                || (string) $consumingIntent->beneficiary_id !== (string) $beneficiary->id
                || $consumingIntent->customer !== $stored->binding['customer']
                || $consumingIntent->source_wallet !== $stored->binding['wallet']
                || ($corridor['provider'] ?? null) !== 'nium'
                || ($corridor['client'] ?? null) !== $stored->binding['client']
                || ($corridor['customer'] ?? null) !== $stored->binding['customer']
                || ($corridor['fundingWallet'] ?? null) !== $stored->binding['wallet']
                || $consumingIntent->quote_consumption_key !== $key || $consumingIntent->quote_id !== $stored->quote_id) {
                throw new RuntimeException('dynamic_quote_already_consumed');
            }
        }
    }

    /** Refresh only existing V2-bound quotes, outside admission/dispatch locks. */
    public function refreshCustomerBinding(NiumDynamicPayoutQuote $stored, User $user, Beneficiary $beneficiary, Balance $wallet): void
    {
        if (! isset($stored->binding['beneficiary_customer_binding_sha256'])) return;
        $this->outsideTransaction();
        $current = $this->binding($user, $beneficiary, $wallet, refreshCustomerBinding: true,
            withCountries: isset($stored->binding['country_binding_version']));
        $original = $stored->binding;
        unset($original['amount_mode'], $original['entered_amount']);
        ksort($original, SORT_STRING);
        if ($current !== $original) throw new RuntimeException('dynamic_quote_binding_changed');
    }

    private function assertUnused(int $providerId, array $binding, string $quoteId): void
    {
        $environment = $this->quoteEnvironment($binding['base_url'])->identity;
        $key = NiumDynamicIntent::quoteConsumptionKey($providerId, $environment, $binding['client'],
            $binding['customer'], $quoteId);
        if (NiumDynamicIntent::query()->where('quote_consumption_key', $key)->exists()) {
            // Cancellation/release never makes a consumed quote available again.
            throw new RuntimeException('dynamic_quote_already_consumed');
        }
    }

    public function project(NiumDynamicPayoutQuote $stored): array
    {
        $quote = $this->parsed($stored);
        $beneficiary = Beneficiary::query()->findOrFail($stored->beneficiary_id);
        if (($stored->binding['customer_pricing_sha256'] ?? null) !== $this->financial->fingerprint($beneficiary)) {
            throw new RuntimeException('dynamic_quote_binding_changed');
        }

        return ['status' => 'QUOTE_REFERENCE_ONLY', 'dynamic_quote_id' => $stored->id,
            'provider_quote_id' => $stored->quote_id, 'beneficiary_id' => $stored->beneficiary_id,
            'amount_mode' => $stored->binding['amount_mode'], 'entered_amount' => $stored->binding['entered_amount'],
            'source_currency' => 'USD', 'destination_currency' => $stored->binding['destination_currency'],
            'payout_rail' => $stored->binding['payout_method'], 'quote_expires_at' => $stored->expires_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'quoted_principal' => ['currency' => 'USD', 'amount' => $quote['sourceAmount']->value],
            'planned_included_fee' => ['currency' => 'USD', 'amount' => FinalizedUsdPayoutPreparation::FEE_USD],
            'planned_total_usd_debit' => FinalizedUsdPayoutPreparation::plannedDebitForPrincipal($quote['sourceAmount'])->amount->value,
            'quoted_destination_amount' => ['currency' => $stored->binding['destination_currency'], 'amount' => $quote['destinationAmount']->value],
            'nium_quoted_fx_rate' => $quote['netExchangeRate']->value,
            'customer_pricing' => $this->financial->pricing($beneficiary),
            'contracted_nium_transaction_fee' => ['currency' => 'USD', 'amount' => FinalizedUsdPayoutPreparation::FEE_USD],
            'financial_verification' => 'CUSTOMER_PRICING_AUTHORIZED_PROVIDER_SETTLEMENT_UNVERIFIED',
            'review' => 'REQUIRED', 'admission' => 'REVIEW_REQUIRED', 'dispatch' => 'DENIED',
            'pricing_status' => 'CONTRACTUAL_CUSTOMER_TERMS', 'reason_codes' => []];
    }

    private function parsed(NiumDynamicPayoutQuote $stored): array
    {
        $b = $stored->binding;
        if (($b['version'] ?? null) !== (\App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($b) === []
            ? 'nium-dynamic-reference-quote-v3' : 'nium-dynamic-reference-quote-v4')) {
            throw new RuntimeException('dynamic_quote_binding_changed');
        }
        $this->quotePath($b['base_url']);
        $this->assertQuoteDestination($b['destination_currency']);
        $request = FinalizedUsdPayoutPreparation::quoteRequestForAmount($b['customer'], $b['destination_currency'],
            PayoutAmountMode::from($b['amount_mode']), $b['entered_amount']);
        if ($stored->request_json !== $request->json()) {
            throw new RuntimeException('dynamic_quote_binding_changed');
        }
        $quote = PayoutRateQuote::referenceFromJson($stored->response_json, $request);
        $this->checkAmounts($quote);

        return $quote;
    }

    public function admissionLocalBinding(User $user, Beneficiary $beneficiary, Balance $wallet, ?array $retainedScope = null): array
    {
        return $this->binding($user, $beneficiary, $wallet, requirePricing: false, refreshCustomerBinding: false,
            withCountries: $retainedScope === null || \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($retainedScope) !== []);
    }

    /** Explicit navigation/preparation acquisition only; admission and retained readers stay non-refreshing. */
    public function preparationLocalBinding(User $user, Beneficiary $beneficiary, Balance $wallet, DynamicAcquisitionBudget $budget): array
    {
        $budget->check();
        return $this->binding($user, $beneficiary, $wallet, requirePricing: false, refreshCustomerBinding: true, budget: $budget);
    }

    private function binding(User $user, Beneficiary $beneficiary, Balance $wallet, bool $requirePricing = true,
        bool $refreshCustomerBinding = false, bool $captureFinancialV2 = false,
        ?DynamicFinancialV2BeneficiaryObservation &$capture = null, ?DynamicAcquisitionBudget $budget = null, bool $withCountries = true): array
    {
        // Only retained legacy scope may select the old single-country binding.
        if (! $withCountries && $beneficiary->destinationCountry() !== $beneficiary->country_code) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        if (config('nium_dynamic_quotes.quote_contract_enabled', false) !== true
            || ! (bool) config('services.nium.payout_fx_enabled', false)) {
            throw new RuntimeException('dynamic_provider_quote_disabled');
        }
        $account = $this->accounts->assertEligibleForWallet($user, $wallet);
        if ($user->status !== 'active' || ! in_array($user->kyc_status, ['verified', 'approved'], true)
            || ! in_array(strtolower((string) $user->kycProfile?->status), ['approved', 'verified'], true)
            || ! in_array($user->kycProfile?->applicant_type, ['individual', 'business'], true)
            || $beneficiary->user_id !== $user->id || $wallet->user_id !== $user->id
            || $beneficiary->provider_id !== $account->provider_id || $wallet->provider_id !== $account->provider_id
            || $beneficiary->provider?->code !== 'nium' || $beneficiary->provider?->status !== 'active'
            || ! in_array($beneficiary->status, ['active', 'approved', 'verified'], true)
            || ! in_array($beneficiary->beneficiary_type, ['individual', 'business'], true)
            || preg_match('/^[A-Z][A-Z0-9_]*$/D', (string) $beneficiary->payout_method) !== 1
            || preg_match('/^[A-Z]{2}$/D', (string) $beneficiary->country_code) !== 1
            || preg_match('/^[A-Z]{2}$/D', (string) $beneficiary->destinationCountry()) !== 1
            || preg_match('/^[A-Z]{3}$/D', (string) $beneficiary->currency) !== 1
            || $wallet->currency !== 'USD' || $wallet->external_account_id !== $account->external_account_id
            || ! DynamicAccountEligibility::permitsAuxiliaryObservations($account->compliance_status, $account->odd_status)
            || ! DynamicTransferConfirmationService::permitsRfi($account)
            || $account->reconciliation_status !== 'reconciled'
            || $account->customer_id_verified_at->isFuture() || $account->wallet_id_verified_at->isFuture()) {
            throw new RuntimeException('dynamic_quote_local_eligibility_changed');
        }
        $evidence = $this->registration->successfulRequestEvidence($beneficiary);
        $log = $evidence === null ? null : ApiRequestLog::query()->find($evidence->apiRequestLogId);
        $exchange = $log?->niumExchangeEvidence;
        $base = $this->quoteEnvironment()->origin;
        $path = $this->nium->path((string) config('services.nium.beneficiary_endpoint'),
            ['client' => $this->nium->clientId(), 'customer' => $account->external_customer_id]);
        // Both persisted URLs redact client/customer path identifiers. Do not mistake
        // this event for a complete registered receiving-account/customer attestation.
        $loggedUrl = $base.preg_replace('~/(client|customer)/[^/]+~', '/$1/[REDACTED]', $path);
        if ($evidence?->payoutMethod !== $beneficiary->payout_method || $log === null || $log->created_at->isFuture()
            || $log->created_at->lessThan($account->customer_id_verified_at)
            || $log->client_hash_id !== $this->nium->clientId()
            || $exchange === null || ! $exchange->response_received || $exchange->capture_version !== 1
            || $exchange->request_method !== 'POST' || $exchange->request_url !== $loggedUrl
            || ! is_string($exchange->raw_request_body) || ! is_string($exchange->raw_response_body)
            || hash('sha256', $exchange->raw_request_body) !== $exchange->request_body_sha256
            || hash('sha256', $exchange->raw_response_body) !== $exchange->response_body_sha256) {
            throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        }
        $registeredRequest = ExactProviderJson::decode($exchange->raw_request_body);
        $registeredResponse = ExactProviderJson::decode($exchange->raw_response_body);
        if (($registeredRequest['payoutMethod'] ?? null) !== $beneficiary->payout_method
            || ($registeredRequest['destinationCountry'] ?? null) !== $beneficiary->destinationCountry()
            || ($registeredRequest['beneficiaryCountryCode'] ?? null) !== $beneficiary->country_code
            || ($registeredRequest['destinationCurrency'] ?? null) !== $beneficiary->currency
            || ($registeredResponse['beneficiaryHashId'] ?? $registeredResponse['data']['beneficiaryHashId'] ?? null)
                !== $beneficiary->external_beneficiary_id) {
            throw new RuntimeException('dynamic_quote_registration_evidence_unavailable');
        }

        $binding = ['version' => $withCountries ? 'nium-dynamic-reference-quote-v4' : 'nium-dynamic-reference-quote-v3',
            ...($withCountries ? DynamicReceivingAccountBinding::countries($beneficiary) : []), 'owner' => (string) $user->id,
            'provider_account_id' => $account->id, 'customer' => $account->external_customer_id,
            'wallet' => $wallet->external_account_id, 'balance_id' => $wallet->id,
            'beneficiary_id' => $beneficiary->id, 'destination_currency' => $beneficiary->currency,
            'destination_country' => $beneficiary->destinationCountry(), 'payout_method' => $beneficiary->payout_method,
            'current_receiving_record_sha256' => $withCountries ? DynamicReceivingAccountBinding::fingerprintWithCountries($beneficiary)
                : DynamicReceivingAccountBinding::fingerprint($beneficiary),
            'registration_log_id' => $evidence->apiRequestLogId, 'base_url' => $base, 'client' => $this->nium->clientId(),
            'registration_request_sha256' => $exchange->request_body_sha256,
            'registration_response_sha256' => $exchange->response_body_sha256,
            ...($requirePricing ? ['customer_pricing_sha256' => $this->financial->fingerprint($beneficiary)] : []),
            'customer_verified_at' => $account->customer_id_verified_at->toISOString(),
            'wallet_verified_at' => $account->wallet_id_verified_at->toISOString()];
        $registrationResponse = $registeredResponse['data'] ?? $registeredResponse;
        if ($captureFinancialV2) {
            $capture = $this->registeredAccount->capture($beneficiary, $account, $binding, $budget);
            if (isset($capture->registration()['customer_binding_sha256'])) {
                $binding['beneficiary_customer_binding_sha256'] = $capture->registration()['customer_binding_sha256'];
            }
        } elseif (! array_key_exists('customerHashId', $registrationResponse)) {
            $registered = $this->registeredAccount->inspect($beneficiary, $account, $binding, $refreshCustomerBinding, budget: $budget);
            if (isset($registered['customer_binding_sha256'])) {
                $binding['beneficiary_customer_binding_sha256'] = $registered['customer_binding_sha256'];
            }
        }
        ksort($binding, SORT_STRING);

        return $binding;
    }

    private function quoteEnvironment(?string $origin = null): DynamicPayoutEnvironment
    {
        $environment = DynamicPayoutEnvironment::configured();
        if ($origin !== null) {
            $environment->assertBinding($origin);
        }

        return $environment;
    }

    private function quotePath(?string $origin = null): string
    {
        $environment = $this->quoteEnvironment($origin);
        if (config('nium_dynamic_quotes.quote_contract_enabled', false) !== true
            || ! (bool) config('services.nium.payout_fx_enabled', false)) {
            throw new RuntimeException('dynamic_provider_quote_disabled');
        }
        $client = $this->nium->clientId();
        $path = $this->nium->path((string) config('services.nium.quote_endpoint'), ['client' => $client]);
        $environment->assertQuoteReferenceEndpoint($path, $client);

        return $path;
    }

    private function assertQuoteDestination(string $currency): void
    {
        // The FX quote contract requires distinct currencies. SGD uses the same
        // customer entitlement, pricing and execution evidence as other FX tuples.
        if ($currency === 'USD') {
            throw new RuntimeException('dynamic_same_currency_quote_contract_unverified');
        }
    }

    private function checkAmounts(array $quote): void
    {
        if ($quote['expiresAt'] <= now()->toDateTimeImmutable()) {
            throw new RuntimeException('dynamic_quote_expired');
        }
        foreach (['sourceAmount', 'destinationAmount'] as $field) {
            if (! $quote[$field]->fitsScale(2) || strlen(explode('.', $quote[$field]->value)[0]) > 12) {
                throw new RuntimeException('dynamic_quote_amount_precision_unavailable');
            }
        }
        DynamicReservationLedger::storage(FinalizedUsdPayoutPreparation::plannedDebitForPrincipal($quote['sourceAmount'])->amount->value, true);
    }

    private function assertFunds(Balance $wallet, string $debit): void
    {
        DynamicProviderBalance::normalize($wallet->raw_data['provider_available_balance'] ?? null,
            'dynamic_quote_wallet_balance_unavailable');
        OwnerFirst::users([$wallet->user_id], function () use ($wallet, $debit): void {
            app(DynamicReservationLedger::class)->assertAvailableForReservation($wallet, $debit);
        });
    }

    private function outsideTransaction(): void
    {
        OwnerFirst::outside();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_quote_requires_network_outside_transaction');
        }
    }
}
