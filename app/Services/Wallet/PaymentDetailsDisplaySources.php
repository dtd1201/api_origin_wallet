<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\{Beneficiary, IntegrationProvider, NiumDynamicIntent, Transfer, User, UserProviderAccount};

/** Detail-only local reads. Never an instruction, provider client or financial authority reader. */
final class PaymentDetailsDisplaySources
{
    public static function dynamic(NiumDynamicIntent $intent): array
    {
        return self::linked($intent->user_id, $intent->provider_id, $intent->beneficiary_id);
    }

    public static function transfer(Transfer $transfer): array
    {
        $sources = self::linked($transfer->user_id, $transfer->provider_id, $transfer->beneficiary_id);
        $provider = IntegrationProvider::query()->find($transfer->provider_id, ['id', 'code']);
        $reference = $transfer->external_transfer_id;
        $sources['webhook'] = null;
        if ($provider?->code !== 'nium' || ! is_string($reference) || $reference === ''
            || ! is_array($transfer->raw_data['last_webhook_payload'] ?? null)) return $sources;
        // A duplicated order reference cannot borrow another owner's historical evidence.
        $unique = Transfer::query()->where('provider_id', $transfer->provider_id)
            ->where('external_transfer_id', $reference)->limit(2)->get(['id', 'user_id'])->count() === 1;
        $accounts = UserProviderAccount::query()->where('provider_id', $transfer->provider_id)
            ->where('user_id', $transfer->user_id)->get(['user_id', 'provider_id', 'external_customer_id', 'external_account_id']);
        $sources['webhook'] = self::correlatedWebhook($transfer, $provider, $accounts, $unique);
        return $sources;
    }

    private static function linked(mixed $owner, mixed $provider, mixed $beneficiary): array
    {
        return [
            'user' => User::query()->find($owner, ['id', 'full_name']),
            // Full internal record is needed to compare the frozen receiving-record hash.
            // It never crosses the API boundary; the projection emits an explicit allowlist.
            'beneficiary' => $beneficiary === null ? null : Beneficiary::query()->where('user_id', $owner)
                ->where('provider_id', $provider)->find($beneficiary),
        ];
    }

    /**
     * Writer: NiumWebhookService::handleWebhook authenticates x-partner-key before ingestion;
     * findTransfer/OwnerFirst recheck provider, unique reference and any customer/wallet scope.
     * This reads only its retained last_webhook_payload, never arbitrary beneficiary raw_data.
     * Sanitized legacy envelopes may omit account IDs. Exact provider-wide unique order linkage
     * remains mandatory; any present account identity must match one scoped account here too.
     */
    public static function correlatedWebhook(Transfer $t, ?IntegrationProvider $provider, iterable $accounts, bool $unique): ?array
    {
        $payload = $t->raw_data['last_webhook_payload'] ?? null;
        if (! $unique || $provider?->code !== 'nium' || (string) $provider->id !== (string) $t->provider_id
            || ! is_array($payload) || ! is_string($t->external_transfer_id) || $t->external_transfer_id === ''
            || ! in_array($payload['template'] ?? null, ['REMIT_TRANSACTION_PAID_WEBHOOK', 'REMIT_TRANSACTION_COMPLETED_WEBHOOK'], true)) return null;
        $resource = $payload['data']['resource'] ?? $payload['resource'] ?? $payload['data'] ?? $payload['payload'] ?? $payload;
        if (! is_array($resource) || ($resource['systemReferenceNumber'] ?? null) !== $t->external_transfer_id) return null;
        // The chosen resource cannot conceal contradicting envelope identities or display fields.
        foreach (['systemReferenceNumber', 'customerHashId', 'walletHashId', 'beneficiaryHashId',
            'beneficiaryName', 'beneficiaryBankName', 'beneficiaryAccountNumber', 'transactionAmount',
            'transactionCurrency', 'billingAmount', 'billingCurrency', 'exchangeRate', 'remitter'] as $field) {
            if (array_key_exists($field, $payload) && array_key_exists($field, $resource)
                && $payload[$field] !== $resource[$field]) return null;
        }
        foreach (['user_id' => $t->user_id, 'provider_id' => $t->provider_id] as $field => $expected) {
            foreach ([$payload, $resource] as $part) if (array_key_exists($field, $part)
                && (string) $part[$field] !== (string) $expected) return null;
        }
        $identities = [];
        foreach (['customerHashId' => 'external_customer_id', 'walletHashId' => 'external_account_id'] as $field => $column) {
            $value = $resource[$field] ?? $payload[$field] ?? null;
            if ($value !== null) {
                if (! is_string($value) || trim($value) === '' || $value === '[REDACTED]') return null;
                $identities[$column] = $value;
            }
        }
        if ($identities !== []) {
            $matches = 0;
            foreach ($accounts as $account) {
                if ((string) $account->user_id !== (string) $t->user_id || (string) $account->provider_id !== (string) $t->provider_id) continue;
                foreach ($identities as $column => $value) if ($account->$column !== $value) continue 2;
                $matches++;
            }
            if ($matches !== 1) return null;
        }
        // A current beneficiary identity is not needed to preserve history after deletion.
        // The immutable transfer/order reference is the historical beneficiary association.
        return ['transfer_id' => $t->id, 'user_id' => $t->user_id, 'provider_id' => $t->provider_id,
            'reference' => $t->external_transfer_id, 'resource' => $resource];
    }
}
