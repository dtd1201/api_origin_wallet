<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Http\Resources\Admin\{TransactionDetailResource, TransferListResource};
use App\Http\Resources\User\TransactionResource;
use App\Models\{IntegrationProvider, NiumDynamicIntent, Transaction, Transfer, User};
use App\Services\Nium\DynamicConfirmation\{DynamicPaymentReadService, DynamicTransactionCorrelation};
use App\Services\Nium\NiumDynamicFeeObservation;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read projections only. No fake transactions/transfers and no financial writes. */
final class UnifiedPaymentActivity
{
    public function __construct(private readonly DynamicPaymentReadService $payments,
        private readonly TransactionWalletContextService $walletContext,
        private readonly PaymentDetailsProjection $details = new PaymentDetailsProjection()) {}

    public function transactions(Request $request, ?User $owner = null): array
    {
        $provider = DB::table('transactions as tr')->leftJoin('integration_providers as tp', 'tp.id', '=', 'tr.provider_id')
            ->selectRaw("'provider' as kind, tr.id::text as selector,
            tr.created_at as occurred_at, tr.currency, tr.status,
            concat_ws(' ', tr.external_transaction_id, tr.description, tr.reference_text, tr.transaction_type, tr.direction, tp.name, tp.code) as search_text");
        if ($owner !== null) $provider->where('tr.user_id', $owner->id);
        DynamicTransactionCorrelation::excludeLinked($provider, 'tr');
        return $this->page($request, $this->dynamicQuery($owner)->unionAll($provider),
            fn ($row) => $row->kind === 'dynamic' ? $this->dynamic($row->selector, $owner)
                : $this->provider((int) $row->selector, $request, $owner));
    }

    public function detail(Request $request, string $selector, ?User $owner = null): array
    {
        if (preg_match('/^dynamic:([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/D', $selector, $match) === 1) return $this->dynamic($match[1], $owner, true, $this->instructionVisible($request, $owner));
        abort_unless(ctype_digit($selector), 404);
        $record = Transaction::query()->when($owner !== null, fn ($q) => $q->where('user_id', $owner->id))->findOrFail($selector);
        // Detail navigation remains stable after a verified provider row is folded into its payment.
        $unlinked = DB::table('transactions as tr')->where('tr.id', $record->id);
        DynamicTransactionCorrelation::excludeLinked($unlinked, 'tr');
        if (! $unlinked->exists()) return $this->dynamic($record->raw_data['dynamic_wallet_mapping']['verified_intent_id'], $owner, true, $this->instructionVisible($request, $owner));
        return $this->provider($record->id, $request, $owner, true);
    }

    public function transfers(Request $request): array
    {
        $legacy = DB::table('transfers as lt')->join('users as lu', 'lu.id', '=', 'lt.user_id')
            ->selectRaw("'legacy' as kind, lt.id::text as selector, lt.created_at as occurred_at,
                lt.source_currency as currency, lt.status,
                concat_ws(' ', lt.transfer_no, lt.external_transfer_id, lt.external_payment_id, lt.client_reference, lu.email, lu.full_name) as search_text");
        return $this->page($request, $this->dynamicQuery()->unionAll($legacy), function ($row) use ($request): array {
            if ($row->kind === 'legacy') {
                $transfer = Transfer::query()->with(['user', 'provider', 'approvals.approver'])->findOrFail($row->selector);
                return ['record_kind' => 'legacy', 'activity_key' => 'legacy:'.$transfer->id,
                    ...(new TransferListResource($transfer))->resolve($request)];
            }
            $payment = $this->dynamic($row->selector);
            $intent = NiumDynamicIntent::query()->findOrFail($row->selector);
            $provider = IntegrationProvider::query()->findOrFail($intent->provider_id);
            $user = User::query()->findOrFail($intent->user_id);
            // Common queue fields are a DTO, never a Transfer model or a dispatch instruction.
            return ['record_kind' => 'dynamic', 'activity_key' => $payment['id'], 'id' => $intent->id,
                'transfer_type' => 'dynamic_payment', 'transfer_no' => $intent->client_reference, 'user_id' => (int) $intent->user_id,
                'provider_id' => (int) $intent->provider_id, 'source_currency' => $payment['currency'],
                'source_amount' => $payment['payment']['authorized']['amount'],
                'target_currency' => $payment['payment']['destination']['currency'],
                'target_amount' => $payment['payment']['destination']['amount'],
                'external_transfer_id' => $payment['provider_reference'], 'external_payment_id' => null,
                'status' => $payment['status'], 'failure_reason' => null, 'created_at' => $payment['created_at'],
                'submitted_at' => $payment['submitted_at'],
                'user' => ['id' => $user->id, 'email' => $user->email, 'full_name' => $user->full_name],
                'provider' => ['id' => $provider->id, 'code' => $provider->code, 'name' => $provider->name, 'logo_url' => $provider->logo_url],
                'allowed_actions' => ['approve' => false, 'reject' => false, 'sync' => false, 'resubmit' => false, 'cancel' => false],
                'payment' => $payment['payment']];
        });
    }

    private function dynamicQuery(?User $owner = null): Builder
    {
        $q = DB::table('nium_dynamic_intents as di')->join('nium_dynamic_payout_outbox as po', 'po.intent_id', '=', 'di.id')
            ->join('users as du', 'du.id', '=', 'di.user_id')->where('di.execution_contract_version', 2)
            ->selectRaw("'dynamic' as kind, di.id::text as selector, di.created_at as occurred_at, di.source_currency as currency,
                CASE WHEN po.financial_state = 'discrepancy' THEN 'exception'
                  WHEN po.financial_state = 'released' THEN 'cancelled'
                  WHEN po.financial_state = 'refunded' THEN 'refunded'
                  WHEN po.provider_status = 'RETURNED' THEN 'returned'
                  WHEN po.provider_status IN ('REJECTED','FAILED','CANCELLED','DECLINED','ERROR','BLOCKED','REVERSAL') THEN 'failed'
                  WHEN po.financial_state = 'settled' AND po.provider_status = 'PAID' AND po.exception_code IS NULL THEN 'completed'
                  WHEN po.state = 'exception' THEN 'exception' ELSE 'processing' END as status,
                concat_ws(' ', di.id::text, di.client_reference, po.provider_reference, du.email, du.full_name) as search_text");
        if ($owner !== null) $q->where('di.user_id', $owner->id);
        return $q;
    }

    private function page(Request $request, Builder $union, callable $project): array
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'currency' => ['sometimes', 'nullable', 'regex:/^[A-Z]{3}$/D'],
            'status' => ['sometimes', 'nullable', 'regex:/^[a-z_]{1,40}$/D'],
            'sort' => ['sometimes', 'in:newest,oldest']]);
        $q = DB::query()->fromSub($union, 'activity');
        // Facets come from the complete owner-scoped feed, independent of page and selected filters.
        $currencies = (clone $q)->whereNotNull('currency')->distinct()->orderBy('currency')->pluck('currency')->all();
        $statuses = (clone $q)->whereNotNull('status')->distinct()->orderBy('status')->pluck('status')->all();
        foreach (['currency', 'status'] as $field) if (! empty($input[$field])) $q->where($field, $input[$field]);
        if (isset($input['search']) && $input['search'] !== '') {
            // Position treats percent/underscore literally and uses bound parameters.
            $q->whereRaw("position(lower(?) in lower(concat_ws(' ', search_text, status, currency))) > 0", [$input['search']]);
        }
        $direction = ($input['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $page = $q->orderBy('occurred_at', $direction)->orderBy('kind')->orderBy('selector', $direction)
            ->paginate((int) ($input['per_page'] ?? 15), ['*'], 'page', (int) ($input['page'] ?? 1));
        return ['data' => $page->getCollection()->map($project)->values()->all(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currencies' => $currencies, 'statuses' => $statuses];
    }

    private function provider(int $id, Request $request, ?User $owner, bool $detail = false): array
    {
        $record = Transaction::query()->when($owner !== null, fn ($q) => $q->where('user_id', $owner->id))->findOrFail($id);
        if ($owner !== null) $record->setAttribute('wallet_context_projection', $this->walletContext->context($record));
        $resource = $owner === null ? new TransactionDetailResource($record) : new TransactionResource($record);
        $mapping = $record->raw_data['dynamic_wallet_mapping'] ?? null;
        $result = [...$resource->resolve($request), 'record_kind' => 'provider', 'activity_key' => 'provider:'.$id,
            'billing_observation' => is_array($mapping) ? ($mapping['billing'] ?? null) : null,
            'destination_observation' => is_array($mapping) ? ($mapping['destination'] ?? null) : null,
            // This branch is reached only after excludeLinked retained the standalone row.
            'correlation_pending' => is_array($mapping)];
        if ($detail) {
            $transfer = null;
            if ($mapping === null && $record->transfer_id !== null && $this->instructionVisible($request, $owner)) {
                $transfer = Transfer::query()->with('provider:id,code')->where('user_id', $record->user_id)
                    ->where('provider_id', $record->provider_id)->find($record->transfer_id);
            }
            $result['payment_details'] = $this->details->transaction($record, $result, $transfer,
                $transfer === null ? [] : PaymentDetailsDisplaySources::transfer($transfer));
        }
        return $result;
    }

    private function instructionVisible(Request $request, ?User $owner): bool
    {
        // Transfer/monitoring permission stays separate from transactions.view.
        return $owner !== null || $request->user()?->hasPermission('transfers.view') === true;
    }

    private function dynamic(string $id, ?User $owner = null, bool $detail = false, bool $instructionVisible = true): array
    {
        $intent = NiumDynamicIntent::query()->where('execution_contract_version', 2)
            ->when($owner !== null, fn ($q) => $q->where('user_id', $owner->id))->findOrFail($id);
        $admin = $owner === null;
        $owner ??= User::query()->findOrFail($intent->user_id);
        $p = $this->payments->customer($owner, $id);
        $money = fn (?string $amount) => $amount === null ? null : ['amount' => $amount, 'currency' => $p['source_currency']];
        $records = DB::table('transactions as tr')->where('tr.user_id', $owner->id)->where('tr.provider_id', $intent->provider_id)
            ->where('tr.raw_data->dynamic_wallet_mapping->verified_intent_id', $id);
        // Repeat the same scope/linkage check used by list suppression. Never expose guessed aliases.
        $linked = clone $records;
        DynamicTransactionCorrelation::excludeLinked($linked, 'tr');
        $unlinkedIds = $linked->pluck('tr.id');
        $verifiedRecords = $records->whereNotIn('tr.id', $unlinkedIds)->orderBy('tr.id')->get();
        $remittanceRecords = $verifiedRecords->filter(static fn ($row) =>
            $row->direction === 'debit'
            && in_array($row->transaction_type, ['Remittance_Debit_External', 'Remittance_Debit'], true)
        );
        $bookedRecord = $remittanceRecords->count() === 1
            ? $remittanceRecords->first() : null;
        $providerRecords = $verifiedRecords
            ->map(static function ($row): array {
                $metadata = json_decode($row->raw_data, true)['dynamic_wallet_mapping'];
                return ['id' => $row->id, 'movement_id' => $metadata['movement_id'],
                    'billing' => $metadata['billing'], 'destination' => $metadata['destination'],
                    'fee_observation' => NiumDynamicFeeObservation::publicObservation($metadata),
                    'provider_status' => $metadata['provider_status'], 'settlement_status' => $metadata['settlement_status'],
                    'association_basis' => $metadata['correlation']['association_basis'],
                    'financial_order_correlated' => $metadata['correlation']['financial_order_correlated'],
                    'posting_authorized' => false];
            })->all();
        $status = match ($p['status']) {
            'paid' => 'completed', 'requires_attention' => 'exception',
            'queued', 'processing', 'pending_provider_confirmation' => 'processing', default => $p['status'],
        };
        $result = ['id' => 'dynamic:'.$id, 'record_kind' => 'dynamic', 'activity_key' => 'dynamic:'.$id,
            'user_id' => (int) $intent->user_id, 'provider_id' => (int) $intent->provider_id,
            'bank_account_id' => null, 'transfer_id' => null, 'external_transaction_id' => $p['client_reference'],
            'transaction_type' => 'Dynamic payment', 'direction' => 'debit', 'currency' => $p['source_currency'],
            'amount' => $p['actual_debit_usd'], 'fee_amount' => null, 'description' => 'Payment',
            'reference_text' => $p['client_reference'], 'provider_reference' => $intent->outbox->provider_reference,
            'status' => $status, 'booked_at' => $bookedRecord?->booked_at,
            'value_date' => $bookedRecord?->value_date, 'wallet_context' => null,
            'compliance_review_required' => false, 'compliance_status' => null, 'compliance_reviewed_at' => null,
            'created_at' => $p['created_at'], 'updated_at' => null, 'submitted_at' => $p['submission_started_at'],
            'payment' => ['intent_id' => $id, 'authorized' => $money($p['total_usd_debit']),
                'reserved' => $money($p['reservation_state'] === 'held' ? $p['total_usd_debit'] : '0'),
                'posted_debit' => $money($p['actual_debit_usd']), 'destination' => $p['destination_amount'],
                'refund' => $money($p['actual_refund_usd']), 'provider_status' => $p['provider_status'],
                'financial_state' => $p['financial_state'], 'reservation_state' => $p['reservation_state'],
                'payout_rail' => $p['payout_rail'] ?? 'LOCAL', 'recipient_net_guaranteed' => false,
                'provider_records' => $providerRecords], 'can_resubmit' => false];
        if ($detail) {
            $result['payment_details'] = $this->details->dynamic($intent, $p, $result, $instructionVisible,
                $instructionVisible ? PaymentDetailsDisplaySources::dynamic($intent) : []);
            if ($admin) {
                $result['payment_details_admin'] = [
                    'customer_id' => (int) $intent->user_id,
                    // Operational provider metadata; never a historical party snapshot.
                    'provider_name' => IntegrationProvider::query()->whereKey($intent->provider_id)->value('name'),
                    'financial_reconciled' => $instructionVisible ? $p['financial_reconciled'] : null,
                ];
            }
        }
        return $result;
    }
}
