<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{Balance, NiumDynamicIntent, NiumDynamicPayoutOutbox, NiumDynamicReservation};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Clearance of an existing commitment only. Never grants funds, dispatch or settlement authority. */
final class DynamicWalletCommitmentPolicy
{
    public static function assertNormalCommitment(string $outboxId, int $providerId, string $wallet): void
    {
        $found = NiumDynamicPayoutOutbox::query()->useWritePdo()->findOrFail($outboxId);
        if ($found->state !== 'claimed') {
            self::assertNormalSubmitted($outboxId, $providerId, $wallet);
            return;
        }
        if (DB::getDriverName() !== 'pgsql') C::refuse('dynamic_wallet_has_unresolved_payout');
        $owner = NiumDynamicIntent::query()->useWritePdo()->findOrFail($found->intent_id)->user_id;
        OwnerFirst::users([$owner], function () use ($owner, $outboxId, $providerId, $wallet): void {
            $o = NiumDynamicPayoutOutbox::query()->useWritePdo()->findOrFail($outboxId);
            $i = NiumDynamicIntent::query()->useWritePdo()->findOrFail($o->intent_id);
            if ((string) $i->user_id !== (string) $owner || (int) $i->provider_id !== $providerId
                || $i->source_wallet !== $wallet || (int) $i->execution_contract_version !== 2
                || $o->state !== 'claimed' || $o->attempts !== 0 || $o->submission_started_at !== null
                || $o->provider_reference !== null || $o->provider_status !== null || $o->exception_code !== null
                || $o->financial_state !== 'pending' || $o->financial_risk_state !== 'PROVIDER_ACCOUNTING_UNVERIFIED'
                || ! \Illuminate\Support\Str::isUuid($o->claim_token ?? '')
                || ! \Illuminate\Support\Str::isUuid($o->operation_key ?? '') || $o->claimed_at === null
                || $o->claimed_at->isFuture() || $o->claimed_at->copy()->addSeconds(max(60,
                    (int) config('nium_dynamic_payouts.claim_timeout_seconds', 120)))->lessThanOrEqualTo(now())) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            $w = Balance::query()->lockForUpdate()->findOrFail($i->balance_id);
            if ((string) $w->user_id !== (string) $owner || (int) $w->provider_id !== $providerId
                || $w->external_account_id !== $wallet || $w->currency !== 'USD') C::refuse('dynamic_wallet_has_unresolved_payout');
            SharedWalletReservationInvariant::assertConsistent($w);
            DynamicFinancialExecutionV2Contract::reservationDebit($i);
            $scope = DynamicFinancialExecutionV2Request::scope($i);
            DynamicPayoutEnvironment::configured()->assertBinding($scope['provider_origin'], $scope['environment']);
            $json = DynamicFinancialExecutionV2Request::json($i, $o->operation_key);
            $r = NiumDynamicReservation::query()->useWritePdo()->findOrFail($i->financial_reservation_id);
            if ($scope['client'] !== config('services.nium.client_id') || $r->state !== 'held'
                || $o->request_json !== $json || $o->request_sha256 !== hash('sha256', $json)
                || DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->exists()) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            // A durable, valid, not-yet-started wire claim is a LOCAL commitment.
            // Its entire hold stays in U; this grants neither dispatch nor provider inclusion.
        });
    }

