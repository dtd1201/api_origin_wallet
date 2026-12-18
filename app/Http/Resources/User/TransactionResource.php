<?php

namespace App\Http\Resources\User;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Nium\NiumDynamicFeeObservation;

class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $mapping = $this->resource->raw_data['dynamic_wallet_mapping'] ?? null;
        $standardNium = ! is_array($mapping) && $this->provider?->code === 'nium';
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'provider_id' => $this->provider_id,
            'bank_account_id' => $this->bank_account_id,
            'transfer_id' => $this->transfer_id,
            'external_transaction_id' => $this->external_transaction_id,
            'transaction_type' => $this->transaction_type,
            'direction' => $this->direction,
            'currency' => $this->currency,
            'amount' => $this->amount,
            // Dynamic storage is an observation/compatibility value, never a posted fee.
            'fee_amount' => is_array($mapping) ? null : ($standardNium
                ? \App\Services\Nium\NiumStandardFeeEvidence::scalar($this->resource) : $this->fee_amount),
            ...($standardNium ? ['nium_fee_observation' => \App\Services\Nium\NiumStandardFeeEvidence::publicRecord($this->resource),
                'fee_currency' => \App\Services\Nium\NiumStandardFeeEvidence::publicRecord($this->resource)['currency'] ?? null] : []),
            ...(is_array($mapping) ? ['fee_observation' => NiumDynamicFeeObservation::publicObservation($mapping)] : []),
            'description' => $this->description,
            'reference_text' => $this->reference_text,
            'status' => $this->status,
            'booked_at' => $this->booked_at,
            'value_date' => $this->value_date,
            'compliance_review_required' => $this->compliance_review_required,
            'compliance_status' => $this->compliance_status,
            'compliance_reviewed_at' => $this->compliance_reviewed_at,
            'wallet_context' => $this->walletContext(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function walletContext(): ?array
    {
        $context = $this->resource->getAttribute('wallet_context_projection');

        return is_array($context) ? $context : null;
    }

}
