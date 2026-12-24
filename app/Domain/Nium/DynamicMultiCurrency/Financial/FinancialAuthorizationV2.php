<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Immutable, exact server-side candidate contract. This validates structure and
 * equations, not authenticity. Never hydrate this from customer input or use it
 * as FinancialReadiness/PayoutConfirmation evidence. D3.1 cannot admit it to an
 * intent, reservation or outbox; provider applicability and accounting are pending.
 * Historical FinancialTerms/PayoutConfirmation serialization is unchanged.
 */
final readonly class FinancialAuthorizationV2
{
    public const VERSION = 'nium-provider-financial-authorization-v2';

    private array $terms;

    public function __construct(array $candidate, DateTimeImmutable $at)
    {
        self::keys($candidate, ['scope', 'amount_mode', 'input_amount', 'instruction_sha256',
            'principal', 'provider_instruction', 'fees', 'origin_service_fee_usd', 'origin_fx_markup',
            'fx', 'total_usd_debit', 'recipient_gross', 'recipient_net', 'evidence', 'valid_until', 'fee_configuration',
            ...(array_key_exists('fee_absence', $candidate) ? ['fee_absence'] : [])]);
        $scope = $candidate['scope'];
        self::keys($scope, ['owner_id', 'provider_id', 'provider_account_id', 'balance_id', 'beneficiary_id',
            'provider_origin', 'environment', 'client', 'customer', 'wallet', 'receiving_account_id',
            'receiving_account_sha256', 'source_currency', 'destination_country', 'destination_currency', 'payout_rail',
            ...array_keys(FinancialAuthorityV2Contract::countryBinding($scope))]);
        foreach (['owner_id', 'provider_id', 'provider_account_id', 'balance_id', 'beneficiary_id'] as $key) {
            if (! is_int($scope[$key]) || $scope[$key] < 1) self::invalid();
        }
        foreach (['client', 'customer', 'wallet', 'receiving_account_id', 'payout_rail'] as $key) self::text($scope[$key]);
        self::digest($scope['receiving_account_sha256']);
        self::digest($candidate['instruction_sha256']);
        $environment = match ($scope['provider_origin']) {
            'https://gateway.nium.com', 'https://api.spend.nium.com' => 'production',
            'https://gatewaysandbox.nium.com' => 'sandbox',
            default => null,
        };
        if ($environment === null || $scope['environment'] !== $environment
            || $scope['source_currency'] !== 'USD'
            || ! is_string($scope['destination_country']) || preg_match('/^[A-Z]{2}$/D', $scope['destination_country']) !== 1
            || ! is_string($scope['payout_rail']) || preg_match('/^[A-Z][A-Z0-9_]*$/D', $scope['payout_rail']) !== 1) self::invalid();
        self::currency($scope['destination_currency']);
        if (! in_array($candidate['amount_mode'], ['SOURCE_AMOUNT', 'DESTINATION_AMOUNT'], true)) self::invalid();

        // Zero Origin charges are policy, never a claim that Nium charges zero.
        foreach (['origin_service_fee_usd', 'origin_fx_markup'] as $key) {
            if (self::decimal($candidate[$key]) !== '0') self::invalid();
            $candidate[$key] = '0';
        }
        foreach (['input_amount', 'principal', 'total_usd_debit', 'recipient_gross', 'recipient_net'] as $key) {
            $candidate[$key] = self::decimal($candidate[$key], positive: true);
        }
        self::keys($candidate['provider_instruction'], ['currency', 'amount']);
        $instruction = &$candidate['provider_instruction'];
        $instruction['amount'] = self::decimal($instruction['amount'], positive: true);
        if ($instruction['currency'] !== ($candidate['amount_mode'] === 'SOURCE_AMOUNT' ? 'USD' : $scope['destination_currency'])
            || $instruction['amount'] !== ($instruction['currency'] === 'USD'
                ? $candidate['principal'] : $candidate['recipient_gross'])) self::invalid();
        unset($instruction);

        self::list($candidate['evidence']);
        if ($candidate['evidence'] === []) throw new RuntimeException('dynamic_fee_evidence_unavailable');
        $references = [];
        $deadline = self::instant($candidate['valid_until']);
        if ($deadline <= $at) throw new RuntimeException('dynamic_confirmation_evidence_expired');
        foreach ($candidate['evidence'] as &$record) {
            self::keys($record, ['id', 'response_sha256', 'contract_reference', 'observed_at', 'valid_from', 'valid_until']);
            self::text($record['id']);
            self::text($record['contract_reference']);
            self::digest($record['response_sha256']);
            if (isset($references['id:'.$record['id']])) self::invalid();
            $references['id:'.$record['id']] = true;
            $from = self::instant($record['valid_from']);
            $observed = self::instant($record['observed_at']);
            $until = self::instant($record['valid_until']);
            if ($from > $at || $observed > $at || $until <= $at || $until <= $from || $deadline > $until) {
                throw new RuntimeException('dynamic_confirmation_evidence_expired');
            }
            foreach (['observed_at', 'valid_from', 'valid_until'] as $key) $record[$key] = self::utc(self::instant($record[$key]));
        }
        unset($record);

        // Name the configuration evidence explicitly; a generic fee-rule text
        // or unchanged amount cannot hide a changed configuration after review.
        self::keys($candidate['fee_configuration'], ['evidence_id', 'fingerprint']);
        self::reference($candidate['fee_configuration']['evidence_id'], $references);
        self::digest($candidate['fee_configuration']['fingerprint']);
        foreach ($candidate['evidence'] as $record) {
            if ($record['id'] === $candidate['fee_configuration']['evidence_id']
                && ! hash_equals($record['response_sha256'], $candidate['fee_configuration']['fingerprint'])) {
                throw new RuntimeException('dynamic_financial_terms_changed');
            }
        }

        self::list($candidate['fees']);
        // An explicit provider-backed zero component is representable; missing
        // components are not an implicit provider-backed zero price.
        if (array_key_exists('fee_absence', $candidate)) {
            if ($candidate['fees'] !== [] || ! is_array($candidate['fee_absence'])) self::invalid();
            FxOnlyFeeEvidence::assert($candidate['fee_absence'], $scope, $candidate['fee_configuration']);
        } elseif ($candidate['fees'] === []) throw new RuntimeException('dynamic_fee_completeness_unverified');
        $walletFees = BigDecimal::zero();
        $deductions = BigDecimal::zero();
        $feeIds = [];
        foreach ($candidate['fees'] as &$fee) {
            self::keys($fee, ['id', 'type', 'calculation', 'rule_reference', 'amount', 'currency', 'payer', 'collection', 'evidence_id']);
            foreach (['id', 'type', 'rule_reference'] as $key) self::text($fee[$key]);
            self::reference($fee['evidence_id'], $references);
            if (isset($feeIds['id:'.$fee['id']]) || ! in_array($fee['calculation'], ['FIXED', 'PERCENTAGE', 'TIERED', 'CONDITIONAL'], true)) self::invalid();
            $feeIds['id:'.$fee['id']] = true;
            $fee['amount'] = self::decimal($fee['amount']);
            self::currency($fee['currency']);
            if (in_array($fee['collection'], ['USD_WALLET_BUDGET', 'USD_WALLET_ADDITIONAL'], true)) {
                if ($fee['currency'] !== 'USD' || $fee['payer'] !== 'SENDER') self::invalid();
                $walletFees = $walletFees->plus($fee['amount']);
            } elseif ($fee['collection'] === 'RECIPIENT_DEDUCTION') {
                if ($fee['currency'] !== $scope['destination_currency'] || $fee['payer'] !== 'RECIPIENT') self::invalid();
                $deductions = $deductions->plus($fee['amount']);
            } elseif ($fee['collection'] !== 'INVOICED' || $fee['payer'] !== 'SENDER') {
                throw new RuntimeException('dynamic_fee_collection_unverified');
            }
        }
        unset($fee);
        if (! BigDecimal::of($candidate['principal'])->plus($walletFees)->isEqualTo($candidate['total_usd_debit'])
            || ! BigDecimal::of($candidate['recipient_gross'])->minus($deductions)->isEqualTo($candidate['recipient_net'])
            || ($candidate['amount_mode'] === 'SOURCE_AMOUNT' && $candidate['input_amount'] !== $candidate['total_usd_debit'])
            || ($candidate['amount_mode'] === 'DESTINATION_AMOUNT' && $candidate['input_amount'] !== $candidate['recipient_net'])) self::invalid();

        if ($scope['destination_currency'] === 'USD') {
            if ($candidate['fx'] !== null || $candidate['principal'] !== $candidate['recipient_gross']) self::invalid();
        } else {
            self::keys($candidate['fx'], ['quote_id', 'rate', 'source_amount', 'destination_amount', 'expires_at', 'evidence_id']);
            $fx = &$candidate['fx'];
            self::text($fx['quote_id']);
            self::reference($fx['evidence_id'], $references);
            foreach (['rate', 'source_amount', 'destination_amount'] as $key) $fx[$key] = self::decimal($fx[$key], positive: true);
            $expiry = self::instant($fx['expires_at']);
            if ($expiry <= $at || $deadline > $expiry) throw new RuntimeException('dynamic_quote_expired');
            if ($fx['source_amount'] !== $candidate['principal'] || $fx['destination_amount'] !== $candidate['recipient_gross']) self::invalid();
            $fx['expires_at'] = self::utc($expiry);
            unset($fx);
        }
        $candidate['valid_until'] = self::utc($deadline);
        // Stable component order as well as recursive object-key order. JSONB
        // key order and provider row ordering must not change accepted terms.
        usort($candidate['fees'], static fn ($a, $b) => strcmp($a['id'], $b['id']));
        usort($candidate['evidence'], static fn ($a, $b) => strcmp($a['id'], $b['id']));
        $this->terms = self::canonical(['version' => self::VERSION, 'authorization' => 'CANDIDATE_ONLY',
            'dispatch' => 'DENIED', ...$candidate]);
    }

    public function snapshot(): array { return $this->terms; }

    public function state(): FinancialLifecycleState { return FinancialLifecycleState::Candidate; }

    /** Comparison only. The current observation must be acquired in the same owned scope. */
    public function assertFeeConfigurationUnchanged(string $fingerprint, DateTimeImmutable $at): void
    {
        $this->assertUnchanged($this->fingerprint(), $at);
        if (! hash_equals($this->terms['fee_configuration']['fingerprint'], $fingerprint)) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
    }

    /** Structural validity and matching fingerprints never grant executable consent. */
    public function assertExecutable(): never
    {
        throw new RuntimeException('dynamic_financial_authorization_unavailable');
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Comparison only: does not record consent or permit financial execution. */
    public function assertUnchanged(string $fingerprint, DateTimeImmutable $at): void
    {
        if (! hash_equals($this->fingerprint(), $fingerprint)) throw new RuntimeException('dynamic_financial_terms_changed');
        if (self::instant($this->terms['valid_until']) <= $at) throw new RuntimeException('dynamic_confirmation_evidence_expired');
        foreach ($this->terms['evidence'] as $record) {
            if (self::instant($record['observed_at']) > $at || self::instant($record['valid_from']) > $at
                || self::instant($record['valid_until']) <= $at) throw new RuntimeException('dynamic_confirmation_evidence_expired');
        }
    }

    /**
     * Compare real parsed quote/context evidence with frozen terms. This verifies
     * binding only, never customer fee assignment, collection or authorization.
     * A caller must supply the actual locked balance ID, not a client selector.
     */
    public function assertBindings(PayoutQuoteContext $context, int $balanceId, PayoutInstruction $instruction,
        ?PayoutRateQuote $quote, DateTimeImmutable $at): void
    {
        $this->assertUnchanged($this->fingerprint(), $at);
        $scope = $this->terms['scope'];
        $context->assertUsable((string) $scope['owner_id'], $at);
        if (FinancialAuthorityV2Contract::countryBinding($scope) !== FinancialAuthorityV2Contract::canonical($context->countryBinding)) {
            throw new \RuntimeException('dynamic_financial_terms_changed');
        }
        $c = $context->corridor;
        foreach (['provider_id' => $context->providerId, 'provider_account_id' => $context->providerAccountId,
            'beneficiary_id' => $context->beneficiaryId, 'owner_id' => $context->beneficiary->scope->ownerUserId] as $key => $value) {
            if ((string) $scope[$key] !== $value) throw new RuntimeException('dynamic_financial_terms_changed');
        }
        foreach (['client' => $c->client, 'customer' => $c->customer, 'wallet' => $c->fundingWallet,
            'environment' => $c->environment, 'source_currency' => $c->sourceCurrency,
            'destination_country' => $c->destinationCountry, 'destination_currency' => $c->destinationCurrency,
            'payout_rail' => $c->payoutMethod, 'provider_origin' => $context->providerOrigin,
            'receiving_account_id' => $context->externalBeneficiaryId,
            'receiving_account_sha256' => $context->receivingAccountFingerprint] as $key => $value) {
            if ($scope[$key] !== $value) throw new RuntimeException('dynamic_financial_terms_changed');
        }
        if ($c->provider !== 'nium' || $scope['balance_id'] !== $balanceId
            || $c->account !== $c->fundingWallet
            || ! hash_equals($this->terms['instruction_sha256'], hash('sha256', json_encode($instruction->snapshot(), JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        $fx = $this->terms['fx'];
        if ($fx === null) {
            if ($quote !== null) throw new RuntimeException('dynamic_financial_terms_changed');
            return; // Direct USD payout representation: no synthetic FX evidence.
        }
        if ($quote === null || $quote->contextFingerprint !== $context->fingerprint()
            || $quote->id !== $fx['quote_id'] || $quote->request->mode->value !== $this->terms['amount_mode']
            || $quote->request->customer !== $scope['customer'] || $quote->request->sourceCurrency !== 'USD'
            || $quote->request->destinationCurrency !== $scope['destination_currency']
            || $quote->rate->value !== $fx['rate'] || $quote->sourceAmount->value !== $this->terms['principal']
            || $quote->destinationAmount->value !== $this->terms['recipient_gross']
            || self::utc($quote->expiresAt) !== $fx['expires_at']) throw new RuntimeException('dynamic_financial_terms_changed');
        if ($quote->expiresAt <= $at) throw new RuntimeException('dynamic_quote_expired');
        $expectedInput = $quote->request->mode === PayoutAmountMode::Source ? $this->terms['principal'] : $this->terms['recipient_gross'];
        if ($quote->request->amount->value !== $expectedInput) throw new RuntimeException('dynamic_financial_terms_changed');
        foreach ($this->terms['evidence'] as $record) {
            if ($record['id'] === $fx['evidence_id']) {
                if (! hash_equals($record['response_sha256'], $quote->responseSha256)) throw new RuntimeException('dynamic_financial_terms_changed');
                return;
            }
        }
        throw new RuntimeException('dynamic_fee_evidence_unavailable');
    }

    private static function decimal(mixed $value, bool $positive = false): string
    {
        if (! is_string($value) || strlen($value) > 128) self::invalid();
        $decimal = new Decimal($value);
        if ($positive && $decimal->isZero()) self::invalid();
        return $decimal->value;
    }

    private static function currency(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^[A-Z]{3}$/D', $value) !== 1) self::invalid();
    }

    private static function keys(mixed $value, array $keys): void
    {
        if (! is_array($value) || array_diff(array_keys($value), $keys) !== [] || array_diff($keys, array_keys($value)) !== []) self::invalid();
    }

    private static function list(mixed $value): void
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 500) self::invalid();
    }

    private static function text(mixed $value): void
    {
        if (! is_string($value) || trim($value) !== $value || $value === '' || strlen($value) > 512
            || preg_match('/[\x00-\x1F\x7F]/', $value)) self::invalid();
    }

    private static function digest(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) self::invalid();
    }

    private static function reference(mixed $value, array $references): void
    {
        self::text($value);
        if (! isset($references['id:'.$value])) throw new RuntimeException('dynamic_fee_evidence_unavailable');
    }

    private static function instant(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value) !== 1) self::invalid();
        try { $at = new DateTimeImmutable($value); } catch (\Throwable) { self::invalid(); }
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) self::invalid();
        return $at;
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) ksort($value, SORT_STRING);
        // Rebuild to detach any caller-owned PHP array references as well.
        $copy = [];
        foreach ($value as $key => $item) $copy[$key] = is_array($item) ? self::canonical($item) : $item;
        return $copy;
    }

    private static function invalid(): never { throw new RuntimeException('dynamic_financial_snapshot_invalid'); }
}