    public static function assertNormalSubmitted(string $outboxId, int $providerId, string $wallet): void
    {
        if (DB::getDriverName() !== 'pgsql') C::refuse('dynamic_wallet_has_unresolved_payout');
        $found = NiumDynamicPayoutOutbox::query()->useWritePdo()->findOrFail($outboxId);
        $owner = NiumDynamicIntent::query()->useWritePdo()->findOrFail($found->intent_id)->user_id;
        // Joins only an authenticated existing owner root, or creates a brief owner root.
        // All financial writers serialize here; no provider I/O or new authority acquisition.
        OwnerFirst::users([$owner], function () use ($owner, $outboxId, $providerId, $wallet): void {
            $o = NiumDynamicPayoutOutbox::query()->useWritePdo()->findOrFail($outboxId);
            $i = NiumDynamicIntent::query()->useWritePdo()->findOrFail($o->intent_id);
            if ((string) $i->user_id !== (string) $owner || (int) $i->provider_id !== $providerId
                || $i->source_wallet !== $wallet || (int) $i->execution_contract_version !== 2
                || $o->state !== 'submitted' || $o->attempts !== 1 || $o->submission_started_at === null
                || $o->exception_code !== null || $o->financial_state !== 'pending'
                || $o->financial_risk_state !== 'PROVIDER_ACCOUNTING_UNVERIFIED'
                || ! in_array($o->provider_status, ['ACCEPTED', 'PENDING', 'PROCESSING', 'APPROVED', 'PAID'], true)
                || ! is_string($o->provider_reference)
                || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $o->provider_reference) !== 1) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            $w = Balance::query()->lockForUpdate()->findOrFail($i->balance_id);
            if ((string) $w->user_id !== (string) $owner || (int) $w->provider_id !== $providerId
                || $w->external_account_id !== $wallet || $w->currency !== 'USD') {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            // Existing deployed SELECT-only graph verifier checks reciprocal authority,
            // consent, consumption, exact owned hold and ledger identity, and revocation.
            // false permits an already accepted quote to expire; no deadline is renewed.
            DB::select('SELECT nium_v2_assert_graph(?, false)', [$i->id]);
            DynamicFinancialExecutionV2Contract::reservationDebit($i);
            $binding = DynamicFinancialV2EvidenceIssuer::binding($i, $o); // Exact frozen bytes and regenerated wire identity.
            DynamicPayoutEnvironment::configured()->assertBinding($binding['scope']['provider_origin'], $binding['scope']['environment']);
            if ($binding['scope']['client'] !== config('services.nium.client_id')
                || NiumDynamicPayoutOutbox::query()->useWritePdo()->join('nium_dynamic_intents as peer', 'peer.id', '=', 'nium_dynamic_payout_outbox.intent_id')
                    ->where('peer.provider_id', $providerId)->where('peer.source_wallet', $wallet)
                    ->where('nium_dynamic_payout_outbox.provider_reference', $o->provider_reference)
                    ->where('nium_dynamic_payout_outbox.id', '!=', $o->id)->exists()) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            $r = NiumDynamicReservation::query()->useWritePdo()->findOrFail($i->financial_reservation_id);
            $reserved = BigDecimal::of(DynamicReservationLedger::storage((string) $w->reserved_balance));
            SharedWalletReservationInvariant::assertConsistent($w);
            if ($r->state !== 'held' || $reserved->isLessThan($i->total_debit)
                || DB::table('nium_dynamic_v2_financial_receipts')->where('intent_id', $i->id)->exists()) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            $e = $o->financial_evidence;
            if (! is_array($e) || ($e['operation_key'] ?? null) !== $o->operation_key
                || ($e['request_sha256'] ?? null) !== $o->request_sha256) {
                C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            if (($e['kind'] ?? null) === 'POST' && ($e['correlated'] ?? null) === true
                && is_int($e['http_status'] ?? null) && $e['http_status'] >= 200 && $e['http_status'] < 300) {
                C::digest($e['response_sha256'] ?? null);
                self::observed($e['observed_at'] ?? null, $o);
                return; // Includes PAID awaiting financial evidence: full hold stays in U, no early closure.
            }
            self::assertGetObservation($i, $o, $e);
        });
    }

    private static function observed(mixed $value, NiumDynamicPayoutOutbox $o): void
    {
        $at = C::instant($value);
        if ($at < $o->submission_started_at->toDateTimeImmutable() || $at > now()->toDateTimeImmutable()) {
            C::refuse('dynamic_wallet_has_unresolved_payout');
        }
    }

    private static function assertGetObservation(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, array $e): void
    {
        $result = $e['result'] ?? null;
        if (($e['kind'] ?? null) !== 'GET' || ! is_array($result) || ($result['reason'] ?? null) !== null
            || ($result['provider_reference'] ?? null) !== $o->provider_reference
            || ($result['provider_status'] ?? null) !== $o->provider_status
            || ! is_array($result['response_sha256'] ?? null) || ! array_is_list($result['response_sha256'])
            || $result['response_sha256'] === [] || count($result['response_sha256']) > 100) {
            C::refuse('dynamic_wallet_has_unresolved_payout');
        }
        foreach ($result['response_sha256'] as $hash) C::digest($hash);
        self::observed($result['observed_at'] ?? null, $o);
        $binding = DynamicTransactionCorrelation::forIntent($i, $o);
        // GET replaces the latest POST projection. Require the actual retained authenticated
        // batch as well, and recompute supported correlation; never trust a status/boolean alone.
        $observations = DB::table('nium_dynamic_v2_financial_observations')->where('intent_id', $i->id)
            ->where('verified', false)->where('document->kind', 'UNVERIFIED_FINANCIAL_BATCH')
            ->where('document->batch->observed_at', $result['observed_at'])->limit(101)->get();
        if ($observations->count() > 100) C::refuse('dynamic_wallet_has_unresolved_payout');
        foreach ($observations as $observation) {
            $document = json_decode($observation->document, true, 64, JSON_THROW_ON_ERROR);
            if (C::hash($document) !== $observation->fingerprint) C::refuse('dynamic_wallet_has_unresolved_payout');
            $batch = $document['batch'] ?? [];
            if (($batch['response_sha256'] ?? null) !== $result['response_sha256'] || ($batch['complete'] ?? null) !== true
                || ! is_array($batch['records'] ?? null) || ! array_is_list($batch['records'])
                || isset($batch['rejected_financial_observation'])) continue;
            $counts = DynamicTransactionCorrelation::movementCounts($batch['records']);
            $matches = [];
            foreach ($batch['records'] as $row) {
                if (! is_array($row) || ! DynamicTransactionCorrelation::scopeMatches($row, $binding['scope'])
                    || ($counts[DynamicTransactionCorrelation::movementId($row) ?? ''] ?? 0) !== 1) {
                    C::refuse('dynamic_wallet_has_unresolved_payout');
                }
                if (DynamicTransactionCorrelation::remittanceCandidate($binding, $row)) $matches[] = $row;
            }
            if (count($matches) !== 1) continue;
            $row = $matches[0];
            $decision = DynamicTransactionCorrelation::assess($binding, $row);
            if ($decision['observation_correlated'] !== true
                || C::canonical($decision) !== C::canonical($result['correlation'] ?? [])
                || DynamicProviderStatus::normalize($row['status'] ?? null) !== $o->provider_status) continue;
            foreach ($i->confirmed_terms['provider_instruction']['remittance'] as $field => $value) {
                if (array_key_exists($field, $row) && $row[$field] !== $value) C::refuse('dynamic_wallet_has_unresolved_payout');
            }
            return; // Observation proves acceptance only; it cannot debit, release or establish inclusion.
        }
        C::refuse('dynamic_wallet_has_unresolved_payout');
    }
}
