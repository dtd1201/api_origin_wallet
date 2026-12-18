<?php

declare(strict_types=1);

namespace App\Services\Nium\FeeEvidence;

/**
 * Compares documented literal constraints, never selects a customer's fee plan
 * or calculates a charge. A matching condition is not financial authorization.
 */
final class DynamicFeeApplicability
{
    public const REFUSALS = [
        'dynamic_fee_transaction_scope_unverified', 'dynamic_fee_plan_assignment_ambiguous',
        'dynamic_fee_rule_precedence_unverified', 'dynamic_fee_percentage_basis_unverified',
        'dynamic_fee_tier_semantics_unverified', 'dynamic_fee_threshold_semantics_unverified',
        'dynamic_fee_currency_conversion_unverified', 'dynamic_fee_rounding_unverified',
        'dynamic_fee_condition_semantics_unverified',
    ];

    public function assess(array $projection, string $dialect, array $context): array
    {
        $scopeComplete = ($context['source_currency'] ?? null) === 'USD'
            && is_string($context['destination_country'] ?? null)
            && preg_match('/^[A-Z]{2}$/D', $context['destination_country']) === 1
            && is_string($context['destination_currency'] ?? null)
            && preg_match('/^[A-Z]{3}$/D', $context['destination_currency']) === 1
            && is_string($context['payout_method'] ?? null)
            && preg_match('/^[A-Z][A-Z0-9_]*$/D', $context['payout_method']) === 1;
        // Unknown/omitted fields must never be erased into an apparent match,
        // including an unknown OR operand or an undocumented min/max extension.
        $complete = $scopeComplete && $projection['missing_fields'] === [] && $projection['unsupported_fields'] === [];
        $reasons = $scopeComplete ? [] : ['dynamic_fee_transaction_scope_unverified'];
        $plans = [];
        $possiblePlans = 0;
        foreach ($projection['plans'] as $pi => $plan) {
            $rules = [];
            if ($dialect === 'V2') {
                $inactivePlan = in_array($plan['status'] ?? null, ['Inactive', 'INACTIVE'], true);
                foreach ($plan['fees'] ?? [] as $fi => $fee) {
                    // V2 has currencies/status but no country/rail/customer
                    // assignment. Do not infer a rail from a matching fee name.
                    $state = ! $complete ? 'UNKNOWN' : $this->v2Currencies($fee, $context);
                    if ($inactivePlan || in_array($fee['status'] ?? null, ['Inactive', 'INACTIVE'], true)) $state = 'CONFLICT';
                    $rules[] = ['reference' => 'response['.$pi.'].fees['.$fi.']', 'constraint_match' => $state,
                        'calculation' => isset($fee['fixed']) ? ($fee['fixed'] ? 'FIXED' : 'PERCENTAGE') : 'UNKNOWN'];
                    if (($fee['fixed'] ?? null) === false) $reasons[] = 'dynamic_fee_percentage_basis_unverified';
                    if (array_key_exists('slabFrom', $fee) || array_key_exists('slabTo', $fee)) $reasons[] = 'dynamic_fee_tier_semantics_unverified';
                    // Zero threshold does not prove that no minimum/maximum applies.
                    if (array_key_exists('thresholdFeeValue', $fee)) $reasons[] = 'dynamic_fee_threshold_semantics_unverified';
                    if (isset($fee['feeCurrency']) && $fee['feeCurrency'] !== 'USD') $reasons[] = 'dynamic_fee_currency_conversion_unverified';
                }
            } else {
                foreach ($plan['products'] ?? [] as $productIndex => $product) {
                    foreach ($product['fees'] ?? [] as $feeIndex => $fee) {
                        $matches = 0;
                        foreach ($fee['rules'] ?? [] as $ri => $rule) {
                            $state = $complete ? $this->condition($rule['condition'] ?? [], $context) : 'UNKNOWN';
                            if ($state === 'UNKNOWN') $reasons[] = 'dynamic_fee_condition_semantics_unverified';
                            if ($state === 'MATCH') ++$matches;
                            $rules[] = ['reference' => 'feePlans['.$pi.'].products['.$productIndex.'].fees['.$feeIndex.'].rules['.$ri.']',
                                'constraint_match' => $state,
                                'literal_comparisons' => $complete ? $this->comparisons($rule['condition'] ?? [], $context) : [],
                                'calculation' => $rule['type'] === 'tier'
                                    ? 'TIERED' : ($rule['price']['type'] ?? 'UNKNOWN')];
                            if ($rule['type'] === 'tier') $reasons[] = 'dynamic_fee_tier_semantics_unverified';
                            $prices = isset($rule['price']) ? [$rule['price']] : array_column($rule['tier']['ranges'] ?? [], 'price');
                            foreach ($prices as $price) {
                                if (($price['type'] ?? null) === 'percentage') $reasons[] = 'dynamic_fee_percentage_basis_unverified';
                                if (isset($price['currency']) && $price['currency'] !== 'USD') $reasons[] = 'dynamic_fee_currency_conversion_unverified';
                            }
                        }
                        if ($matches > 1) $reasons[] = 'dynamic_fee_rule_precedence_unverified';
                    }
                }
            }
            if (array_filter($rules, static fn ($rule) => $rule['constraint_match'] !== 'CONFLICT') !== []) ++$possiblePlans;
            $plans[] = ['reference' => ($dialect === 'V2' ? 'response' : 'feePlans').'['.$pi.']',
                'assignment' => 'UNVERIFIED', 'rules' => $rules];
        }
        if ($possiblePlans > 1) $reasons[] = 'dynamic_fee_plan_assignment_ambiguous';
        // Even flat configuration does not establish charged currency precision,
        // conversion rounding, collection, validity or complete recipient terms.
        $reasons[] = 'dynamic_fee_rounding_unverified';

        return ['plan_selection' => 'UNVERIFIED', 'charge_calculation' => 'DENIED',
            'possible_plan_count' => $possiblePlans, 'plans' => $plans,
            'reason_codes' => array_values(array_unique($reasons))];
    }

