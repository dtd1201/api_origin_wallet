<?php

namespace App\Services\Wallet;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\Balance;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use App\Services\Nium\NiumBalanceOwnership;
use App\Services\Nium\NiumTransferReviewService;
use App\Services\Nium\DynamicConfirmation\{SharedWalletFundsPolicy, SharedWalletReservationInvariant};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LedgerService
{
    private const SCALE = 8;

    /** Server-verified Nium funding only; caller holds the owner/account locks. */
    public function creditNiumFunding(Balance $balance, array $movement, array $provenance): LedgerEntry
    {
        OwnerFirst::current([$balance->user_id]);
        return OwnerFirst::users([$balance->user_id], function () use ($balance, $movement, $provenance): LedgerEntry {
            if (! $this->enabled()) throw new RuntimeException('nium_funding_ledger_disabled');
            $balance = Balance::query()->lockForUpdate()->findOrFail($balance->id);
            if ((string) $balance->user_id !== $movement['owner_id']
                || (string) $balance->provider_id !== $movement['provider_id']
                || $balance->external_account_id !== $movement['wallet'] || $balance->currency !== $movement['currency']) {
                throw new RuntimeException('nium_funding_wallet_binding_changed');
            }
            $hash = \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::hash($movement);
            $reference = 'nium-funding:'.hash('sha256', implode("\0", [
                $movement['provider_id'], $movement['customer'], $movement['wallet'], $movement['id'],
            ]));
            $amount = \App\Services\Nium\DynamicConfirmation\DynamicReservationLedger::storage($movement['amount'], true);
            $prior = LedgerEntry::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($prior !== null) {
                if ((string) $prior->balance_id !== (string) $balance->id || (string) $prior->user_id !== $movement['owner_id']
                    || (string) $prior->provider_id !== $movement['provider_id'] || $prior->currency !== $movement['currency']
                    || $prior->source_type !== 'nium_funding' || $prior->source_id !== $movement['id']
                    || $prior->entry_type !== 'credit' || $prior->status !== 'posted' || $prior->amount !== $amount
                    || ($prior->raw_data['movement_sha256'] ?? null) !== $hash) {
                    throw new RuntimeException('nium_funding_movement_replay_conflict');
                }
                return $prior;
            }
            $this->assertBooks($balance);
            $ledger = \App\Services\Nium\DynamicConfirmation\DynamicReservationLedger::storage($this->add($balance->ledger_balance, $amount));
            $available = \App\Services\Nium\DynamicConfirmation\DynamicReservationLedger::storage($this->add($balance->available_balance, $amount));
            if (! $balance->update(['ledger_balance' => $ledger, 'available_balance' => $available,
                'raw_data' => $this->invalidateNiumSnapshot($balance)])) {
                throw new RuntimeException('nium_funding_books_not_persisted');
            }
            $entry = LedgerEntry::query()->create([
                'balance_id' => $balance->id, 'user_id' => $balance->user_id, 'provider_id' => $balance->provider_id,
                'reference' => $reference, 'entry_type' => 'credit', 'status' => 'posted', 'currency' => $balance->currency,
                'amount' => $amount, 'balance_after' => $ledger, 'source_type' => 'nium_funding', 'source_id' => $movement['id'],
                'description' => 'Authenticated Nium wallet funding.', 'posted_at' => now(),
                'raw_data' => ['movement' => $movement, 'movement_sha256' => $hash, 'provenance' => $provenance],
            ]);
            if (! $entry->exists) throw new RuntimeException('nium_funding_credit_not_persisted');
            return $entry;
        });
    }

    public function reserveTransfer(Transfer $transfer): ?LedgerEntry
    {
        if (! $this->enabled()) {
            return null;
        }

        return OwnerFirst::transfer($transfer, function () use ($transfer): LedgerEntry {
            $transfer = $this->lockTransfer($transfer);
            $reference = $this->reference($transfer, 'hold');
            $entries = $this->lifecycleEntries($transfer);
            $this->assertReservable($transfer);

            if ($entries->has('hold')) {
                $this->assertHeldLifecycle($transfer, $entries, reservation: true);

                return $entries->get('hold');
            }
            $this->assertNoMissingHold($transfer);

            $balance = $this->lockTransferBalance($transfer, reservation: true);
            $amount = $this->positiveAmount($transfer);
            $this->assertBooks($balance);

            if ($transfer->provider?->code === 'nium' && $balance->currency === 'USD') {
                SharedWalletReservationInvariant::assertConsistent($balance);
            }

            if ($this->compare($balance->available_balance, $amount) < 0) {
                throw new RuntimeException('Insufficient available balance for this transfer.');
            }

            if ($transfer->provider?->code === 'nium' && $balance->currency === 'USD') {
                \App\Services\Nium\DynamicConfirmation\DynamicProviderBalance::normalize(
                    $balance->raw_data['provider_available_balance'] ?? null,
                    'Nium provider available balance is required before reserving this transfer.');
                SharedWalletFundsPolicy::assertNew($balance, $amount,
                    refusal: 'Insufficient available balance for this transfer.');
            }

            $newAvailable = $this->subtract($balance->available_balance, $amount);
            $newReserved = $this->add($balance->reserved_balance, $amount);

            if (! $balance->update([
                'available_balance' => $newAvailable,
                'reserved_balance' => $newReserved,
                'as_of' => now(),
                'raw_data' => $this->withLedgerMetadata($balance->raw_data, [
                    'last_hold_reference' => $reference,
                    'last_hold_transfer_id' => $transfer->id,
                ]),
            ])) {
                throw new RuntimeException('Transfer wallet book update was not persisted.');
            }

            $entry = $this->createEntry(
                transfer: $transfer,
                balance: $balance->fresh(),
                reference: $reference,
                entryType: 'hold',
                amount: $this->negative($amount),
                balanceAfter: $newAvailable,
                description: 'Transfer funds reserved before provider submission.',
            );

            $this->mergeTransferWalletData($transfer, [
                'balance_id' => $balance->id,
                'hold_reference' => $reference,
                'held_amount' => $amount,
                'held_at' => now()->toISOString(),
            ]);

            return $entry;
        });
    }

    public function settleTransfer(Transfer $transfer): ?LedgerEntry
    {
        if (! $this->enabled()) {
            return null;
        }

        return OwnerFirst::transfer($transfer, function () use ($transfer): LedgerEntry {
            $transfer = $this->lockTransfer($transfer);
            $reference = $this->reference($transfer, 'debit');

            $entries = $this->lifecycleEntries($transfer);
            if ($entries->has('release')) {
                throw new RuntimeException('A released transfer hold cannot be settled.');
            }
            [$balance, $amount] = $this->assertHoldIdentity($transfer, $entries);
            if ($entries->has('debit')) {
                return $entries->get('debit');
            }

            if ($this->compare($balance->reserved_balance, $amount) < 0) {
                throw new RuntimeException('Reserved balance is not sufficient to settle this transfer.');
            }

            $newReserved = $this->subtract($balance->reserved_balance, $amount);
            $newLedger = $this->subtract($balance->ledger_balance, $amount);

            if (! $balance->update([
                'ledger_balance' => $newLedger,
                'reserved_balance' => $newReserved,
                'as_of' => now(),
                'raw_data' => $this->withLedgerMetadata($this->invalidateNiumSnapshot($balance), [
                    'last_debit_reference' => $reference,
                    'last_debit_transfer_id' => $transfer->id,
                ]),
            ])) {
                throw new RuntimeException('Transfer wallet book update was not persisted.');
            }

            $entry = $this->createEntry(
                transfer: $transfer,
                balance: $balance->fresh(),
                reference: $reference,
                entryType: 'debit',
                amount: $this->negative($amount),
                balanceAfter: $newLedger,
                description: 'Transfer settled after provider completion.',
            );

            $this->mergeTransferWalletData($transfer, [
                'debit_reference' => $reference,
                'settled_amount' => $amount,
                'settled_at' => now()->toISOString(),
            ]);

            return $entry;
        });
    }

    public function releaseTransferHold(Transfer $transfer, string $reason = 'Transfer hold released.'): ?LedgerEntry
    {
        if (! $this->enabled()) {
            return null;
        }

        return OwnerFirst::transfer($transfer, function () use ($transfer, $reason): ?LedgerEntry {
            $transfer = $this->lockTransfer($transfer);
            $reference = $this->reference($transfer, 'release');

            $entries = $this->lifecycleEntries($transfer);
            if ($entries->isEmpty()) {
                // A never-reserved instruction has nothing to release. Claimed
                // wallet receipts without their journal are not this no-op case.
                $this->assertNoMissingHold($transfer);

                return null;
            }
            if ($entries->has('debit')) {
                throw new RuntimeException('A debited transfer hold cannot be released.');
            }
            [$balance, $amount] = $this->assertHoldIdentity($transfer, $entries);
            if ($entries->has('release')) {
                return $entries->get('release');
            }
            if ($this->compare($balance->reserved_balance, $amount) < 0) {
                throw new RuntimeException('Reserved balance is not sufficient to release this transfer hold.');
            }

            $newAvailable = $this->add($balance->available_balance, $amount);
            $newReserved = $this->subtract($balance->reserved_balance, $amount);

            if (! $balance->update([
                'available_balance' => $newAvailable,
                'reserved_balance' => $newReserved,
                'as_of' => now(),
                'raw_data' => $this->withLedgerMetadata($this->invalidateNiumSnapshot($balance), [
                    'last_release_reference' => $reference,
                    'last_release_transfer_id' => $transfer->id,
                ]),
            ])) {
                throw new RuntimeException('Transfer wallet book update was not persisted.');
            }

            $entry = $this->createEntry(
                transfer: $transfer,
                balance: $balance->fresh(),
                reference: $reference,
                entryType: 'release',
                amount: $amount,
                balanceAfter: $newAvailable,
                description: $reason,
            );

            $this->mergeTransferWalletData($transfer, [
                'release_reference' => $reference,
                'released_amount' => $amount,
                'released_at' => now()->toISOString(),
            ]);

            return $entry;
        });
    }

    /** Local validation before an atomic administrative rejection receipt/status mutation. */
    public function assertTransferHoldReleasable(Transfer $transfer): void
    {
        OwnerFirst::current([$transfer->user_id]);
        OwnerFirst::transfer($transfer, function () use ($transfer): void {
            if (! $this->enabled()) return;
            $transfer = $this->lockTransfer($transfer);
            $entries = $this->lifecycleEntries($transfer);
            if ($entries->isEmpty()) {
                $this->assertNoMissingHold($transfer);
                return;
            }
            if ($entries->has('debit')) throw new RuntimeException('A debited transfer hold cannot be released.');
            [$balance, $amount] = $this->assertHoldIdentity($transfer, $entries);
            if (! $entries->has('release') && $this->compare($balance->reserved_balance, $amount) < 0) {
                throw new RuntimeException('Reserved balance is not sufficient to release this transfer hold.');
            }
        });
    }

    /** Called inside Nium's locked submission transaction; never creates a hold. */
    public function assertTransferReserved(Transfer $transfer, string $providerWallet): LedgerEntry
    {
        OwnerFirst::current([$transfer->user_id]);
        return OwnerFirst::transfer($transfer, function () use ($transfer, $providerWallet): LedgerEntry {
            if (! $this->enabled()) {
                throw new RuntimeException('An active wallet reservation transaction is required before Nium submission.');
            }
            $transfer = $this->lockTransfer($transfer);
            $this->assertReservable($transfer);
            $entries = $this->lifecycleEntries($transfer);
            [$balance] = $this->assertHeldLifecycle($transfer, $entries);
            if ($balance->external_account_id !== $providerWallet) {
                throw new RuntimeException('Transfer hold wallet does not match the Nium submission wallet.');
            }

            return $entries->get('hold');
        });
    }

    /**
     * Cleanup authority is local to the call that INSERTed this hold. A loaded
     * duplicate has wasRecentlyCreated=false and never grants cleanup authority.
     * The caller must additionally supply a conclusive typed no-wire outcome.
     */
    public function releaseOwnedTransferHoldBeforeWire(
        Transfer $transfer, LedgerEntry $createdHold, ?string $noWireOperationKey = null,
    ): ?LedgerEntry {
        if (! $this->enabled() || ! $createdHold->wasRecentlyCreated) {
            return null;
        }

        return OwnerFirst::transfer($transfer, function () use ($transfer, $createdHold, $noWireOperationKey): ?LedgerEntry {
            $transfer = $this->lockTransfer($transfer);
            if (filled($transfer->external_transfer_id) || filled($transfer->external_payment_id)
                || $transfer->submitted_at !== null || $transfer->provider_status_at !== null) {
                return null;
            }
            if ($noWireOperationKey === null) {
                // Preflight never committed a submission claim. A competing
                // request that did so fences cleanup even while its POST runs.
                if (! in_array($transfer->status, ['draft', 'approval_required', 'approved'], true)
                    || filled($transfer->provider_operation_key)) {
                    return null;
                }
            } elseif ($noWireOperationKey === '' || $transfer->provider_operation_key !== $noWireOperationKey
                || $transfer->status !== 'failed'
                || ! in_array($transfer->failure_code, ['remittance_dispatch_held', 'payout_terms_expired_or_changed'], true)) {
                return null;
            }
            $entries = $this->lifecycleEntries($transfer);
            $this->assertHeldLifecycle($transfer, $entries);
            if ((string) $entries->get('hold')->id !== (string) $createdHold->id) {
                throw new RuntimeException('Submission cleanup does not own this transfer hold.');
            }

            return $this->releaseTransferHold($transfer, 'Transfer hold released after proven no-wire submission failure.');
        });
    }

    /** Transfer row lock serializes all supported writers; financial journals are never rewritten. */
    private function lifecycleEntries(Transfer $transfer): Collection
    {
        $references = array_map(fn (string $event): string => $this->reference($transfer, $event), ['hold', 'debit', 'release']);
        $rows = LedgerEntry::query()->where(function ($query) use ($transfer, $references): void {
            $query->where(fn ($source) => $source->where('source_type', 'transfer')->where('source_id', (string) $transfer->id))
                ->orWhereIn('reference', $references);
        })->get();
        $entries = collect();
        foreach ($rows as $entry) {
            if (! in_array($entry->entry_type, ['hold', 'debit', 'release'], true)
                || $entry->reference !== $this->reference($transfer, $entry->entry_type)
                || $entry->source_type !== 'transfer' || $entry->source_id !== (string) $transfer->id
                || $entry->status !== 'posted' || $entries->has($entry->entry_type)) {
                throw new RuntimeException('Transfer reservation journal evidence is missing or contradictory.');
            }
            $entries->put($entry->entry_type, $entry);
        }
        if (($entries->isNotEmpty() && ! $entries->has('hold'))
            || ($entries->has('debit') && $entries->has('release'))) {
            throw new RuntimeException('Transfer reservation journal lifecycle is contradictory.');
        }

        return $entries;
    }

    private function assertNoMissingHold(Transfer $transfer): void
    {
        $wallet = (array) ($transfer->raw_data['wallet'] ?? []);
        foreach (['hold_reference', 'held_amount', 'debit_reference', 'release_reference'] as $field) {
            if (array_key_exists($field, $wallet)) {
                throw new RuntimeException('Transfer wallet receipt has no matching hold journal.');
            }
        }
    }

    private function assertReservable(Transfer $transfer): void
    {
        if (! in_array($transfer->status, ['draft', 'approval_required', 'approved'], true)
            || filled($transfer->provider_operation_key) || filled($transfer->external_transfer_id)
            || filled($transfer->external_payment_id) || $transfer->submitted_at !== null
            || $transfer->provider_status_at !== null) {
            throw new RuntimeException('Transfer has already entered submission or a terminal lifecycle.');
        }
    }

    /** @return array{Balance, string} */
    private function assertHeldLifecycle(Transfer $transfer, Collection $entries, bool $reservation = false): array
    {
        if ($entries->has('release') || $entries->has('debit')) {
            throw new RuntimeException('Released or debited transfer holds cannot be reused as active reservations.');
        }
        [$balance, $amount] = $this->assertHoldIdentity($transfer, $entries, $reservation);
        if ($this->compare($balance->reserved_balance, $amount) < 0) {
            throw new RuntimeException('Reserved balance is not sufficient for this transfer hold.');
        }

        return [$balance, $amount];
    }

    /**
     * Validate frozen journal ownership before any idempotent return or mutation.
     * balance_id is the original wallet binding for existing journals. New entries
     * additionally retain the external wallet ID; historical journals are not rewritten.
     *
     * @return array{Balance, string}
     */
    private function assertHoldIdentity(Transfer $transfer, Collection $entries, bool $reservation = false): array
    {
        $this->assertReservationReceiptIdentity($transfer, $entries);
        $balance = $this->lockTransferBalance($transfer, $reservation);
        $this->assertReservationJournalIdentity($transfer, $entries, $balance);

        return [$balance, $this->positiveAmount($transfer)];
    }

    /** Read existing obligations under the owner's root; never reserves, settles or releases funds. */
    public function outstandingReservationAmount(Transfer $transfer, Balance $balance): string
    {
        OwnerFirst::current([$balance->user_id]);
        if ((string) $transfer->user_id !== (string) $balance->user_id
            || (string) $transfer->provider_id !== (string) $balance->provider_id
            || strtoupper((string) $transfer->source_currency) !== $balance->currency) {
            throw new RuntimeException('Transfer reservation wallet ownership is inconsistent.');
        }
        $entries = $this->lifecycleEntries($transfer);
        if ($entries->isEmpty()) {
            $this->assertNoMissingHold($transfer);
            return '0.00000000';
        }
        $this->assertReservationJournalIdentity($transfer, $entries, $balance);
        // Match the frozen wallet selection used by lockTransferBalance, without
        // taking account/provider/transfer locks after the caller's wallet lock.
        // All supported mutations already serialize on this authenticated owner root.
        if (NiumTransferReviewService::applies($transfer)) {
            $account = $transfer->user->providerAccounts()->useWritePdo()
                ->where('provider_id', $transfer->provider_id)->firstOrFail();
            $wallet = $transfer->fxQuote?->raw_data['provider_context']['wallet'] ?? $account->external_account_id;
            if ($wallet !== $balance->external_account_id) {
                throw new RuntimeException('Transfer reservation provider wallet is inconsistent.');
            }
        }
        foreach (['debit' => 'settled_amount', 'release' => 'released_amount'] as $event => $amountKey) {
            $receipt = (array) ($transfer->raw_data['wallet'] ?? []);
            if (! $entries->has($event) && (array_key_exists($event.'_reference', $receipt) || array_key_exists($amountKey, $receipt))) {
                throw new RuntimeException('Transfer closure receipt has no matching journal.');
            }
        }
        foreach (['debit' => 'settled_amount', 'release' => 'released_amount'] as $event => $amountKey) {
            if ($entries->has($event)) {
                if (($event === 'release' && $transfer->status === 'completed')
                    || ($event === 'debit' && in_array($transfer->status, ['failed', 'cancelled', 'rejected'], true))) {
                    throw new RuntimeException('Transfer terminal status contradicts its financial closure.');
                }
                $receipt = (array) ($transfer->raw_data['wallet'] ?? []);
                if (($receipt[$event.'_reference'] ?? null) !== $entries->get($event)->reference
                    || $this->decimal($receipt[$amountKey] ?? null) !== $this->positiveAmount($transfer)) {
                    throw new RuntimeException('Transfer closure receipt does not match its journal.');
                }
                return '0.00000000';
            }
        }
        if (in_array($transfer->status, ['completed', 'failed', 'cancelled', 'rejected'], true)) {
            throw new RuntimeException('Terminal transfer has an unclosed hold.');
        }
        return $this->positiveAmount($transfer);
    }

    private function assertReservationJournalIdentity(Transfer $transfer, Collection $entries, Balance $balance): void
    {
        $amount = $this->assertReservationReceiptIdentity($transfer, $entries);
        $this->assertBooks($balance);
        foreach ($entries as $event => $entry) {
            $expected = $event === 'release' ? $amount : $this->negative($amount);
            if ((string) $entry->balance_id !== (string) $balance->id
                || (string) $entry->user_id !== (string) $transfer->user_id
                || (string) $entry->provider_id !== (string) $transfer->provider_id
                || $entry->currency !== strtoupper((string) $transfer->source_currency)
                || $this->decimal($entry->amount) !== $expected || $entry->balance_after === null
                || (array_key_exists('wallet_id', $entry->raw_data ?? [])
                    && $entry->raw_data['wallet_id'] !== $balance->external_account_id)) {
                throw new RuntimeException('Transfer financial identity or amount does not match its frozen journal.');
            }
        }
    }

    private function assertReservationReceiptIdentity(Transfer $transfer, Collection $entries): string
    {
        $hold = $entries->get('hold');
        if ($hold === null) {
            throw new RuntimeException('An own hold journal is required for this transfer.');
        }
        $wallet = (array) ($transfer->raw_data['wallet'] ?? []);
        $amount = $this->positiveAmount($transfer);
        if ((string) ($wallet['balance_id'] ?? '') !== (string) $hold->balance_id
            || ($wallet['hold_reference'] ?? null) !== $hold->reference
            || $this->decimal($wallet['held_amount'] ?? null) !== $amount) {
            throw new RuntimeException('Transfer wallet receipt does not match its frozen hold.');
        }
        return $amount;
    }

    private function positiveAmount(Transfer $transfer): string
    {
        $amount = $this->decimal($transfer->source_amount);
        if ($this->compare($amount, '0') <= 0) {
            throw new RuntimeException('Transfer reservation amount must be positive.');
        }

        return $amount;
    }

    private function assertBooks(Balance $balance): void
    {
        if ($this->compare($balance->ledger_balance, $this->add($balance->available_balance, $balance->reserved_balance)) !== 0) {
            throw new RuntimeException(NiumBalanceOwnership::hasDynamicBooks($balance)
                ? 'Dynamic-history wallet book balances are inconsistent.' : 'Wallet book balances are inconsistent.');
        }
        if ($this->compare($balance->available_balance, '0') < 0
            || $this->compare($balance->reserved_balance, '0') < 0) {
            throw new RuntimeException('Wallet book balances cannot be negative.');
        }
    }

    public function applyTransferTerminalStatus(Transfer $transfer): void
    {
        if ($transfer->status === 'completed') {
            $this->settleTransfer($transfer);

            return;
        }

        if (in_array($transfer->status, ['failed', 'cancelled', 'rejected'], true)) {
            $this->releaseTransferHold($transfer, 'Transfer hold released after terminal status.');
        }
    }

    private function lockTransfer(Transfer $transfer): Transfer
    {
        OwnerFirst::current([$transfer->user_id]);
        $locked = Transfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
        if ((string) $locked->user_id !== (string) $transfer->user_id
            || (string) $locked->provider_id !== (string) $transfer->provider_id) {
            throw new \App\Services\Wallet\Concurrency\OwnerBindingChanged('Transfer financial binding changed.');
        }

        return $locked;
    }

    private function lockTransferBalance(Transfer $transfer, bool $reservation = false): Balance
    {
        $wallet = (array) (($transfer->raw_data ?? [])['wallet'] ?? []);
        $balanceId = $wallet['balance_id'] ?? null;

        $query = Balance::query()
            ->where('user_id', $transfer->user_id)
            ->where('provider_id', $transfer->provider_id)
            ->where('currency', strtoupper((string) $transfer->source_currency))
            ->lockForUpdate();

        if (NiumTransferReviewService::applies($transfer)) {
            $account = $transfer->user->providerAccounts()->where('provider_id', $transfer->provider_id)->lockForUpdate()->firstOrFail();
            $boundWallet = $transfer->fxQuote?->raw_data['provider_context']['wallet'] ?? $account->external_account_id;
            if ($reservation && (! is_string($account->external_account_id) || $account->external_account_id === ''
                || $boundWallet !== $account->external_account_id)) {
                throw new RuntimeException('Nium reservation wallet binding does not match the provider account.');
            }
            $walletId = $balanceId !== null
                ? $boundWallet
                : $account->external_account_id;
            $query->where('external_account_id', $walletId);
        }

        if ($reservation && ! NiumTransferReviewService::applies($transfer)
            && strtolower((string) $transfer->provider?->code) === 'nium') {
            $account = $transfer->user->providerAccounts()->where('provider_id', $transfer->provider_id)->lockForUpdate()->firstOrFail();
            if (! is_string($account->external_account_id) || $account->external_account_id === '') {
                throw new RuntimeException('Nium reservation wallet binding is missing.');
            }
            $query->where('external_account_id', $account->external_account_id);
        }

        if ($balanceId !== null) {
            $query->whereKey($balanceId);
        } else {
            $query->latest('as_of')->latest('id');
        }

        // J's provider FK must not first request its KEY SHARE after holding B.
        \App\Models\IntegrationProvider::query()->whereKey($transfer->provider_id)->lock('for key share')->firstOrFail();
        $balance = $query->first();

        if ($balance === null) {
            throw new RuntimeException('A synced wallet balance is required before submitting this transfer.');
        }

        return $balance;
    }

    private function createEntry(
        Transfer $transfer,
        Balance $balance,
        string $reference,
        string $entryType,
        string $amount,
        string $balanceAfter,
        string $description,
    ): LedgerEntry {
        OwnerFirst::current([$transfer->user_id]);
        $entry = LedgerEntry::query()->create([
            'balance_id' => $balance->id,
            'user_id' => $transfer->user_id,
            'provider_id' => $transfer->provider_id,
            'reference' => $reference,
            'entry_type' => $entryType,
            'status' => 'posted',
            'currency' => strtoupper((string) $transfer->source_currency),
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'source_type' => 'transfer',
            'source_id' => (string) $transfer->id,
            'description' => $description,
            'posted_at' => now(),
            'raw_data' => [
                'wallet_id' => $balance->external_account_id,
                'transfer_no' => $transfer->transfer_no,
                'external_transfer_id' => $transfer->external_transfer_id,
                'external_payment_id' => $transfer->external_payment_id,
            ],
        ]);
        if (! $entry->exists) {
            throw new RuntimeException('Transfer journal entry was not persisted.');
        }

        return $entry;
    }

    private function mergeTransferWalletData(Transfer $transfer, array $walletData): void
    {
        $rawData = (array) ($transfer->raw_data ?? []);
        $rawData['wallet'] = array_merge((array) ($rawData['wallet'] ?? []), $walletData);

        if (! $transfer->update(['raw_data' => $rawData])) {
            throw new RuntimeException('Transfer wallet receipt was not persisted.');
        }
    }

    private function invalidateNiumSnapshot(Balance $balance): array
    {
        return $balance->provider?->code === 'nium'
            ? \App\Services\Nium\DynamicConfirmation\DynamicPayoutWalletSnapshot::invalidatedRaw($balance->raw_data ?? [])
            : ($balance->raw_data ?? []);
    }

    private function withLedgerMetadata(?array $rawData, array $metadata): array
    {
        $rawData ??= [];
        $rawData['_origin_ledger'] = array_merge((array) ($rawData['_origin_ledger'] ?? []), $metadata);

        return $rawData;
    }

    private function reference(Transfer $transfer, string $event): string
    {
        return "transfer:{$transfer->id}:{$event}";
    }

    private function enabled(): bool
    {
        return (bool) config('wallet.ledger.enabled', true);
    }

    private function decimal(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value))
            || preg_match('/^-?[0-9]+(?:\.[0-9]{1,8})?$/D', (string) $value) !== 1) {
            throw new RuntimeException('Wallet ledger amounts must be exact decimals with at most eight places.');
        }
        $normalized = (string) $value;

        return bcadd($normalized, '0', self::SCALE);
    }

    private function add(mixed $left, mixed $right): string
    {
        return bcadd($this->decimal($left), $this->decimal($right), self::SCALE);
    }

    private function subtract(mixed $left, mixed $right): string
    {
        return bcsub($this->decimal($left), $this->decimal($right), self::SCALE);
    }

    private function negative(mixed $value): string
    {
        return bcsub('0', $this->decimal($value), self::SCALE);
    }

    private function compare(mixed $left, mixed $right): int
    {
        return bccomp($this->decimal($left), $this->decimal($right), self::SCALE);
    }
}
