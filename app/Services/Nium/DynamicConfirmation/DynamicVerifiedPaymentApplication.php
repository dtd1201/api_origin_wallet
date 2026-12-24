<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{DynamicPayoutFinancialSemantics as S, FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C, PayoutAmountMode, PayoutInstruction};
use App\Models\{Balance, Beneficiary, NiumDynamicIntent, User, UserProviderAccount};
use App\Services\Nium\{NiumDynamicPayoutQuoteService, NiumProviderAccountStateService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;

/** Application orchestration only. Issuance, consent, execution and accounting remain D43–D46. */
final class DynamicVerifiedPaymentApplication
{
    public const VERSION = 'nium-dynamic-verified-payment-v2';
    public const SWIFT_VERSION = 'nium-dynamic-verified-payment-v3';
    public function __construct(private readonly DynamicFinancialAuthorityIssuer $issuer,
        private readonly DynamicFinancialExecutionV2Service $execution,
        private readonly NiumProviderAccountStateService $accounts, private readonly NiumService $nium,
        private readonly NiumDynamicPayoutQuoteService $quotes) {}

    public function options(User $owner, Beneficiary $payee): array
    {
        $wallet = Balance::query()->where('user_id', $owner->id)->where('provider_id', $payee->provider_id)->where('currency','USD')->sole();
        $account = $this->accounts->assertEligibleForWallet($owner, $wallet);
        $scope = $this->scope($owner, ['provider_account_id' => $account->id, 'balance_id' => $wallet->id, 'beneficiary_id' => $payee->id,
            'destination_country' => $payee->destinationCountry(), 'destination_currency' => $payee->currency, 'payout_rail' => $payee->payout_method]);
        $this->gate($scope);
        // This advertises an input protocol, never fees, currency precision, entitlement or authority.
        return ['contract_version' => $scope['payout_rail'] === 'SWIFT' ? self::SWIFT_VERSION : self::VERSION, 'status' => 'PREPARATION_ONLY', 'confirmable' => false,
            'source_currency' => 'USD', 'provider_account_id' => $scope['provider_account_id'], 'balance_id' => $scope['balance_id'],
            'beneficiary_id' => $scope['beneficiary_id'], ...C::countryBinding($scope), 'destination_country' => $scope['destination_country'],
            'destination_currency' => $scope['destination_currency'], 'payout_rail' => $scope['payout_rail'],
            'supported_amount_modes' => ['SOURCE_AMOUNT','DESTINATION_AMOUNT'], 'input_max_scale' => 8];
    }

    /** Quote references are never archived as executable authorities or accepted by Review/Confirm. */
    public function quoteOnly(User $owner, array $input): array
    {
        OwnerFirst::outside();
        $scope = $this->scope($owner, $input); $this->gate($scope);
        $request = new \App\Domain\Nium\DynamicMultiCurrency\Financial\QuoteOnlyRequest(
            $scope, PayoutAmountMode::from($input['amount_mode']), $input['entered_amount']);
        $admission = DynamicProductionAdmission::forQuoteOnly($request);
        $quote = $this->quotes->acquireQuoteOnly($owner,
            Beneficiary::query()->where('user_id', $owner->id)->findOrFail($scope['beneficiary_id']),
            Balance::query()->where('user_id', $owner->id)->findOrFail($scope['balance_id']),
            $request->mode, $request->inputAmount, $admission);
        if (C::canonical($this->scope($owner, $input)) !== $request->scope) C::refuse('dynamic_financial_terms_changed');
        return ['contract_version' => 'nium-dynamic-quote-only-v1', 'status' => 'QUOTE_ONLY',
            'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED',
            ...array_intersect_key($scope, array_flip(['provider_account_id','balance_id','beneficiary_id','country_binding_version','beneficiary_country','bank_country','source_currency','destination_country','destination_currency','payout_rail'])),
            'amount_mode' => $request->mode->value, 'entered_amount' => $request->inputAmount,
            'source_amount_semantics' => 'REFERENCE_PRINCIPAL_NOT_TOTAL_DEBIT',
            'destination_amount_semantics' => 'REFERENCE_PAYOUT_NOT_RECIPIENT_NET',
            'quote' => $quote, 'principal_usd' => null, 'fees' => null, 'total_usd_debit' => null,
            'instructed_payout' => null, 'recipient_net' => null, 'financial_valid_until' => null,
            'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0',
            'net_amount_guarantee' => 'NOT_GUARANTEED',
            'reason_codes' => ['dynamic_quote_only_not_executable']];
    }

    public function quote(User $owner, array $input, PayoutInstruction $instruction): array
    {
        OwnerFirst::outside();
        $scope = $this->scope($owner, $input); $this->gate($scope);
        $request = new FinancialAuthorityRequestV2($this->scope($owner, $input), PayoutAmountMode::from($input['amount_mode']), $input['entered_amount'], $instruction);
        try { $authority = $this->issuer->issue($request, now()->toDateTimeImmutable()); }
        catch (\RuntimeException $refusal) {
            if ($scope['payout_rail'] === 'SWIFT' || ! $this->issuer->usesRealNiumSource() || $refusal->getMessage() !== 'dynamic_authority_provider_evidence_incomplete') throw $refusal;
            try {
                $reference = $this->quotes->acquireFinancialV2Reference($owner,
                    Beneficiary::query()->where('user_id', $owner->id)->findOrFail($request->scope['beneficiary_id']),
                    Balance::query()->where('user_id', $owner->id)->findOrFail($request->scope['balance_id']),
                    $request->mode, $request->inputAmount, $instruction);
            } catch (\RuntimeException $acquisition) {
                // Missing retained registration cannot become quote/authority
                // evidence. Preserve the existing default-deny public contract.
                if (in_array($acquisition->getMessage(), ['dynamic_quote_registration_evidence_unavailable',
                    'dynamic_registered_account_payload_changed', 'dynamic_registered_account_customer_scope_unavailable',
                    'dynamic_provider_quote_disabled'], true)) throw $refusal;
                throw $acquisition;
            }
            if (C::canonical($this->scope($owner, $input)) !== $request->scope) C::refuse('dynamic_financial_terms_changed');
            $s = $request->scope; $q = $reference['quote'];
            return ['contract_version' => self::VERSION, 'status' => 'QUOTE_REFERENCE_ONLY',
                'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED',
                ...array_intersect_key($s, array_flip(['provider_account_id','balance_id','beneficiary_id','country_binding_version','beneficiary_country','bank_country','source_currency','destination_country','destination_currency','payout_rail'])),
                'amount_mode' => $request->mode->value, 'entered_amount' => $request->inputAmount,
                'instruction' => ['purpose_code' => $instruction->purposeCode, 'source_of_funds' => $instruction->sourceOfFunds, 'comment' => $instruction->comment],
                'quote' => ['id' => $q['id'], 'source_amount' => $q['source_reference_amount'],
                    'destination_amount' => $q['destination_reference_amount'], 'rate' => $q['rate'], 'expires_at' => $q['expires_at']],
                'fees' => null, 'total_usd_debit' => null, 'financial_valid_until' => null,
                'reason_codes' => $reference['reason_codes']];
        }
        $id = $this->execution->review($owner, $request, $authority);
        return $this->project($id, $authority->fingerprint(), $authority->snapshot(), $instruction, false);
    }

    public function review(User $owner, array $input, PayoutInstruction $instruction): array
    {
        OwnerFirst::outside();
        $this->gate($this->scope($owner, $input));
        [$row, $document] = $this->archive($owner, $input, $instruction);
        $request = new FinancialAuthorityRequestV2($this->scope($owner, $input), PayoutAmountMode::from($input['amount_mode']), $input['entered_amount'], $instruction);
        $authority = $this->issuer->issue($request, now()->toDateTimeImmutable());
        $current = $authority->snapshot(); $current['issued_at'] = $document['issued_at'];
        if (C::canonical($current) !== C::canonical($document)) C::refuse('dynamic_financial_terms_changed');
        // Reuse D44 validation and retained trusted evidence checks; no archive hydration.
        $this->execution->review($owner, $request, $authority);
        return $this->project($row->id, $row->fingerprint, $document, $instruction, true);
    }

    public function confirm(User $owner, array $input, PayoutInstruction $instruction): NiumDynamicIntent
    {
        OwnerFirst::outside();
        $attempts = app(DynamicConfirmationAttemptService::class);
        $outcome = $attempts->begin($owner, $input);
        if ($outcome['outcome'] === 'DEFINITIVELY_REJECTED') C::refuse('dynamic_confirmation_permanently_fenced');
        try {
            [$row] = $this->archive($owner, $input, $instruction);
            if (! hash_equals(self::reviewFingerprint($row->id, $row->fingerprint, $row->request_fingerprint), $input['review_fingerprint'])) C::refuse('dynamic_financial_terms_changed');
            // Exact retry retrieves the immutable result even after deadlines or a later source outage.
            $existing = NiumDynamicIntent::query()->where('user_id', $owner->id)->where('reference_sha256', hash('sha256', $input['client_reference']))->first();
            if ($existing !== null) {
                if ((int) $existing->execution_contract_version !== 2 || $existing->financial_authority_id !== $row->id) C::refuse('dynamic_confirmation_idempotency_conflict');
                return $this->execution->confirm($owner, $existing->financial_consent_id, $row->fingerprint, $input['client_reference']);
            }
            $this->gate($this->scope($owner, $input));
            // D44 independently reloads local scope and current trusted evidence under OwnerFirst.
            // Consent and confirmation retain their existing independent durable/idempotent boundaries.
            $consent = $this->execution->consent($owner, $row->id, $row->fingerprint, $input['client_reference']);
            return $this->execution->confirm($owner, $consent, $row->fingerprint, $input['client_reference']);
        } catch (\Throwable $failure) {
            try { $attempts->rejectAfterRollback($owner, $input, $failure); }
            catch (\Throwable) { /* Unknown outcome/closure failure keeps GET-only recovery. */ }
            throw $failure;
        }
    }

    private function archive(User $owner, array $input, PayoutInstruction $instruction): array
    {
        $row = DB::table('nium_dynamic_verified_authorities')->where('user_id', $owner->id)->where('id', $input['authority_id'])->first();
        abort_if($row === null, 404);
        if (! hash_equals($row->fingerprint, $input['authority_fingerprint'])) C::refuse('dynamic_financial_terms_changed');
        $saved = json_decode($row->request, true, 512, JSON_THROW_ON_ERROR);
        foreach (['provider_account_id','balance_id','beneficiary_id','destination_country','destination_currency','payout_rail'] as $key)
            if ((string) $input[$key] !== (string) $saved['scope'][$key]) C::refuse('dynamic_financial_terms_changed');
        if ($input['amount_mode'] !== $saved['amount_mode'] || C::decimal($input['entered_amount'], true)->value !== $saved['input_amount']
            || C::canonical($instruction->snapshot()) !== C::canonical($saved['remittance'])) C::refuse('dynamic_financial_terms_changed');
        return [$row, json_decode($row->document, true, 512, JSON_THROW_ON_ERROR)];
    }

    private function scope(User $owner, array $input): array
    {
        $payee = Beneficiary::query()->where('user_id', $owner->id)->findOrFail($input['beneficiary_id']);
        $wallet = Balance::query()->where('user_id', $owner->id)->where('provider_id', $payee->provider_id)->where('currency','USD')->findOrFail($input['balance_id']);
        $account = UserProviderAccount::query()->where('user_id', $owner->id)->where('provider_id', $payee->provider_id)->findOrFail($input['provider_account_id']);
        if ((int) $this->accounts->assertEligibleForWallet($owner, $wallet)->id !== (int) $account->id
            || $payee->provider?->code !== 'nium' || $payee->provider?->status !== 'active'
            || ! in_array($payee->status, ['active','approved','verified'], true)
            || ! in_array($payee->payout_method, ['LOCAL', 'SWIFT'], true) || $payee->currency === 'USD'
            || ! DynamicReceivingAccountBinding::matchesTuple($payee, ['destination_country' => $input['destination_country'],
                'destination_currency' => $input['destination_currency'], 'payout_method' => $input['payout_rail']])) C::refuse('dynamic_financial_terms_changed');
        $env = DynamicPayoutEnvironment::configured();
        return ['owner_id' => (int) $owner->id, 'provider_id' => (int) $payee->provider_id, 'provider_account_id' => (int) $account->id,
            'balance_id' => (int) $wallet->id, 'beneficiary_id' => (int) $payee->id, 'provider_origin' => $env->origin,
            'environment' => $env->identity, 'client' => $this->nium->clientId(), 'customer' => $account->external_customer_id,
            'wallet' => $wallet->external_account_id, 'receiving_account_id' => $payee->external_beneficiary_id,
            ...DynamicReceivingAccountBinding::countries($payee),
            'receiving_account_sha256' => DynamicReceivingAccountBinding::fingerprintWithCountries($payee), 'source_currency' => 'USD',
            'destination_country' => $payee->destinationCountry(), 'destination_currency' => $payee->currency, 'payout_rail' => $payee->payout_method];
    }

    /** Narrow operator preparation adapter; same owned scope as customer requests. */
    public function admissionScope(User $owner, array $input): array { return $this->scope($owner, $input); }

    private function gate(array $scope): void
    {
        DynamicPayoutGate::assertDispatchEnabled(preparationScope: $scope);
    }

    public static function reviewFingerprint(string $id, string $fingerprint, string $requestFingerprint): string
    { return C::hash(['authority_id' => $id, 'authority_fingerprint' => $fingerprint, 'request_fingerprint' => $requestFingerprint]); }

    private function project(string $id, string $fingerprint, array $d, PayoutInstruction $instruction, bool $reviewed): array
    {
        S::assertDocument($d);
        $t = $d['terms']; $s = $t['scope']; $swift = $s['payout_rail'] === 'SWIFT';
        return ['contract_version' => $swift ? self::SWIFT_VERSION : self::VERSION, 'status' => $reviewed ? 'REVIEWED' : 'VERIFIED', 'financial_authority' => 'VERIFIED',
            'confirmable' => $reviewed, 'dispatch' => 'AUTOMATIC_AFTER_CONFIRMATION', 'authority_id' => $id, 'authority_fingerprint' => $fingerprint,
            'review_fingerprint' => $reviewed ? self::reviewFingerprint($id, $fingerprint, $d['request_sha256']) : null,
            ...array_intersect_key($s, array_flip(['provider_account_id','balance_id','beneficiary_id','country_binding_version','beneficiary_country','bank_country','source_currency','destination_country','destination_currency','payout_rail'])),
            'currency_scales' => $d['currency_scales'], 'amount_mode' => $t['amount_mode'], 'entered_amount' => $t['input_amount'],
            'instruction' => ['purpose_code' => $instruction->purposeCode, 'source_of_funds' => $instruction->sourceOfFunds, 'comment' => $instruction->comment],
            'instruction_fingerprint' => $t['instruction_sha256'], 'fx_requirement' => 'REQUIRED', 'financial_valid_until' => $t['valid_until'],
            'financial_values' => ['status' => 'VERIFIED', ...array_intersect_key($t, array_flip(['principal','total_usd_debit','recipient_gross','recipient_net','origin_service_fee_usd','origin_fx_markup'])),
                ...($swift ? S::fields($t['quoted_destination_amount']) : []),
                ...(! isset($t['fee_absence']) ? [] : ['fee_absence' => array_intersect_key($t['fee_absence'],
                    array_flip(['version','configuration_sha256','clarification', ...($swift ? ['fee_scope','swift_fee'] : [])]))]),
                'provider_instruction' => $t['provider_instruction'], 'fees' => array_map(static fn ($f) => array_intersect_key($f, array_flip(['id','type','amount','currency','payer','collection'])), $t['fees']),
                'fx' => array_intersect_key($t['fx'], array_flip(['quote_id','rate','source_amount','destination_amount','expires_at']))], 'reason_codes' => []];
    }
}
