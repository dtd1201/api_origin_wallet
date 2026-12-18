<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use App\Services\Nium\FeeEvidence\CommonNiumFeePlan;

/** Structural extension only. Authentication remains exclusively in the trusted source/issuer. */
final class FxOnlyFeeEvidence
{
    public static function assert(array $proof, array $scope, array $configuration): void
    {
        $c = FinancialAuthorityV2Contract::class;
        if (($scope['payout_rail'] ?? null) === 'SWIFT') {
            $c::keys($proof, ['version', 'configuration_sha256', 'plan_reference', 'source_currency',
                'destination_currency', 'payout_method', 'clarification', 'selection_basis', 'provider_customer_assignment',
                'fee_scope', 'swift_fee']);
            if ($proof['version'] !== DynamicPayoutFinancialSemantics::FEE_PROOF || $proof['fee_scope'] !== 'WALLET_ONLY'
                || ! is_array($proof['swift_fee']) || $c::canonical($proof['swift_fee']) !== $c::canonical(DynamicPayoutFinancialSemantics::charge())) {
                $c::refuse('dynamic_fee_completeness_unverified');
            }
            // Run the unchanged common identity/provenance checks on a detached LOCAL projection.
            // This projection is not issued, persisted or treated as LOCAL financial authority.
            unset($proof['fee_scope'], $proof['swift_fee']);
            $proof['version'] = 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1';
            if ($proof['payout_method'] !== 'SWIFT') $c::refuse('dynamic_fee_completeness_unverified');
            $proof['payout_method'] = 'LOCAL'; $scope['payout_rail'] = 'LOCAL';
        }
        $c::keys($proof, ['version', 'configuration_sha256', 'plan_reference', 'source_currency',
            'destination_currency', 'payout_method', 'clarification', 'selection_basis', 'provider_customer_assignment']);
        $c::text($proof['plan_reference']);
        if ($proof['version'] !== 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1'
            || $proof['configuration_sha256'] !== $configuration['fingerprint']
            || $proof['source_currency'] !== 'USD' || $scope['source_currency'] !== 'USD'
            || $proof['destination_currency'] !== $scope['destination_currency']
            || $proof['payout_method'] !== $scope['payout_rail'] || $scope['payout_rail'] !== 'LOCAL'
            || $proof['clarification'] !== CommonNiumFeePlan::CLARIFICATION
            || $proof['selection_basis'] !== 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY'
            || $proof['provider_customer_assignment'] !== 'UNVERIFIED'
            || preg_match('/^'.preg_quote($configuration['fingerprint'], '/').'#response\[[0-9]+\]$/D', $proof['plan_reference']) !== 1) {
            $c::refuse('dynamic_fee_completeness_unverified');
        }
    }
}