    private function v2Currencies(array $fee, array $context): string
    {
        if (($fee['authCurrency'] ?? null) !== $context['source_currency']
            || ($fee['transactionCurrency'] ?? null) !== $context['destination_currency']) return 'CONFLICT';
        return 'MATCH'; // Currency constraints only; never customer/corridor applicability.
    }

    private function condition(array $condition, array $context): string
    {
        // The retained source does not establish provider condition evaluation.
        // Compare a literal leaf only; never reduce AND/OR to plan applicability,
        // infer inline-field combination, amount comparisons or threshold rules.
        if (count($condition) !== 1) return 'UNKNOWN';
        $field = array_key_first($condition);
        $key = ['sourceCurrency' => 'source_currency', 'destinationCurrency' => 'destination_currency',
            'destinationCountry' => 'destination_country', 'payoutMethod' => 'payout_method'][$field] ?? null;
        if ($key === null || ! is_string($condition[$field]) || ! isset($context[$key])) return 'UNKNOWN';
        return $condition[$field] === $context[$key] ? 'MATCH' : 'CONFLICT';
    }

    private function comparisons(array $condition, array $context, string $path = 'condition', int $depth = 0): array
    {
        if ($depth > 12) return [];
        $comparisons = [];
        foreach ($condition as $key => $value) {
            if ($key === 'operands') {
                foreach ($value as $index => $operand) {
                    $comparisons = [...$comparisons, ...$this->comparisons($operand, $context, $path.'.operands['.$index.']', $depth + 1)];
                }
            } elseif ($key !== 'operator') {
                $comparisons[] = ['path' => $path.'.'.$key, 'literal_match' => $this->condition([$key => $value], $context)];
            }
        }
        return $comparisons;
    }
}
