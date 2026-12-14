<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Beneficiary, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation, User};
use App\Services\Nium\DynamicConfirmation\DynamicPayoutExecutionContract;
use Carbon\CarbonImmutable;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;
use RuntimeException;

/** Local, read-only monitoring. No execution service, transport, writer or model serialization. */
final class NiumDynamicMonitoringController extends Controller
{
    public const STATUSES = ['held', 'eligible', 'cancelled', 'claimed', 'submitted', 'ambiguous', 'matched', 'exception'];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'status' => ['sometimes', 'required', Rule::in(self::STATUSES)],
            'search' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[^\x00-\x1f\x7f]+$/u'],
        ]);
        $query = NiumDynamicIntent::query();
        if (isset($input['status'])) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('nium_dynamic_payout_outbox as o')
                ->whereColumn('o.intent_id', 'nium_dynamic_intents.id')->where('o.state', $input['status']));
        }
        if (isset($input['search'])) {
            $search = $input['search'];
            // Exact schema-backed selectors, no wildcard scans or JSON/evidence search.
            $query->where(function ($q) use ($search): void {
                $q->where('client_reference', $search)
                    ->orWhereExists(fn ($o) => $o->selectRaw('1')->from('nium_dynamic_payout_outbox as o')
                        ->whereColumn('o.intent_id', 'nium_dynamic_intents.id')->where('o.provider_reference', $search))
                    ->orWhereExists(fn ($u) => $u->selectRaw('1')->from('users as u')
                        ->whereColumn('u.id', 'nium_dynamic_intents.user_id')->where('u.email', $search));
                if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $search) === 1) $q->orWhere('id', $search);
            });
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate((int) ($input['per_page'] ?? 15));
        return $this->json(['data' => $this->project($page->items()), 'page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'has_more' => $page->hasMorePages(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null]);
    }

    public function show(string $intent): JsonResponse
    {
        $row = NiumDynamicIntent::query()->findOrFail($intent);
        $result = $this->project([$row])[0];
        // Reuse canonical detail/correlation and booking rules; historical V1 remains historical.
        if ((int) $row->execution_contract_version === 2) {
            $activity = app(\App\Services\Wallet\UnifiedPaymentActivity::class)->detail(request(), 'dynamic:'.$row->id);
            $result['payment_details'] = $activity['payment_details'];
            $result['payment_details_admin'] = $activity['payment_details_admin'];
        } else {
            $result['payment_details'] = null;
        }
        return $this->json($result);
    }

    /** Fixed query count per bounded page; Candidates are never queried. */
    private function project(array $intents): array
    {
        $ids = array_map(static fn ($i) => $i->id, $intents);
        $outboxes = NiumDynamicPayoutOutbox::query()->whereIn('intent_id', $ids)->get()->keyBy('intent_id');
        $reservations = NiumDynamicReservation::query()->whereIn('intent_id', $ids)->get()->keyBy('intent_id');
        $users = User::query()->whereIn('id', array_map(static fn ($i) => $i->user_id, $intents))
            ->get(['id', 'full_name', 'email'])->keyBy('id');
        $payees = Beneficiary::query()->whereIn('id', array_map(static fn ($i) => $i->beneficiary_id, $intents))
            ->get(['id', 'full_name', 'company_name'])->keyBy('id');
        return array_map(function (NiumDynamicIntent $i) use ($outboxes, $reservations, $users, $payees): array {
            if ((int) $i->execution_contract_version === 2) return app(\App\Services\Nium\DynamicConfirmation\DynamicPaymentReadService::class)->admin($i->id);
            $o = $outboxes->get($i->id); $r = $reservations->get($i->id);
            $user = $users->get($i->user_id); $payee = $payees->get($i->beneficiary_id);
            try { DynamicPayoutExecutionContract::assertHistoricalReader($i); $historical = true; }
            catch (RuntimeException) { $historical = false; }
            $terms = $historical ? $i->confirmed_terms : [];
            $corridor = $terms['context']['corridor'] ?? [];
            $financial = $terms['financial_terms'] ?? [];
            $entered = $this->money($terms['finalized_usd_preparation']['entered_amount'] ?? null);
            // Decrypt only the allowlisted diagnostic source for supported historical records.
            $evidence = $historical ? ($o?->financial_evidence ?? []) : [];
            $bound = $r !== null && $o !== null && $o->reservation_id === $r->id
                && (int) $r->balance_id === (int) $i->balance_id;
            $settled = $historical && $bound && $o->state === 'matched' && $o->financial_state === 'matched'
                && $o->financial_risk_state === 'OBSERVED_PROVIDER_ACCOUNTING_MATCHED'
                && $r->state === 'consumed' && $r->debit_entry_id !== null
                && ! in_array($o->provider_status, ['RETURNED', 'REJECTED', 'FAILED', 'CANCELLED'], true);
            $feeRecords = ($evidence['fee_evidence'] ?? null) === 'SETTLED_FEE_RECORDS'
                && is_array($evidence['provider_fee_records'] ?? null) ? $evidence['provider_fee_records'] : null;
            $fees = $feeRecords === null ? null : array_map(fn ($fee) => $this->money($fee), array_slice($feeRecords, 0, 50));
            $observedDebits = null;
            if (is_array($evidence['provider_wallet_debits'] ?? null)) {
                $observedDebits = [];
                foreach (array_slice($evidence['provider_wallet_debits'], 0, 50, true) as $currency => $amount) {
                    $observedDebits[] = $this->money(['currency' => $currency, 'amount' => $amount]);
                }
            }
            $eligible = $historical && $bound && $o->attempts === 1
                && in_array($o->state, ['submitted', 'ambiguous', 'exception'], true)
                && ($o->next_reconciliation_at !== null || $o->state === 'exception')
                && ($o->next_reconciliation_at === null || ! $o->next_reconciliation_at->isFuture())
                && ($o->reconciliation_claimed_at === null || ! $o->reconciliation_claimed_at->addSeconds(120)->isFuture());
            return [
                'id' => $i->id, 'record_type' => 'PAYMENT_INTENT',
                'customer' => ['id' => (int) $i->user_id, 'name' => $this->text($user?->full_name), 'email' => $this->text($user?->email)],
                'beneficiary' => ['id' => (int) $i->beneficiary_id, 'name' => $this->text($payee?->company_name ?: $payee?->full_name)],
                'client_reference' => $this->text($i->client_reference),
                'contract' => ['version' => $this->identifier($i->confirmed_terms['version'] ?? null),
                    'interpretation' => $historical ? 'HISTORICAL_ONLY' : 'UNSUPPORTED', 'v2_authority' => false],
                'corridor' => ['destination_country' => $this->code($corridor['destinationCountry'] ?? null, 2),
                    'destination_currency' => $this->code($i->destination_currency, 3),
                    'source_currency' => $this->code($i->source_currency, 3),
                    'payout_rail' => $historical ? $this->identifier($corridor['payoutMethod'] ?? null) : null],
                'amount_mode' => in_array($i->amount_mode, ['SOURCE_AMOUNT', 'DESTINATION_AMOUNT'], true) ? $i->amount_mode : null,
                'amounts' => ['classification' => $historical ? 'HISTORICAL_AUTHORIZED_TERMS' : 'UNAVAILABLE',
                    'source_input' => $i->amount_mode === 'SOURCE_AMOUNT' ? $entered : null,
                    'destination_input' => $i->amount_mode === 'DESTINATION_AMOUNT' ? $entered : null,
                    'principal' => $this->money($financial['principal'] ?? null),
                    'authorized_debit' => $historical ? $this->money(['currency' => $i->source_currency, 'amount' => $i->total_debit]) : null,
                    'destination' => $this->money($financial['estimated_recipient'] ?? null),
                    'historical_fee' => $this->money($financial['transaction_fee'] ?? null),
                    'provider_fee_classification' => $feeRecords === null ? 'UNVERIFIED' : 'SETTLED_FEE_RECORDS',
                    'provider_fees' => $fees, 'recipient_net' => null],
                'reservation' => $r === null ? null : ['state' => $this->identifier($r->state),
                    'amount' => $this->money(['currency' => $r->currency, 'amount' => $r->amount]),
                    'debit_posted' => $r->debit_entry_id !== null, 'released_at' => $this->utc($r->released_at)],
                'dispatch' => ['state' => $this->identifier($o?->state), 'attempts' => $o?->attempts,
                    'provider_reference' => $this->identifier($o?->provider_reference),
                    'provider_status' => $this->identifier($o?->provider_status),
                    'outcome_uncertain' => $o !== null && ($o->state === 'ambiguous'
                        || ($o->attempts === 1 && $o->provider_reference === null))],
                'accounting' => ['financial_state' => $this->identifier($o?->financial_state),
                    'risk_state' => $this->identifier($o?->financial_risk_state), 'reconciled' => $settled,
                    'exception_code' => $this->diagnostic($o?->exception_code),
                    'provider_minus_customer_usd' => $this->decimal($evidence['provider_minus_customer_usd'] ?? null, true),
                    'destination_minus_estimate' => $this->decimal($evidence['destination_minus_estimate'] ?? null, true),
                    'observed_wallet_debit_usd' => $this->decimal($evidence['wallet_debit_usd'] ?? null),
                    'observed_wallet_debits' => $observedDebits,
                    'binding_supported' => $historical && $bound],
                'recovery' => ['informational_only' => true, 'reference_present' => $o?->provider_reference !== null && $o !== null,
                    'read_only_reconciliation_eligible' => $o?->state === 'matched' ? null
                        : ($eligible && config('nium_dynamic_payouts.reconciliation_enabled', false) === true),
                    'scheduled' => $o?->next_reconciliation_at !== null && $o !== null,
                    'attempts' => $o?->reconciliation_attempts, 'next_at' => $this->utc($o?->next_reconciliation_at),
                    'claimed_at' => $this->utc($o?->reconciliation_claimed_at)],
                'times' => ['created_at' => $this->utc($i->created_at), 'consented_at' => $this->utc($i->consented_at),
                    'quote_expires_at' => $this->utc($i->quote_expires_at), 'claimed_at' => $this->utc($o?->claimed_at),
                    'submission_started_at' => $this->utc($o?->submission_started_at), 'reconciled_at' => $this->utc($o?->reconciled_at)],
            ];
        }, $intents);
    }

    private function money(mixed $value): ?array
    {
        if (! is_array($value)) return null;
        $currency = $this->code($value['currency'] ?? null, 3); $amount = $this->decimal($value['amount'] ?? null);
        return $currency === null || $amount === null ? null : ['currency' => $currency, 'amount' => $amount];
    }
    private function decimal(mixed $v, bool $signed = false): ?string
    {
        return is_string($v) && strlen($v) <= 128
            && preg_match($signed ? '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D' : '/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $v) === 1 ? $v : null;
    }
    private function code(mixed $v, int $length): ?string
    {
        return is_string($v) && preg_match('/^[A-Z]{'.$length.'}$/D', $v) === 1 ? $v : null;
    }
    private function text(mixed $v): ?string
    {
        return is_string($v) && $v !== '' && strlen($v) <= 255 && preg_match('/[\x00-\x1f\x7f]/', $v) !== 1 ? $v : null;
    }
    private function identifier(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $v) === 1 ? $v : null;
    }
    private function diagnostic(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^dynamic_[a-z0-9_]{1,120}$/D', $v) === 1 ? $v : null;
    }
    private function utc(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toISOString();
    }
    private function json(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
