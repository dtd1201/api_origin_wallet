<?php

declare(strict_types=1);

namespace App\Services\Nium\FeeEvidence;

use RuntimeException;

/**
 * Calculation admission for retained fee observations. There is currently no
 * verified Nium rule evaluator: fixed/percentage/tier shapes do not establish
 * assignment, rounding or collection. Never accept caller-supplied VERIFIED
 * labels as a substitute for a reviewed provider contract.
 */
final class DynamicFeeCalculation
{
    public const REFUSALS = [];

    public function assess(array $observation, string $destinationCurrency): array
    {
        $fingerprint = $observation['response_sha256'] ?? null;
        $validFingerprint = is_string($fingerprint) && preg_match('/^[a-f0-9]{64}$/D', $fingerprint) === 1;
        $reasons = $observation['reason_codes'] ?? [];
        $reasons = is_array($reasons) ? array_values(array_filter($reasons, static fn ($reason) =>
            is_string($reason) && in_array($reason, DynamicFeeObservation::REFUSALS, true))) : [];
        if (! $validFingerprint) $reasons[] = 'dynamic_fee_evidence_unavailable';
        $reasons = [...$reasons, 'dynamic_fee_customer_applicability_unverified',
            'dynamic_fee_rule_semantics_unverified', 'dynamic_fee_rounding_unverified',
            'dynamic_fee_collection_unverified', 'dynamic_fee_completeness_unverified',
            'dynamic_fee_validity_unverified', 'dynamic_recipient_amount_semantics_unverified'];
        // Ticket #1193243 Q2 explicitly asks whether the FX fee is in the returned
        // rate. Answer: "It is already incorporated." Never collect it again.
        // This resolves inclusion only, not assignment, payout fees or calculation.

        return ['status' => 'BLOCKED', 'financial_authority' => 'UNVERIFIED', 'dispatch' => 'DENIED',
            // Raw-response identity is conservative: even a formatting change
            // requires comparison again. It proves neither assignment nor validity.
            'configuration_fingerprint' => $validFingerprint ? $fingerprint : null,
            'supported_verified_rules' => [], 'fees' => null, 'total_usd_debit' => null,
            'recipient_net' => null, 'reason_codes' => array_values(array_unique($reasons))];
    }

    public function calculate(array $observation, string $destinationCurrency): never
    {
        $assessment = $this->assess($observation, $destinationCurrency);
        throw new RuntimeException($assessment['reason_codes'][0]);
    }
}
