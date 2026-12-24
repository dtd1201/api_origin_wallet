<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use DateTimeImmutable;

/** Internal contract, never provider evidence or a candidate-to-authority factory. */
final class DynamicPayoutFinancialSemantics
{
    public const VERSION = 'NIUM_SWIFT_SHA_PAYOUT_V1';
    public const CALCULATION = 'NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1';
    public const FEE_PROOF = 'NIUM_FX_ONLY_WALLET_FEES_V2';
    public const DISCLOSURE = 'SWIFT_SHA_NET_UNCERTAIN_V1';
    public const SNAPSHOT = '8c300162f0b71426bbb8ee6f03f05353ffb67ee326f47c07d57e26a751a5a084';
    public const CONTRACT = 'NIUM_OPENAPI_2026_11_23#/components/schemas/Payout/properties/swiftFeeType';
    public const TEXT = 'SWIFT charges are shared (SHA). Intermediary or correspondent banks may deduct charges from this payout. The final amount credited to the recipient is not guaranteed.';

    public static function charge(): array
    {
        return ['effective_type' => 'SHA', 'wire_mode' => 'OMIT_PROVIDER_DEFAULT',
            'contract_reference' => self::CONTRACT, 'snapshot_sha256' => self::SNAPSHOT];
    }

    public static function fields(string $destination): array
    {
        return ['financial_semantics_version' => self::VERSION, 'quoted_destination_amount' => $destination,
            'destination_amount_semantics' => 'INSTRUCTED_PAYOUT', 'recipient_net' => null,
            'net_amount_guarantee' => 'NOT_GUARANTEED', 'intermediary_deductions' => 'UNKNOWN_MAY_REDUCE_PAYOUT',
            'swift_fee' => self::charge(), 'disclosure_version' => self::DISCLOSURE];
    }

