<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\{Beneficiary, NiumDynamicIntent, Transaction, Transfer, User};
use App\Services\Nium\DynamicConfirmation\DynamicFinancialExecutionV2Request;
use App\Services\Nium\DynamicConfirmation\DynamicReceivingAccountBinding;
use App\Services\Nium\{NiumSgdLocalCugScope, NiumSgdLocalPayoutWorkflow, NiumSgdLocalZeroFeePolicy};
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Detail display only. Historical evidence and labelled linked profiles; no acquisition or financial writes. */
final class PaymentDetailsProjection
{
    public const VERSION = 'payment-details-v1';
    public const SWIFT_DISCLOSURE = 'Intermediary bank charges may reduce the amount credited to the recipient. The final recipient credited amount is not verified here.';

    /** $payment is the existing owner-bound DynamicPaymentReadService::customer result. */
    public function dynamic(NiumDynamicIntent $intent, array $payment, array $activity, bool $instructionVisible = true, array $sources = []): array
    {
        $detail = $this->base('dynamic', $activity);
        // Never combine a reader result or activity belonging to a different intent/customer/provider.
        if (($payment['id'] ?? null) !== $intent->id
            || ($activity['id'] ?? null) !== 'dynamic:'.$intent->id
            || ! $this->sameId($activity['user_id'] ?? null, $intent->user_id)
            || ! $this->sameId($activity['provider_id'] ?? null, $intent->provider_id)) return $detail;
        try {
            $scope = DynamicFinancialExecutionV2Request::scope($intent);
        } catch (\Throwable) {
            // Additional historical evidence is optional; invalid/missing binding never becomes display authority.
            return $detail;
        }
        $terms = $intent->confirmed_terms['financial_authority']['terms'];
        $detail['sender']['currency'] = $scope['source_currency'];
        $detail['sender']['account_kind'] = 'wallet';
        $detail['pay_with'] = 'origin_wallet';
        $detail['beneficiary']['destination_country'] = $scope['destination_country'];
        $detail['transfer_method'] = $scope['payout_rail'];
        $detail['client_reference'] = $this->text($payment['client_reference'] ?? null);
        $detail['amounts']['source_principal'] = $this->moneyValue($payment['principal'] ?? null);
        $detail['amounts']['authorized_debit'] = $this->money($payment['total_usd_debit'] ?? null, $scope['source_currency']);
        $detail['amounts']['posted_debit'] = $this->money($payment['actual_debit_usd'] ?? null, $scope['source_currency']);
        $detail['amounts']['destination'] = $this->moneyValue($payment['destination_amount'] ?? null);
        $detail['destination_amount_basis'] = $detail['amounts']['destination'] === null ? null : 'instructed_payout';
        $detail['fees']['agreed'] = $this->moneyList($payment['provider_fees'] ?? null);
        $hasPosting = $detail['amounts']['posted_debit'] !== null;
        $detail['amounts']['actual_principal'] = $hasPosting ? $this->moneyValue($payment['actual_principal'] ?? null) : null;
        $detail['fees']['actual'] = $hasPosting ? $this->moneyList($payment['actual_fees'] ?? null) : null;
        $detail['provider_payment_reference'] = $this->text($activity['provider_reference'] ?? null);
        $detail['timestamps']['payment_created_at'] = $this->timestamp($payment['created_at'] ?? null);
        $detail['timestamps']['submitted_at'] = $this->timestamp($payment['submission_started_at'] ?? null);
        $detail['provenance']['financial_terms'] = 'bound_dynamic_consent';
        $detail['provenance']['actual_financials'] = $detail['amounts']['posted_debit'] === null ? 'unavailable' : 'retained_financial_receipt';
        $detail['provenance']['destination'] = $detail['destination_amount_basis'];
        if ($instructionVisible) {
            $detail['exchange_rate']['agreed'] = $this->rate($terms['fx']['rate'] ?? null, $scope['source_currency'], $scope['destination_currency']);
            $remittance = $intent->confirmed_terms['provider_instruction']['remittance'] ?? [];
            $detail['purpose_code'] = $this->text($remittance['purposeCode'] ?? null);
            $detail['payment_reference'] = $this->text($remittance['customerComments'] ?? null);
            $detail['provenance']['instruction'] = 'bound_dynamic_consent';
            $detail = $this->parties($detail, $intent->user_id, $intent->provider_id, $intent->beneficiary_id, $sources, $scope);
        }
        if ($scope['payout_rail'] === 'SWIFT') $detail['disclosures'][] = self::SWIFT_DISCLOSURE;
        return $detail;
    }

