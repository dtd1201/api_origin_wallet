<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Services\Nium\DynamicConfirmation\DynamicProviderStatus;
use Brick\Math\BigDecimal;
use RuntimeException;

/** Exact paired observations for Dynamic ingestion. Does not attest posting or order correlation. */
final class NiumDynamicWalletMapping
{
    public const VERSION = 'dynamic-wallet-billing-v1';

    public function project(array $row): array
    {
        $billing = $this->pair($row['billingAmount'] ?? null, $row['billingCurrencyCode'] ?? null);
        $destination = $this->pair($row['transactionAmount'] ?? $row['cardTransactionAmount'] ?? null,
            $row['transactionCurrencyCode'] ?? null);
        if (isset($row['transactionAmount'], $row['cardTransactionAmount'])
            && ! BigDecimal::of($this->amount($row['transactionAmount']))->isEqualTo($this->amount($row['cardTransactionAmount']))) {
            throw new RuntimeException('dynamic_transaction_destination_conflict');
        }
        if (($row['debit'] ?? null) !== true || ! in_array($row['transactionType'] ?? null,
            ['Remittance_Debit', 'Remittance_Debit_External'], true)) {
            throw new RuntimeException('dynamic_transaction_direction_unverified');
        }
        $status = DynamicProviderStatus::normalize($row['status'] ?? null);
        if ($status === null) throw new RuntimeException('dynamic_transaction_status_unverified');
        // A provider record remains an observation. The unified payment reader derives completion from receipts.
        $local = in_array($status, ['REJECTED', 'DECLINED', 'FAILED', 'ERROR', 'BLOCKED', 'REVERSAL', 'RETURNED'], true)
            ? 'failed' : ($status === 'CANCELLED' ? 'cancelled' : 'pending');
        return ['amount' => $billing['amount'], 'currency' => $billing['currency'], 'direction' => 'debit', 'status' => $local,
            'metadata' => ['version' => self::VERSION, 'billing' => $billing, 'destination' => $destination,
                'provider_status' => $status, 'provider_status_raw' => $row['status'],
                'settlement_status' => $row['settlementStatus'] ?? null, 'posting_authorized' => false]];
    }

    private function pair(mixed $amount, mixed $currency): array
    {
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new RuntimeException('dynamic_transaction_currency_unverified');
        }
        return ['amount' => $this->amount($amount), 'currency' => $currency];
    }

    private function amount(mixed $amount): string
    {
        // Callers must decode authenticated response bytes with ExactProviderJson, never float-to-string a price.
        if (! is_string($amount) || strlen($amount) > 64
            || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $amount) !== 1) {
            throw new RuntimeException('dynamic_transaction_amount_unverified');
        }
        $decimal = BigDecimal::of($amount);
        if ($decimal->isLessThanOrEqualTo(0) || $decimal->stripTrailingZeros()->getScale() > 8
            || strlen(explode('.', $amount)[0]) > 12) throw new RuntimeException('dynamic_transaction_amount_unrepresentable');
        return $amount;
    }
}
