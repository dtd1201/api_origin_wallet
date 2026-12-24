<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\{CorridorIdentity, EvidenceState};
use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C,
    DynamicPayoutFinancialSemantics as S, FinancialSnapshotV2, PayoutQuoteContext, PayoutRateQuote};
use App\Domain\Nium\DynamicMultiCurrency\Options\{BeneficiarySnapshot, CustomerAccountScope};
use App\Domain\Nium\DynamicMultiCurrency\Registry\RevocationStatus;
use App\Models\{Balance, Beneficiary, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation,
    NiumDynamicPayoutQuote, User, UserProviderAccount};
use App\Services\Nium\{NiumDynamicFeeEvidenceService, NiumDynamicPayoutQuoteService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Authenticated acquisition outside locks; short-lived server evidence only inside financial transactions. */
final class NiumFinancialAuthorityEvidenceSource implements DynamicFinancialAuthorityEvidenceSource
{
    public function loadAuthenticated(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): array
    {
        return DynamicFinancialEvidenceDiagnostics::stage('retained', fn () => $this->load($request, $at));
    }

    /** No acquisition or mutation: only a still-unsent committed intent under its owner root. */
    public function loadForCommittedExecution(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at, string $intentId): array
    {
        OwnerFirst::current([$request->scope['owner_id']]);
        if (DB::transactionLevel() < 1) C::refuse('dynamic_v2_owner_transaction_required');
        $i = NiumDynamicIntent::query()->useWritePdo()->where('user_id', $request->scope['owner_id'])->findOrFail($intentId);
        $o = NiumDynamicPayoutOutbox::query()->useWritePdo()->findOrFail($i->financial_outbox_id);
        $r = NiumDynamicReservation::query()->useWritePdo()->findOrFail($i->financial_reservation_id);
        if ((int) $i->execution_contract_version !== 2 || $o->intent_id !== $i->id || $r->intent_id !== $i->id
            || $o->reservation_id !== $r->id || $r->state !== 'held'
            || ! in_array($o->state, ['held', 'eligible', 'claimed'], true) || $o->attempts !== 0
            || $o->submission_started_at !== null || $o->provider_reference !== null || $o->exception_code !== null
            || ($i->confirmed_terms['financial_authority']['request_sha256'] ?? null) !== $request->fingerprint()
            || C::canonical($i->confirmed_terms['financial_authority']['terms']['scope'] ?? []) !== $request->scope) {
            C::refuse('dynamic_execution_authority_requires_unsent_intent');
        }
        DynamicFinancialExecutionV2Contract::reservationDebit($i);
        return DynamicFinancialEvidenceDiagnostics::stage('retained', fn () => $this->load($request, $at, true));
    }

    private function load(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at, bool $committedExecution = false): array
    {
        if (! \Illuminate\Container\Container::getInstance()->bound('config')) C::refuse('dynamic_authority_provider_evidence_incomplete');
        $s = $request->scope;
        $env = DynamicPayoutEnvironment::configured();
        $env->assertBinding($s['provider_origin'], $s['environment']);
        $admission = DynamicProductionAdmission::forRequest($request);
        if (! in_array($s['payout_rail'], ['LOCAL', 'SWIFT'], true) || $s['destination_currency'] === 'USD'
            || app(NiumService::class)->clientId() !== $s['client']) C::refuse('dynamic_financial_terms_changed');
        if (config('nium_dynamic_quotes.quote_contract_enabled', false) !== true
            || ! config('services.nium.payout_fx_enabled', false)) C::refuse('dynamic_provider_quote_disabled');
        $user = User::query()->findOrFail($s['owner_id']);
        $beneficiary = Beneficiary::query()->where('user_id', $user->id)->findOrFail($s['beneficiary_id']);
        $wallet = Balance::query()->where('user_id', $user->id)->findOrFail($s['balance_id']);
        $account = UserProviderAccount::query()->where('user_id', $user->id)->findOrFail($s['provider_account_id']);
        if ((int) $account->provider_id !== $s['provider_id'] || (int) $wallet->provider_id !== $s['provider_id']
            || (int) $beneficiary->provider_id !== $s['provider_id'] || $wallet->currency !== 'USD'
            || $wallet->external_account_id !== $s['wallet'] || $account->external_customer_id !== $s['customer']
            || $beneficiary->external_beneficiary_id !== $s['receiving_account_id']
            || DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $s) !== $s['receiving_account_sha256']
            || DynamicReceivingAccountBinding::matchesCountries($beneficiary, $s) === false || $beneficiary->currency !== $s['destination_currency']
            || $beneficiary->payout_method !== $s['payout_rail']) C::refuse('dynamic_financial_terms_changed');
        $key = 'nium:dynamic:exact-remittance-evidence:retained-details:v3:'.($s['payout_rail'] === 'SWIFT' ? 'nium:dynamic:'.S::VERSION.':'.S::SNAPSHOT.':' : 'nium:dynamic:fx-only-authority-evidence:v1:').($admission === null ? '' : $admission->evidenceKey().':').$request->fingerprint();
        $key = 'nium:dynamic:retained:v4:'.hash('sha256', $key);
        $e = self::cache(fn () => Cache::get($key));
        if (! is_array($e)) {
            DynamicFinancialEvidenceDiagnostics::event('retained', 'cache_miss');
            // Never acquire inside D44 retryable owner transactions or dispatch validation.
            if ($admission?->authorization() !== null) C::refuse('dynamic_live_admission_fresh_preparation_required');
            OwnerFirst::outside();
            $e = $this->acquire($request, $user, $beneficiary, $wallet, $account, $admission);
            // First acquisition wins for this exact request; concurrent preparation cannot replace it.
            if (! self::cache(fn () => Cache::add($key, $e, C::instant($e['valid_until'])))) {
                $e = self::cache(fn () => Cache::get($key));
                if (! is_array($e)) C::refuse('dynamic_authority_provider_evidence_incomplete');
            }
        }
        $admission?->assertCurrent();
        if ($admission !== null && ($expiry = $admission->expiry()) !== null && C::instant($e['valid_until']) > $expiry) C::refuse('dynamic_financial_terms_changed');
        try {
            $observations = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($e['observations_sealed'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) { C::refuse('dynamic_acquisition_evidence_integrity_failure'); }
        $binding = $e['acquisition_binding'];
        if (! is_array($observations) || ($observations['version'] ?? null) !== 1
            || ($observations['request_sha256'] ?? null) !== $request->fingerprint()
            || ($observations['valid_until'] ?? null) !== $e['valid_until']
            || ($observations['binding_sha256'] ?? null) !== C::hash($binding)
            || ($observations['credential_sha256'] ?? null) !== self::credentialScope()) C::refuse('dynamic_financial_terms_changed');
        DynamicFinancialEvidenceDiagnostics::deadline('retained', C::instant($e['valid_until']));
        foreach (['provider_origin' => 'base_url', 'client' => 'client', 'customer' => 'customer', 'wallet' => 'wallet',
            'provider_account_id' => 'provider_account_id', 'balance_id' => 'balance_id', 'beneficiary_id' => 'beneficiary_id',
            'destination_country' => 'destination_country', 'destination_currency' => 'destination_currency', 'payout_rail' => 'payout_method',
            'receiving_account_sha256' => 'current_receiving_record_sha256'] as $scopeKey => $bindingKey) {
            if (($binding[$bindingKey] ?? null) !== $s[$scopeKey]) C::refuse('dynamic_financial_terms_changed');
        }
        if (C::countryBinding($binding) !== C::countryBinding($s)) C::refuse('dynamic_financial_terms_changed');
        app(DynamicPayoutEligibility::class)->assertLocalScope($binding, $user, $beneficiary);
        $retainedDetails = $observations['details'] ?? null;
        if (isset($binding['beneficiary_customer_binding_sha256']) && ! is_array($retainedDetails)) C::refuse('dynamic_beneficiary_evidence_missing');
        $registration = app(DynamicRegisteredAccountEvidence::class)->inspect($beneficiary, $account, $binding, retainedDetails: $retainedDetails);
        if (! $registration['payload_matches'] || ! $registration['customer_scope_confirmed']) C::refuse('dynamic_financial_terms_changed');
        $corridor = $e['context']->corridor;
        if ($corridor->legalEntity !== $registration['legal_entity']
            || $corridor->customerType !== strtoupper((string) $user->kycProfile?->applicant_type)
            || $corridor->beneficiaryType !== strtoupper((string) $beneficiary->beneficiary_type)) C::refuse('dynamic_financial_terms_changed');
        $fee = app(NiumDynamicFeeEvidenceService::class)->retainedObservation($user, $beneficiary, $binding, $observations['fee'] ?? null);
        $options = app(DynamicPayoutEligibility::class)->retainedOptionsObservation($binding, $user, $beneficiary, $observations['options'] ?? null);
        if (($fee['response_sha256'] ?? null) !== $e['fee_absence']['configuration_sha256']
            || ($fee['scope_sha256'] ?? null) !== hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR))
            || $options === null || $options['payout_schema_sha256'] !== $e['schema_sha256']
            || $options['customer_corridors_sha256'] !== $e['corridors_sha256']) C::refuse('dynamic_financial_terms_changed');
        if (! is_array($e['validation_receipt'] ?? null) || ! is_string($e['execution_contract'] ?? null)) {
            C::refuse('dynamic_instruction_validation_binding_changed');
        }
        $at = now()->toDateTimeImmutable(); // Acquisition may have completed after the caller's instant.
        $q = $e['quote'];
        $resolution = DynamicSourceAmountExecutionContract::check($options['schema_observation'],
            $s['destination_currency'], $request->mode, self::amounts($q));
        if ($resolution !== $e['execution_contract']) C::refuse('dynamic_financial_terms_changed');
        DynamicPayoutInstructionValidation::assertRetained($e['validation_receipt'], $request, $q, $at);
        if (C::instant($e['valid_until']) > C::instant($e['validation_receipt']['expires_at'])) {
            C::refuse('dynamic_financial_terms_changed');
        }
        if (! is_array($observations['wallet'] ?? null)) C::refuse('dynamic_authority_provider_evidence_incomplete');
        if (! $committedExecution && DB::transactionLevel() === 0 && ! DB::connection()->getPdo()->inTransaction()) {
            // Reusing immutable quote/fee evidence must not reuse pre-wire capacity.
            // Refresh only outside financial transactions; later locked checks use
            // this independently authenticated current P and the exact final D.
            try { app(DynamicPayoutWalletSnapshot::class)->current($user, $wallet, $account); }
            catch (\RuntimeException) {
                app(DynamicPayoutWalletSnapshot::class)->refresh($user, $wallet);
                $wallet->refresh();
            }
        }
        if ($committedExecution) {
            // Original sealed observation remains immutable provenance, never current funds authority.
            app(DynamicPayoutWalletSnapshot::class)->forCommittedExecution($user, $wallet, $account, $observations['wallet']);
        } else {
            app(DynamicPayoutWalletSnapshot::class)->retained($user, $wallet, $account, $observations['wallet']);
        }
        $references = array_column($e['references'], null, 'kind');
        if (($observations['wallet']['response_sha256'] ?? null)
            !== $references['WALLET']['response_sha256']) C::refuse('dynamic_financial_terms_changed');
        if (($references['ELIGIBILITY']['response_sha256'] ?? null) !== self::eligibilityHash(
            $request, $q, $options, $registration, $e['validation_receipt'], $resolution)) {
            C::refuse('dynamic_financial_terms_changed');
        }
        unset($e['acquisition_binding'], $e['schema_sha256'], $e['corridors_sha256'],
            $e['validation_receipt'], $e['execution_contract'], $e['observations_sealed']);
        return $e;
    }

    private static function amounts(PayoutRateQuote $q): array
    {
        return ['quoted_principal' => ['currency' => 'USD', 'amount' => $q->sourceAmount->value],
            'quoted_destination_amount' => ['currency' => $q->request->destinationCurrency, 'amount' => $q->destinationAmount->value]];
    }

    private static function eligibilityHash(FinancialAuthorityRequestV2 $r, PayoutRateQuote $q, array $options,
        array $registration, array $receipt, string $resolution): string
    {
        return C::hash(['contract' => $resolution, 'request' => $r->fingerprint(), 'quote' => $q->responseSha256,
            'schema' => $options['payout_schema_sha256'], 'corridors' => $options['customer_corridors_sha256'],
            ...(isset($r->scope['country_binding_version']) ? ['client_catalogue' => $options['client_catalogue_sha256']] : []),
            'registration' => $registration, 'validation' => $receipt,
            ...($r->scope['payout_rail'] === 'SWIFT' ? ['charge' => S::charge(), 'disclosure' => S::DISCLOSURE] : [])]);
    }

    private function acquire(FinancialAuthorityRequestV2 $r, User $user, Beneficiary $beneficiary,
        Balance $wallet, UserProviderAccount $account, ?DynamicProductionAdmission $admission): array
    {
        OwnerFirst::outside();
        $budget = DynamicAcquisitionBudget::start(fn () => $admission?->assertCurrent());
        $a = app(NiumDynamicPayoutQuoteService::class)->acquireFinancialV2Reference($user, $beneficiary, $wallet,
            $r->mode, $r->inputAmount, $r->instruction, requireFxOnly: true, admission: $admission, budget: $budget);
        $b = $a['binding'];
        $capture = $a['beneficiary_observation'];
        $credential = $capture->credentialFingerprint();
        $details = $a['beneficiary_observation']->details();
        $registration = $a['beneficiary_observation']->registration();
        if (! $registration['payload_matches'] || ! $registration['customer_scope_confirmed']) C::refuse('dynamic_financial_terms_changed');
        if (! is_string($a['registration']['legal_entity']) || preg_match('/^[A-Z]{2}$/D', $a['registration']['legal_entity']) !== 1) {
            C::refuse('dynamic_quote_registration_evidence_unavailable');
        }
        $deadline = min(C::instant($a['quote']['expires_at']), DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::ReferenceQuote, C::instant($a['observed_at'])),
            DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::Fees, C::instant($a['fee_observation']['observed_at'])));
        if ($details !== null) $deadline = min($deadline, C::instant($details['expires_at']));
        if ($admission !== null && ($expiry = $admission->expiry()) !== null) $deadline = min($deadline, $expiry);
        $budget = $budget->boundedBy($deadline);
        DynamicFinancialEvidenceDiagnostics::deadline('options', $deadline);
        $options = DynamicFinancialEvidenceDiagnostics::stage('options',
            fn () => $capture->withinCredentialScope(fn () => app(DynamicPayoutEligibility::class)->options($user, $beneficiary, $b,
                $a['registration']['legal_entity'], evidenceDeadline: $deadline, budget: $budget)));
        $deadline = min($deadline, C::instant($options['expires_at']));
        $budget = $budget->boundedBy($deadline);
        DynamicFinancialEvidenceDiagnostics::deadline('validation', $deadline);
        $q = $a['quote'];
        $admission?->assertTotal($q['source_reference_amount']);
        $resolution = DynamicFinancialEvidenceDiagnostics::stage('amount_contract', fn () => DynamicSourceAmountExecutionContract::check($options['schema_observation'], $beneficiary->currency, $r->mode,
            ['quoted_principal' => ['currency' => 'USD', 'amount' => $q['source_reference_amount']],
             'quoted_destination_amount' => ['currency' => $beneficiary->currency, 'amount' => $q['destination_reference_amount']]]));
        // Existing non-settling validator accepts an internally constructed quote model.
        // It is not persisted, promoted from customer data, or dispatched as a payout.
        $model = new NiumDynamicPayoutQuote;
        $model->forceFill(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $user->id,
            'provider_id' => $account->provider_id, 'provider_account_id' => $account->id,
            'beneficiary_id' => $beneficiary->id, 'balance_id' => $wallet->id, 'quote_id' => $q['id'],
            'binding' => [...$b, 'amount_mode' => $r->mode->value], 'expires_at' => $q['expires_at']]);
        $validation = DynamicFinancialEvidenceDiagnostics::stage('validation', fn () => $capture->withinCredentialScope(fn () => app(DynamicPayoutInstructionValidation::class)->validate($user, $beneficiary, $model, $r->instruction,
            ['quoted_principal' => ['currency' => 'USD', 'amount' => $q['source_reference_amount']],
             'quoted_destination_amount' => ['currency' => $beneficiary->currency, 'amount' => $q['destination_reference_amount']]], budget: $budget)));
        $deadline = min($deadline, C::instant($validation['expires_at']));
        $budget = $budget->boundedBy($deadline);
        DynamicFinancialEvidenceDiagnostics::deadline('wallet', $deadline);
        $walletEvidence = DynamicFinancialEvidenceDiagnostics::stage('wallet', fn () => $capture->withinCredentialScope(
            fn () => app(DynamicPayoutWalletSnapshot::class)->refresh($user, $wallet, budget: $budget)));
        $budget->check();
        $wallet->refresh();
        $from = now()->toDateTimeImmutable();
        $until = min(C::instant($q['expires_at']), C::instant($options['expires_at']), C::instant($validation['expires_at']),
            C::instant($walletEvidence['expires_at']), DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::ReferenceQuote, C::instant($a['observed_at'])),
            DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::Fees, C::instant($a['fee_observation']['observed_at'])));
        if ($details !== null) $until = min($until, C::instant($details['expires_at']));
        if ($admission !== null && ($expiry = $admission->expiry()) !== null) $until = min($until, $expiry);
        if ($until <= $from) C::refuse('dynamic_confirmation_evidence_expired');
        DynamicFinancialEvidenceDiagnostics::deadline('retained', $until);
        if (self::credentialScope() !== $credential) C::refuse('dynamic_financial_terms_changed');
        $s = $r->scope;
        $c = new CorridorIdentity('nium', $s['environment'], $s['client'], $a['registration']['legal_entity'],
            $s['customer'], $s['wallet'], $s['wallet'], 'USD', $s['destination_country'], $s['destination_currency'], $s['payout_rail'],
            strtoupper($user->kycProfile->applicant_type), strtoupper($beneficiary->beneficiary_type),
            'NIUM_SUPPORT_1199310', $options['payout_schema_sha256']);
        // Expiry below is our revalidation deadline, not a provider guarantee that fees are locked.
        $owner = new CustomerAccountScope((string) $user->id, 'nium', $c->environment, $c->client, $c->legalEntity,
            $c->customer, $c->account, $c->customerType, $c->profileVersion, ['USD' => $c->fundingWallet],
            EvidenceState::Verified, $from, $until, RevocationStatus::NotRevoked);
        $payee = new BeneficiarySnapshot($owner, $c->destinationCountry, $c->destinationCurrency, $c->payoutMethod, $c->beneficiaryType,
            EvidenceState::Verified, true, $details === null ? $from : C::instant($details['observed_at']),
            $details === null ? $until : C::instant($details['expires_at']), RevocationStatus::NotRevoked);
        $context = new PayoutQuoteContext($c, $payee, (string) $account->provider_id, (string) $account->id,
            (string) $beneficiary->id, $s['receiving_account_id'], $s['receiving_account_sha256'], $s['provider_origin'], C::countryBinding($s));
        $quote = PayoutRateQuote::fromJson($a['quote_body'], $a['quote_request'], $context);
        DynamicPayoutInstructionValidation::assertRetained($validation, $r, $quote, $from);
        $plan = $a['fee_observation']['common_plan']; $proof = $plan['zero_fee_provenance'];
        $hashes = ['BUSINESS_POLICY' => C::hash(['policy' => $proof['selection_basis']]),
            'CONFIGURATION' => $proof['configuration_sha256'], 'COMPLETE_FEES' => $proof['configuration_sha256'],
            'PROVIDER_AMOUNTS' => $quote->responseSha256, 'QUOTE' => $quote->responseSha256,
            'ELIGIBILITY' => self::eligibilityHash($r, $quote, $options, $registration, $validation, $resolution),
            'WALLET' => $walletEvidence['response_sha256'], 'PRECISION' => $options['payout_schema_sha256'],
            'EXECUTION_VALIDITY' => C::hash(['quote' => $quote->responseSha256, 'local_revalidation_deadline' => C::utc($until),
                'beneficiary_details' => $details === null ? null : DynamicBeneficiaryDetailsEvidence::observation($details)])];
        $observationTimes = ['CONFIGURATION' => $a['fee_observation']['observed_at'],
            'COMPLETE_FEES' => $a['fee_observation']['observed_at'], 'QUOTE' => $a['received_at'],
            'PROVIDER_AMOUNTS' => $a['received_at'], 'ELIGIBILITY' => $validation['observed_at'],
            'PRECISION' => $options['observed_at'], 'WALLET' => $walletEvidence['observed_at']];
        $refs = [];
        foreach ($hashes as $kind => $hash) $refs[] = ['id' => 'nium-'.$kind.'-'.$hash, 'kind' => $kind,
            'response_sha256' => $hash, 'contract_reference' => match ($kind) {
                'BUSINESS_POLICY' => $proof['selection_basis'], 'COMPLETE_FEES' => $proof['clarification'],
                'EXECUTION_VALIDITY' => 'LOCAL_REVALIDATION_DEADLINE_NOT_PROVIDER_FEE_LOCK',
                default => 'NIUM_AUTHENTICATED_V1_V2/'.$kind},
            'scope_sha256' => FinancialSnapshotV2::scopeFingerprint($s), 'request_sha256' => $r->fingerprint(),
            'observed_at' => C::utc(C::instant($observationTimes[$kind] ?? C::utc($from))), 'valid_from' => C::utc($from), 'valid_until' => C::utc($until)];
        return ['scope' => $s, 'request_sha256' => $r->fingerprint(), 'context' => $context, 'quote' => $quote,
            'currency_scales' => $options['currency_scales'], 'plan' => ['id' => $plan['plan_reference'],
                'version' => $proof['configuration_sha256'], 'assignment_evidence_id' => 'nium-BUSINESS_POLICY-'.$hashes['BUSINESS_POLICY'],
                'configuration_evidence_id' => 'nium-CONFIGURATION-'.$hashes['CONFIGURATION']],
            'fees' => [], 'complete_fee_ids' => [], 'fee_absence' => $proof,
            'calculation' => $s['payout_rail'] === 'SWIFT' ? S::CALCULATION : DynamicFinancialAuthorityIssuer::PROVIDER_AMOUNTS, 'references' => $refs,
            'valid_until' => C::utc($until), 'acquisition_binding' => $b,
            'observations_sealed' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                'version' => 1, 'request_sha256' => $r->fingerprint(), 'binding_sha256' => C::hash($b), 'valid_until' => C::utc($until),
                'credential_sha256' => $credential, 'details' => $details,
                'fee' => array_intersect_key($a['fee_observation'], array_flip([
                    'response_sha256', 'reason_codes', 'scope_sha256', 'observed_at', 'received_at', 'valid_until'])),
                'options' => $options, 'wallet' => $walletEvidence,
            ], JSON_THROW_ON_ERROR)),
            'validation_receipt' => $validation, 'execution_contract' => $resolution,
            'schema_sha256' => $options['payout_schema_sha256'], 'corridors_sha256' => $options['customer_corridors_sha256']];
    }

    private static function cache(\Closure $operation): mixed
    {
        try { return $operation(); }
        catch (\Throwable $failure) {
            DynamicFinancialEvidenceDiagnostics::event('retained', 'cache_persistence_failure');
            throw $failure;
        }
    }

    private static function credentialScope(): string
    {
        return DynamicFinancialV2BeneficiaryObservation::credentialScope();
    }
}
