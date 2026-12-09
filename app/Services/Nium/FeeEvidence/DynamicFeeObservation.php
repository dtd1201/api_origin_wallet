<?php

declare(strict_types=1);

namespace App\Services\Nium\FeeEvidence;

use RuntimeException;

/** Authenticated configuration is an observation, not a transaction price. */
final class DynamicFeeObservation
{
    public const REFUSALS = [
        'dynamic_fee_evidence_unavailable', 'dynamic_fee_response_contract_unavailable',
        'dynamic_fee_plan_missing', 'dynamic_fee_configuration_incomplete',
        'dynamic_fee_rule_semantics_unverified', 'dynamic_fee_customer_applicability_unverified',
        'dynamic_fee_collection_unverified', 'dynamic_fee_completeness_unverified',
        'dynamic_fee_validity_unverified', 'dynamic_recipient_amount_semantics_unverified',
        'dynamic_fee_evidence_scope_changed',
        ...DynamicFeeApplicability::REFUSALS,
        ...DynamicFeeCalculation::REFUSALS,
    ];

    public function project(string $raw, string $dialect, array $context = []): array
    {
        try {
            $projection = match ($dialect) {
                'V2' => (new V2FeeConfigurationProjection)->project($raw),
                'V3' => (new FeeConfigurationProjection)->project($raw),
                default => throw new RuntimeException('dynamic_fee_response_contract_unavailable'),
            };
        } catch (\Throwable $exception) {
            throw new RuntimeException('dynamic_fee_response_contract_unavailable', 0, $exception);
        }
        $reasons = [];
        if ($projection['plans'] === []) $reasons[] = 'dynamic_fee_plan_missing';
        if ($projection['missing_fields'] !== []) $reasons[] = 'dynamic_fee_configuration_incomplete';
        if ($projection['unsupported_fields'] !== []) $reasons[] = 'dynamic_fee_rule_semantics_unverified';
        $applicability = (new DynamicFeeApplicability)->assess($projection, $dialect, $context);

        // Neither retained dialect proves customer/amount applicability, collection,
        // an exhaustive charge set, fee validity or recipient net semantics. In
        // particular DEFAULT + ACTIVE and an explicit zero are not attestations.
        $observation = ['status' => 'BLOCKED', 'financial_authority' => 'UNVERIFIED', 'dispatch' => 'DENIED',
            'dialect' => $dialect, 'response_sha256' => hash('sha256', $raw),
            ...$projection, 'applicability_assessment' => $applicability, 'reason_codes' => [...$reasons,
                'dynamic_fee_customer_applicability_unverified', 'dynamic_fee_collection_unverified',
                'dynamic_fee_completeness_unverified', 'dynamic_fee_validity_unverified',
                'dynamic_recipient_amount_semantics_unverified', ...$applicability['reason_codes']]];
        $calculation = (new DynamicFeeCalculation)->assess($observation, $context['destination_currency'] ?? '');
        return [...$observation, 'calculation_assessment' => $calculation,
            'reason_codes' => $calculation['reason_codes']];
    }
}