    /** Recovery validates at issuance time, not against an expired quote's current time. */
    public static function assertDocument(array $d): void
    {
        if (! is_array($d['terms'] ?? null) || ! is_array($d['terms']['scope'] ?? null)) self::invalid();
        $t = $d['terms'];
        if ($t['scope']['payout_rail'] === 'LOCAL') {
            foreach (array_keys(self::fields('1')) as $key) {
                if ($key !== 'recipient_net' && array_key_exists($key, $t)) self::invalid();
            }
            if (($d['calculation'] ?? null) === self::CALCULATION) self::invalid();
            return;
        }
        if (($d['version'] ?? null) !== VerifiedFinancialAuthorityV2::VERSION
            || ($d['authority'] ?? null) !== 'VERIFIED' || ($d['execution'] ?? null) !== 'NOT_INTEGRATED'
            || ($d['calculation'] ?? null) !== self::CALCULATION || ($d['complete_fee_ids'] ?? null) !== []
            || ($d['fx_requirement'] ?? null) !== 'REQUIRED'
            || ($d['fx_fee_treatment'] ?? null) !== 'INCORPORATED_IN_QUOTED_RATE') self::invalid();
        $c = FinancialAuthorityV2Contract::class;
        $c::keys($d, ['version','authority','execution','fx_requirement','issued_at','request_sha256','context_sha256',
            'fee_plan','complete_fee_ids','calculation','fx_fee_treatment','currency_scales','evidence_references','terms']);
        $c::digest($d['request_sha256']); $c::digest($d['context_sha256']);
        $c::keys($d['fee_plan'], ['id','version','assignment_evidence_id','configuration_evidence_id']);
        if (! is_array($d['currency_scales']) || ! is_array($d['evidence_references']) || ! array_is_list($d['evidence_references'])
            || count($d['evidence_references']) !== 9) self::invalid();
        self::assertTerms($t, $d['currency_scales'], $c::instant($d['issued_at']));
        $kinds = []; $projected = []; $byKind = [];
        foreach ($d['evidence_references'] as $r) {
            $c::keys($r, ['id','kind','response_sha256','contract_reference','scope_sha256','request_sha256','observed_at','valid_from','valid_until']);
            if (! is_string($r['kind']) || ! in_array($r['kind'], ['BUSINESS_POLICY','CONFIGURATION','COMPLETE_FEES',
                'PROVIDER_AMOUNTS','QUOTE','ELIGIBILITY','WALLET','PRECISION','EXECUTION_VALIDITY'], true)
                || isset($kinds[$r['kind']]) || $r['scope_sha256'] !== FinancialSnapshotV2::scopeFingerprint($t['scope'])
                || $r['request_sha256'] !== $d['request_sha256']) self::invalid();
            $kinds[$r['kind']] = true; $byKind[$r['kind']] = $r;
            unset($r['kind'], $r['scope_sha256'], $r['request_sha256']); $projected[] = $r;
        }
        usort($projected, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if ($c::canonical($projected) !== $c::canonical($t['evidence'])
            || $byKind['QUOTE']['response_sha256'] !== $byKind['PROVIDER_AMOUNTS']['response_sha256']
            || $t['fx']['evidence_id'] !== $byKind['QUOTE']['id']
            || $d['fee_plan']['id'] !== $t['fee_absence']['plan_reference']
            || $d['fee_plan']['version'] !== $t['fee_configuration']['fingerprint']
            || $d['fee_plan']['assignment_evidence_id'] !== $byKind['BUSINESS_POLICY']['id']
            || $d['fee_plan']['configuration_evidence_id'] !== $byKind['CONFIGURATION']['id']
            || $t['fee_configuration']['evidence_id'] !== $byKind['CONFIGURATION']['id']
            || $byKind['COMPLETE_FEES']['response_sha256'] !== $t['fee_configuration']['fingerprint']
            || $byKind['COMPLETE_FEES']['contract_reference'] !== $t['fee_absence']['clarification']
            || $byKind['BUSINESS_POLICY']['contract_reference'] !== $t['fee_absence']['selection_basis']) self::invalid();
    }

    public static function assertTerms(array $t, array $scales, DateTimeImmutable $at): void
    {
        $c = FinancialAuthorityV2Contract::class;
        $c::keys($t, ['scope', 'amount_mode', 'input_amount', 'instruction_sha256', 'principal',
            'provider_instruction', 'fees', 'origin_service_fee_usd', 'origin_fx_markup', 'fx', 'total_usd_debit',
            'fee_configuration', 'evidence', 'valid_until', 'fee_absence', ...array_keys(self::fields('1'))]);
        if (! is_array($t['scope']) || ! is_string($t['quoted_destination_amount']) || ! is_array($t['swift_fee'])
            || ! is_array($t['fee_absence'])) self::invalid();
        FinancialSnapshotV2::scopeFingerprint($t['scope']);
        $s = $t['scope']; $destination = $s['destination_currency'];
        if ($s['payout_rail'] !== 'SWIFT' || $destination === 'USD' || $s['source_currency'] !== 'USD'
            || ! in_array($t['amount_mode'], ['SOURCE_AMOUNT', 'DESTINATION_AMOUNT'], true)
            || $t['fees'] !== [] || $t['origin_service_fee_usd'] !== '0' || $t['origin_fx_markup'] !== '0') self::invalid();
        foreach (self::fields($t['quoted_destination_amount']) as $key => $value) {
            if (is_array($value) ? $c::canonical($t[$key]) !== $c::canonical($value) : $t[$key] !== $value) self::invalid();
        }
        $c::keys($scales, ['USD', $destination]);
        if ($scales['USD'] !== 2) self::invalid();
        foreach (['principal' => 'USD', 'total_usd_debit' => 'USD', 'quoted_destination_amount' => $destination,
            'input_amount' => $t['amount_mode'] === 'SOURCE_AMOUNT' ? 'USD' : $destination] as $field => $currency) {
            if ($c::money($t[$field], $currency, $scales, true) !== $t[$field]) self::invalid();
        }
        if ($t['total_usd_debit'] !== $t['principal'] || $t['input_amount'] !==
            ($t['amount_mode'] === 'SOURCE_AMOUNT' ? $t['total_usd_debit'] : $t['quoted_destination_amount'])) self::invalid();
        $c::digest($t['instruction_sha256']);
        $c::keys($t['provider_instruction'], ['currency', 'amount']);
        $selected = $t['amount_mode'] === 'SOURCE_AMOUNT' ? $t['principal'] : $t['quoted_destination_amount'];
        if ($c::canonical($t['provider_instruction']) !== $c::canonical([
                'currency' => $t['amount_mode'] === 'SOURCE_AMOUNT' ? 'USD' : $destination, 'amount' => $selected])) self::invalid();
        if (! $c::decimal($selected)->fitsScale(2)) self::invalid();
        $c::keys($t['fx'], ['quote_id', 'rate', 'source_amount', 'destination_amount', 'expires_at', 'evidence_id']);
        $fx = $t['fx'];
        if (! is_string($fx['quote_id']) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $fx['quote_id']) !== 1
            || $fx['source_amount'] !== $t['principal'] || $fx['destination_amount'] !== $t['quoted_destination_amount']) self::invalid();
        $c::decimal($fx['rate'], true);
        $until = $c::instant($t['valid_until']);
        if ($until <= $at || $until > $c::instant($fx['expires_at'])) self::invalid();
        if (! is_array($t['evidence']) || ! array_is_list($t['evidence']) || count($t['evidence']) !== 9) self::invalid();
        $refs = [];
        foreach ($t['evidence'] as $r) {
            $c::keys($r, ['id', 'response_sha256', 'contract_reference', 'observed_at', 'valid_from', 'valid_until']);
            $c::text($r['id']); $c::text($r['contract_reference']); $c::digest($r['response_sha256']);
            if (isset($refs[$r['id']]) || $c::instant($r['observed_at']) > $at || $c::instant($r['valid_from']) > $at
                || $c::instant($r['valid_until']) < $until || $c::instant($r['valid_until']) <= $c::instant($r['valid_from'])) self::invalid();
            $refs[$r['id']] = $r;
        }
        $c::keys($t['fee_configuration'], ['evidence_id', 'fingerprint']);
        $cfg = $t['fee_configuration']; $c::digest($cfg['fingerprint']);
        if (($refs[$cfg['evidence_id']]['response_sha256'] ?? null) !== $cfg['fingerprint']
            || ! isset($refs[$fx['evidence_id']])) self::invalid();
        FxOnlyFeeEvidence::assert($t['fee_absence'], $s, $cfg);
    }

