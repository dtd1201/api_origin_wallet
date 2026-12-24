<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\NiumDynamicPayoutOutbox;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DynamicPayoutGate
{
    public static function assertDispatchEnabled(?\App\Models\NiumDynamicIntent $intent = null, ?array $preparationScope = null): void
    {
        self::controls($preparationScope !== null);
        if (DynamicPayoutEnvironment::configured()->identity === 'production') {
            if ($preparationScope !== null) DynamicProductionAdmission::forScope($preparationScope);
            elseif ($intent !== null) DynamicProductionAdmission::assertIntent($intent);
            else throw new RuntimeException('dynamic_live_admission_denied');
        }
    }

    /** Control checks only: creating a grant grants no transport or submission permission. */
    public static function assertPreparationControls(): void { self::controls(true); }
    public static function assertSubmissionControls(): void { self::controls(false); }

    private static function controls(bool $preparation): void
    {
        if (config('nium_dynamic_confirmation.automatic_dispatch_enabled', false) !== true
            || config('nium_dynamic_confirmation.enabled', false) !== true
            || config('nium_dynamic_quotes.quote_contract_enabled', false) !== true
            || config('nium_dynamic_quotes.confirmation_contract_enabled', false) !== true) {
            throw new RuntimeException('dynamic_automatic_dispatch_disabled');
        }
        $environment = DynamicPayoutEnvironment::configured();
        if ($environment->identity === 'production' && ! $preparation) {
            $policy = DynamicProductionAdmissionMode::current();
            $reference = config('nium_dynamic_payouts.operator_authorization_reference');
            if (config('nium_dynamic_payouts.live_automatic_dispatch_authorized', false) !== true
                || ($policy->mode === 'CONTROLLED' && (! is_string($reference) || trim($reference) === '' || strlen($reference) > 255
                || preg_match('/[\x00-\x1F\x7F]/', $reference)))) {
                throw new RuntimeException('dynamic_live_dispatch_requires_operator_authorization');
            }
        }
        if (config('nium_dynamic_payouts.reconciliation_enabled', false) !== true) {
            throw new RuntimeException('dynamic_dispatch_requires_reconciliation');
        }
        $environment->assertContract('remittance');
        // Require the technical GET recovery contract. Complete financial evidence
        // is evaluated separately; missing fees must never become matched settlement.
        $environment->assertTransactionsReadContract();
    }

    public static function assertWalletClear(int $providerId, string $wallet, ?string $exceptIntent = null): void
    {
        // A Standard sender may have sent a POST without a retained acceptance.
        // Normal pending/submitted work is deliberately not a wallet-wide fence.
        if (\App\Models\Transfer::query()->useWritePdo()->where('provider_id', $providerId)
            ->whereIn('status', ['submitting', 'submission_unknown'])
            ->whereIn('raw_data->wallet->balance_id', \App\Models\Balance::query()->where('provider_id', $providerId)
                ->where('external_account_id', $wallet)->selectRaw('CAST(id AS TEXT)'))->exists()) {
            throw new RuntimeException('dynamic_wallet_has_unresolved_payout');
        }
        $blocking = NiumDynamicPayoutOutbox::query()->useWritePdo()->join('nium_dynamic_intents as i', 'i.id', '=', 'nium_dynamic_payout_outbox.intent_id')
            ->where('i.provider_id', $providerId)->where('i.source_wallet', $wallet)
            ->when($exceptIntent !== null, fn ($q) => $q->where('i.id', '!=', $exceptIntent))
            ->where(function ($q): void {
                $q->whereIn('nium_dynamic_payout_outbox.state', ['claimed', 'submitted', 'ambiguous'])
                    ->orWhere('nium_dynamic_payout_outbox.financial_state', 'discrepancy')
                    ->orWhere(fn ($exceptions) => $exceptions->where('nium_dynamic_payout_outbox.state', 'exception')
                        ->where('nium_dynamic_payout_outbox.attempts', 1));
            })
            ->when(
                Schema::hasColumn('nium_dynamic_intents', 'execution_contract_version')
                    && Schema::hasColumns('nium_dynamic_payout_outbox', [
                        'financial_risk_state',
                        'exception_code',
                        'financial_state',
                        'provider_status',
                    ]),
                function ($query): void {
                    $query->whereNot(function ($resolved): void {
                        $resolved->where('i.execution_contract_version', 2)
                            ->where('nium_dynamic_payout_outbox.financial_risk_state', 'V2_AUTHENTICATED_ACCOUNTING')
                            ->whereNull('nium_dynamic_payout_outbox.exception_code')
                            ->where(function ($state): void {
                                $state->where('nium_dynamic_payout_outbox.financial_state', 'refunded')
                                    ->orWhere(fn ($paid) => $paid->where('nium_dynamic_payout_outbox.financial_state', 'settled')
                                        ->where('nium_dynamic_payout_outbox.provider_status', 'PAID'));
                            });
                    });
                }
            )
            ->pluck('nium_dynamic_payout_outbox.id');
        foreach ($blocking as $id) {
            try { DynamicWalletCommitmentPolicy::assertNormalCommitment($id, $providerId, $wallet); }
            catch (\Throwable $e) { throw new RuntimeException('dynamic_wallet_has_unresolved_payout', 0, $e); }
        }
    }
}
