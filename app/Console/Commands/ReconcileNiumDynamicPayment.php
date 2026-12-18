<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};
use App\Services\Nium\DynamicConfirmation\DynamicPayoutReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Narrow operational entry to existing GET recovery. Never dispatches or alters retry eligibility. */
final class ReconcileNiumDynamicPayment extends Command
{
    protected $signature = 'nium:reconcile-dynamic-payment {intent : Existing V2 intent UUID}';
    protected $description = 'Run due authenticated reconciliation for one submitted Dynamic V2 payment';

    public function handle(DynamicPayoutReconciler $reconciler): int
    {
        $id = (string) $this->argument('intent');
        if (! Str::isUuid($id) || config('nium_dynamic_payouts.reconciliation_enabled', false) !== true) {
            $this->error('A valid intent and enabled reconciliation are required.');
            return self::FAILURE;
        }
        $intent = NiumDynamicIntent::query()->where('execution_contract_version', 2)->find($id);
        $outbox = $intent === null ? null : NiumDynamicPayoutOutbox::query()
            ->where('intent_id', $id)->find($intent->financial_outbox_id);
        if ($outbox === null || $outbox->attempts !== 1 || $outbox->submission_started_at === null
            || ! in_array($outbox->state, ['submitted', 'ambiguous', 'exception'], true)) {
            $this->error('No submitted V2 payment eligible for retained reconciliation.');
            return self::FAILURE;
        }
        if ($outbox->next_reconciliation_at?->isFuture()
            || $outbox->reconciliation_claimed_at?->addSeconds(120)->isFuture()) {
            $this->info('Skipped: reconciliation is scheduled later or already claimed.');
            return self::SUCCESS;
        }
        $before = $outbox->reconciliation_attempts;
        $reconciler->reconcile($outbox->id);
        $outbox->refresh();
        $this->line(json_encode(['intent_id' => $id, 'outbox_id' => $outbox->id,
            'reconciliation_attempted' => $outbox->reconciliation_attempts > $before,
            'state' => $outbox->state, 'provider_status' => $outbox->provider_status,
            'financial_state' => $outbox->financial_state, 'exception_code' => $outbox->exception_code,
            'next_reconciliation_at' => $outbox->next_reconciliation_at?->toISOString()], JSON_THROW_ON_ERROR));
        // Success means the entry point completed, never a declaration of financial settlement.
        return self::SUCCESS;
    }
}
