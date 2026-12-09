<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

/** Owned quote selectors only. Contains no remittance, consent or financial authority. */
final readonly class QuoteOnlyRequest
{
    public array $scope;
    public string $inputAmount;

    public function __construct(array $scope, public PayoutAmountMode $mode, string $amount)
    {
        FinancialSnapshotV2::scopeFingerprint($scope);
        if ($scope['destination_currency'] === 'USD') FinancialAuthorityV2Contract::refuse('dynamic_authority_fx_required');
        $this->scope = FinancialAuthorityV2Contract::canonical($scope);
        $decimal = FinancialAuthorityV2Contract::decimal($amount, true);
        if (! $decimal->fitsScale(8)) FinancialAuthorityV2Contract::refuse('dynamic_quote_amount_precision_unavailable');
        $this->inputAmount = $decimal->value;
    }
}
