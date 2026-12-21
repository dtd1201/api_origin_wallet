<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{Balance, LedgerEntry, NiumDynamicIntent, NiumDynamicReservation, Transfer};
use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Services\Wallet\LedgerService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Validates existing shared-wallet obligations. No financial authority, writes or provider I/O. */
final class SharedWalletReservationInvariant
{
    public static function assertConsistent(Balance $wallet): void
    {
        OwnerFirst::current([$wallet->user_id]);
        // Callers already lock the wallet after the owner. Never acquire peer owner,
        // transfer, account or provider locks here: owner serialization stabilizes
        // the supported journals, while invalid foreign bindings fail closed.
        $current = Balance::query()->useWritePdo()->findOrFail($wallet->id);
        foreach (['user_id', 'provider_id', 'external_account_id', 'currency',
            'ledger_balance', 'reserved_balance', 'available_balance'] as $key) {
            if ((string) $current->$key !== (string) $wallet->$key) self::refuse();
        }
        if ($wallet->currency !== 'USD' || ! is_string($wallet->external_account_id) || $wallet->external_account_id === '') self::refuse();
        $ledger = self::money($wallet->ledger_balance);
        $reserved = self::money($wallet->reserved_balance);
        $available = self::money($wallet->available_balance);
        if ($ledger->isNegative() || $reserved->isNegative() || $available->isNegative()
            || ! $ledger->minus($reserved)->isEqualTo($available)) self::refuse();

        // Include malformed reservation rows as well as their declared wallet.
        // A foreign-wallet entry carrying this external wallet must not disappear
        // from the inventory merely because its balance_id was changed.
        $entries = LedgerEntry::query()->useWritePdo()->where(fn ($q) => $q->where('balance_id', $wallet->id)
            ->orWhere('raw_data->wallet_id', $wallet->external_account_id))
            ->where(fn ($q) => $q->whereIn('source_type', ['transfer', 'nium_dynamic_reservation'])
                ->orWhereIn('entry_type', ['hold', 'release'])->orWhere('reference', 'like', 'transfer:%')
                ->orWhere('reference', 'like', 'dynamic:%'))->get();
        foreach ($entries as $entry) {
            if (! in_array($entry->source_type, ['transfer', 'nium_dynamic_reservation'], true)
                || (string) $entry->user_id !== (string) $wallet->user_id
                || (string) $entry->provider_id !== (string) $wallet->provider_id
                || (string) $entry->balance_id !== (string) $wallet->id || $entry->currency !== $wallet->currency) self::refuse();
        }
        $transferIds = $entries->where('source_type', 'transfer')->pluck('source_id')->unique()->all();
        $transfers = Transfer::query()->useWritePdo()->where(fn ($q) => $q
            ->where('raw_data->wallet->balance_id', (string) $wallet->id)->orWhereIn('id', $transferIds))->get();
        if (array_diff($transferIds, $transfers->modelKeys()) !== []) self::refuse();
        $total = BigDecimal::zero();
        $books = app(LedgerService::class);
        foreach ($transfers as $transfer) $total = $total->plus($books->outstandingReservationAmount($transfer, $wallet));

        $reservationIds = $entries->where('source_type', 'nium_dynamic_reservation')->pluck('source_id')->unique()->all();
        $intents = NiumDynamicIntent::query()->useWritePdo()->where('balance_id', $wallet->id)
            ->orWhere(fn ($q) => $q->where('provider_id', $wallet->provider_id)->where('source_wallet', $wallet->external_account_id))->get();
        $reservations = NiumDynamicReservation::query()->useWritePdo()->where('balance_id', $wallet->id)
            ->orWhereIn('id', $reservationIds)->orWhereIn('intent_id', $intents->modelKeys())->get();
        if (array_diff($reservationIds, $reservations->modelKeys()) !== []
            || array_diff($intents->modelKeys(), $reservations->pluck('intent_id')->all()) !== []) self::refuse();
        foreach ($reservations as $reservation) {
            $intent = NiumDynamicIntent::query()->useWritePdo()->findOrFail($reservation->intent_id);
            if ((string) $intent->user_id !== (string) $wallet->user_id
                || (string) $intent->provider_id !== (string) $wallet->provider_id
                || (string) $intent->balance_id !== (string) $wallet->id || $intent->source_wallet !== $wallet->external_account_id
                || $intent->source_currency !== $wallet->currency || (string) $reservation->balance_id !== (string) $wallet->id
                || $reservation->currency !== $wallet->currency
                || ! self::money($reservation->amount)->isEqualTo(self::money($intent->total_debit))) self::refuse();
            if ((int) $intent->execution_contract_version === 2) {
                DynamicFinancialExecutionV2Request::scope($intent);
                DynamicFinancialExecutionV2Contract::reservationDebit($intent);
                DB::select('SELECT nium_v2_assert_graph(?, false)', [$intent->id]);
                DB::select('SELECT nium_v2_assert_financial(?)', [$intent->id]);
            } else {
                self::assertHistoricalReservation($intent, $reservation, $wallet);
            }
            if ($reservation->state === 'held') $total = $total->plus(self::money($reservation->amount));
            elseif (! in_array($reservation->state, ['consumed', 'released'], true)) self::refuse();
        }
        // Count each obligation once, not its hold ledger entry a second time.
        if (! $reserved->isEqualTo($total)) self::refuse();
    }

