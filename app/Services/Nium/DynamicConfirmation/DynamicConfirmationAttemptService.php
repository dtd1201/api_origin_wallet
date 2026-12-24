<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{DynamicConfirmationOutcomeContract as O, FinancialAuthorityV2Contract as C, PayoutInstruction};
use App\Models\{NiumDynamicIntent, User};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Execution safety metadata. No acquisition, dispatch, wallet mutation or provider access. */
final class DynamicConfirmationAttemptService
{
    private const SAFE_REFUSALS = ['dynamic_financial_terms_changed', 'dynamic_confirmation_evidence_expired',
        'dynamic_quote_expired', 'dynamic_financial_authority_revoked', 'dynamic_insufficient_available_funds'];

    /** Separate durable root, before consent. Failures here never authorize a negative receipt. */
    public function begin(User $owner, array $input): array
    {
        OwnerFirst::outside();
        return OwnerFirst::users([$owner->id], function () use ($owner, $input): array {
            $this->ownedArchive($owner, $input);
            $a = $this->attempt($owner, $input, true);
            return $this->receipt($a);
        }, 3);
    }

    /** All V2 service entry points call this under their existing owner boundary. */
    public static function assertUnfenced(User $owner, string $authority, string $reference): void
    {
        OwnerFirst::current([$owner->id]);
        if (DB::table('nium_dynamic_confirmation_attempts')->where('outcome', 'DEFINITIVELY_REJECTED')
                ->where(fn ($q) => $q->where('authority_id', $authority)->orWhere(fn ($q) => $q
                    ->where('user_id', $owner->id)->where('reference_sha256', hash('sha256', $reference))))->exists()) {
            C::refuse('dynamic_confirmation_permanently_fenced');
        }
        if (DB::table('nium_dynamic_verified_revocations')->where('authority_id', $authority)->exists()) C::refuse('dynamic_financial_authority_revoked');
    }

    /** Called before financial root commit, including exact committed retry retrieval. */
    public function committed(User $owner, NiumDynamicIntent $intent): void
    {
        OwnerFirst::current([$owner->id]);
        $a = DB::table('nium_dynamic_confirmation_attempts')->where('user_id', $owner->id)
            ->where('reference_sha256', $intent->reference_sha256)->lockForUpdate()->first();
        if ($a === null) return; // Existing internal/historical V2 paths retain their contract and DB fence checks.
        if ($a->authority_id !== $intent->financial_authority_id || $a->outcome === 'DEFINITIVELY_REJECTED'
            || ($a->outcome === 'COMMITTED' && $a->intent_id !== $intent->id)) C::refuse('dynamic_confirmation_idempotency_conflict');
        if ($a->outcome === 'COMMITTED') return;
        if (DB::table('nium_dynamic_confirmation_attempts')->where('id', $a->id)->where('outcome', 'PENDING')->update([
            'outcome' => 'COMMITTED', 'intent_id' => $intent->id, 'reason_code' => 'dynamic_confirmation_committed',
            'recorded_at' => C::utc(now()->toDateTimeImmutable()),
        ]) !== 1) C::refuse('dynamic_confirmation_outcome_not_persisted');
    }

    /** Only after an observed domain refusal has escaped and fully rolled back its root. */
    public function rejectAfterRollback(User $owner, array $input, Throwable $failure): ?array
    {
        OwnerFirst::outside();
        $knownFundsRefusal = $failure::class === DynamicEvidenceFailure::class
            && $failure->getMessage() === 'dynamic_insufficient_available_funds'
            && in_array($failure->category, ['insufficient_local_funds', 'insufficient_provider_funds', 'unverified_commitment_inclusion'], true);
        if (($failure::class !== RuntimeException::class && ! $knownFundsRefusal) || $failure->getPrevious() !== null
            || ! in_array($failure->getMessage(), self::SAFE_REFUSALS, true)
            || DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) return null;
        return $this->close($owner, $input, $failure->getMessage());
    }

