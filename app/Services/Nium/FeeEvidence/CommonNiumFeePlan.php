<?php

declare(strict_types=1);

namespace App\Services\Nium\FeeEvidence;

/** Common-plan policy plus the confirmed FX-only absence rule; never evaluates configured fee formulas. */
final class CommonNiumFeePlan
{
    public const REMITTANCE_FEES = ['REMIT_BANK_FEE', 'REMIT_BANK_FEE_LOCAL', 'REMIT_BANK_FEE_SWIFT'];
    public const CLARIFICATION = 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02';
    public function project(array $observation, string $destinationCurrency, string $payoutMethod = 'LOCAL'): array
    {
        $result = ['version' => 'nium-common-fee-plan-observation-v1',
            'policy' => 'COMMON_ACTIVE_DEFAULT', 'status' => 'UNAVAILABLE',
            'plan_selection_basis' => 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY',
            'provider_customer_assignment' => 'UNVERIFIED',
            'configuration_sha256' => $observation['response_sha256'], 'plan_reference' => null,
            'rows' => [], 'payable_fee_usd' => null, 'total_usd_debit' => null,
            'fx_fee_treatment' => 'INCORPORATED_IN_QUOTED_RATE',
            'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0',
            'financial_authority' => 'UNVERIFIED', 'dispatch' => 'DENIED', 'reason_codes' => []];
        $selected = [];
        foreach ($observation['plans'] as $index => $plan) {
            if (! is_bool($plan['default'] ?? null) || (($plan['default'] ?? null) === true
                && ! in_array($plan['status'] ?? null, ['Active', 'ACTIVE', 'Inactive', 'INACTIVE'], true))) {
                $result['reason_codes'] = ['dynamic_fee_configuration_incomplete'];
                return $result;
            }
            if (($plan['default'] ?? null) === true && in_array($plan['status'] ?? null, ['Active', 'ACTIVE'], true)) {
                $selected[$index] = $plan;
            }
        }
        if (count($selected) !== 1) {
            $result['reason_codes'] = [count($selected) === 0 ? 'dynamic_fee_plan_missing' : 'dynamic_fee_plan_ambiguous'];
            return $result;
        }
        $index = array_key_first($selected);
        // No stable provider plan/row ID exists in this dialect. These are local
        // response locations, explicitly not provider movement or authority IDs.
        $result['plan_reference'] = $observation['response_sha256'].'#response['.$index.']';
        $result['status'] = 'COMMON_CONFIGURATION_SELECTED';
        $matching = 0;
        foreach ($selected[$index]['fees'] ?? [] as $fi => $fee) {
            $match = ($fee['authCurrency'] ?? null) === 'USD'
                && ($fee['transactionCurrency'] ?? null) === $destinationCurrency
                && in_array($fee['status'] ?? null, ['Active', 'ACTIVE'], true);
            $name = $fee['feeName'] ?? null;
            if ($match && in_array($name, self::REMITTANCE_FEES, true)) $matching++;
            $result['rows'][] = ['configuration_row_reference' => $result['plan_reference'].'.fees['.$fi.']',
                'literal_currency_status_match' => $match,
                'treatment' => in_array($name, ['FX_MARKUP', 'FX_MARKUP_SETTLE_IMMEDIATE'], true)
                    ? 'EMBEDDED_FX_NOT_ADDITIONAL' : 'CONFIGURATION_ONLY',
                // Preserve exact tokens, fixed/percentage flag, bounds, threshold
                // and unsupported currency observations. No defaults or rounding.
                'configuration' => $fee];
        }
        // This evaluates absence only, never FX-rule precedence, slabs or markup arithmetic.
        // ANY on an FX row is not selected over an exact row: Nium quotes the net rate.
        $fx = false; $ambiguous = false; $separate = false;
        foreach ($selected[$index]['fees'] ?? [] as $fee) {
            if (! in_array($fee['status'] ?? null, ['Active', 'ACTIVE'], true)) continue;
            $applicable = in_array($fee['authCurrency'] ?? null, ['USD', 'ANY'], true)
                && in_array($fee['transactionCurrency'] ?? null, [$destinationCurrency, 'ANY'], true);
            if (! $applicable) continue;
            if (($fee['feeName'] ?? null) === 'FX_MARKUP') $fx = true;
            elseif (in_array($fee['feeName'] ?? null, self::REMITTANCE_FEES, true)) $separate = true;
            else $ambiguous = true;
        }
        // Only the explicitly unused FX fee currency / wildcard dimensions may be
        // unresolved. All other unsupported fields and missing fields still deny.
        foreach ($observation['unsupported_fields'] as $field) {
            $allowed = false;
            foreach ($selected[$index]['fees'] ?? [] as $fi => $fee) {
                if (($fee['feeName'] ?? null) !== 'FX_MARKUP') continue;
                $prefix = 'response['.$index.'].fees['.$fi.'].';
                $member = str_starts_with($field['path'] ?? '', $prefix) ? substr($field['path'], strlen($prefix)) : '';
                if (($field['reason'] ?? null) === 'currency_unresolved'
                    && (($member === 'feeCurrency' && ($fee['feeCurrency'] ?? null) === null)
                        || (in_array($member, ['authCurrency', 'transactionCurrency'], true) && ($fee[$member] ?? null) === 'ANY'))) $allowed = true;
            }
            if (! $allowed) $ambiguous = true;
        }
        if (in_array($payoutMethod, ['LOCAL', 'SWIFT'], true) && $fx && ! $separate && ! $ambiguous && $observation['missing_fields'] === []) {
            $result['status'] = 'FX_ONLY_ZERO_SEPARATE_FEES';
            $result['payable_fee_usd'] = '0';
            $result['zero_fee_provenance'] = ['version' => 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1',
                'configuration_sha256' => $observation['response_sha256'], 'plan_reference' => $result['plan_reference'],
                'source_currency' => 'USD', 'destination_currency' => $destinationCurrency, 'payout_method' => $payoutMethod,
                'clarification' => self::CLARIFICATION, 'selection_basis' => $result['plan_selection_basis'],
                'provider_customer_assignment' => 'UNVERIFIED'];
            if ($payoutMethod === 'SWIFT') {
                $result['zero_fee_provenance']['version'] = \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::FEE_PROOF;
                $result['zero_fee_provenance']['fee_scope'] = 'WALLET_ONLY';
                $result['zero_fee_provenance']['swift_fee'] = \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::charge();
            }
            $result['reason_codes'] = [];
            return $result; // No fee row or provider fee ID was created.
        }
        $result['reason_codes'] = array_values(array_unique([
            ...($matching === 0 ? ['dynamic_fee_records_missing'] : []),
            ...($observation['missing_fields'] !== [] ? ['dynamic_fee_configuration_incomplete'] : []),
            ...($observation['unsupported_fields'] !== [] ? ['dynamic_fee_rule_semantics_unverified'] : []),
            'dynamic_fee_customer_applicability_unverified',
            'dynamic_fee_rule_semantics_unverified', 'dynamic_fee_completeness_unverified',
            'dynamic_fee_validity_unverified', 'dynamic_authority_currency_precision_unverified',
        ]));
        return $result;
    }
}
