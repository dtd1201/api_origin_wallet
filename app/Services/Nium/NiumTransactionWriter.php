<?php

namespace App\Services\Nium;

use App\Models\{BankAccount, IntegrationProvider, Transaction, Transfer};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Both Nium ingestion paths share the same absent-row exclusion and immutable ownership. */
final class NiumTransactionWriter
{
    public function save(IntegrationProvider $provider, int $owner, string $externalId, array $values): Transaction
    {
        OwnerFirst::current([$owner]);
        $feeObservation = $values['_nium_fee_observation'] ?? null;
        unset($values['_nium_fee_observation']);
        // Serialize Nium transaction writes per provider, including inserts with no row to lock.
        // Existing provider/external-id uniqueness remains the final database constraint.
        DB::selectOne('SELECT pg_advisory_xact_lock(?, ?)', [1313428820, $provider->id], false);
        $incomingMapping = ($values['raw_data']['dynamic_wallet_mapping']['version'] ?? null) === NiumDynamicWalletMapping::VERSION;
        $existing = Transaction::query()->where('provider_id', $provider->id)
            ->where('external_transaction_id', $externalId)->lockForUpdate()->first();
        if ($incomingMapping) {
            // An earlier sync may have selected an order/trace ID. Upgrade identity only when its
            // persisted authCode proves the very same movement; never merge by order reference.
            $aliases = Transaction::query()->where('provider_id', $provider->id)->where('user_id', $owner)
                ->where('raw_data->auth_code', $externalId)->where('external_transaction_id', '!=', $externalId)
                ->lockForUpdate()->get();
            if ($aliases->count() > 1 || ($existing !== null && $aliases->isNotEmpty())) {
                throw new RuntimeException('Dynamic movement identity is ambiguous.');
            }
            if ($aliases->isNotEmpty()) {
                $alias = $aliases->sole();
                $scope = $values['raw_data']['dynamic_wallet_mapping'];
                if ($alias->transfer_id !== null || $alias->bank_account_id !== null
                    || ($alias->raw_data['wallet_hash_id'] ?? null) !== $scope['wallet']
                    || ($alias->raw_data['customer_hash_id'] ?? null) !== $scope['customer']) {
                    throw new RuntimeException('Dynamic movement identity scope is unverified.');
                }
                $existing = $alias;
                $existing->external_transaction_id = $externalId;
            }
        }
        if ($existing !== null && (string) $existing->user_id !== (string) $owner) {
            throw new RuntimeException('Nium transaction ownership conflict.');
        }
        if ($incomingMapping && $existing?->transfer_id !== null) {
            throw new RuntimeException('Dynamic observation cannot replace a Legacy transaction.');
        }
        $protectedMapping = (($existing?->raw_data ?? [])['dynamic_wallet_mapping']['version'] ?? null) === NiumDynamicWalletMapping::VERSION;
        if ($protectedMapping && ! $incomingMapping) {
            // A legacy webhook may observe this ID, but cannot replace authenticated paired billing observations.
            foreach (['amount', 'currency', 'direction', 'status', 'fee_amount', 'transaction_type', 'transfer_id', 'bank_account_id'] as $field) {
                unset($values[$field]);
            }
            $values['raw_data'] = $existing->raw_data;
        }
        if (! $incomingMapping && $existing !== null && in_array($existing->status, ['completed', 'failed', 'cancelled'], true)
            && ($values['status'] ?? null) === 'pending') {
            $values['status'] = $existing->status;
        }
        foreach (['transfer_id' => Transfer::class, 'bank_account_id' => BankAccount::class] as $field => $model) {
            $incoming = $values[$field] ?? null;
            $verified = $existing?->{$field};
            if ($verified !== null && $incoming !== null && (string) $verified !== (string) $incoming) {
                throw new RuntimeException('Nium transaction verified linkage conflict.');
            }
            $linked = $incoming ?? $verified;
            if ($linked !== null && ! $model::query()->whereKey($linked)->where('user_id', $owner)
                ->where('provider_id', $provider->id)->exists()) {
                throw new RuntimeException('Nium transaction linkage ownership conflict.');
            }
            $values[$field] = $linked;
        }
        unset($values['raw_data'][NiumStandardFeeEvidence::KEY]);
        $values['raw_data'] = array_replace((array) ($existing?->raw_data ?? []), (array) ($values['raw_data'] ?? []));
        $previousFee = $existing?->fee_amount;
        $record = $existing ?? new Transaction(['provider_id' => $provider->id, 'external_transaction_id' => $externalId]);
        $record->fill([...$values, 'user_id' => $owner]);
        if (! $record->save()) throw new RuntimeException('Nium transaction was not persisted.');
        if (! $incomingMapping && ! $protectedMapping) {
            $raw = NiumStandardFeeEvidence::merge($record->raw_data ?? [], $feeObservation, NiumStandardFeeEvidence::context($record));
            $record->raw_data = $raw;
            // Keep historical storage intact when no verified same-currency
            // replacement exists. Readers do not mistake that scalar for evidence.
            $record->fee_amount = NiumStandardFeeEvidence::scalar($record) ?? $previousFee ?? 0;
            if (! $record->save()) throw new RuntimeException('Nium fee evidence was not persisted.');
        }
        return $record;
    }

    public static function isDynamicRecord(Transaction $record): bool
    {
        if (isset($record->raw_data['dynamic_wallet_mapping'])) return true;
        return \App\Models\NiumDynamicIntent::query()->where('execution_contract_version', 2)
            ->where('user_id', $record->user_id)->where('provider_id', $record->provider_id)
            ->whereHas('outbox', fn ($q) => $q->where('provider_reference', $record->external_transaction_id))->exists();
    }

    public function findTransfer(IntegrationProvider $provider, int $owner, array $references): ?Transfer
    {
        $references = array_values(array_unique(array_filter($references, static fn ($r) => is_string($r) && trim($r) !== '')));
        if ($references === []) return null;
        $matches = Transfer::query()->where('provider_id', $provider->id)->where('user_id', $owner)
            ->where(function ($q) use ($references): void {
                foreach (['external_transfer_id', 'external_payment_id', 'transfer_no', 'client_reference', 'provider_operation_key'] as $field) {
                    $q->orWhereIn($field, $references);
                }
            })->limit(2)->get();
        if ($matches->count() > 1) throw new RuntimeException('Nium transfer reference is ambiguous.');
        return $matches->first();
    }
}