    /** Standalone funding, fee, refund and uncorrelated observations retain their own record meaning. */
    public function transaction(Transaction $transaction, array $activity, ?Transfer $transfer = null, array $sources = []): array
    {
        $detail = $this->base('provider_transaction', $activity);
        if (! $this->sameId($activity['id'] ?? null, $transaction->id)
            || ! $this->sameId($activity['user_id'] ?? null, $transaction->user_id)
            || ! $this->sameId($activity['provider_id'] ?? null, $transaction->provider_id)) return $detail;
        $detail['sender']['currency'] = $this->currency($transaction->currency);
        $detail['amounts']['recorded'] = $this->money($transaction->amount, $transaction->currency);
        $detail['payment_reference'] = $this->text($transaction->reference_text);
        $detail['provenance']['record'] = 'saved_transaction';
        // A mapped observation, fee or refund is not an outbound legacy payment certificate.
        if ($transfer !== null && ! isset($transaction->raw_data['dynamic_wallet_mapping'])
            && $transaction->direction === 'debit'
            && in_array($transaction->transaction_type, ['Remittance_Debit', 'Remittance_Debit_External'], true)
            && $this->sameId($transaction->transfer_id, $transfer->id)
            && $this->sameId($transaction->user_id, $transfer->user_id)
            && $this->sameId($transaction->provider_id, $transfer->provider_id)) {
            $detail = $this->transfer($transfer, $activity, $sources);
            $detail['amounts']['recorded'] = $this->money($transaction->amount, $transaction->currency);
            $detail['provenance']['record'] = 'saved_transaction';
        }
        return $detail;
    }

