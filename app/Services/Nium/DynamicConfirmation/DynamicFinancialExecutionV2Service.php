<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C,
    PayoutAmountMode, PayoutInstruction, VerifiedFinancialAuthorityV2};
use App\Models\{Balance, Beneficiary, IntegrationProvider, KycProfile, NiumDynamicIntent,
    NiumDynamicPayoutOutbox, NiumDynamicReservation, User, UserProviderAccount};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Internal verified consent boundary; dispatch is scheduled only after root commit. */
final class DynamicFinancialExecutionV2Service
{
    public function __construct(
        private readonly DynamicReservationLedger $ledger,
        private readonly DynamicFinancialAuthorityIssuer $issuer = new DynamicFinancialAuthorityIssuer,
    ) {}

    /** Retain an issued capability, never a caller document or a promoted Candidate. */
    public function review(User $owner, FinancialAuthorityRequestV2 $request, VerifiedFinancialAuthorityV2 $authority): string
    {
        $this->storage($owner);
        if ($request->scope['owner_id'] !== (int) $owner->id) C::refuse('dynamic_financial_terms_changed');
        return OwnerFirst::users([$owner->id], function () use ($owner, $request, $authority): string {
            $document = $authority->snapshot();
            $authority->assertBinding($request, $authority->fingerprint(), now()->toDateTimeImmutable());
            $records = $this->validate($owner, $request, $document);
            $this->ledger->assertAvailableForReservation($records->wallet, $document['terms']['total_usd_debit']);
            $existing = DB::table('nium_dynamic_verified_authorities')->where('user_id', $owner->id)
                ->where('fingerprint', $authority->fingerprint())->lockForUpdate()->first();
            if ($existing !== null) return $existing->id;
            $s = $request->scope;
            $id = (string) Str::uuid();
            if (! DB::table('nium_dynamic_verified_authorities')->insert([
                'id' => $id, 'user_id' => $owner->id, 'provider_id' => $s['provider_id'],
                'provider_account_id' => $s['provider_account_id'], 'balance_id' => $s['balance_id'],
                'beneficiary_id' => $s['beneficiary_id'], 'fingerprint' => $authority->fingerprint(),
                'request_fingerprint' => $request->fingerprint(), 'document' => $this->json($document),
                'request' => $this->json($this->requestDocument($request)),
                'financial_valid_until' => $document['terms']['valid_until'],
                'quote_expires_at' => $document['terms']['fx']['expires_at'],
                'quote_consumption_key' => $this->quoteKey($document), 'created_at' => C::utc(now()->toDateTimeImmutable()),
            ])) C::refuse('dynamic_financial_authority_not_persisted');
            return $id;
        }, 3);
    }

