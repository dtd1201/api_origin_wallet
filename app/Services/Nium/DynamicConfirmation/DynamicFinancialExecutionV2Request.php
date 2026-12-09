<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{Decimal, DynamicPayoutFinancialSemantics as S, FinancialAuthorityV2Contract as C, PayoutAmountMode, PayoutInstruction};
use App\Models\NiumDynamicIntent;

/** Exact evidenced remittance wire vocabulary. No pricing, authority issuance or settlement. */
final class DynamicFinancialExecutionV2Request
{
    public static function scope(NiumDynamicIntent $intent): array
    {
        $d = $intent->confirmed_terms;
        if ((int) $intent->execution_contract_version !== 2 || ($d['version'] ?? null) !== DynamicFinancialExecutionV2Contract::VERSION
            || C::hash($d) !== $intent->terms_fingerprint
            || ($d['financial_authority']['authority'] ?? null) !== 'VERIFIED'
            || ($d['authority_fingerprint'] ?? null) !== C::hash($d['financial_authority'])) {
            C::refuse('dynamic_v2_execution_contract_invalid');
        }
        S::assertDocument($d['financial_authority']);
        $s = $d['financial_authority']['terms']['scope'];
        if ($s['owner_id'] !== (int) $intent->user_id || $s['provider_id'] !== (int) $intent->provider_id
            || $s['provider_account_id'] !== (int) $intent->provider_account_id || $s['balance_id'] !== (int) $intent->balance_id
            || $s['beneficiary_id'] !== (int) $intent->beneficiary_id || $s['wallet'] !== $intent->source_wallet
            || $s['customer'] !== $intent->customer || $s['source_currency'] !== 'USD'
            || $intent->source_currency !== 'USD' || $s['destination_currency'] !== $intent->destination_currency
            || $s['destination_currency'] === 'USD' || ! in_array($s['payout_rail'], ['LOCAL', 'SWIFT'], true)) {
            C::refuse('dynamic_v2_execution_scope_invalid');
        }
        return $s;
    }

    public static function json(NiumDynamicIntent $intent, string $key): string
    {
        $s = self::scope($intent);
        $d = $intent->confirmed_terms;
        $t = $d['financial_authority']['terms'];
        $instruction = $d['provider_instruction'];
        $mode = PayoutAmountMode::from($intent->amount_mode);
        $financial = $t['provider_instruction'];
        $expected = $mode === PayoutAmountMode::Source ? $t['principal'] : S::destination($t);
        $currency = $mode === PayoutAmountMode::Source ? 'USD' : $s['destination_currency'];
        if (! \Illuminate\Support\Str::isUuid($key) || $t['amount_mode'] !== $mode->value
            || $financial['amount'] !== $expected || $financial['currency'] !== $currency
            || C::canonical($instruction['financial']) !== C::canonical($financial)
            || $instruction['quote_id'] !== $intent->quote_id || $t['fx']['quote_id'] !== $intent->quote_id) {
            C::refuse('dynamic_v2_provider_instruction_changed');
        }
        $amount = new Decimal($financial['amount']);
        $scale = $d['financial_authority']['currency_scales'][$currency] ?? null;
        if (! is_int($scale) || $amount->isZero() || ! $amount->fitsScale($scale) || ! $amount->fitsScale(2)) {
            C::refuse('dynamic_remittance_amount_unrepresentable');
        }
        $r = $instruction['remittance'];
        $r = new PayoutInstruction($r['purposeCode'], $r['sourceOfFunds'], $r['customerComments']);
        if (hash('sha256', json_encode($r->snapshot(), JSON_THROW_ON_ERROR)) !== $t['instruction_sha256']) C::refuse('dynamic_v2_provider_instruction_changed');
        $payout = json_encode(['sourceCurrency' => 'USD', 'quoteId' => $intent->quote_id,
            'tradeOrderID' => $key], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $payout = substr($payout, 0, -1).',"'.$mode->quoteField().'":'.$amount->value.'}';
        if ($s['payout_rail'] === 'SWIFT') $payout = S::swiftPayout($mode, $amount->value, $intent->quote_id, $key, $t['swift_fee']);
        $body = json_encode(['beneficiary' => ['id' => $s['receiving_account_id']], ...$r->snapshot(),
            'externalId' => $key], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return substr($body, 0, -1).',"payout":'.$payout.'}';
    }
}
