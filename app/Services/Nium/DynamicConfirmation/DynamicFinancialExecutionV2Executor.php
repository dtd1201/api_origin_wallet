<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{Balance, LedgerEntry, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation, User};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Version-specific execution and authenticated financial recovery on the existing outbox. */
final class DynamicFinancialExecutionV2Executor
{
    public function __construct(private readonly DynamicFinancialExecutionV2Service $confirmation,
        private readonly DynamicPayoutTransport $transport,
        private readonly DynamicFinancialV2EvidenceIssuer $financialIssuer = new DynamicFinancialV2EvidenceIssuer,
        private readonly DynamicFinancialV2Accounting $accounting = new DynamicFinancialV2Accounting) {}

    public function dispatch(string $id, DynamicPayoutDispatcher $dispatcher): void
    {
        OwnerFirst::outside();
        $this->gateForOutbox($id);
        $outbox = NiumDynamicPayoutOutbox::query()->findOrFail($id);
        if (! in_array($outbox->state, ['held', 'eligible'], true) || $outbox->attempts !== 0) return;
        $intent = NiumDynamicIntent::query()->findOrFail($outbox->intent_id);
        try {
            app(SharedWalletWireCapacity::class)->run(Balance::query()->findOrFail($intent->balance_id), $intent->id,
                fn () => $this->dispatchWithCapacity($id, $dispatcher));
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'dynamic_wallet_has_unresolved_payout') throw $e;
        }
    }

    private function dispatchWithCapacity(string $id, DynamicPayoutDispatcher $dispatcher): void
    {
        try { $claimed = $this->claim($id); }
        catch (Throwable $e) {
            // Serialize refusal with any concurrent claim. Only an unclaimed intent may be refused here.
            $this->locked($id, function ($i, $o) use ($e): void {
                // Wallet contention may clear after another independent claim is accepted.
                // Defer only untouched work; the next dispatch revalidates everything.
                // Unknown/unsafe peers remain fenced, and expiry recovery remains unchanged.
                if ($e instanceof \RuntimeException && $e->getMessage() === 'dynamic_wallet_has_unresolved_payout'
                    && in_array($o->state, ['held', 'eligible'], true) && $o->attempts === 0
                    && $o->submission_started_at === null && $o->provider_reference === null
                    && $o->operation_key === null && $o->request_json === null && $o->request_sha256 === null
                    && $o->exception_code === null) return;
                if (in_array($o->state, ['held', 'eligible'], true)) $this->refuse($o, $this->reason($e));
            });
            return;
        }
        if (! $claimed) return;
        $o = NiumDynamicPayoutOutbox::query()->findOrFail($id);
        $i = NiumDynamicIntent::query()->findOrFail($o->intent_id);
        try {
            OwnerFirst::outside();
            $result = $this->transport->submit($i, $o, new DynamicPayoutWireClaim($dispatcher, $id, $o->claim_token));
        } catch (Throwable $e) {
            $result = ['reason' => $this->reason($e)];
        }
        // A failed persistence transaction leaves a started claim for stale-claim GET recovery.
        $this->locked($id, function ($i, $current) use ($o, $result): void {
            if (! in_array($current->state, ['claimed', 'ambiguous', 'exception'], true)
                || $current->claim_token !== $o->claim_token) return;
            if ($current->attempts === 0) {
                if ($current->state !== 'claimed') return;
                $this->refuse($current, $result['reason'] ?? 'dynamic_v2_submission_not_started');
                return;
            }
            $bound = ($result['correlation_valid'] ?? null) === true
                && ($result['operation_key'] ?? null) === $current->operation_key
                && ($result['request_sha256'] ?? null) === $current->request_sha256
                && is_array($result['scope'] ?? null)
                && C::canonical($result['scope']) === C::canonical(DynamicFinancialExecutionV2Request::scope($i))
                && $this->digest($result['response_sha256'] ?? null);
            $reference = $result['provider_reference'] ?? null;
            $validReference = is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) === 1;
            $http = $result['http_status'] ?? null;
            $conflict = $bound && $validReference && $current->provider_reference !== null
                && $current->provider_reference !== $reference;
            $accepted = $bound && $validReference && ! $conflict && is_int($http) && $http >= 200 && $http < 300;
            $sticky = $current->state === 'exception';
            $receipt = ['kind' => 'POST', 'http_status' => is_int($http) ? $http : null,
                'response_sha256' => $this->digest($result['response_sha256'] ?? null) ? $result['response_sha256'] : null,
                'operation_key' => $current->operation_key, 'request_sha256' => $current->request_sha256,
                'correlated' => $bound, 'observed_at' => now()->toISOString(), 'settlement_authorized' => false];
            DynamicPayoutDispatcher::persist($current->forceFill([
                'state' => $sticky || $conflict ? 'exception' : ($accepted ? 'submitted' : 'ambiguous'),
                'provider_reference' => $bound && $validReference && ! $conflict ? $reference : $current->provider_reference,
                'provider_status' => $sticky ? $current->provider_status : ($accepted ? 'ACCEPTED' : $current->provider_status), 'financial_evidence' => $receipt,
                'exception_code' => $conflict ? 'dynamic_provider_reference_conflict'
                    : ($sticky ? $current->exception_code : ($accepted ? null : ($result['reason'] ?? 'dynamic_v2_provider_submission_unknown'))),
                'next_reconciliation_at' => now()]));
        });
    }

    /** Eligible is durable independently of the subsequent atomic claim. No network in either transaction. */
    public function claim(string $id): bool
    {
        OwnerFirst::outside();
        $this->gateForOutbox($id);
        $this->locked($id, function ($i, $o): void {
            if ($o->state !== 'held') return;
            $this->gate($i);
            $this->confirmation->revalidateCommitted($i);
            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'eligible']));
        });
        return $this->locked($id, function ($i, $o): bool {
            if ($o->state !== 'eligible' || $o->attempts !== 0 || $o->claim_token !== null) return false;
            $this->gate($i);
            $this->confirmation->revalidateCommitted($i);
            $key = (string) Str::uuid();
            $json = DynamicFinancialExecutionV2Request::json($i, $key);
            DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'claimed', 'claimed_at' => now(),
                'claim_token' => (string) Str::uuid(), 'operation_key' => $key, 'request_json' => $json,
                'request_sha256' => hash('sha256', $json)]));
            return true;
        });
    }

    public function beginWire(string $id, string $token): void
    {
        OwnerFirst::outside();
        $this->gateForOutbox($id);
        $this->locked($id, function ($i, $o) use ($token): void {
            if ($o->state !== 'claimed' || $o->claim_token !== $token || $o->attempts !== 0
                || $o->submission_started_at !== null || $o->claimed_at === null
                || $o->claimed_at->addSeconds(max(60, (int) config('nium_dynamic_payouts.claim_timeout_seconds', 120)))->lessThanOrEqualTo(now())) {
                C::refuse('dynamic_submission_already_claimed');
            }
            $this->gate($i);
            $this->confirmation->revalidateCommitted($i);
            $json = DynamicFinancialExecutionV2Request::json($i, $o->operation_key);
            if ($o->request_json !== $json || $o->request_sha256 !== hash('sha256', $json)) {
                C::refuse('dynamic_payout_request_changed');
            }
            $wallet = Balance::query()->lockForUpdate()->findOrFail($i->balance_id);
            SharedWalletWireCapacity::consume($wallet, (string) $i->total_debit,
                'nium_dynamic_reservation', $i->financial_reservation_id);
            // Durable authorization precedes the only HTTP attempt. A crash here consumes that authorization.
            DynamicPayoutDispatcher::persist($o->forceFill(['attempts' => 1, 'submission_started_at' => now(),
                'next_reconciliation_at' => now()->addSeconds(120)]));
        });
    }

    public function recoverInterrupted(string $id): void
    {
        $this->locked($id, function ($i, $o, $r): void {
            if (in_array($o->state, ['held', 'eligible'], true)
                && (now()->greaterThanOrEqualTo($i->quote_expires_at) || now()->greaterThanOrEqualTo($i->financial_valid_until))) {
                $this->refuse($o, 'dynamic_v2_expired_before_submission');
            } elseif ($o->state === 'claimed' && $o->claimed_at !== null
                && $o->claimed_at->addSeconds(max(60, (int) config('nium_dynamic_payouts.claim_timeout_seconds', 120)))->lessThanOrEqualTo(now())) {
                if ($o->attempts === 0) $this->refuse($o, 'dynamic_claim_interrupted_before_submission');
                else DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'ambiguous',
                    'exception_code' => 'dynamic_submission_worker_interrupted', 'next_reconciliation_at' => now()]));
            }
            $this->accounting->releaseUnsent($i, $o, $r);
        });
    }

    /** Authenticated GET only. Quote expiry never authorizes another POST or blocks retained status recovery. */
    public function reconcile(string $id): void
    {
        OwnerFirst::outside();
        if (config('nium_dynamic_payouts.reconciliation_enabled', false) !== true) return;
        $token = (string) Str::uuid();
        $claimed = $this->locked($id, function ($i, $o) use ($token): bool {
            if ($o->attempts !== 1 || ! in_array($o->state, ['submitted', 'ambiguous', 'exception'], true)
                || $o->next_reconciliation_at?->isFuture()
                || $o->reconciliation_claimed_at?->addSeconds(120)->isFuture()) return false;
            DynamicPayoutDispatcher::persist($o->forceFill(['reconciliation_token' => $token,
                'reconciliation_claimed_at' => now(), 'reconciliation_attempts' => $o->reconciliation_attempts + 1]));
            return true;
        });
        if (! $claimed) return;
        $o = NiumDynamicPayoutOutbox::query()->findOrFail($id);
        $i = NiumDynamicIntent::query()->findOrFail($o->intent_id);
        $batch = []; $financial = null; $financialReason = null;
        try {
            $batch = $this->transport->transactions($i);
            $result = $this->observe($i, $o, $batch);
            $result['response_sha256'] = $batch['response_sha256'];
            $result['observed_at'] = $batch['observed_at'];
        }
        catch (Throwable) { $result = ['reason' => 'dynamic_v2_recovery_unavailable']; }
        try { $financial = $this->financialIssuer->issue($i, $o, $batch); }
        catch (Throwable $e) {
            $financialReason = $this->reason($e);
            if ($e instanceof RejectedFinancialV2Evidence) $batch['rejected_financial_observation'] = $e->snapshot();
            if ($e instanceof UnverifiedNiumFinancialObservation) $batch['provider_record_projection'] = $e->snapshot();
        }
        try {
        $this->locked($id, function ($i, $current, $r) use ($token, $result, $batch, $financial, $financialReason): void {
            if ($current->reconciliation_token !== $token) return;
            if ($financial !== null) {
                $latest = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)
                    ->where('verified', true)->orderByDesc('observed_at')->first();
                if ($latest !== null && C::instant($financial->snapshot()['observed_at']) < new \DateTimeImmutable($latest->observed_at)) {
                    $this->accounting->apply($i, $current, $r, $financial);
                    DynamicPayoutDispatcher::persist($current->forceFill(['reconciliation_token' => null,
                        'reconciliation_claimed_at' => null, 'next_reconciliation_at' => now()->addSeconds(DynamicPayoutDispatcher::recoveryDelay())]));
                    return;
                }
            }
            $fields = ['reconciliation_token' => null, 'reconciliation_claimed_at' => null, 'reconciled_at' => now(),
                'next_reconciliation_at' => now()->addSeconds(DynamicPayoutDispatcher::recoveryDelay()),
                // Only validated accounting may clear a financial-write rollback.
                // A correlated status-only GET cannot resolve missing financial evidence.
                'exception_code' => $current->exception_code === 'dynamic_v2_accounting_write_rolled_back'
                    ? $current->exception_code : ($current->state === 'exception'
                    ? ($current->exception_code ?? ($result['reason'] ?? null)) : ($result['reason'] ?? null)),
                'financial_evidence' => [
                    'kind' => 'GET', 'result' => $result, 'request_sha256' => $current->request_sha256,
                    'operation_key' => $current->operation_key, 'settlement_authorized' => false]];
            if (isset($result['provider_status'])) {
                $terminal = in_array($result['provider_status'], ['RETURNED', 'REJECTED', 'DECLINED', 'FAILED', 'ERROR', 'BLOCKED', 'CANCELLED', 'REVERSAL'], true);
                $fields['provider_status'] = DynamicFinancialV2Accounting::providerStatus($current->provider_status, $result['provider_status']);
                // Exceptions are sticky: later success cannot erase a terminal/mismatched observation.
                $fields['state'] = $terminal || $current->state === 'exception' ? 'exception' : 'submitted';
            } elseif (($result['reason'] ?? '') === 'dynamic_v2_recovery_correlation_mismatch') {
                $fields['state'] = 'exception';
            }
            if (($fields['provider_status'] ?? $current->provider_status) === 'RETURNED'
                && $current->financial_state === 'settled') $fields['financial_state'] = 'return_pending';
            // Bound fast polling, then keep slower GET recovery open to late financial/return evidence.
            if ($current->reconciliation_attempts < max(1, (int) config('nium_dynamic_payouts.max_reconciliation_attempts', 8))) {
                $delays = config('nium_dynamic_payouts.reconciliation_delays_seconds', [60]);
                $fields['next_reconciliation_at'] = now()->addSeconds(max(30, (int) ($delays[
                    min($current->reconciliation_attempts - 1, count($delays) - 1)] ?? 60)));
            }
            DynamicPayoutDispatcher::persist($current->forceFill($fields));
            if ($financial !== null) $this->accounting->apply($i, $current, $r, $financial);
            else $this->accounting->unavailable($i, $current, $batch, $financialReason ?? 'dynamic_v2_financial_provider_evidence_incomplete');
        });
        } catch (Throwable) {
            // Financial effects rolled back. Preserve recoverable work in a separate local transaction.
            $this->locked($id, function ($i, $current) use ($token, $batch, $financial): void {
                if ($current->reconciliation_token !== $token) return;
                $this->accounting->unavailable($i, $current, ['transport' => $batch,
                    'failed_financial_observation' => $financial?->snapshot()], 'dynamic_v2_accounting_write_rolled_back');
                DynamicPayoutDispatcher::persist($current->forceFill(['reconciliation_token' => null,
                    'reconciliation_claimed_at' => null, 'next_reconciliation_at' => now()->addSeconds(DynamicPayoutDispatcher::recoveryDelay()),
                    'exception_code' => 'dynamic_v2_accounting_write_rolled_back']));
            });
        }
    }

    /** Called only by the existing authenticated webhook receiver. Status/scheduling, never money. */
    public function observeWebhook(string $id, array $data, ?string $reference, ?string $external): void
    {
        $this->locked($id, function ($i, $o) use ($data, $reference, $external): void {
            $s = DynamicFinancialExecutionV2Request::scope($i);
            DynamicPayoutEnvironment::configured()->assertBinding($s['provider_origin'], $s['environment']);
            if (($data['clientHashId'] ?? null) !== $s['client'] || ($data['customerHashId'] ?? null) !== $i->customer
                || ($data['walletHashId'] ?? null) !== $i->source_wallet || $reference === null
                || $o->provider_reference === null || $reference !== $o->provider_reference
                || (isset($data['externalId']) && ! is_string($data['externalId']))
                || ($external !== null && $external !== $o->operation_key)) C::refuse('dynamic_webhook_scope_unverified');
            $status = match (strtoupper((string) ($data['template'] ?? ''))) {
                'REMIT_TRANSACTION_RETURNED_WEBHOOK' => 'RETURNED', 'REMIT_TRANSACTION_REJECTED_WEBHOOK' => 'REJECTED',
                'REMIT_TRANSACTION_PAID_WEBHOOK' => 'PAID', default => strtoupper((string) ($data['status'] ?? '')),
            };
            if ($status === 'RETURN') $status = 'RETURNED';
            $terminal = ['RETURNED','REJECTED','FAILED','CANCELLED','DECLINED','ERROR','BLOCKED','REVERSAL'];
            if (in_array($status, [...$terminal, 'PAID','APPROVED','PENDING'], true))
                $o->provider_status = DynamicFinancialV2Accounting::providerStatus($o->provider_status, $status);
            if (in_array($status, $terminal, true)) $o->state = 'exception';
            if ($o->provider_status === 'RETURNED' && $o->financial_state === 'settled') $o->financial_state = 'return_pending';
            if ($status === 'RETURNED') {
                $observation = (new NiumFinancialV2RecordProjection)->returnedWebhook($data, $s);
                $this->accounting->unavailable($i, $o, ['provider_return_observation' => $observation],
                    'dynamic_v2_return_wallet_credit_pending');
            }
            $o->next_reconciliation_at = now();
            DynamicPayoutDispatcher::persist($o); // Bank-return amounts never create financial receipts.
        });
    }

    private function observe(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, array $batch): array
    {
        $s = DynamicFinancialExecutionV2Request::scope($i);
        if (! is_array($batch['records'] ?? null) || ! array_is_list($batch['records'])
            || ! is_array($batch['response_sha256'] ?? null) || $batch['response_sha256'] === []
            || ! is_string($batch['observed_at'] ?? null)) C::refuse('dynamic_v2_recovery_unavailable');
        foreach ($batch['response_sha256'] as $hash) if (! $this->digest($hash)) C::refuse('dynamic_v2_recovery_unavailable');
        $observed = C::instant($batch['observed_at']);
        if ($observed > now()->toDateTimeImmutable() || $o->submission_started_at === null
            || $observed < $o->submission_started_at->toDateTimeImmutable()) C::refuse('dynamic_v2_recovery_unavailable');
        $binding = DynamicTransactionCorrelation::forIntent($i, $o);
        $counts = DynamicTransactionCorrelation::movementCounts($batch['records']);
        $matches = [];
        foreach ($batch['records'] as $row) {
            if (! is_array($row) || ! DynamicTransactionCorrelation::scopeMatches($row, $s))
                return ['reason' => 'dynamic_v2_recovery_correlation_mismatch'];
            $id = DynamicTransactionCorrelation::movementId($row);
            if ($id === null || ($counts[$id] ?? 0) !== 1)
                return ['reason' => 'dynamic_v2_recovery_correlation_mismatch'];
            if (DynamicTransactionCorrelation::remittanceCandidate($binding, $row)) $matches[] = $row;
        }
        if (count($matches) === 0) return ['reason' => 'dynamic_v2_recovery_unresolved',
            'response_sha256' => $batch['response_sha256'], 'observed_at' => $batch['observed_at']];
        if (count($matches) !== 1) return ['reason' => 'dynamic_v2_recovery_correlation_mismatch'];
        $row = $matches[0];
        $correlation = DynamicTransactionCorrelation::assess($binding, $row, $counts[$row['authCode']]);
        if (! $correlation['observation_correlated']) return ['reason' => $correlation['reason'], 'correlation' => $correlation];
        if ($correlation['basis'] === 'EXACT_OUTBOUND_STATUS_OBSERVATION' && ($batch['complete'] ?? null) !== true) {
            return ['reason' => 'dynamic_v2_recovery_unavailable'];
        }
        foreach ($i->confirmed_terms['provider_instruction']['remittance'] as $field => $value) {
            if (array_key_exists($field, $row) && $row[$field] !== $value) return ['reason' => 'dynamic_v2_recovery_correlation_mismatch'];
        }
        $status = DynamicProviderStatus::normalize($row['status'] ?? null);
        if ($status === null) C::refuse('dynamic_v2_recovery_unavailable');
        return ['provider_status' => $status, 'provider_reference' => $o->provider_reference,
            'response_sha256' => $batch['response_sha256'], 'observed_at' => $batch['observed_at'],
            'provider_status_raw' => $row['status'] ?? null, 'correlation' => $correlation,
            'settlement_authorized' => false,
            'reason' => in_array($status, ['RETURNED', 'REJECTED', 'DECLINED', 'FAILED', 'ERROR', 'BLOCKED', 'CANCELLED', 'REVERSAL'], true)
                ? 'dynamic_v2_provider_terminal_requires_d46' : null];
    }

    public function locked(string $id, callable $work): mixed
    {
        if (DB::getDriverName() !== 'pgsql') C::refuse('dynamic_execution_requires_postgresql');
        $found = NiumDynamicPayoutOutbox::query()->findOrFail($id);
        $owner = NiumDynamicIntent::query()->findOrFail($found->intent_id)->user_id;
        return OwnerFirst::users([$owner], function () use ($found, $owner, $id, $work) {
            User::query()->lockForUpdate()->findOrFail($owner);
            $i = NiumDynamicIntent::query()->lockForUpdate()->findOrFail($found->intent_id);
            DynamicFinancialExecutionV2Request::scope($i);
            $r = NiumDynamicReservation::query()->where('id', $i->financial_reservation_id)->lockForUpdate()->sole();
            $o = NiumDynamicPayoutOutbox::query()->lockForUpdate()->findOrFail($id);
            LedgerEntry::query()->lockForUpdate()->findOrFail($r->hold_entry_id);
            if ((string) $i->user_id !== (string) $owner || $i->financial_outbox_id !== $o->id
                || $o->intent_id !== $i->id || $r->intent_id !== $i->id || $o->reservation_id !== $r->id) {
                C::refuse('dynamic_v2_execution_scope_invalid');
            }
            return $work($i, $o, $r);
        }, 3);
    }

    private function gateForOutbox(string $id): void
    {
        $outbox = NiumDynamicPayoutOutbox::query()->findOrFail($id);
        $this->gate(NiumDynamicIntent::query()->findOrFail($outbox->intent_id));
    }

    private function gate(NiumDynamicIntent $intent): void
    {
        DynamicPayoutGate::assertDispatchEnabled($intent);
    }

    private function refuse(NiumDynamicPayoutOutbox $o, string $reason): void
    {
        DynamicPayoutDispatcher::persist($o->forceFill(['state' => 'exception', 'exception_code' => $reason,
            'next_reconciliation_at' => null])); // Original HOLD remains, including proven pre-wire refusals.
    }

    private function reason(Throwable $e): string
    {
        return preg_match('/^dynamic_[a-z0-9_]{1,85}$/D', $e->getMessage()) === 1
            ? $e->getMessage() : 'dynamic_v2_execution_evidence_unavailable';
    }
    private function digest(mixed $v): bool { return is_string($v) && preg_match('/^[a-f0-9]{64}$/D', $v) === 1; }
}
