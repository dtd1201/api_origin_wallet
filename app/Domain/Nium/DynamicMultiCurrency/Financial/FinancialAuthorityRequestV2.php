<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

/** An owned server request, not evidence. No verification flags or evidence selectors. */
final readonly class FinancialAuthorityRequestV2
{
    public array $scope;
    public string $inputAmount;

    public function __construct(array $scope, public PayoutAmountMode $mode, string $inputAmount,
        public PayoutInstruction $instruction)
    {
        FinancialSnapshotV2::scopeFingerprint($scope); // Reuse the strict existing USD scope contract.
        if ($scope['destination_currency'] === 'USD') {
            FinancialAuthorityV2Contract::refuse('dynamic_authority_fx_required');
        }
        $this->scope = FinancialAuthorityV2Contract::canonical($scope);
        $this->inputAmount = FinancialAuthorityV2Contract::decimal($inputAmount, true)->value;
    }

    public function instructionSha256(): string
    {
        // Preserve the existing instruction-digest byte contract.
        return hash('sha256', json_encode($this->instruction->snapshot(), JSON_THROW_ON_ERROR));
    }

    public function snapshot(): array
    {
        return ['scope' => $this->scope, 'amount_mode' => $this->mode->value,
            'input_amount' => $this->inputAmount, 'instruction_sha256' => $this->instructionSha256(),
            ...($this->scope['payout_rail'] === 'SWIFT' ? ['financial_semantics_version' => DynamicPayoutFinancialSemantics::VERSION] : [])];
    }

    public function fingerprint(): string { return FinancialAuthorityV2Contract::hash($this->snapshot()); }
}