    public static function assertBindings(array $t, PayoutQuoteContext $context, PayoutRateQuote $quote,
        FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): void
    {
        $context->assertUsable((string) $request->scope['owner_id'], $at);
        $s = $request->scope; $c = $context->corridor;
        if (FinancialAuthorityV2Contract::countryBinding($s) !== FinancialAuthorityV2Contract::canonical($context->countryBinding)) self::invalid();
        foreach (['provider_id' => $context->providerId, 'provider_account_id' => $context->providerAccountId,
            'beneficiary_id' => $context->beneficiaryId, 'owner_id' => $context->beneficiary->scope->ownerUserId] as $key => $value) {
            if ((string) $s[$key] !== $value) self::invalid();
        }
        foreach (['client' => $c->client, 'customer' => $c->customer, 'wallet' => $c->fundingWallet,
            'environment' => $c->environment, 'source_currency' => $c->sourceCurrency,
            'destination_country' => $c->destinationCountry, 'destination_currency' => $c->destinationCurrency,
            'payout_rail' => $c->payoutMethod, 'provider_origin' => $context->providerOrigin,
            'receiving_account_id' => $context->externalBeneficiaryId, 'receiving_account_sha256' => $context->receivingAccountFingerprint] as $key => $value) {
            if ($s[$key] !== $value) self::invalid();
        }
        if ($c->provider !== 'nium' || $c->account !== $c->fundingWallet
            || $t['instruction_sha256'] !== $request->instructionSha256()
            || $quote->contextFingerprint !== $context->fingerprint() || $quote->id !== $t['fx']['quote_id']
            || $quote->request->mode !== $request->mode || $quote->request->customer !== $s['customer']
            || $quote->request->sourceCurrency !== 'USD' || $quote->request->destinationCurrency !== $s['destination_currency']
            || $quote->request->amount->value !== $request->inputAmount || $quote->sourceAmount->value !== $t['principal']
            || $quote->destinationAmount->value !== $t['quoted_destination_amount'] || $quote->rate->value !== $t['fx']['rate']
            || FinancialAuthorityV2Contract::utc($quote->expiresAt) !== $t['fx']['expires_at']) self::invalid();
    }

    public static function destination(array $t): string
    {
        if ($t['scope']['payout_rail'] === 'LOCAL') return $t['recipient_net'];
        if (($t['financial_semantics_version'] ?? null) !== self::VERSION || $t['scope']['payout_rail'] !== 'SWIFT') self::invalid();
        return $t['quoted_destination_amount'];
    }

    /** Shared validation/final-wire JSON: omission of swiftFeeType is deliberate and immutable. */
    public static function swiftPayout(PayoutAmountMode $mode, string $amount, string $quote, ?string $key, array $charge): string
    {
        if (FinancialAuthorityV2Contract::canonical($charge) !== FinancialAuthorityV2Contract::canonical(self::charge())) self::invalid();
        $decimal = FinancialAuthorityV2Contract::decimal($amount, true);
        if (! $decimal->fitsScale(2)) self::invalid();
        $json = json_encode(['sourceCurrency' => 'USD', 'quoteId' => $quote,
            ...($key === null ? [] : ['tradeOrderID' => $key])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return substr($json, 0, -1).',"'.$mode->quoteField().'":'.$decimal->value.'}';
    }

    private static function invalid(): never
    { FinancialAuthorityV2Contract::refuse('dynamic_swift_financial_semantics_unverified'); }
}
