<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\IntegrationProvider;
use App\Models\NiumDynamicIntent;
use App\Models\NiumDynamicPayoutOutbox;
use Illuminate\Http\Request;
use RuntimeException;

/** Called only inside the existing authenticated, deduplicated Nium webhook infrastructure. */
final class DynamicPayoutWebhook
{
    public function __construct(private readonly DynamicPayoutDispatcher $dispatcher) {}

    /** Header identity is for delivery deduplication only, scoped to a known Dynamic V2 target. */
    public function deliveryId(IntegrationProvider $provider, array $payload, array $resource, Request $request): ?string
    {
        if (config('nium_dynamic_payouts.reconciliation_enabled', false) !== true
            && config('nium_dynamic_confirmation.automatic_dispatch_enabled', false) !== true) return null;
        $header = $request->header('x-request-id');
        if (! is_string($header) || trim($header) === '') return null;
        $data = array_merge($payload, $resource);
        $reference = $data['systemReferenceNumber'] ?? null;
        if (! is_string($reference)) return null;
        $targets = NiumDynamicPayoutOutbox::query()->join('nium_dynamic_intents as i', 'i.id', '=', 'nium_dynamic_payout_outbox.intent_id')
            ->where('i.provider_id', $provider->id)->where('i.execution_contract_version', 2)->where('attempts', 1)
            ->where('provider_reference', $reference)->select('nium_dynamic_payout_outbox.*')->limit(2)->get();
        if ($targets->count() !== 1) return null;
        $outbox = $targets->sole();
        $intent = NiumDynamicIntent::query()->findOrFail($outbox->intent_id);
        $scope = DynamicFinancialExecutionV2Request::scope($intent);
        if (($data['clientHashId'] ?? null) !== $scope['client'] || ($data['customerHashId'] ?? null) !== $scope['customer']
            || ($data['walletHashId'] ?? null) !== $scope['wallet']
            || (isset($data['externalId']) && $data['externalId'] !== $outbox->operation_key)) return null;
        if (strlen($header) > 255 || trim($header) !== $header || preg_match('/[\x00-\x1F\x7F]/', $header)) {
            throw new RuntimeException('dynamic_webhook_event_identity_invalid');
        }
        return $header;
    }

    public function observe(IntegrationProvider $provider, array $payload, array $resource): bool
    {
        if (config('nium_dynamic_payouts.reconciliation_enabled', false) !== true
            && config('nium_dynamic_confirmation.automatic_dispatch_enabled', false) !== true) {
            return false;
        }
        $data = array_merge($payload, $resource);
        $reference = $data['systemReferenceNumber'] ?? $data['system_reference_number'] ?? $data['authCode'] ?? null;
        $external = $data['externalId'] ?? null;
        // externalId is provider text; only UUID-compatible values can query the internal UUID key.
        // Keep $external untouched for the locked ownership/correlation checks.
        $lookupOperationKey = \Illuminate\Support\Str::isUuid($external) ? $external : null;
        if (! is_string($reference) && $lookupOperationKey === null) {
            return false;
        }
        $ids = NiumDynamicPayoutOutbox::query()->join('nium_dynamic_intents as i', 'i.id', '=', 'nium_dynamic_payout_outbox.intent_id')
            ->where('i.provider_id', $provider->id)->where('attempts', 1)
            ->where(function ($q) use ($reference, $lookupOperationKey): void {
                if (is_string($reference)) {
                    $q->where('provider_reference', $reference);
                }
                if ($lookupOperationKey !== null) {
                    $q->orWhere('operation_key', $lookupOperationKey);
                }
            })->select('nium_dynamic_payout_outbox.id')->get();
        if ($ids->isEmpty()) {
            return false;
        }
        if ($ids->count() !== 1) {
            throw new RuntimeException('dynamic_webhook_reference_conflict');
        }
        if ($this->dispatcher->isV2($ids->sole()->id)) {
            $this->dispatcher->observeV2Webhook($ids->sole()->id, $data,
                is_string($reference) ? $reference : null, is_string($external) ? $external : null);
            return true;
        }
        $this->dispatcher->locked($ids->sole()->id, function ($intent, $outbox) use ($data, $reference, $external): void {
            OwnerFirst::current([$intent->user_id]);
            $c = $intent->confirmed_terms['context']['corridor'];
            if (($data['clientHashId'] ?? null) !== $c['client'] || ($data['customerHashId'] ?? null) !== $intent->customer
                || ($data['walletHashId'] ?? null) !== $intent->source_wallet
                || (is_string($external) && $external !== $outbox->operation_key)
                || (is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference) !== 1)
                || (is_string($reference) && $outbox->provider_reference !== null && $reference !== $outbox->provider_reference)) {
                throw new RuntimeException('dynamic_webhook_scope_unverified');
            }
            if (is_string($reference)) {
                // A callback can beat the POST response, including one that times out.
                $outbox->provider_reference = $reference;
            }
            $status = strtoupper(trim((string) ($data['status'] ?? $data['subStatus'] ?? '')));
            $status = match (strtoupper((string) ($data['template'] ?? ''))) {
                'REMIT_TRANSACTION_RETURNED_WEBHOOK' => 'RETURNED',
                'REMIT_TRANSACTION_REJECTED_WEBHOOK' => 'REJECTED',
                'REMIT_TRANSACTION_PAID_WEBHOOK' => 'PAID',
                default => $status,
            };
            $status = match ($status) {
                'DECLINED' => 'REJECTED',
                'ERROR', 'BLOCKED' => 'FAILED',
                default => $status,
            };
            if (in_array($status, ['RETURNED', 'REJECTED', 'FAILED', 'CANCELLED'], true)) {
                // A late failure must not downgrade an already observed return.
                $outbox->provider_status = $outbox->provider_status === 'RETURNED' ? 'RETURNED' : $status;
                $outbox->financial_risk_state = 'PROVIDER_EXCEPTION_REQUIRES_REVIEW';
                DynamicPayoutDispatcher::exception($outbox, 'dynamic_provider_terminal_exception');
                // Preserve any consumed debit. A return is never authority to repost or refund locally.
            } else {
                if (! in_array($outbox->provider_status, ['RETURNED', 'REJECTED', 'FAILED', 'CANCELLED'], true)) {
                    if ($status === 'PAID') {
                        $outbox->provider_status = 'PAID';
                    }
                    if ($outbox->state !== 'matched') {
                        $outbox->next_reconciliation_at = now();
                    }
                }
                DynamicPayoutDispatcher::persist($outbox);
            }
            // Browser/webhook amounts never mark accounting matched; only the authenticated GET does.
        });

        return true;
    }
}
