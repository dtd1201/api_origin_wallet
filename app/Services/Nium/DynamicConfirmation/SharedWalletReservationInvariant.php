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
    public const LOCAL_ONLY = 'LOCAL_ONLY';
    public const PROVIDER_REFLECTED_VERIFIED = 'PROVIDER_REFLECTED_VERIFIED';
    public const PROVIDER_REFLECTION_UNVERIFIED = 'PROVIDER_REFLECTION_UNVERIFIED';
    public const TERMINAL_ACCOUNTED = 'TERMINAL_ACCOUNTED';
    public const AMBIGUOUS_OR_CONTRADICTORY = 'AMBIGUOUS_OR_CONTRADICTORY';

    public static function assertConsistent(Balance $wallet): void
    { self::inventory($wallet); }

    /**
     * Current owned journal inventory under the caller's owner/wallet locks.
     * Classification describes local accounting/submission only, never provider inclusion.
     * Invalid graphs throw; a valid graph with an unknown wire outcome remains fully in U.
     * No supported provider contract can currently issue PROVIDER_REFLECTED_VERIFIED.
     *
     * @return array{reserved: string, reflected: string, unreflected: string, commitments: array<string, array{classification: string, amount: string, outstanding: string}>}
     */
    public static function inventory(Balance $wallet): array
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
        $commitments = [];
        $books = app(LedgerService::class);
        foreach ($transfers as $transfer) {
            $outstanding = $books->outstandingReservationAmount($transfer, $wallet);
            $total = $total->plus($outstanding);
            // A never-reserved transfer is not a terminal-accounted commitment.
            if (! $entries->contains(fn ($e) => $e->source_type === 'transfer' && $e->source_id === (string) $transfer->id)) continue;
            $commitments['transfer:'.$transfer->id] = [
                'classification' => self::money($outstanding)->isZero() ? self::TERMINAL_ACCOUNTED : self::standardState($transfer),
                'amount' => (string) self::money((string) $transfer->source_amount)->toScale(8), 'outstanding' => $outstanding];
        }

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
            $commitments['nium_dynamic_reservation:'.$reservation->id] = [
                'classification' => $reservation->state === 'held' ? self::dynamicState($intent) : self::TERMINAL_ACCOUNTED,
                'amount' => (string) self::money($reservation->amount)->toScale(8),
                'outstanding' => $reservation->state === 'held' ? (string) self::money($reservation->amount)->toScale(8) : '0.00000000'];
        }
        // Count each obligation once, not its hold ledger entry a second time.
        if (! $reserved->isEqualTo($total)) self::refuse();
        // R=I+U. Neither statuses, operation references, wallet hashes nor caller flags can reduce U.
        return ['reserved' => (string) $reserved->toScale(8), 'reflected' => '0.00000000',
            'unreflected' => (string) $total->toScale(8), 'commitments' => $commitments];
    }

    private static function standardState(Transfer $transfer): string
    {
        if (in_array($transfer->status, ['submitting', 'submission_unknown'], true)) return self::AMBIGUOUS_OR_CONTRADICTORY;
        if (in_array($transfer->status, ['draft', 'approval_required', 'approved'], true)
            && ! filled($transfer->provider_operation_key) && ! filled($transfer->external_transfer_id)
            && ! filled($transfer->external_payment_id) && $transfer->submitted_at === null
            && $transfer->provider_status_at === null && ! filled($transfer->provider_status)) return self::LOCAL_ONLY;
        return self::PROVIDER_REFLECTION_UNVERIFIED;
    }

    private static function dynamicState(NiumDynamicIntent $intent): string
    {
        $outbox = $intent->outbox()->useWritePdo()->first();
        if ($outbox === null || in_array($outbox->state, ['ambiguous', 'exception'], true)
            || $outbox->exception_code !== null || $outbox->financial_state === 'discrepancy'
            || ($outbox->state === 'claimed' && $outbox->attempts !== 0)) return self::AMBIGUOUS_OR_CONTRADICTORY;
        if (in_array($outbox->state, ['held', 'eligible', 'claimed'], true) && $outbox->attempts === 0
            && $outbox->submission_started_at === null && $outbox->provider_reference === null
            && $outbox->provider_status === null) return self::LOCAL_ONLY;
        return self::PROVIDER_REFLECTION_UNVERIFIED;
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