    private static function assertHistoricalReservation(NiumDynamicIntent $i, NiumDynamicReservation $r, Balance $wallet): void
    {
        DynamicPayoutExecutionContract::assertHistoricalReader($i);
        // V1 fingerprints use original snapshot order and PHP's default escaping.
        if (hash('sha256', json_encode($i->confirmed_terms, JSON_THROW_ON_ERROR)) !== $i->terms_fingerprint) self::refuse();
        $authorized = $i->confirmed_terms['financial_terms']['wallet_debit'] ?? [];
        if (($authorized['currency'] ?? null) !== $wallet->currency
            || ! self::money($authorized['amount'] ?? '0')->isEqualTo(self::money($r->amount))) self::refuse();
        $rows = LedgerEntry::query()->useWritePdo()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('source_type', 'nium_dynamic_reservation')->where('source_id', $r->id))
            ->orWhere('raw_data->intent_id', $i->id)->orWhereIn('reference', array_map(
                fn ($event) => 'dynamic:'.$r->id.':'.$event, ['hold','debit','release'])))->get();
        $expected = ['hold' => $r->hold_entry_id];
        if ($r->state === 'consumed' && $r->debit_entry_id !== null && $r->release_entry_id === null) $expected['debit'] = $r->debit_entry_id;
        elseif ($r->state === 'released' && $r->release_entry_id !== null && $r->debit_entry_id === null) $expected['release'] = $r->release_entry_id;
        elseif ($r->state !== 'held' || $r->debit_entry_id !== null || $r->release_entry_id !== null) self::refuse();
        if ($rows->count() !== count($expected)) self::refuse();
        foreach ($expected as $type => $id) {
            $e = $rows->firstWhere('id', $id);
            if ($e === null || $e->source_type !== 'nium_dynamic_reservation' || $e->source_id !== $r->id
                || (string) $e->balance_id !== (string) $wallet->id || (string) $e->user_id !== (string) $i->user_id
                || (string) $e->provider_id !== (string) $i->provider_id || $e->currency !== $wallet->currency
                || $e->entry_type !== $type || $e->status !== 'posted' || $e->reference !== 'dynamic:'.$r->id.':'.$type
                || ($e->raw_data['intent_id'] ?? null) !== $i->id || ($e->raw_data['terms_fingerprint'] ?? null) !== $i->terms_fingerprint
                || ! BigDecimal::of($e->amount)->isEqualTo($type === 'release' ? self::money($r->amount) : self::money($r->amount)->negated())) self::refuse();
        }
    }

    private static function money(string $amount): BigDecimal
    {
        try { return BigDecimal::of(DynamicReservationLedger::storage($amount)); }
        catch (\InvalidArgumentException) { self::refuse(); }
    }

    private static function refuse(): never
    { C::refuse('dynamic_v2_financial_books_inconsistent'); }
}
