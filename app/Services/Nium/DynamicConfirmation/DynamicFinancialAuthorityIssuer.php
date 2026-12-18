<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{DynamicPayoutFinancialSemantics as S, FinancialAuthorizationV2, FinancialAuthorityRequestV2,
    FinancialAuthorityV2Contract as C, FinancialSnapshotV2, PayoutAmountMode, PayoutQuoteContext,
    PayoutRateQuote, VerifiedFinancialAuthorityV2};
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use DateTimeImmutable;

/** Issuance over a trusted source; acquisition belongs to that source, execution admission remains separate. */
final readonly class DynamicFinancialAuthorityIssuer
{
    public const CALCULATION = 'FIXED_USD_FEES_EXACT_QUOTED_RATE_V1';
    public const PROVIDER_AMOUNTS = 'NIUM_PROVIDER_RETURNED_AMOUNTS_V1';
    public const EVIDENCE_KINDS = ['ASSIGNMENT', 'CONFIGURATION', 'COMPLETE_FEES', 'EXACT_CALCULATION',
        'QUOTE', 'ELIGIBILITY', 'WALLET', 'PRECISION', 'EXECUTION_VALIDITY'];

    private DynamicFinancialAuthorityEvidenceSource $source;

    public function __construct(?DynamicFinancialAuthorityEvidenceSource $source = null)
    {
        $this->source = $source ?? new NiumFinancialAuthorityEvidenceSource;
    }

    public function issue(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): VerifiedFinancialAuthorityV2
    {
        return DynamicFinancialEvidenceDiagnostics::stage('authority', fn () => VerifiedFinancialAuthorityV2::issueUsing($this, $request, $at));
    }

    public function issueForCommittedExecution(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at,
        string $intentId): VerifiedFinancialAuthorityV2
    {
        return DynamicFinancialEvidenceDiagnostics::stage('authority',
            fn () => VerifiedFinancialAuthorityV2::issueForCommittedExecutionUsing($this, $request, $at, $intentId));
    }

    /** Select acquisition only, never a runtime evidence override or admission switch. */
    public function usesRealNiumSource(): bool { return $this->source instanceof NiumFinancialAuthorityEvidenceSource; }

    /** Internal factory collaboration; a returned array cannot hydrate an authority. */
    public function evaluate(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): array
    {
        return $this->evaluateEvidence($request, $at);
    }

    /** Only the owned Nium retained source supports independently authenticated execution funds. */
    public function evaluateForCommittedExecution(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at,
        string $intentId): array
    {
        if (! $this->source instanceof NiumFinancialAuthorityEvidenceSource) C::refuse('dynamic_execution_authority_unsupported');
        return $this->evaluateEvidence($request, $at, $intentId);
    }

    private function evaluateEvidence(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at, ?string $intentId = null): array
    {
        if (! in_array($request->scope['payout_rail'], ['LOCAL', 'SWIFT'], true)) C::refuse('dynamic_authority_rail_semantics_unsupported');
        $swift = $request->scope['payout_rail'] === 'SWIFT';
        $e = C::canonical($intentId === null ? $this->source->loadAuthenticated($request, $at)
            : $this->source->loadForCommittedExecution($request, $at, $intentId));
        C::keys($e, ['scope', 'request_sha256', 'context', 'quote', 'currency_scales', 'plan', 'fees',
            'complete_fee_ids', 'calculation', 'references', 'valid_until',
            ...(array_key_exists('fee_absence', $e) ? ['fee_absence'] : [])]);
        // Acquisition completes before issuance; retained revalidation performs no I/O.
        if ($this->usesRealNiumSource()) $at = now()->toDateTimeImmutable();
        $fxOnly = array_key_exists('fee_absence', $e);
        if (C::canonical($e['scope']) !== $request->scope || $e['request_sha256'] !== $request->fingerprint()) {
            C::refuse('dynamic_authority_evidence_scope_mismatch');
        }
        $deadline = C::instant($e['valid_until']);
        if ($deadline <= $at) C::refuse('dynamic_confirmation_evidence_expired');
        if ($swift && ($e['calculation'] !== S::CALCULATION || ! $fxOnly)) C::refuse('dynamic_authority_rail_semantics_unsupported');
        $providerAmounts = $e['calculation'] === ($swift ? S::CALCULATION : self::PROVIDER_AMOUNTS);
        $kinds = array_map(static fn ($kind) => $fxOnly && $kind === 'ASSIGNMENT' ? 'BUSINESS_POLICY'
            : ($providerAmounts && $kind === 'EXACT_CALCULATION' ? 'PROVIDER_AMOUNTS' : $kind), self::EVIDENCE_KINDS);
        $references = $this->references($e['references'], $request, $deadline, $at, $kinds);
        $byKind = array_column($references, null, 'kind');

        C::keys($e['plan'], ['id', 'version', 'assignment_evidence_id', 'configuration_evidence_id']);
        C::text($e['plan']['id']);
        C::text($e['plan']['version']);
        if ($e['plan']['assignment_evidence_id'] !== $byKind[$fxOnly ? 'BUSINESS_POLICY' : 'ASSIGNMENT']['id']) {
            C::refuse('dynamic_fee_customer_applicability_unverified');
        }
        if ($e['plan']['configuration_evidence_id'] !== $byKind['CONFIGURATION']['id']) {
            C::refuse('dynamic_fee_evidence_unavailable');
        }
        if (! $providerAmounts && $e['calculation'] !== self::CALCULATION) C::refuse('dynamic_fee_rule_semantics_unverified');

        $context = $e['context'];
        $quote = $e['quote'];
        if (! $context instanceof PayoutQuoteContext || ! $quote instanceof PayoutRateQuote) {
            C::refuse('dynamic_authority_quote_evidence_unavailable');
        }
        $context->assertUsable((string) $request->scope['owner_id'], $at);
        if ($deadline > $quote->expiresAt || $quote->expiresAt <= $at) C::refuse('dynamic_quote_expired');
        if ($deadline > $context->beneficiary->expiresAt || $deadline > $context->beneficiary->scope->expiresAt) {
            C::refuse('dynamic_financial_validity_unverified');
        }
        if ($byKind['QUOTE']['response_sha256'] !== $quote->responseSha256) {
            C::refuse('dynamic_financial_terms_changed');
        }
        if ($providerAmounts && $byKind['PROVIDER_AMOUNTS']['response_sha256'] !== $quote->responseSha256) {
            C::refuse('dynamic_financial_terms_changed');
        }

        $destination = $request->scope['destination_currency'];
        C::keys($e['currency_scales'], ['USD', $destination]);
        if ($e['currency_scales']['USD'] !== 2) C::refuse('dynamic_authority_currency_precision_unverified');
        $scales = $e['currency_scales'];
        $input = C::money($request->inputAmount,
            $request->mode === PayoutAmountMode::Source ? 'USD' : $destination, $scales, true);
        if ($fxOnly) {
            if (! $providerAmounts || $e['fees'] !== [] || $e['complete_fee_ids'] !== [] || ! is_array($e['fee_absence'])) {
                C::refuse('dynamic_fee_completeness_unverified');
            }
            \App\Domain\Nium\DynamicMultiCurrency\Financial\FxOnlyFeeEvidence::assert($e['fee_absence'], $request->scope,
                ['fingerprint' => $byKind['CONFIGURATION']['response_sha256']]);
            if ($e['fee_absence']['plan_reference'] !== $e['plan']['id']
                || $e['plan']['version'] !== $byKind['CONFIGURATION']['response_sha256']
                || $byKind['COMPLETE_FEES']['response_sha256'] !== $byKind['CONFIGURATION']['response_sha256']
                || $byKind['COMPLETE_FEES']['contract_reference'] !== $e['fee_absence']['clarification']
                || $byKind['BUSINESS_POLICY']['contract_reference'] !== $e['fee_absence']['selection_basis']) {
                C::refuse('dynamic_fee_completeness_unverified');
            }
            $fees = [];
        } else $fees = $this->fees($e['fees'], $e['complete_fee_ids'], $byKind['CONFIGURATION']['id'], $scales);
        $feeTotal = BigDecimal::zero();
        foreach ($fees as $fee) $feeTotal = $feeTotal->plus($fee['amount']);
        $rate = C::decimal($quote->rate->value, true)->value;
        try {
            if ($providerAmounts) {
                // Nium's returned amounts already reflect its precision behavior.
                // Complete fees, precision and execution validity are still
                // independently required. No FX multiplication or division.
                $principal = BigDecimal::of($quote->sourceAmount->value);
                $receive = BigDecimal::of($quote->destinationAmount->value);
                if (($request->mode === PayoutAmountMode::Source && ! $principal->plus($feeTotal)->isEqualTo($input))
                    || ($request->mode === PayoutAmountMode::Destination && ! $receive->isEqualTo($input))) {
                    C::refuse('dynamic_financial_terms_changed');
                }
            } elseif ($request->mode === PayoutAmountMode::Source) {
                $principal = BigDecimal::of($input)->minus($feeTotal);
                if ($principal->isLessThanOrEqualTo(0)) C::refuse('dynamic_authority_amount_invalid');
                $receive = $principal->multipliedBy($rate);
            } else {
                $receive = BigDecimal::of($input);
                $principal = $receive->dividedByExact($rate); // No chosen scale or rounding mode.
            }
        } catch (MathException $exception) {
            C::refuse('dynamic_authority_calculation_not_exact');
        }
        $principal = C::money((string) $principal, 'USD', $scales, true);
        $receive = C::money((string) $receive, $destination, $scales, true);
        $total = C::money((string) BigDecimal::of($principal)->plus($feeTotal), 'USD', $scales, true);
        $providerAmount = $request->mode === PayoutAmountMode::Source ? $principal : $receive;
        // Recorded Transfer Money source/destination fields allow at most two decimals.
        if (! C::decimal($providerAmount)->fitsScale(2)) C::refuse('dynamic_authority_instruction_precision_unsupported');

        $evidence = array_map(static fn (array $r): array => array_intersect_key($r, array_flip([
            'id', 'response_sha256', 'contract_reference', 'observed_at', 'valid_from', 'valid_until'])), $references);
        $terms = ['scope' => $request->scope, 'amount_mode' => $request->mode->value, 'input_amount' => $input,
            'instruction_sha256' => $request->instructionSha256(), 'principal' => $principal,
            'provider_instruction' => ['currency' => $request->mode === PayoutAmountMode::Source ? 'USD' : $destination,
                'amount' => $providerAmount], 'fees' => $fees, 'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0',
            'fx' => ['quote_id' => $quote->id, 'rate' => $rate, 'source_amount' => $principal,
                'destination_amount' => $receive, 'expires_at' => C::utc($quote->expiresAt),
                'evidence_id' => $byKind['QUOTE']['id']],
            'total_usd_debit' => $total, 'recipient_gross' => $receive, 'recipient_net' => $receive,
            'fee_configuration' => ['evidence_id' => $byKind['CONFIGURATION']['id'],
                'fingerprint' => $byKind['CONFIGURATION']['response_sha256']],
            'evidence' => $evidence, 'valid_until' => C::utc($deadline),
            ...($fxOnly ? ['fee_absence' => $e['fee_absence']] : [])];

        if ($swift) {
            unset($terms['recipient_gross'], $terms['recipient_net']);
            $terms = C::canonical([...$terms, ...S::fields($receive)]);
            S::assertTerms($terms, $scales, $at);
            S::assertBindings($terms, $context, $quote, $request, $at);
        } else {
            // Preserve the exact LOCAL candidate structural checks; never promote a Candidate.
            $checked = new FinancialAuthorizationV2($terms, $at);
            $checked->assertBindings($context, $request->scope['balance_id'], $request->instruction, $quote, $at);
            $terms = $checked->snapshot();
            unset($terms['version'], $terms['authorization'], $terms['dispatch']);
        }
        $feeIds = array_column($fees, 'id');
        sort($feeIds, SORT_STRING);
        $document = C::canonical(['version' => VerifiedFinancialAuthorityV2::VERSION, 'authority' => 'VERIFIED',
            'execution' => 'NOT_INTEGRATED', 'fx_requirement' => 'REQUIRED', 'issued_at' => C::utc($at),
            'request_sha256' => $request->fingerprint(), 'context_sha256' => $context->fingerprint(),
            'fee_plan' => $e['plan'], 'complete_fee_ids' => $feeIds, 'calculation' => $e['calculation'],
            'fx_fee_treatment' => 'INCORPORATED_IN_QUOTED_RATE', 'currency_scales' => $scales,
            'evidence_references' => $references, 'terms' => $terms]);
        if ($request->scope['environment'] === 'production') {
            DynamicProductionAdmission::forRequest($request)?->assertDocument($document);
        }
        return $document;
    }

    private function references(mixed $records, FinancialAuthorityRequestV2 $request,
        DateTimeImmutable $deadline, DateTimeImmutable $at, array $kinds): array
    {
        if (! is_array($records) || ! array_is_list($records) || count($records) !== count(self::EVIDENCE_KINDS)) {
            C::refuse('dynamic_authority_evidence_incomplete');
        }
        $ids = $seenKinds = [];
        foreach ($records as &$r) {
            C::keys($r, ['id', 'kind', 'response_sha256', 'contract_reference', 'scope_sha256', 'request_sha256',
                'observed_at', 'valid_from', 'valid_until']);
            C::text($r['id']);
            C::text($r['contract_reference']);
            C::digest($r['response_sha256']);
            if (! is_string($r['kind']) || ! in_array($r['kind'], $kinds, true)
                || isset($ids[$r['id']]) || isset($seenKinds[$r['kind']])) C::refuse('dynamic_authority_evidence_invalid');
            $ids[$r['id']] = $seenKinds[$r['kind']] = true;
            if ($r['scope_sha256'] !== FinancialSnapshotV2::scopeFingerprint($request->scope)
                || $r['request_sha256'] !== $request->fingerprint()) C::refuse('dynamic_authority_evidence_scope_mismatch');
            $from = C::instant($r['valid_from']);
            $until = C::instant($r['valid_until']);
            $observed = C::instant($r['observed_at']);
            if ($observed > $at || $from > $at || $until <= $at || $until <= $from || $deadline > $until) {
                C::refuse('dynamic_confirmation_evidence_expired');
            }
            $r['observed_at'] = C::utc($observed);
            $r['valid_from'] = C::utc($from);
            $r['valid_until'] = C::utc($until);
        }
        unset($r);
        usort($records, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        return $records;
    }

    private function fees(mixed $fees, mixed $completeIds, string $configurationId, array $scales): array
    {
        if (! is_array($fees) || ! array_is_list($fees) || $fees === [] || count($fees) > 100
            || ! is_array($completeIds) || ! array_is_list($completeIds) || $completeIds === []) {
            C::refuse('dynamic_fee_completeness_unverified');
        }
        $ids = [];
        foreach ($fees as &$fee) {
            C::keys($fee, ['id', 'type', 'calculation', 'rule_reference', 'amount', 'currency', 'payer', 'collection', 'evidence_id']);
            foreach (['id', 'rule_reference'] as $key) C::text($fee[$key]);
            if (! in_array($fee['type'], \App\Services\Nium\FeeEvidence\CommonNiumFeePlan::REMITTANCE_FEES, true) || $fee['calculation'] !== 'FIXED') {
                C::refuse('dynamic_fee_rule_semantics_unverified');
            }
            if ($fee['currency'] !== 'USD' || $fee['payer'] !== 'SENDER'
                || $fee['collection'] !== 'USD_WALLET_ADDITIONAL') C::refuse('dynamic_fee_collection_unverified');
            if ($fee['evidence_id'] !== $configurationId) C::refuse('dynamic_fee_evidence_unavailable');
            if (in_array($fee['id'], $ids, true)) C::refuse('dynamic_fee_completeness_unverified');
            $ids[] = $fee['id'];
            $fee['amount'] = C::money($fee['amount'], 'USD', $scales);
        }
        unset($fee);
        foreach ($completeIds as $id) C::text($id);
        sort($ids, SORT_STRING);
        sort($completeIds, SORT_STRING);
        if ($ids !== $completeIds) C::refuse('dynamic_fee_completeness_unverified');
        return $fees;
    }
}
