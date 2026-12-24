<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C, PayoutQuoteRequest};
use App\Models\{Balance, Beneficiary, NiumDynamicIntent, User};
use App\Services\Nium\NiumDynamicPayoutQuoteService;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Server-created preparation capability. Every use reads the shared writer database. */
final readonly class DynamicProductionAdmission
{
    private function __construct(public ?string $grantId, private FinancialAuthorityRequestV2|\App\Domain\Nium\DynamicMultiCurrency\Financial\QuoteOnlyRequest $request,
        private string $mode = 'CONTROLLED', private ?int $revision = null) {}

    /** Stable cache partition; GENERAL has no fabricated scoped grant. */
    public function evidenceKey(): string
    { return $this->mode === 'GENERAL' ? 'GENERAL:'.$this->revision : (string) $this->grantId; }

    public static function forRequest(FinancialAuthorityRequestV2 $request): ?self
    {
        return self::forPreparation($request);
    }

    /** Same production selection, mode, amount and revision restrictions; no fake remittance. */
    public static function forQuoteOnly(\App\Domain\Nium\DynamicMultiCurrency\Financial\QuoteOnlyRequest $request): ?self
    {
        return self::forPreparation($request);
    }

    private static function forPreparation(FinancialAuthorityRequestV2|\App\Domain\Nium\DynamicMultiCurrency\Financial\QuoteOnlyRequest $request): ?self
    {
        if (DynamicPayoutEnvironment::configured()->identity !== 'production') {
            if ($request->scope['environment'] === 'production') self::deny();
            return null;
        }
        $g = self::forScope($request->scope);
        if (($g->mode ?? null) === 'GENERAL') {
            $capability = new self(null, $request, 'GENERAL', $g->revision);
            $capability->assertCurrent();
            return $capability;
        }
        if ($g->amount_mode !== $request->mode->value || $g->input_amount !== $request->inputAmount) self::deny();
        if ($request->mode->value === 'SOURCE_AMOUNT') self::cap($g, $request->inputAmount);
        $capability = new self($g->id, $request);
        $capability->assertCurrent();
        return $capability;
    }

    public static function forScope(array $scope): object
    {
        DynamicPayoutEnvironment::configured()->assertBinding($scope['provider_origin'], $scope['environment']);
        if ($scope['environment'] !== 'production') self::deny();
        $policy = DynamicProductionAdmissionMode::current();
        if ($policy->mode === 'GENERAL') {
            self::sharedCache();
            return $policy;
        }
        if (($scope['payout_rail'] ?? null) !== 'LOCAL') self::deny(); // CONTROLLED SWIFT remains unavailable.
        $rows = self::activeQuery()->where('user_id', $scope['owner_id'])->where('scope_sha256', C::hash($scope))->get();
        if ($rows->count() !== 1 || C::canonical(self::decode($rows[0]->scope)) !== C::canonical($scope)) self::deny();
        self::sharedCache();
        return $rows[0];
    }

    public function assertCurrent(): object
    {
        DynamicPayoutGate::assertPreparationControls();
        $policy = DynamicProductionAdmissionMode::current($this->mode, $this->mode === 'GENERAL' ? $this->revision : null);
        if ($this->mode === 'GENERAL') {
            self::sharedCache();
            $this->localBinding();
            return $policy;
        }
        $g = self::activeQuery()->where('id', $this->grantId)->first();
        if ($g === null || C::canonical(self::decode($g->scope)) !== $this->request->scope
            || $g->amount_mode !== $this->request->mode->value || $g->input_amount !== $this->request->inputAmount) self::deny();
        // Original registration identity remains exact; never refresh provider evidence here.
        if (self::registration($this->localBinding()) !== C::canonical(self::decode($g->registration))) self::deny();
        return $g;
    }

    private function localBinding(): array
    {
        $s = $this->request->scope;
        DynamicPayoutEnvironment::configured()->assertBinding($s['provider_origin'], $s['environment']);
        if ($s['environment'] !== 'production' || $s['source_currency'] !== 'USD' || ! in_array($s['payout_rail'], $this->mode === 'GENERAL' ? ['LOCAL','SWIFT'] : ['LOCAL'], true)
            || $s['destination_currency'] === 'USD'
            || app(\App\Services\Nium\NiumService::class)->clientId() !== $s['client']) self::deny();
        $owner = User::query()->findOrFail($s['owner_id']);
        $payee = Beneficiary::query()->where('user_id', $owner->id)->findOrFail($s['beneficiary_id']);
        $wallet = Balance::query()->where('user_id', $owner->id)->findOrFail($s['balance_id']);
        if ((int) $payee->provider_id !== $s['provider_id'] || (int) $wallet->provider_id !== $s['provider_id']) self::deny();
        $b = app(NiumDynamicPayoutQuoteService::class)->admissionLocalBinding($owner, $payee, $wallet, $s);
        foreach (['provider_account_id'=>'provider_account_id', 'balance_id'=>'balance_id',
            'beneficiary_id'=>'beneficiary_id', 'client'=>'client', 'customer'=>'customer', 'wallet'=>'wallet',
            'destination_country'=>'destination_country', 'destination_currency'=>'destination_currency',
            'payout_rail'=>'payout_method', 'receiving_account_sha256'=>'current_receiving_record_sha256'] as $key=>$bindingKey) {
            if (($b[$bindingKey] ?? null) !== $s[$key]) self::deny();
        }
        if (C::countryBinding($b) !== C::countryBinding($s)
            || $payee->external_beneficiary_id !== $s['receiving_account_id']) self::deny();
        return $b;
    }

    public function assertSelection(User $owner, Beneficiary $beneficiary, Balance $wallet): void
    {
        $this->assertCurrent(); $s = $this->request->scope;
        if ((int) $owner->id !== $s['owner_id'] || (int) $beneficiary->id !== $s['beneficiary_id']
            || (int) $wallet->id !== $s['balance_id']) self::deny();
    }

    public function assertQuote(PayoutQuoteRequest $quote, User $owner): void
    {
        $this->assertCurrent();
        $r = $this->request; $s = $r->scope;
        if ((int) $owner->id !== $s['owner_id'] || $quote->customer !== $s['customer'] || $quote->sourceCurrency !== 'USD'
            || $quote->destinationCurrency !== $s['destination_currency'] || $quote->mode !== $r->mode
            || $quote->amount->value !== $r->inputAmount) self::deny();
        // Authorization freezes the reviewed quote. A missing cache can never silently reprice it.
        if ($this->authorization() !== null) C::refuse('dynamic_live_admission_fresh_preparation_required');
    }

    public function assertTotal(string $total): void
    {
        $g = $this->assertCurrent();
        C::decimal($total, true);
        if ($this->mode === 'CONTROLLED') self::cap($g, $total);
    }
    public function expiry(): ?\DateTimeImmutable
    { $g = $this->assertCurrent(); return $this->mode === 'CONTROLLED' ? new \DateTimeImmutable($g->expires_at) : null; }
    public function authorization(): ?object
    { if ($this->mode === 'GENERAL') return null; return DB::table('nium_dynamic_live_authorizations')->useWritePdo()->where('grant_id', $this->grantId)->first(); }

    public function assertDocument(array $document): void
    {
        $this->assertTotal($document['terms']['total_usd_debit']);
        $a = $this->authorization();
        if ($a !== null) {
            $pinned = DB::table('nium_dynamic_verified_authorities')->useWritePdo()->where('id', $a->authority_id)->first();
            if ($pinned === null) self::deny();
            $document['issued_at'] = self::decode($pinned->document)['issued_at'];
            if (! hash_equals($a->authority_fingerprint, C::hash($document))) C::refuse('dynamic_financial_terms_changed');
        }
    }

    public static function assertAuthority(object $authority): object
    {
        $d = self::decode($authority->document);
        $provenance = self::provenance($authority->id);
        if ($provenance !== null && $provenance->mode === 'GENERAL') {
            DynamicProductionAdmissionMode::current('GENERAL', (int) $provenance->revision);
            if (DB::table('nium_dynamic_general_consumptions')->useWritePdo()->where('authority_id', $authority->id)->exists()) self::deny();
            return $provenance;
        }
        DynamicProductionAdmissionMode::current('CONTROLLED');
        $g = self::forScope($d['terms']['scope']);
        $a = DB::table('nium_dynamic_live_authorizations')->useWritePdo()->where('grant_id', $g->id)->first();
        if ($a === null || $a->authority_id !== $authority->id || $a->authority_fingerprint !== $authority->fingerprint
            || $a->review_fingerprint !== DynamicVerifiedPaymentApplication::reviewFingerprint($authority->id, $authority->fingerprint, $authority->request_fingerprint)
            || DB::table('nium_dynamic_live_consumptions')->useWritePdo()->where('grant_id', $g->id)->exists()) self::deny();
        self::cap($g, $d['terms']['total_usd_debit']);
        return $g;
    }

    public static function assertIntent(NiumDynamicIntent $intent): void
    {
        if ((int) $intent->execution_contract_version !== 2) self::deny();
        $s = DynamicFinancialExecutionV2Request::scope($intent);
        DynamicPayoutEnvironment::configured()->assertBinding($s['provider_origin'], $s['environment']);
        $p = self::provenance($intent->financial_authority_id);
        if ($p !== null && $p->mode === 'GENERAL') {
            DynamicProductionAdmissionMode::current('GENERAL', (int) $p->revision);
            $c = DB::table('nium_dynamic_general_consumptions')->useWritePdo()->where('intent_id', $intent->id)->first();
            if ($c === null || $c->authority_id !== $intent->financial_authority_id || $c->outbox_id !== $intent->financial_outbox_id) self::deny();
            return;
        }
        DynamicProductionAdmissionMode::current('CONTROLLED');
        $g = self::forScope($s);
        $a = DB::table('nium_dynamic_live_authorizations')->useWritePdo()->where('grant_id', $g->id)->first();
        $c = DB::table('nium_dynamic_live_consumptions')->useWritePdo()->where('grant_id', $g->id)->first();
        if ($a === null || $c === null || $c->intent_id !== $intent->id || $c->outbox_id !== $intent->financial_outbox_id
            || $a->authority_id !== $intent->financial_authority_id) self::deny();
        self::cap($g, (string) $intent->total_debit);
    }

    public static function consume(object $authority, NiumDynamicIntent $intent): void
    {
        OwnerFirst::current([$intent->user_id]);
        $g = self::assertAuthority($authority);
        if (($g->mode ?? null) === 'GENERAL') {
            DB::table('nium_dynamic_general_consumptions')->insert(['authority_id' => $authority->id,
                'intent_id' => $intent->id, 'outbox_id' => $intent->financial_outbox_id]);
            return;
        }
        DB::table('nium_dynamic_live_consumptions')->insert(['grant_id' => $g->id, 'intent_id' => $intent->id,
            'outbox_id' => $intent->financial_outbox_id]);
    }

    public static function prepare(User $owner, array $input, string $mode, string $amount, string $cap, string $expiry, string $reference): array
    {
        self::reference($reference);
        DynamicProductionAdmissionMode::current('CONTROLLED');
        if (! in_array($mode, ['SOURCE_AMOUNT','DESTINATION_AMOUNT'], true)) self::deny();
        $amount = C::decimal($amount, true)->value; $cap = C::decimal($cap, true)->value;
        if (! C::decimal($amount)->fitsScale(8) || ! C::decimal($cap)->fitsScale(2)) self::deny();
        $until = C::instant($expiry);
        return OwnerFirst::users([$owner->id], function () use ($owner, $input, $mode, $amount, $cap, $until, $reference): array {
            $s = app(DynamicVerifiedPaymentApplication::class)->admissionScope($owner, $input);
            if ($s['environment'] !== 'production' || $until <= now()->toDateTimeImmutable()) self::deny();
            DynamicPayoutGate::assertPreparationControls();
            self::sharedCache();
            if ($mode === 'SOURCE_AMOUNT' && BigDecimal::of($amount)->isGreaterThan($cap)) self::deny();
            $b = app(NiumDynamicPayoutQuoteService::class)->admissionLocalBinding($owner,
                Beneficiary::query()->findOrFail($s['beneficiary_id']), Balance::query()->findOrFail($s['balance_id']));
            $id = (string) Str::uuid();
            DB::table('nium_dynamic_live_grants')->insert(['id' => $id, 'user_id' => $owner->id, 'scope' => self::json($s),
                'scope_sha256' => C::hash($s), 'registration' => self::json(self::registration($b)),
                'amount_mode' => $mode, 'input_amount' => $amount, 'max_total_usd_debit' => $cap,
                'expires_at' => C::utc($until), 'operator_reference' => $reference]);
            return self::status($id, $reference);
        }, 3);
    }

    public static function authorize(string $id, string $authorityId, string $fingerprint, string $review, string $reference): array
    {
        self::reference($reference); DynamicProductionAdmissionMode::current('CONTROLLED'); $g = self::grant($id);
        return OwnerFirst::users([$g->user_id], function () use ($g, $authorityId, $fingerprint, $review, $reference): array {
            DynamicPayoutGate::assertSubmissionControls();
            // Existing issuer's retained-only revalidation; never create authority from CLI pricing.
            $a = app(DynamicFinancialExecutionV2Service::class)->revalidateAuthorityForAdmission(
                User::query()->findOrFail($g->user_id), $authorityId);
            if (self::provenance($a->id)?->mode === 'GENERAL') self::deny();
            if ($a->fingerprint !== $fingerprint || $review !== DynamicVerifiedPaymentApplication::reviewFingerprint($a->id, $a->fingerprint, $a->request_fingerprint)
                || self::forScope(self::decode($a->document)['terms']['scope'])->id !== $g->id) self::deny();
            $existing = DB::table('nium_dynamic_live_authorizations')->where('grant_id', $g->id)->first();
            if ($existing !== null) {
                if ($existing->authority_id !== $a->id || $existing->authority_fingerprint !== $fingerprint || $existing->review_fingerprint !== $review
                    || $existing->operator_reference !== $reference) self::deny();
                return self::status($g->id, $reference);
            }
            DB::table('nium_dynamic_live_authorizations')->insert(['grant_id' => $g->id, 'authority_id' => $a->id,
                'authority_fingerprint' => $fingerprint, 'review_fingerprint' => $review, 'operator_reference' => $reference]);
            return self::status($g->id, $reference);
        }, 3);
    }

    public static function disable(string $id, string $reference): array
    {
        self::reference($reference); $g = self::grant($id);
        return OwnerFirst::users([$g->user_id], function () use ($g, $reference): array {
            if (! DB::table('nium_dynamic_live_disables')->where('grant_id', $g->id)->exists()) {
                DB::table('nium_dynamic_live_disables')->insert(['grant_id' => $g->id, 'operator_reference' => $reference]);
            }
            return self::status($g->id, $reference);
        }, 3);
    }

    public static function status(string $id, string $reference): array
    {
        self::reference($reference); $g = self::grant($id);
        $a = DB::table('nium_dynamic_live_authorizations')->useWritePdo()->where('grant_id', $id)->first();
        $c = DB::table('nium_dynamic_live_consumptions')->useWritePdo()->where('grant_id', $id)->first();
        $disabled = DB::table('nium_dynamic_live_disables')->useWritePdo()->where('grant_id', $id)->exists();
        $active = self::activeQuery()->where('id', $id)->exists();
        $started = $c !== null && DB::table('nium_dynamic_payout_outbox')->useWritePdo()->where('id', $c->outbox_id)->where('attempts', 1)->exists();
        $s = self::decode($g->scope);
        return ['grant_id' => $id, 'owner_id' => $g->user_id, 'provider_account_id' => $s['provider_account_id'],
            'balance_id' => $s['balance_id'], 'beneficiary_id' => $s['beneficiary_id'], 'environment' => $s['environment'],
            'provider_origin' => $s['provider_origin'], ...C::countryBinding($s), 'destination_country' => $s['destination_country'],
            'destination_currency' => $s['destination_currency'], 'payout_rail' => $s['payout_rail'],
            'amount_mode' => $g->amount_mode, 'input_amount' => $g->input_amount, 'max_total_usd_debit' => $g->max_total_usd_debit,
            'expires_at' => $g->expires_at, 'state' => $disabled ? 'DISABLED' : (! $active ? 'EXPIRED' : ($c ? 'CONSUMED' : ($a ? 'AUTHORIZED' : 'PREPARED'))),
            'authority_id' => $a?->authority_id, 'authority_fingerprint' => $a?->authority_fingerprint,
            'intent_id' => $c?->intent_id, 'outbox_id' => $c?->outbox_id,
            'wire_status' => $started ? 'STARTED_NOT_RECALLED_RECOVERY_REQUIRED' : 'NOT_STARTED',
            'preparation_operator_reference' => $g->operator_reference, 'authorization_operator_reference' => $a?->operator_reference];
    }

    /** Missing provenance means pre-D5.2D CONTROLLED only; it can never become GENERAL. */
    private static function provenance(string $authorityId): ?object
    {
        return DB::table('nium_dynamic_admission_provenance')->useWritePdo()->where('authority_id', $authorityId)->first();
    }

    private static function grant(string $id): object
    {
        if (! Str::isUuid($id) || DB::getDriverName() !== 'pgsql') self::deny();
        return DB::table('nium_dynamic_live_grants')->useWritePdo()->where('id', $id)->first() ?? self::deny();
    }
    private static function activeQuery(): \Illuminate\Database\Query\Builder
    {
        if (DB::getDriverName() !== 'pgsql') self::deny();
        return DB::table('nium_dynamic_live_grants')->useWritePdo()->whereRaw('expires_at > clock_timestamp()')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('nium_dynamic_live_disables')->whereColumn('grant_id', 'nium_dynamic_live_grants.id'));
    }
    private static function sharedCache(): void
    {
        $store = config('cache.default');
        if (! is_string($store) || config('cache.stores.'.$store.'.driver') !== 'database') {
            C::refuse('dynamic_live_admission_shared_database_cache_required');
        }
    }
    private static function registration(array $b): array
    { return C::canonical(array_intersect_key($b, array_flip(['registration_log_id','registration_request_sha256','registration_response_sha256','current_receiving_record_sha256']))); }
    private static function cap(object $g, string $total): void
    { if (BigDecimal::of(C::decimal($total, true)->value)->isGreaterThan($g->max_total_usd_debit)) C::refuse('dynamic_live_admission_debit_cap_exceeded'); }
    private static function reference(string $reference): void
    { if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $reference) !== 1) C::refuse('dynamic_live_admission_operator_reference_invalid'); }
    private static function deny(): never { C::refuse('dynamic_live_admission_denied'); }
    private static function json(array $v): string { return json_encode(C::canonical($v), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); }
    private static function decode(string $v): array { return json_decode($v, true, 512, JSON_THROW_ON_ERROR); }
}