    /** Only authorized detail callers supply scoped, read-only display sources. */
    public function transfer(Transfer $transfer, ?array $activity = null, array $sources = []): array
    {
        if ($activity !== null && (! $this->sameId($activity['transfer_id'] ?? null, $transfer->id)
            || ! $this->sameId($activity['user_id'] ?? null, $transfer->user_id)
            || ! $this->sameId($activity['provider_id'] ?? null, $transfer->provider_id))) {
            return $this->base('provider_transaction', $activity);
        }
        $detail = $this->base('legacy_payment', $activity ?? [
            'id' => $transfer->transfer_no ?: (string) $transfer->id, 'status' => $transfer->status,
            'direction' => 'debit', 'created_at' => $transfer->created_at,
        ]);
        $detail['timestamps']['payment_created_at'] = $this->timestamp($transfer->created_at);
        $detail['timestamps']['submitted_at'] = $this->timestamp($transfer->submitted_at);
        $detail['client_reference'] = $this->text($transfer->client_reference);
        $detail['sender']['currency'] = $this->currency($transfer->source_currency);
        $detail['amounts']['source_principal'] = $this->money($transfer->source_amount, $transfer->source_currency);
        $detail['payment_reference'] = $this->text($transfer->reference_text);
        $detail['purpose_code'] = $this->text($transfer->purpose_code);
        $detail['provider_payment_reference'] = $this->text($transfer->external_payment_id);
        $detail['provider_transfer_reference'] = $this->text($transfer->external_transfer_id);
        $detail['provenance']['financial_terms'] = 'saved_transfer';
        $detail['provenance']['instruction'] = 'saved_transfer';
        $providerCode = $transfer->relationLoaded('provider') ? $transfer->getRelation('provider')?->code : null;
        $retainedSgd = ($transfer->raw_data['sgd_local_workflow']['release'] ?? null) === NiumSgdLocalCugScope::RELEASE;
        $sgdLocal = $transfer->source_currency === 'USD' && $transfer->target_currency === 'SGD'
            && ($retainedSgd || $providerCode === null || strtolower((string) $providerCode) === 'nium');
        if (! $sgdLocal) {
            if ($providerCode === 'nium' && $transfer->source_currency === 'USD' && $transfer->target_currency === 'USD') {
                $fees = \App\Services\Nium\NiumStandardFeeEvidence::details($transfer);
                $detail['fees']['actual'] = $fees['actual'];
                if ($fees['basis'] !== 'unavailable') {
                    $detail['disclosures'][] = $fees['actual'] !== null
                        ? 'Actual fee reported by Nium. Source-wallet fee posting and recipient-bank deductions are not independently reconciled here.'
                        : 'Nium fee evidence is pending or conflicting. Actual fee and total wallet debit remain unverified.';
                }
            }
            $detail['amounts']['destination'] = $this->money($transfer->target_amount, $transfer->target_currency);
            $detail['destination_amount_basis'] = $detail['amounts']['destination'] === null ? null : 'saved_transfer_amount';
            $detail['provenance']['destination'] = $detail['destination_amount_basis'];
            $detail['exchange_rate']['agreed'] = $this->rate($transfer->fx_rate, $transfer->source_currency, $transfer->target_currency);
            // Generic fee_amount may originate from an ingestion default. It is not actual fee evidence.
            return $this->legacyDisplay($detail, $transfer, $sources);
        }
        // SGD's legacy target/fee scalars intentionally do not establish delivered credit or actual fees.
        $instruction = $this->acceptedSgdInstruction($transfer);
        if ($instruction === null) return $this->legacyDisplay($detail, $transfer, $sources);
        $account = $instruction['receiving_account'] ?? [];
        $detail['beneficiary']['name'] = $this->text($account['name'] ?? null);
        $detail['beneficiary']['bank_name'] = $this->text($account['bank'] ?? null);
        $lastFour = $account['last_four'] ?? null;
        $detail['beneficiary']['account_display'] = is_string($lastFour) && preg_match('/^[0-9]{4}$/D', $lastFour) === 1 ? '•••• '.$lastFour : null;
        $detail['transfer_method'] = 'LOCAL';
        $detail['client_reference'] = $this->text($instruction['client_reference'] ?? null);
        $detail['payment_reference'] = $this->text($instruction['reference_text'] ?? null);
        $detail['purpose_code'] = $this->text($instruction['purpose_code'] ?? null);
        $detail['exchange_rate']['agreed'] = $this->rate($instruction['rate'] ?? null, 'USD', 'SGD');
        $detail['amounts']['source_principal'] = $this->money($instruction['source_amount'], 'USD');
        $detail['provenance']['financial_terms'] = 'retained_sgd_acceptance';
        $detail['provenance']['instruction'] = 'retained_sgd_acceptance';
        $detail['provenance']['beneficiary'] = 'retained_sgd_acceptance';
        foreach (['name', 'bank_name', 'account_display'] as $field) {
            if ($detail['beneficiary'][$field] !== null) $detail['display_sources']['beneficiary.'.$field] = 'retained_sgd_acceptance';
        }
        $detail['display_sources']['transfer_method'] = 'retained_sgd_acceptance';
        $agreed = $this->sgdAgreedFinancials($instruction, $transfer->raw_data['sgd_local_workflow']['customer_authorization']['accepted_at']);
        if ($agreed !== null) {
            $detail['fees']['agreed'] = [$agreed['fee']];
            $detail['amounts']['authorized_debit'] = $agreed['debit'];
            $detail['beneficiary']['destination_country'] = 'SG';
            $detail['provenance']['financial_terms'] = 'retained_sgd_business_confirmation';
        }
        // The validated historical SGD acceptance always wins. Do not import webhook financials.
        return $this->parties($detail, $transfer->user_id, $transfer->provider_id, $transfer->beneficiary_id, $sources);
    }