    /** A customer action persists the exact reviewed authority; client money is never accepted. */
    public function consent(User $owner, string $authorityId, string $acceptedFingerprint, string $reference): string
    {
        $this->storage($owner);
        $this->selectors($authorityId, $acceptedFingerprint, $reference);
        return OwnerFirst::users([$owner->id], function () use ($owner, $authorityId, $acceptedFingerprint, $reference): string {
            $a = $this->archive($owner, $authorityId);
            if (! hash_equals($a->fingerprint, $acceptedFingerprint)) C::refuse('dynamic_financial_terms_changed');
            $existing = DB::table('nium_dynamic_verified_consents')->where('user_id', $owner->id)
                ->where('reference_sha256', hash('sha256', $reference))->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->authority_id !== $a->id || $existing->authority_fingerprint !== $acceptedFingerprint) {
                    C::refuse('dynamic_confirmation_idempotency_conflict');
                }
                if (! NiumDynamicIntent::query()->where('user_id', $owner->id)->where('financial_consent_id', $existing->id)->exists()) {
                    DynamicConfirmationAttemptService::assertUnfenced($owner, $a->id, $reference);
                    [$request, $document] = $this->restoreRequest($a);
                    $this->validate($owner, $request, $document);
                }
                return $existing->id; // Committed receipt retrieval survives expiry; an unused consent was independently revalidated.
            }
            DynamicConfirmationAttemptService::assertUnfenced($owner, $a->id, $reference);
            if (DB::table('nium_dynamic_verified_consents')->where('authority_id', $a->id)->exists()) {
                C::refuse('dynamic_confirmation_idempotency_conflict');
            }
            if ($this->decode($a->document)['terms']['scope']['environment'] === 'production') {
                DynamicPayoutGate::assertSubmissionControls();
                DynamicProductionAdmission::assertAuthority($a);
            }
            [$request, $document] = $this->restoreRequest($a);
            $this->validate($owner, $request, $document);
            $at = C::utc(now()->toDateTimeImmutable());
            $binding = DynamicFinancialExecutionV2Contract::consent($a->id, $document, (string) $owner->id, $reference, $at);
            $id = (string) Str::uuid();
            if (! DB::table('nium_dynamic_verified_consents')->insert([
                'id' => $id, 'authority_id' => $a->id, 'user_id' => $owner->id,
                'authority_fingerprint' => $acceptedFingerprint, 'reference_sha256' => hash('sha256', $reference),
                'fingerprint' => C::hash($binding), 'binding' => $this->json($binding), 'consented_at' => $at,
            ])) C::refuse('dynamic_financial_consent_not_persisted');
            return $id;
        }, 3);
    }

    /** All execution writes share this owner transaction, including the shared wallet HOLD. */
    public function confirm(User $owner, string $consentId, string $acceptedFingerprint, string $reference): NiumDynamicIntent
    {
        $this->storage($owner);
        $this->selectors($consentId, $acceptedFingerprint, $reference);
        $requestHash = C::hash(['version' => DynamicFinancialExecutionV2Contract::VERSION,
            'owner' => (string) $owner->id, 'consent_id' => $consentId,
            'accepted_fingerprint' => $acceptedFingerprint, 'reference' => $reference]);
        return OwnerFirst::users([$owner->id], function ($context) use ($owner, $consentId, $acceptedFingerprint, $reference, $requestHash): NiumDynamicIntent {
            $existing = NiumDynamicIntent::query()->where('user_id', $owner->id)
                ->where('reference_sha256', hash('sha256', $reference))->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->execution_contract_version !== 2 || $existing->request_fingerprint !== $requestHash
                    || $existing->financial_consent_id !== $consentId) C::refuse('dynamic_confirmation_idempotency_conflict');
                app(DynamicConfirmationAttemptService::class)->committed($owner, $existing);
                return $existing; // Original committed result only; never re-reserve on an expired/revoked retry.
            }
            $c = DB::table('nium_dynamic_verified_consents')->where('user_id', $owner->id)->where('id', $consentId)->first();
            if ($c === null) C::refuse('dynamic_financial_consent_unavailable');
            $a = $this->archive($owner, $c->authority_id);
            DynamicConfirmationAttemptService::assertUnfenced($owner, $a->id, $reference);
            if ($this->decode($a->document)['terms']['scope']['environment'] === 'production') {
                DynamicPayoutGate::assertSubmissionControls();
                DynamicProductionAdmission::assertAuthority($a);
            }
            [$request, $document] = $this->restoreRequest($a);
            $records = $this->validate($owner, $request, $document);
            DB::table('nium_dynamic_verified_authorities')->where('id', $a->id)->lockForUpdate()->first();
            DB::table('nium_dynamic_verified_consents')->where('id', $c->id)->lockForUpdate()->first();
            $binding = $this->decode($c->binding);
            if ($a->fingerprint !== $acceptedFingerprint || $c->authority_fingerprint !== $a->fingerprint
                || $c->reference_sha256 !== hash('sha256', $reference) || C::hash($binding) !== $c->fingerprint
                || C::canonical($binding) !== DynamicFinancialExecutionV2Contract::consent($a->id, $document,
                    (string) $owner->id, $reference, $binding['consented_at'] ?? '')
                || C::instant($binding['consented_at']) > now()->toDateTimeImmutable()
                || C::instant($binding['consented_at']) < C::instant($document['issued_at'])) {
                C::refuse('dynamic_financial_consent_mismatch');
            }
            if (DB::table('nium_dynamic_verified_consumptions')->where('authority_id', $a->id)->orWhere('consent_id', $c->id)->exists()) {
                C::refuse('dynamic_financial_authority_already_consumed');
            }
            if (NiumDynamicIntent::query()->where('quote_consumption_key', $a->quote_consumption_key)->exists()) {
                C::refuse('dynamic_quote_already_consumed');
            }
            $this->ledger->assertAvailableForReservation($records->wallet, $document['terms']['total_usd_debit']);
            $intentId = (string) Str::uuid();
            $consumptionId = (string) Str::uuid();
            $reservationId = (string) Str::uuid();
            $outboxId = (string) Str::uuid();
            $terms = DynamicFinancialExecutionV2Contract::intent($a->id, $c->id, $consumptionId,
                $document, $request->instruction->snapshot());
            $t = $document['terms'];
            $s = $request->scope;
            $amount = DynamicReservationLedger::storage($t['total_usd_debit'], true);
            $at = now();
            $intent = NiumDynamicIntent::query()->forceCreate([
                'id' => $intentId, 'user_id' => $owner->id, 'provider_id' => $s['provider_id'],
                'provider_account_id' => $s['provider_account_id'], 'beneficiary_id' => $s['beneficiary_id'], 'balance_id' => $s['balance_id'],
                'execution_contract_version' => 2, 'financial_authority_id' => $a->id, 'financial_consent_id' => $c->id,
                'financial_consumption_id' => $consumptionId, 'financial_reservation_id' => $reservationId, 'financial_outbox_id' => $outboxId,
                'financial_valid_until' => $t['valid_until'], 'client_reference' => $reference,
                'reference_sha256' => hash('sha256', $reference), 'request_fingerprint' => $requestHash, 'terms_fingerprint' => C::hash($terms),
                'quote_consumption_key' => $a->quote_consumption_key, 'quote_id' => $t['fx']['quote_id'],
                'quote_expires_at' => $t['fx']['expires_at'], 'customer' => $s['customer'], 'source_wallet' => $s['wallet'],
                'amount_mode' => $t['amount_mode'], 'source_currency' => 'USD', 'destination_currency' => $s['destination_currency'],
                'total_debit' => $amount, 'consent_actor_id' => $owner->id, 'consented_at' => $c->consented_at,
                'confirmed_terms' => $terms, 'consent_binding' => $binding,
                'admission_evidence' => ['version' => DynamicFinancialExecutionV2Contract::VERSION,
                    'authority_fingerprint' => $a->fingerprint, 'dispatch' => 'DENIED'], 'created_at' => $at,
            ]);
            if (! $intent->exists) C::refuse('dynamic_intent_not_persisted');
            if (! DB::table('nium_dynamic_verified_consumptions')->insert([
                'id' => $consumptionId, 'authority_id' => $a->id, 'consent_id' => $c->id, 'user_id' => $owner->id,
                'authority_fingerprint' => $a->fingerprint, 'consent_fingerprint' => $c->fingerprint,
                'quote_consumption_key' => $a->quote_consumption_key, 'intent_id' => $intentId,
                'reservation_id' => $reservationId, 'outbox_id' => $outboxId, 'consumed_at' => C::utc($at->toDateTimeImmutable()),
            ])) C::refuse('dynamic_financial_consumption_not_persisted');
            $hold = $this->ledger->reserve($intent, $records->wallet, $reservationId, $context);
            $reservation = NiumDynamicReservation::query()->forceCreate([
                'id' => $reservationId, 'intent_id' => $intentId, 'balance_id' => $s['balance_id'],
                'currency' => 'USD', 'amount' => $amount, 'state' => 'held', 'hold_entry_id' => $hold->id, 'created_at' => $at,
            ]);
            $outbox = NiumDynamicPayoutOutbox::query()->forceCreate([
                'id' => $outboxId, 'intent_id' => $intentId, 'reservation_id' => $reservationId,
                'terms_fingerprint' => $intent->terms_fingerprint, 'state' => 'held', 'dispatchable' => false,
                'attempts' => 0, 'created_at' => $at,
            ]);
            if (! $reservation->exists || ! $outbox->exists) C::refuse('dynamic_v2_financial_graph_not_persisted');
            if ($s['environment'] === 'production') DynamicProductionAdmission::consume($a, $intent);
            $this->assertTimeAndRevocation($a->id, $document); // Server clock after all material writes.
            app(DynamicConfirmationAttemptService::class)->committed($owner, $intent);
            DB::afterCommit(static function () use ($outboxId): void {
                if (config('nium_dynamic_confirmation.automatic_dispatch_enabled', false) !== true) return;
                try { app(DynamicPayoutDispatcher::class)->dispatch($outboxId); }
                catch (\Throwable $e) {
                    // The financial confirmation is already committed. The durable worker owns recovery.
                    try { \Illuminate\Support\Facades\Log::warning('V2 post-commit dispatch deferred.',
                        ['outbox_id' => $outboxId, 'exception_class' => $e::class]); } catch (\Throwable) {}
                }
            });
            return $intent;
        }, 3);
    }

    /** Only committed V2 records, under the execution owner's existing transaction. No I/O. */
    public function revalidateCommitted(NiumDynamicIntent $intent): void
    {
        if (DB::transactionLevel() < 1) C::refuse('dynamic_v2_owner_transaction_required');
        OwnerFirst::current([$intent->user_id]);
        DynamicFinancialExecutionV2Contract::reservationDebit($intent);
        DB::select('SELECT nium_v2_assert_graph(?, false)', [$intent->id]);
        $owner = User::query()->lockForUpdate()->findOrFail($intent->user_id);
        $a = $this->archive($owner, $intent->financial_authority_id);
        [$request, $document] = $this->restoreRequest($a);
        $c = DB::table('nium_dynamic_verified_consents')->where('id', $intent->financial_consent_id)->lockForUpdate()->first();
        $binding = $this->decode($c->binding);
        $confirmationHash = C::hash(['version' => DynamicFinancialExecutionV2Contract::VERSION,
            'owner' => (string) $owner->id, 'consent_id' => $c->id,
            'accepted_fingerprint' => $a->fingerprint, 'reference' => $intent->client_reference]);
        if ($intent->request_fingerprint !== $confirmationHash || C::hash($binding) !== $c->fingerprint || C::canonical($binding) !==
            DynamicFinancialExecutionV2Contract::consent($a->id, $document, (string) $owner->id,
                $intent->client_reference, $binding['consented_at'] ?? '')
            || C::canonical($intent->confirmed_terms) !== DynamicFinancialExecutionV2Contract::intent(
                $a->id, $c->id, $intent->financial_consumption_id, $document, $request->instruction->snapshot())) {
            C::refuse('dynamic_financial_consent_mismatch');
        }
        $records = $this->validate($owner, $request, $document, $intent->id);
        $w = $records->wallet;
        $reserved = \Brick\Math\BigDecimal::of($w->reserved_balance);
        $sum = NiumDynamicReservation::query()->where('balance_id', $w->id)->where('state', 'held')->sum('amount');
        if (! $reserved->isEqualTo((string) $sum)
            || ! \Brick\Math\BigDecimal::of($w->ledger_balance)->minus($reserved)->isEqualTo($w->available_balance)
            || $reserved->isLessThan($intent->total_debit)
            || \Brick\Math\BigDecimal::of(DynamicProviderBalance::normalize(
                $w->raw_data['provider_available_balance'] ?? null))->isLessThan($reserved)) {
            C::refuse('dynamic_v2_wallet_accounting_inconsistent');
        }
        $this->assertTimeAndRevocation($a->id, $document);
    }

    /** Append-only local withdrawal, serialized with consumption. Never edits a financial snapshot. */
    public function revoke(User $owner, string $authorityId): void
    {
        $this->storage($owner);
        if (! Str::isUuid($authorityId)) C::refuse('dynamic_confirmation_request_invalid');
        OwnerFirst::users([$owner->id], function () use ($owner, $authorityId): void {
            $this->archive($owner, $authorityId);
            if (DB::table('nium_dynamic_verified_consumptions')->where('authority_id', $authorityId)->exists()) {
                C::refuse('dynamic_financial_authority_already_consumed');
            }
            DB::table('nium_dynamic_verified_revocations')->insertOrIgnore([
                'authority_id' => $authorityId, 'user_id' => $owner->id, 'revoked_at' => C::utc(now()->toDateTimeImmutable()),
            ]);
        }, 3);
    }

    /** Operator authorization only, under the existing owner transaction; cache misses refuse before I/O. */
    public function revalidateAuthorityForAdmission(User $owner, string $id): object
    {
        OwnerFirst::current([$owner->id]);
        $a = $this->archive($owner, $id);
        [$request, $document] = $this->restoreRequest($a);
        $this->validate($owner, $request, $document);
        $this->assertTimeAndRevocation($a->id, $document);
        return $a;
    }

    private function validate(User $owner, FinancialAuthorityRequestV2 $request, array $document, ?string $exceptIntent = null): LockedPayoutRecords
    {
        $s = $request->scope;
        if ($s['owner_id'] !== (int) $owner->id) C::refuse('dynamic_financial_terms_changed');
        $user = User::query()->lockForUpdate()->findOrFail($owner->id);
        $account = UserProviderAccount::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($s['provider_account_id']);
        $provider = IntegrationProvider::query()->lockForUpdate()->findOrFail($account->provider_id);
        $beneficiary = Beneficiary::query()->where('user_id', $owner->id)->where('provider_id', $provider->id)
            ->lockForUpdate()->findOrFail($s['beneficiary_id']);
        $wallet = Balance::query()->where('user_id', $owner->id)->where('provider_id', $provider->id)
            ->lockForUpdate()->findOrFail($s['balance_id']);
        $kyc = KycProfile::query()->where('user_id', $owner->id)->lockForUpdate()->firstOrFail();
        $records = new LockedPayoutRecords($user, $provider, $account, $beneficiary, $wallet, $kyc, C::hash($document));
        (new DynamicTransferConfirmationService($this->ledger))->assertLocalEligibility($records);
        if ($s['provider_id'] !== (int) $provider->id || $wallet->currency !== 'USD'
            || $s['customer'] !== $account->external_customer_id || $s['wallet'] !== $wallet->external_account_id
            || $s['receiving_account_id'] !== $beneficiary->external_beneficiary_id
            || $s['receiving_account_sha256'] !== DynamicReceivingAccountBinding::fingerprint($beneficiary)
            || $s['destination_country'] !== $beneficiary->country_code || $s['destination_currency'] !== $beneficiary->currency
            || $s['payout_rail'] !== $beneficiary->payout_method) C::refuse('dynamic_financial_terms_changed');
        DynamicPayoutGate::assertWalletClear((int) $provider->id, $s['wallet'], $exceptIntent);
        $this->assertTimeAndRevocation(null, $document);
        // Re-issue over CURRENT authenticated retained evidence. Never hydrate an archived array as a capability.
        $current = ($exceptIntent !== null && $this->issuer->usesRealNiumSource()
            ? $this->issuer->issueForCommittedExecution($request, now()->toDateTimeImmutable(), $exceptIntent)
            : $this->issuer->issue($request, now()->toDateTimeImmutable()))->snapshot();
        $current['issued_at'] = $document['issued_at']; // Issuance instant alone is not a changed financial term.
        if (C::canonical($current) !== C::canonical($document)) C::refuse('dynamic_financial_terms_changed');
        $this->assertTimeAndRevocation(null, $document);
        return $records;
    }

    private function assertTimeAndRevocation(?string $id, array $d): void
    {
        $at = now()->toDateTimeImmutable();
        if ($at < C::instant($d['issued_at']) || $at >= C::instant($d['terms']['valid_until'])
            || $at >= C::instant($d['terms']['fx']['expires_at'])) C::refuse('dynamic_confirmation_evidence_expired');
        $query = DB::table('nium_dynamic_verified_revocations as r')
            ->join('nium_dynamic_verified_authorities as a', 'a.id', '=', 'r.authority_id');
        if (($id === null ? $query->where('a.fingerprint', C::hash($d)) : $query->where('a.id', $id))->exists()) {
            C::refuse('dynamic_financial_authority_revoked');
        }
    }

    private function archive(User $owner, string $id): object
    {
        $a = DB::table('nium_dynamic_verified_authorities')->where('id', $id)->where('user_id', $owner->id)->first();
        if ($a === null) C::refuse('dynamic_financial_authority_unavailable');
        return $a;
    }

    /** Audit hydration is NOT authority issuance. Every admitting caller invokes validate next. */
    private function restoreRequest(object $a): array
    {
        $d = $this->decode($a->document);
        $r = $this->decode($a->request);
        C::keys($r, ['scope', 'amount_mode', 'input_amount', 'instruction_sha256', 'remittance',
            ...(($r['scope']['payout_rail'] ?? null) === 'SWIFT' ? ['financial_semantics_version'] : [])]);
        \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::assertDocument($d);
        C::keys($r['remittance'], ['purposeCode', 'sourceOfFunds', 'customerComments']);
        $request = new FinancialAuthorityRequestV2($r['scope'], PayoutAmountMode::from($r['amount_mode']), $r['input_amount'],
            new PayoutInstruction($r['remittance']['purposeCode'], $r['remittance']['sourceOfFunds'], $r['remittance']['customerComments']));
        if (C::canonical($r) !== C::canonical([...$request->snapshot(), 'remittance' => $request->instruction->snapshot()])) C::refuse('dynamic_financial_archive_invalid');
        if (C::hash($d) !== $a->fingerprint || $request->fingerprint() !== $a->request_fingerprint
            || $request->fingerprint() !== ($d['request_sha256'] ?? null)
            || $request->instructionSha256() !== $r['instruction_sha256']
            || $this->quoteKey($d) !== $a->quote_consumption_key) C::refuse('dynamic_financial_archive_invalid');
        return [$request, $d];
    }

    private function requestDocument(FinancialAuthorityRequestV2 $r): array
    {
        return [...$r->snapshot(), 'remittance' => $r->instruction->snapshot()];
    }

    private function quoteKey(array $d): string
    {
        $s = $d['terms']['scope'];
        return NiumDynamicIntent::quoteConsumptionKey($s['provider_id'], $s['environment'], $s['client'], $s['customer'], $d['terms']['fx']['quote_id']);
    }

    private function storage(User $owner): void
    {
        if (DB::getDriverName() !== 'pgsql') C::refuse('dynamic_financial_store_requires_postgres');
        if (! $owner->exists || (int) $owner->id < 1) C::refuse('dynamic_confirmation_request_invalid');
    }

    private function selectors(string $id, string $fingerprint, string $reference): void
    {
        if (! Str::isUuid($id) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $reference) !== 1) C::refuse('dynamic_confirmation_request_invalid');
    }

    private function json(array $value): string { return json_encode(C::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); }
    private function decode(string $value): array { return json_decode($value, true, 512, JSON_THROW_ON_ERROR); }
}