    /** An operator's historical decision is explicitly audited, never labelled a historical exception. */
    public function resolve(User $owner, array $input, bool $apply, ?string $operator, ?string $approval): array
    {
        OwnerFirst::outside();
        if (! $apply) {
            $archive = $this->ownedArchive($owner, $input);
            $existing = $this->find($owner->id, $input['client_reference']);
            if ($existing !== null) $this->assertIdentity($existing, $owner, $input);
            if ($existing?->outcome === 'DEFINITIVELY_REJECTED') return ['dry_run' => true, 'already_closed' => true, 'receipt' => $this->receipt($existing)];
            $this->assertNoObligation($owner, $input, $archive);
            return ['dry_run' => true, 'eligible_at_read' => true, 'authoritative_at_apply' => false,
                'confirmation_request_sha256' => O::digest((int) $owner->id, $input)];
        }
        foreach ([$operator, $approval] as $reference) if (! is_string($reference)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $reference) !== 1) C::refuse('dynamic_confirmation_operator_approval_required');
        return $this->close($owner, $input, 'dynamic_confirmation_operator_closed', $operator, $approval);
    }

    /** Authenticated primary read only; unknown/empty is never evidence of rejection. */
    public function outcome(User $owner, string $reference): array
    {
        $a = $this->find($owner->id, $reference);
        return $a === null ? ['contract_version' => O::VERSION, 'outcome' => 'UNKNOWN', 'retry_same_attempt' => 'GET_ONLY'] : $this->receipt($a);
    }

    private function close(User $owner, array $input, string $reason, ?string $operator = null, ?string $approval = null): array
    {
        // New primary root: previous financial transaction is no longer active or poisoned.
        return OwnerFirst::users([$owner->id], function () use ($owner, $input, $reason, $operator, $approval): array {
            $archive = $this->ownedArchive($owner, $input);
            $a = $this->attempt($owner, $input, $operator !== null);
            // Original committed outcome always wins. The HTTP caller will recover its intent.
            if ($operator !== null && $a->outcome === 'COMMITTED') C::refuse('dynamic_confirmation_obligation_or_uncertainty');
            if ($a->outcome !== 'PENDING') return $this->receipt($a);
            $this->assertNoObligation($owner, $input, $archive);
            DB::table('nium_dynamic_verified_revocations')->insertOrIgnore(['authority_id' => $archive->id,
                'user_id' => $owner->id, 'revoked_at' => C::utc(now()->toDateTimeImmutable())]);
            if (DB::table('nium_dynamic_confirmation_attempts')->where('id', $a->id)->where('outcome', 'PENDING')->update([
                'outcome' => 'DEFINITIVELY_REJECTED', 'reason_code' => $reason, 'operator_reference' => $operator,
                'approval_reference' => $approval, 'recorded_at' => C::utc(now()->toDateTimeImmutable()),
            ]) !== 1) C::refuse('dynamic_confirmation_outcome_not_persisted');
            return $this->receipt($this->find($owner->id, $input['client_reference']));
        }, 3);
    }

    private function assertNoObligation(User $owner, array $input, object $archive): void
    {
        $result = DB::selectOne('SELECT nium_confirmation_has_obligation(?, ?::uuid, ?) AS present',
            [$owner->id, $archive->id, hash('sha256', $input['client_reference'])], false);
        if ($result === null || ! in_array($result->present, [false, 0, '0'], true)) C::refuse('dynamic_confirmation_obligation_or_uncertainty');
        $consents = DB::table('nium_dynamic_verified_consents')->useWritePdo()->where(fn ($q) => $q->where('authority_id', $archive->id)
            ->orWhere(fn ($q) => $q->where('user_id', $owner->id)->where('reference_sha256', hash('sha256', $input['client_reference']))))->get();
        foreach ($consents as $c) {
            $binding = json_decode($c->binding, true, 512, JSON_THROW_ON_ERROR);
            $document = json_decode($archive->document, true, 512, JSON_THROW_ON_ERROR);
            if ($c->authority_id !== $archive->id || (int) $c->user_id !== (int) $owner->id
                || $c->authority_fingerprint !== $archive->fingerprint || $c->reference_sha256 !== hash('sha256', $input['client_reference'])
                || C::hash($binding) !== $c->fingerprint || C::canonical($binding) !== DynamicFinancialExecutionV2Contract::consent(
                    $archive->id, $document, (string) $owner->id, $input['client_reference'], $binding['consented_at'] ?? '')) {
                C::refuse('dynamic_confirmation_obligation_or_uncertainty');
            }
        }
    }

    /** Owned immutable archive validation, with no current evidence acquisition or expiry renewal. */
    private function ownedArchive(User $owner, array $input): object
    {
        O::request((int) $owner->id, $input);
        $a = DB::table('nium_dynamic_verified_authorities')->useWritePdo()->where('user_id', $owner->id)->where('id', $input['authority_id'])->first();
        if ($a === null) C::refuse('dynamic_confirmation_owned_archive_required');
        $r = json_decode($a->request, true, 512, JSON_THROW_ON_ERROR);
        if ($a->fingerprint !== $input['authority_fingerprint'] || $input['review_fingerprint'] !== DynamicVerifiedPaymentApplication::reviewFingerprint(
            $a->id, $a->fingerprint, $a->request_fingerprint)) C::refuse('dynamic_confirmation_idempotency_conflict');
        foreach (['provider_account_id','balance_id','beneficiary_id','destination_country','destination_currency','payout_rail'] as $key) {
            if ((string) $input[$key] !== (string) $r['scope'][$key]) C::refuse('dynamic_confirmation_idempotency_conflict');
        }
        $instruction = new PayoutInstruction(...[$input['instruction']['purpose_code'], $input['instruction']['source_of_funds'], $input['instruction']['comment']]);
        if ($input['amount_mode'] !== $r['amount_mode'] || C::decimal($input['entered_amount'], true)->value !== $r['input_amount']
            || C::canonical($instruction->snapshot()) !== C::canonical($r['remittance'])) C::refuse('dynamic_confirmation_idempotency_conflict');
        return $a;
    }

    private function attempt(User $owner, array $input, bool $create): object
    {
        OwnerFirst::current([$owner->id]);
        $a = $this->find($owner->id, $input['client_reference']);
        if ($a === null && $create) {
            DB::table('nium_dynamic_confirmation_attempts')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner->id,
                'client_reference' => $input['client_reference'], 'reference_sha256' => hash('sha256', $input['client_reference']),
                'authority_id' => $input['authority_id'], 'authority_fingerprint' => $input['authority_fingerprint'],
                'review_fingerprint' => $input['review_fingerprint'], 'confirmation_request_sha256' => O::digest((int) $owner->id, $input),
                'canonical_request' => O::request((int) $owner->id, $input), 'outcome' => 'PENDING', 'reason_code' => 'dynamic_confirmation_pending']);
            $a = $this->find($owner->id, $input['client_reference']);
        }
        if ($a === null) C::refuse('dynamic_confirmation_attempt_missing');
        $this->assertIdentity($a, $owner, $input);
        return $a;
    }

    private function assertIdentity(object $a, User $owner, array $input): void
    {
        if (! hash_equals($a->confirmation_request_sha256, O::digest((int) $owner->id, $input))
            || $a->canonical_request !== O::request((int) $owner->id, $input)) C::refuse('dynamic_confirmation_idempotency_conflict');
    }

    private function find(int $owner, string $reference): ?object
    {
        return DB::table('nium_dynamic_confirmation_attempts')->useWritePdo()->where('user_id', $owner)
            ->where('reference_sha256', hash('sha256', $reference))->first();
    }

    private function receipt(object $a): array
    {
        $rejected = $a->outcome === 'DEFINITIVELY_REJECTED'; $committed = $a->outcome === 'COMMITTED';
        return ['contract_version' => O::VERSION, 'receipt_id' => $a->id, 'authenticated_owner_id' => (int) $a->user_id,
            'client_reference' => $a->client_reference, 'authority_id' => $a->authority_id, 'authority_fingerprint' => $a->authority_fingerprint,
            'review_fingerprint' => $a->review_fingerprint, 'confirmation_request_sha256' => $a->confirmation_request_sha256,
            'outcome' => $a->outcome, 'committed_financial_obligation' => $rejected ? 'NONE' : ($committed ? 'PRESENT' : 'UNKNOWN'),
            'dispatch' => $rejected ? 'PERMANENTLY_FENCED' : ($committed ? 'EXISTING_EXECUTION_ONLY' : 'UNKNOWN'),
            'retry_same_attempt' => $rejected ? 'FORBIDDEN' : 'GET_ONLY', 'reason_code' => $a->reason_code,
            'recorded_at' => C::utc(new \DateTimeImmutable($a->recorded_at)), ...($committed ? ['intent_id' => $a->intent_id] : [])];
    }
}