    private function legacyDisplay(array $d, Transfer $t, array $sources): array
    {
        $evidence = $sources['webhook'] ?? null;
        $w = is_array($evidence) && $this->sameId($evidence['transfer_id'] ?? null, $t->id)
            && $this->sameId($evidence['user_id'] ?? null, $t->user_id)
            && $this->sameId($evidence['provider_id'] ?? null, $t->provider_id)
            && ($evidence['reference'] ?? null) === $t->external_transfer_id ? ($evidence['resource'] ?? null) : null;
        if (is_array($w) && ($w['systemReferenceNumber'] ?? null) === $t->external_transfer_id) {
            foreach (['name' => 'beneficiaryName', 'bank_name' => 'beneficiaryBankName'] as $field => $key) {
                $d['beneficiary'][$field] = $this->text($w[$key] ?? null);
                if ($d['beneficiary'][$field] !== null) $d['display_sources']['beneficiary.'.$field] = 'correlated_provider_webhook';
            }
            $d['beneficiary']['account_display'] = self::maskedAccount($w['beneficiaryAccountNumber'] ?? null);
            if ($d['beneficiary']['account_display'] !== null) $d['display_sources']['beneficiary.account_display'] = 'correlated_provider_webhook';
            $d['sender']['name'] = $this->text($w['remitter']['name'] ?? null);
            if ($d['sender']['name'] !== null) $d['display_sources']['sender.name'] = 'correlated_provider_webhook';
            // A provider-reported payout is neither customer-agreed terms nor recipient-bank credit.
            // billingAmount is deliberately not consumed as principal, debit or fee evidence.
            $reported = $this->money($w['transactionAmount'] ?? null, $w['transactionCurrency'] ?? null);
            if ($reported !== null && $reported['currency'] === $t->target_currency) {
                if ($d['amounts']['destination'] === null) {
                    $d['amounts']['destination'] = $reported;
                    $d['destination_amount_basis'] = 'provider_reported_payout';
                    $d['provenance']['destination'] = 'provider_reported_payout';
                } elseif (! $this->equalDecimal($d['amounts']['destination']['amount'], $reported['amount'])) {
                    $d['disclosures'][] = 'Saved destination terms conflict with the retained provider-reported payout. Saved terms are shown; recipient-bank credit remains unverified.';
                }
                // Validate the orientation against the retained observations, without deriving a rate
                // or treating billing as principal/debit. Rounded/fee-inclusive ambiguity stays null.
                if (($w['billingCurrency'] ?? null) === $t->source_currency) {
                    $rate = $this->rate($w['exchangeRate'] ?? null, $t->source_currency, $reported['currency']);
                    $billing = $this->money($w['billingAmount'] ?? null, $t->source_currency);
                    if ($rate !== null && $billing !== null && ! BigDecimal::of($billing['amount'])->isZero()
                        && BigDecimal::of($billing['amount'])->multipliedBy($rate['rate'])->compareTo($reported['amount']) === 0
                        && ($t->source_currency !== $reported['currency'] || $this->equalDecimal($rate['rate'], '1'))) {
                        $d['exchange_rate']['executed'] = $rate;
                    }
                    if ($d['exchange_rate']['executed'] !== null) $d['display_sources']['exchange_rate.executed'] = 'correlated_provider_webhook';
                }
            } elseif ($reported !== null) {
                $d['disclosures'][] = 'Retained provider payout currency conflicts with the saved destination currency; the provider payout and exchange rate are unavailable.';
            }
        }
        return $this->parties($d, $t->user_id, $t->provider_id, $t->beneficiary_id, $sources, null, true);
    }

    /** No linked profile can override a financial term, verified corridor or historical party value. */
    private function parties(array $d, mixed $owner, mixed $provider, mixed $beneficiaryId, array $sources, ?array $scope = null, bool $legacy = false): array
    {
        $user = $sources['user'] ?? null;
        if ($user instanceof User && $this->sameId($user->id, $owner) && $d['sender']['name'] === null) {
            $name = $this->text($user->full_name);
            if ($name !== null) {
                $d['sender']['name'] = $name;
                $d['display_sources']['sender.name'] = 'current_linked_profile';
            }
        }
        $b = $sources['beneficiary'] ?? null;
        if (! $b instanceof Beneficiary || ! $this->sameId($b->id, $beneficiaryId)
            || ! $this->sameId($b->user_id, $owner) || ! $this->sameId($b->provider_id, $provider)) return $d;
        $basis = 'current_linked_profile';
        if ($scope !== null && ($scope['receiving_account_id'] ?? null) === $b->external_beneficiary_id
            && is_string($scope['receiving_account_sha256'] ?? null)) {
            try {
                if (hash_equals($scope['receiving_account_sha256'], DynamicReceivingAccountBinding::fingerprint($b))) $basis = 'bound_dynamic_receiving_record';
            } catch (\JsonException) { /* Unverifiable records remain explicitly current. */ }
        }
        $values = ['name' => $this->text($b->company_name) ?? $this->text($b->full_name),
            'bank_name' => $this->text($b->bank_name),
            'account_display' => self::maskedAccount($b->iban) ?? self::maskedAccount($b->account_number),
            'routing_display' => $this->bic($b->swift_bic)];
        // Never splice mutable account/routing identifiers into an already captured historical account.
        if ($d['beneficiary']['account_display'] !== null || $d['provenance']['beneficiary'] === 'retained_sgd_acceptance') {
            unset($values['account_display'], $values['routing_display']);
        }
        foreach ($values as $field => $value) {
            if ($d['beneficiary'][$field] !== null || $value === null) continue;
            $d['beneficiary'][$field] = $value;
            $d['display_sources']['beneficiary.'.$field] = $basis;
        }
        if ($legacy && $d['beneficiary']['destination_country'] === null
            && preg_match('/^[A-Z]{2}$/D', $b->destinationCountry()) === 1) {
            $d['beneficiary']['destination_country'] = $b->destinationCountry();
            $d['display_sources']['beneficiary.destination_country'] = 'current_linked_profile';
        }
        if ($legacy && $d['transfer_method'] === null && in_array($b->payout_method, ['LOCAL', 'SWIFT'], true)) {
            $d['transfer_method'] = $b->payout_method;
            $d['display_sources']['transfer_method'] = 'current_linked_profile';
        }
        return $d;
    }

