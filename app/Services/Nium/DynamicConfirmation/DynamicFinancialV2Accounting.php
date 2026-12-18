<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{Balance, LedgerEntry, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** V2 financial effects on the existing wallet/ledger. Every entry requires a reciprocal immutable receipt. */
final class DynamicFinancialV2Accounting
{
    public function apply(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r,
        VerifiedFinancialV2Observation $evidence): void
    {
        OwnerFirst::current([$i->user_id]);
        $evidence->assertBinding($i, $o);
        DB::select('SELECT nium_v2_assert_graph(?, false)', [$i->id]);
        $d = $evidence->snapshot();
        // The Approved-billing path depends on a PAID observation that may change during GET.
        // Recheck it under the existing owner/outbox locks before any financial effect.
        if ($d['contract_reference'] === NiumFinancialV2EvidenceSource::PAID_STATUS_CONTRACT && $o->provider_status !== 'PAID') {
            $this->unavailable($i, $o, ['stale_paid_status_observation' => $d], 'dynamic_v2_paid_status_changed_before_settlement');
            return;
        }
        $previous = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)
            ->where('verified', true)->orderByDesc('observed_at')->first();
        $observation = $this->observation($i, $d, $evidence->fingerprint(), true, $d['observed_at']);
        if ($previous !== null && C::instant($d['observed_at']) < new \DateTimeImmutable($previous->observed_at)) {
            return; // Retain stale evidence without regressing status, money or financial exception state.
        }
        $this->status($o, $d['provider_status']);
        $wallet = $this->wallet($i);
        $this->books($wallet);
        $existing = DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->where('kind', 'settlement')->first();
        $debit = $d['debit'];
        if (! $debit['complete']) {
            if ($existing === null) {
                $this->pending($o, $r, $d['credits'] !== [] ? 'dynamic_v2_refund_before_settlement' : 'dynamic_v2_actual_debit_incomplete');
                return;
            }
            // A later credit receipt need not repeat the complete original debit. Its obligation
            // is already immutable; any debit components it does repeat must agree with that receipt.
            $originalDebit = json_decode($existing->document, true, 512, JSON_THROW_ON_ERROR)['actual'];
            $consistent = ($debit['principal'] === null || C::canonical($debit['principal']) === C::canonical($originalDebit['principal']))
                && ($debit['destination'] === null || C::canonical($debit['destination']) === C::canonical($originalDebit['destination']));
            foreach ($debit['fees'] as $fee) $consistent = $consistent && in_array(C::canonical($fee), C::canonical($originalDebit['fees']), true);
            if (! $consistent) { $this->discrepancy($o, 'dynamic_v2_settled_debit_conflict'); return; }
            $debit = $originalDebit;
        }
        $terms = $i->confirmed_terms['financial_authority']['terms'];
        $movements = [$debit['principal'], ...$debit['fees']];
        $total = BigDecimal::zero(); foreach ($movements as $m) $total = $total->plus($m['amount']);
        $feeMap = [];
        foreach ($debit['fees'] as $fee) {
            if (isset($feeMap[$fee['fee_id']])) { $this->discrepancy($o, 'dynamic_v2_fee_identity_conflict'); return; }
            $feeMap[$fee['fee_id']] = $fee['amount'];
        }
        $expected = array_column($terms['fees'], 'amount', 'id');
        $matched = count($expected) === count($feeMap);
        foreach ($expected as $id => $amount) $matched = $matched && isset($feeMap[$id]) && BigDecimal::of($amount)->isEqualTo($feeMap[$id]);
        $matched = $matched && $total->isEqualTo($i->total_debit)
            && BigDecimal::of($debit['principal']['amount'])->isEqualTo($terms['principal'])
            && $debit['destination']['currency'] === $i->destination_currency
            && BigDecimal::of($debit['destination']['amount'])->isEqualTo(\App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::destination($terms));
        if (! $matched) {
            // Actual movements remain in the immutable observation, including above-consent debits.
            // Exact consent permits no silent underspend settlement or above-consent charge.
            $this->discrepancy($o, 'dynamic_v2_actual_debit_discrepancy'); return;
        }
        if ($r->state === 'released') { $this->discrepancy($o, 'dynamic_v2_debit_after_unsent_release'); return; }
        if ($existing === null) {
            foreach ($movements as $m) {
                if ($this->existingMovement($i, $m['id']) !== null) {
                    $this->discrepancy($o, 'dynamic_v2_debit_identity_conflict'); return;
                }
            }
            if ($r->state !== 'held') C::refuse('dynamic_v2_financial_reservation_invalid');
            $receiptId = (string) Str::uuid();
            $before = $this->bookSnapshot($wallet);
            $amount = DynamicReservationLedger::storage((string) $total, true);
            $this->changeBooks($wallet, BigDecimal::of($amount)->negated(), BigDecimal::of($r->amount)->negated());
            $entry = $this->entry($i, $r, $wallet, $receiptId, 'debit', '-'.$amount);
            $this->receipt($i, $o, $r, $wallet, $receiptId, 'settlement', $amount, $entry, $observation,
                ['authorized' => $terms, 'actual' => $debit, 'actual_total_usd' => (string) $total,
                    'discrepancy' => false, 'origin_revenue' => '0'], $before);
            foreach ($movements as $m) $this->movement($i, $receiptId, $m);
            DynamicPayoutDispatcher::persist($r->forceFill(['state' => 'consumed', 'debit_entry_id' => $entry->id]));
        } else {
            $original = json_decode($existing->document, true, 512, JSON_THROW_ON_ERROR);
            // An equal total with substituted transaction identities is still a conflicting debit.
            if (C::canonical($original['actual']) !== C::canonical($debit)) {
                $this->discrepancy($o, 'dynamic_v2_settled_debit_conflict'); return;
            }
        }
        // Preflight the entire credit set before posting any new customer credit.
        $refunded = BigDecimal::of((string) DB::table('nium_dynamic_v2_financial_receipts')
            ->where('intent_id', $i->id)->where('kind', 'refund')->sum('amount'));
        $new = [];
        foreach ($d['credits'] as $credit) {
            $prior = $this->existingMovement($i, $credit['id']);
            if ($prior !== null) {
                if ($prior->intent_id !== $i->id || C::canonical(json_decode($prior->document, true)) !== C::canonical($credit)) {
                    $this->discrepancy($o, 'dynamic_v2_refund_identity_conflict'); return;
                }
                continue;
            }
            $refunded = $refunded->plus($credit['amount']); $new[] = $credit;
        }
        if ($refunded->isGreaterThan($total)) { $this->discrepancy($o, 'dynamic_v2_refund_exceeds_original_debit'); return; }
        foreach ($new as $credit) {
            $receiptId = (string) Str::uuid(); $before = $this->bookSnapshot($wallet);
            $amount = DynamicReservationLedger::storage($credit['amount'], true);
            $this->changeBooks($wallet, BigDecimal::of($amount), BigDecimal::zero());
            $entry = $this->entry($i, $r, $wallet, $receiptId, 'credit', $amount);
            $this->receipt($i, $o, $r, $wallet, $receiptId, 'refund', $amount, $entry, $observation,
                ['actual_credit' => $credit, 'original_settlement_id' => $existing?->id
                    ?? DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->where('kind', 'settlement')->value('id'),
                    'origin_revenue' => '0'], $before);
            $this->movement($i, $receiptId, $credit);
        }
        $returned = $o->provider_status === 'RETURNED';
        // A prior discrepancy remains visible and fences the wallet until reviewed evidence resolves it.
        $discrepant = $o->financial_state === 'discrepancy';
        DynamicPayoutDispatcher::persist($o->forceFill([
            'financial_state' => $discrepant ? 'discrepancy' : ($refunded->isZero() ? ($returned ? 'return_pending' : 'settled')
                : ($refunded->isEqualTo($total) ? 'refunded' : 'partially_refunded')),
            'financial_risk_state' => $discrepant ? 'V2_FINANCIAL_DISCREPANCY' : 'V2_AUTHENTICATED_ACCOUNTING',
            'exception_code' => $discrepant ? $o->exception_code : ($returned && $refunded->isZero() ? 'dynamic_v2_return_credit_pending' : null),
        ]));
    }

    /** Must first fence the sender by committing exception in the same owner transaction as release. */
    public function releaseUnsent(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r): void
    {
        OwnerFirst::current([$i->user_id]);
        if ($r->state === 'released') return;
        if ($o->state !== 'exception' || $o->attempts !== 0 || $o->submission_started_at !== null
            || $o->provider_reference !== null || $r->state !== 'held') return;
        DB::select('SELECT nium_v2_assert_graph(?, false)', [$i->id]);
        $wallet = $this->wallet($i); $this->books($wallet);
        $receiptId = (string) Str::uuid(); $before = $this->bookSnapshot($wallet);
        $amount = DynamicReservationLedger::storage($r->amount, true);
        $this->changeBooks($wallet, BigDecimal::zero(), BigDecimal::of($amount)->negated());
        $entry = $this->entry($i, $r, $wallet, $receiptId, 'release', $amount);
        $this->receipt($i, $o, $r, $wallet, $receiptId, 'release', $amount, $entry, null,
            ['proof' => 'DURABLE_EXCEPTION_WITHOUT_WIRE_START', 'reason' => $o->exception_code], $before);
        DynamicPayoutDispatcher::persist($r->forceFill(['state' => 'released', 'release_entry_id' => $entry->id, 'released_at' => now()]));
        DynamicPayoutDispatcher::persist($o->forceFill(['financial_state' => 'released',
            'financial_risk_state' => 'NO_PROVIDER_SUBMISSION', 'next_reconciliation_at' => null]));
    }

    public function unavailable(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, array $batch, string $reason): void
    {
        OwnerFirst::current([$i->user_id]);
        $d = ['kind' => 'UNVERIFIED_FINANCIAL_BATCH', 'batch' => $batch, 'reason' => $reason];
        $this->observation($i, $d, C::hash($d), false, now()->toISOString());
        if (isset($batch['rejected_financial_observation'])) $this->discrepancy($o, $reason);
        // Status-only D4.5 evidence never becomes financial authority.
    }

    private function observation(NiumDynamicIntent $i, array $d, string $fingerprint, bool $verified, string $at): string
    {
        $existing = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)->where('fingerprint', $fingerprint)->first();
        if ($existing !== null) return $existing->id;
        $id = (string) Str::uuid();
        DB::table('nium_dynamic_v2_financial_observations')->insert(['id' => $id, 'intent_id' => $i->id,
            'fingerprint' => $fingerprint, 'verified' => $verified, 'observed_at' => $at, 'document' => $this->json($d)]);
        return $id;
    }

    private function status(NiumDynamicPayoutOutbox $o, string $status): void
    {
        // RETURNED has precedence over earlier failures; PAID never erases a terminal observation.
        $terminal = ['RETURNED','REJECTED','FAILED','CANCELLED','DECLINED','ERROR','BLOCKED','REVERSAL'];
        $o->provider_status = self::providerStatus($o->provider_status, $status);
        if (in_array($status, $terminal, true)) $o->state = 'exception';
        if ($o->provider_status === 'RETURNED' && $o->financial_state === 'settled') $o->financial_state = 'return_pending';
        DynamicPayoutDispatcher::persist($o);
    }

    public static function providerStatus(?string $prior, string $incoming): string
    {
        $terminal = ['RETURNED','REJECTED','FAILED','CANCELLED','DECLINED','ERROR','BLOCKED','REVERSAL'];
        if ($incoming === 'RETURNED') return $incoming;
        if (in_array($prior, $terminal, true)) return $prior;
        if ($prior === 'PAID' && ! in_array($incoming, $terminal, true)) return $prior;
        return $incoming;
    }

    private function pending(NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r, string $reason): void
    {
        if ($r->state === 'held') DynamicPayoutDispatcher::persist($o->forceFill(['exception_code' => $reason]));
    }
    private function discrepancy(NiumDynamicPayoutOutbox $o, string $reason): void
    {
        DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'exception', 'financial_state' => 'discrepancy',
            'financial_risk_state' => 'V2_FINANCIAL_DISCREPANCY', 'exception_code' => $reason]));
    }

    private function wallet(NiumDynamicIntent $i): Balance
    {
        $w = Balance::query()->lockForUpdate()->findOrFail($i->balance_id);
        if ((int) $w->user_id !== (int) $i->user_id || (int) $w->provider_id !== (int) $i->provider_id
            || $w->external_account_id !== $i->source_wallet || $w->currency !== 'USD') C::refuse('dynamic_v2_financial_wallet_unbound');
        return $w;
    }
    private function books(Balance $w): void
    {
        if (! BigDecimal::of($w->ledger_balance)->minus($w->reserved_balance)->isEqualTo($w->available_balance)
            || ! BigDecimal::of($w->reserved_balance)->isEqualTo((string) NiumDynamicReservation::query()->where('balance_id', $w->id)->where('state','held')->sum('amount'))) {
            C::refuse('dynamic_v2_financial_books_inconsistent');
        }
    }
    private function bookSnapshot(Balance $w): array
    { return ['ledger' => $w->ledger_balance, 'reserved' => $w->reserved_balance, 'available' => $w->available_balance]; }
    private function changeBooks(Balance $w, BigDecimal $ledgerDelta, BigDecimal $reservedDelta): void
    {
        $ledger = BigDecimal::of($w->ledger_balance)->plus($ledgerDelta);
        $reserved = BigDecimal::of($w->reserved_balance)->plus($reservedDelta);
        $available = $ledger->minus($reserved);
        if ($ledger->isNegative() || $reserved->isNegative() || $available->isNegative()) C::refuse('dynamic_v2_financial_books_inconsistent');
        DynamicPayoutDispatcher::persist($w->forceFill(['ledger_balance' => DynamicReservationLedger::storage((string) $ledger),
            'reserved_balance' => DynamicReservationLedger::storage((string) $reserved),
            'available_balance' => DynamicReservationLedger::storage((string) $available),
            'raw_data' => DynamicPayoutWalletSnapshot::invalidatedRaw($w->raw_data ?? [])]));
    }
    private function entry(NiumDynamicIntent $i, NiumDynamicReservation $r, Balance $w, string $receipt, string $type, string $amount): LedgerEntry
    {
        $e = LedgerEntry::query()->create(['balance_id' => $w->id, 'user_id' => $i->user_id, 'provider_id' => $i->provider_id,
            'reference' => $type === 'credit' ? 'dynamic:'.$r->id.':refund:'.$receipt : 'dynamic:'.$r->id.':'.$type,
            'entry_type' => $type, 'status' => 'posted', 'currency' => 'USD', 'amount' => $amount,
            'balance_after' => $type === 'release' ? $w->available_balance : $w->ledger_balance,
            'source_type' => 'nium_dynamic_reservation', 'source_id' => $r->id,
            'description' => 'Verified V2 financial '.$type.'.', 'posted_at' => now(),
            'raw_data' => ['intent_id' => $i->id, 'execution_contract_version' => 2, 'terms_fingerprint' => $i->terms_fingerprint,
                'financial_receipt_id' => $receipt, 'origin_revenue_recognized' => false]]);
        if (! $e->exists) C::refuse('dynamic_v2_financial_entry_not_persisted');
        return $e;
    }
    private function receipt(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, NiumDynamicReservation $r, Balance $w,
        string $id, string $kind, string $amount, LedgerEntry $entry, ?string $observation, array $document, array $before): void
    {
        DB::table('nium_dynamic_v2_financial_receipts')->insert(['id' => $id, 'intent_id' => $i->id, 'kind' => $kind,
            'amount' => $amount, 'ledger_entry_id' => $entry->id, 'observation_id' => $observation,
            'terms_fingerprint' => $i->terms_fingerprint, 'provider_reference' => $o->provider_reference,
            'operation_key' => $o->operation_key, 'document' => $this->json($document),
            'books_before' => $this->json($before), 'books_after' => $this->json($this->bookSnapshot($w)), 'created_at' => now()]);
    }
    private function existingMovement(NiumDynamicIntent $i, string $external): ?object
    {
        $s = DynamicFinancialExecutionV2Request::scope($i);
        return DB::table('nium_dynamic_v2_financial_movements')->where('provider_id', $i->provider_id)
            ->where('environment', $s['environment'])->where('client', $s['client'])->where('customer', $s['customer'])
            ->where('wallet', $s['wallet'])->where('external_id', $external)->lockForUpdate()->first();
    }
    private function movement(NiumDynamicIntent $i, string $receipt, array $movement): void
    {
        $s = DynamicFinancialExecutionV2Request::scope($i);
        DB::table('nium_dynamic_v2_financial_movements')->insert(['receipt_id' => $receipt, 'intent_id' => $i->id,
            'provider_id' => $i->provider_id, 'environment' => $s['environment'], 'client' => $s['client'],
            'customer' => $s['customer'], 'wallet' => $s['wallet'], 'external_id' => $movement['id'],
            'direction' => $movement['direction'], 'currency' => $movement['currency'], 'amount' => $movement['amount'],
            'document' => $this->json($movement)]);
    }
    private function json(array $d): string { return json_encode(C::canonical($d), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); }
}