    /** Reveal only a four-character suffix, never an entire short account or a redaction marker. */
    public static function maskedAccount(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 128) return null;
        $value = preg_replace('/[ -]/', '', $value);
        return is_string($value) && preg_match('/^[A-Za-z0-9]{5,}$/D', $value) === 1
            ? '•••• '.substr($value, -4) : null;
    }

    private function bic(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D', $value) === 1 ? $value : null;
    }

    private function acceptedSgdInstruction(Transfer $transfer): ?array
    {
        $workflow = $transfer->raw_data['sgd_local_workflow'] ?? null;
        if ($transfer->transfer_type !== 'payout' || $transfer->source_bank_account_id !== null
            || ! is_array($workflow) || ($workflow['version'] ?? null) !== 1
            || ($workflow['release'] ?? null) !== NiumSgdLocalCugScope::RELEASE) return null;
        $receipt = $workflow['customer_authorization'] ?? null;
        $i = is_array($receipt) ? ($receipt['instruction'] ?? null) : null;
        if (! is_array($i) || ($receipt['basis'] ?? null) !== 'authenticated_customer_submit'
            || ($receipt['payment_terms_accepted'] ?? null) !== true || ($receipt['purpose_confirmed'] ?? null) !== true
            || ! $this->sameId($receipt['accepted_by'] ?? null, $transfer->user_id)
            || $this->timestamp($receipt['accepted_at'] ?? null) === null
            || ! $this->sameId($i['transfer_id'] ?? null, $transfer->id)
            || ($i['transfer_no'] ?? null) !== $transfer->transfer_no
            || ! $this->sameId($i['user_id'] ?? null, $transfer->user_id)
            || ! $this->sameId($i['provider_id'] ?? null, $transfer->provider_id)
            || ! $this->sameId($i['beneficiary_id'] ?? null, $i['beneficiary_id'] ?? null)
            // Legacy FK may be nullOnDelete; the receipt still binds the original payee to this transfer.
            || ($transfer->beneficiary_id !== null && ! $this->sameId($i['beneficiary_id'] ?? null, $transfer->beneficiary_id))
            || ($i['source_currency'] ?? null) !== 'USD' || ($i['destination_currency'] ?? null) !== 'SGD'
            || ($i['payout_method'] ?? null) !== 'LOCAL'
            || ! $this->equalDecimal($i['source_amount'] ?? null, $transfer->source_amount)
            || ! is_array($i['receiving_account'] ?? null)
            || ! $this->digest($i['receiving_account']['sha256'] ?? null)
            || ! $this->digest($receipt['submission_token'] ?? null)) return null;
        $token = $this->sgdSubmissionToken($i);
        if ($token === null || ! hash_equals($receipt['submission_token'], $token)) return null;
        return $i;
    }

    /** Validate the saved agreement at acceptance time, never today's policy/configuration or expiry. */
    private function sgdAgreedFinancials(array $i, mixed $acceptedAt): ?array
    {
        $t = $i['financial_terms'] ?? null;
        $confirmation = is_array($t) ? ($t['business_confirmation'] ?? null) : null;
        if (! is_array($confirmation) || ($t['admission_basis'] ?? null) !== NiumSgdLocalZeroFeePolicy::BASIS
            || ($confirmation['basis'] ?? null) !== NiumSgdLocalZeroFeePolicy::BASIS
            || ! $this->sameRecord($confirmation['terms'] ?? null, NiumSgdLocalZeroFeePolicy::TERMS)
            || ! is_array($i['provider_context'] ?? null)
            || ! $this->sameRecord($confirmation['provider_context'] ?? null, $i['provider_context'])
            || ($t['fee_status'] ?? null) === 'unverified'
            || ($t['fee_currency'] ?? null) !== 'USD' || ! $this->equalDecimal($t['fee_amount'] ?? null, '0')
            || ! $this->equalDecimal($t['total_wallet_debit'] ?? null, $i['source_amount'])) return null;
        foreach (['version', 'confirmation_reference', 'confirmed_by'] as $key) {
            if ($this->text($confirmation[$key] ?? null) === null) return null;
        }
        $accepted = $this->timestamp($acceptedAt);
        $confirmed = $this->timestamp($confirmation['confirmed_at'] ?? null);
        $from = $this->timestamp($confirmation['effective_from'] ?? null);
        $until = $this->timestamp($confirmation['expires_at'] ?? null);
        if ($accepted === null || $confirmed === null || $from === null || $until === null
            || $confirmed > $from || $from > $accepted || $accepted >= $until
            || $this->timestamp($t['expires_at'] ?? null) !== $until) return null;
        $intent = [
            'user_id' => $i['user_id'], 'provider_id' => $i['provider_id'],
            'provider_context' => $this->ordered($i['provider_context'], ['client', 'customer', 'wallet', 'base_url']),
            'beneficiary_id' => $i['beneficiary_id'] ?? null, 'external_beneficiary_id' => $i['external_beneficiary_id'] ?? null,
            'source_currency' => 'USD', 'target_currency' => 'SGD', 'source_amount' => $i['source_amount'],
            'payout_method' => 'LOCAL', 'purpose_code' => $i['purpose_code'] ?? null,
        ];
        try {
            if (! $this->digest($t['intent_sha256'] ?? null)
                || ! hash_equals($t['intent_sha256'], hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR)))) return null;
        } catch (\JsonException) { return null; }
        return ['fee' => $this->money($t['fee_amount'], 'USD'), 'debit' => $this->money($t['total_wallet_debit'], 'USD')];
    }

    /**
     * raw_data is JSONB: object key order is not retained. Rebuild the known writer's order
     * from saved values only before checking its order-sensitive token. Unknown schemas
     * remain unavailable; never regenerate an instruction from current records.
     */
    private function sgdSubmissionToken(array $instruction): ?string
    {
        $i = $this->ordered($instruction, ['user_id', 'provider_id', 'provider_context', 'beneficiary_id',
            'external_beneficiary_id', 'source_currency', 'destination_currency', 'source_amount', 'purpose_code',
            'fx_quote_id', 'quote_id', 'rate', 'expires_at', 'transfer_id', 'transfer_no', 'client_reference',
            'payout_method', 'reference_text', 'receiving_account', 'financial_terms']);
        if ($i === null) return null;
        $i['provider_context'] = $this->ordered($i['provider_context'] ?? null, ['client', 'customer', 'wallet', 'base_url']);
        $i['receiving_account'] = $this->ordered($i['receiving_account'] ?? null, ['name', 'bank', 'last_four', 'binding_version', 'sha256']);
        $t = $this->ordered($i['financial_terms'] ?? null, ['admission_basis', 'business_confirmation', 'pricing_version',
            'expires_at', 'intent_sha256', 'fee_amount', 'fee_currency', 'total_wallet_debit', 'business_policy']);
        if ($i['provider_context'] === null || $i['receiving_account'] === null || $t === null) return null;
        $c = $this->ordered($t['business_confirmation'] ?? null, ['basis', 'version', 'confirmation_reference',
            'confirmed_by', 'confirmed_at', 'effective_from', 'expires_at', 'provider_context', 'terms']);
        if ($c === null) return null;
        $c['provider_context'] = $this->ordered($c['provider_context'] ?? null, ['base_url', 'client', 'customer', 'wallet']);
        $c['terms'] = $this->ordered($c['terms'] ?? null, array_keys(NiumSgdLocalZeroFeePolicy::TERMS));
        if ($c['provider_context'] === null || $c['terms'] === null) return null;
        $t['business_confirmation'] = $c;
        if (array_key_exists('business_policy', $t)) {
            $t['business_policy'] = $this->ordered($t['business_policy'], ['basis', 'currency', 'reservation_amount',
                'expected_principal_debit', 'expected_fee_amount']);
            if ($t['business_policy'] === null) return null;
        }
        $i['financial_terms'] = $t;
        try { return NiumSgdLocalPayoutWorkflow::financialTermsToken($i); }
        catch (\JsonException) { return null; }
    }

    private function ordered(mixed $value, array $keys): ?array
    {
        if (! is_array($value) || array_diff(array_keys($value), $keys) !== []) return null;
        $ordered = [];
        foreach ($keys as $key) if (array_key_exists($key, $value)) $ordered[$key] = $value[$key];
        return $ordered;
    }

    private function sameRecord(mixed $left, array $right): bool
    {
        if (! is_array($left)) return false;
        ksort($left); ksort($right);
        return $left === $right;
    }

    private function base(string $kind, array $activity): array
    {
        return [
            'version' => self::VERSION, 'record_kind' => $kind,
            'transaction_id' => $this->identifier($activity['id'] ?? null),
            'status' => $this->text($activity['status'] ?? null), 'direction' => $this->text($activity['direction'] ?? null),
            'client_reference' => null,
            'timestamps' => ['created_at' => $this->timestamp($activity['created_at'] ?? null),
                'payment_created_at' => null, 'booked_at' => $this->timestamp($activity['booked_at'] ?? null),
                'value_date' => $this->date($activity['value_date'] ?? null), 'submitted_at' => null],
            'sender' => ['name' => null, 'account_display' => null, 'account_kind' => null, 'currency' => null],
            'beneficiary' => ['name' => null, 'bank_country' => null, 'destination_country' => null,
                'bank_name' => null, 'account_display' => null, 'routing_display' => null],
            'amounts' => ['source_principal' => null, 'actual_principal' => null, 'authorized_debit' => null,
                'posted_debit' => null, 'destination' => null, 'recipient_credited' => null, 'recorded' => null],
            'destination_amount_basis' => null, 'fees' => ['agreed' => null, 'actual' => null],
            'exchange_rate' => ['agreed' => null, 'executed' => null],
            'pay_with' => null, 'transfer_method' => null, 'payment_reference' => null, 'purpose_code' => null,
            'provider_payment_reference' => null, 'provider_transfer_reference' => null, 'disclosures' => [], 'display_sources' => [],
            'provenance' => ['record' => null, 'financial_terms' => 'unavailable', 'actual_financials' => 'unavailable',
                'instruction' => 'unavailable', 'beneficiary' => 'not_retained', 'destination' => null],
        ];
    }

    private function money(mixed $amount, mixed $currency): ?array
    {
        if (! is_string($amount) || strlen($amount) > 128 || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $amount) !== 1
            || $this->currency($currency) === null) return null;
        return ['amount' => $amount, 'currency' => $currency];
    }

    private function moneyValue(mixed $value): ?array
    {
        return is_array($value) ? $this->money($value['amount'] ?? null, $value['currency'] ?? null) : null;
    }

    private function moneyList(mixed $values): ?array
    {
        if (! is_array($values) || ! array_is_list($values)) return null;
        $result = [];
        foreach ($values as $value) {
            $money = $this->moneyValue($value);
            if ($money === null) return null;
            $result[] = $money;
        }
        return $result;
    }

    private function rate(mixed $rate, mixed $source, mixed $destination): ?array
    {
        if ($this->money($rate, $source) === null || $this->currency($destination) === null
            || preg_match('/^0(?:\.0+)?$/D', $rate) === 1) return null;
        return ['rate' => $rate, 'source_currency' => $source, 'destination_currency' => $destination];
    }

    private function equalDecimal(mixed $left, mixed $right): bool
    {
        return $this->money($left, 'USD') !== null && $this->money($right, 'USD') !== null
            && BigDecimal::of($left)->compareTo($right) === 0;
    }

    private function sameId(mixed $left, mixed $right): bool
    {
        return (is_int($left) || is_string($left)) && (is_int($right) || is_string($right))
            && preg_match('/^[1-9][0-9]*$/D', (string) $left) === 1 && (string) $left === (string) $right;
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function currency(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{3}$/D', $value) === 1 ? $value : null;
    }

    private function identifier(mixed $value): ?string
    {
        return is_int($value) ? (string) $value : $this->text($value);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && ! str_contains($value, '[REDACTED]') && strlen($value) <= 255
            && preg_match('/[\x00-\x1F\x7F]/u', $value) === 0 ? $value : null;
    }

    private function timestamp(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/D', $value) !== 1) return null;
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] || $errors['error_count'])) return null;
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        } catch (\Exception) { return null; }
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) return $value->format('Y-m-d');
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
