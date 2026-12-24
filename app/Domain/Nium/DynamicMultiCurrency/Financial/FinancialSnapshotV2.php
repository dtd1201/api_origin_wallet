<?php

declare(strict_types=1);

namespace App\Domain\Nium\DynamicMultiCurrency\Financial;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Persistence envelope for untrusted financial assertions. Only the validated
 * factories below can construct it; no factory creates verified terms. A full
 * candidate reuses FinancialAuthorizationV2's equations, not historical pricing.
 */
final readonly class FinancialSnapshotV2
{
    public const VERSION = 'nium-financial-snapshot-v2';

    private function __construct(private array $document) {}

    /** Unknown obligations stay null. Observation time is never financial validity. */
    public static function unknown(array $scope, PayoutAmountMode $mode, string $input,
        string $instructionSha256, array $currencyScales, array $evidence, DateTimeImmutable $at): self
    {
        self::validateScope($scope);
        self::digest($instructionSha256);
        $input = self::money($input, $mode === PayoutAmountMode::Source ? 'USD' : $scope['destination_currency'], $currencyScales);
        if ($input === '0') self::invalid();
        return self::make(['scope' => $scope, 'amount_mode' => $mode->value, 'input_amount' => $input,
            'instruction_sha256' => $instructionSha256, 'principal' => null, 'provider_instruction' => null,
            'fees' => null, 'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0',
            'fx' => null, 'total_usd_debit' => null, 'recipient_gross' => null, 'recipient_net' => null,
            'fee_configuration' => null, 'evidence' => [], 'valid_until' => null],
            $currencyScales, $evidence, $at);
    }

    /** Complete asserted numbers remain unverified, even with applicable evidence. */
    public static function fromCandidate(FinancialAuthorizationV2 $candidate, array $currencyScales,
        array $evidence, DateTimeImmutable $at): self
    {
        $candidate->assertUnchanged($candidate->fingerprint(), $at);
        $terms = $candidate->snapshot();
        unset($terms['version'], $terms['authorization'], $terms['dispatch']);
        return self::make($terms, $currencyScales, $evidence, $at);
    }

    private static function make(array $terms, array $scales, array $evidence, DateTimeImmutable $at): self
    {
        self::validateScope($terms['scope']);
        foreach ($scales as $currency => $scale) {
            if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
                || ! is_int($scale) || $scale < 0 || $scale > 8) self::invalid();
        }
        $destination = $terms['scope']['destination_currency'];
        foreach (['USD', $destination] as $currency) if (! array_key_exists($currency, $scales)) self::invalid();
        self::money($terms['input_amount'], $terms['amount_mode'] === 'SOURCE_AMOUNT' ? 'USD' : $destination, $scales);
        foreach (['principal' => 'USD', 'total_usd_debit' => 'USD', 'recipient_gross' => $destination,
            'recipient_net' => $destination] as $field => $currency) {
            if ($terms[$field] !== null) self::money($terms[$field], $currency, $scales);
        }
        if ($terms['provider_instruction'] !== null) {
            self::money($terms['provider_instruction']['amount'], $terms['provider_instruction']['currency'], $scales);
        }
        foreach ($terms['fees'] ?? [] as $fee) self::money($fee['amount'], $fee['currency'], $scales);
        if (! array_is_list($evidence) || count($evidence) > 500) self::invalid();
        $references = [];
        $scopeHash = self::hash($terms['scope']);
        foreach ($evidence as &$reference) {
            self::keys($reference, ['id', 'stage', 'response_sha256', 'provenance', 'scope_sha256',
                'observed_at', 'valid_from', 'valid_until']);
            self::text($reference['id']);
            self::text($reference['provenance']); // Evidence/contract locator, never a credential or raw body.
            self::digest($reference['response_sha256']);
            self::digest($reference['scope_sha256']);
            $stage = is_string($reference['stage']) ? FinancialEvidenceStage::tryFrom($reference['stage']) : null;
            if ($stage === null || $reference['scope_sha256'] !== $scopeHash || isset($references[$reference['id']])) self::invalid();
            $observed = self::instant($reference['observed_at']);
            if ($observed > $at) self::invalid();
            $reference['observed_at'] = self::utc($observed);
            if (($reference['valid_from'] === null) !== ($reference['valid_until'] === null)) self::invalid();
            if ($reference['valid_from'] !== null) {
                $from = self::instant($reference['valid_from']);
                $until = self::instant($reference['valid_until']);
                if ($from >= $until) self::invalid();
                $reference['valid_from'] = self::utc($from);
                $reference['valid_until'] = self::utc($until);
            }
            $references[$reference['id']] = $reference;
        }
        unset($reference);
        // Complete candidate evidence must resolve to the same provenance/hash/window.
        // Settlement-only observations cannot be used as pre-consent fee/FX evidence.
        foreach ($terms['evidence'] as $record) {
            $reference = $references[$record['id']] ?? null;
            if ($reference === null || $reference['stage'] === FinancialEvidenceStage::Settlement->value
                || $reference['response_sha256'] !== $record['response_sha256']
                || $reference['provenance'] !== $record['contract_reference']
                || $reference['observed_at'] !== $record['observed_at']
                || $reference['valid_from'] !== $record['valid_from']
                || $reference['valid_until'] !== $record['valid_until']) self::invalid();
        }
        if ($terms['fee_configuration'] !== null) {
            $feeEvidence = $references[$terms['fee_configuration']['evidence_id']] ?? null;
            if (($feeEvidence['stage'] ?? null) !== FinancialEvidenceStage::ApplicableFee->value) self::invalid();
            foreach ($terms['fees'] as $fee) {
                if (($references[$fee['evidence_id']]['stage'] ?? null) !== FinancialEvidenceStage::ApplicableFee->value) self::invalid();
            }
        }
        if ($terms['fx'] !== null
            && ($references[$terms['fx']['evidence_id']]['stage'] ?? null) !== FinancialEvidenceStage::Observed->value) self::invalid();
        usort($evidence, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        return new self(self::canonical(['version' => self::VERSION,
            'state' => FinancialLifecycleState::Candidate->value, 'dispatch' => 'DENIED',
            'fee_authority' => 'UNVERIFIED', 'fx_requirement' => $destination === 'USD' ? 'NONE' : 'REQUIRED',
            'currency_scales' => $scales, 'evidence_references' => $evidence, 'terms' => $terms]));
    }

    /** Strict hydration for retained candidates, including expired historical records. */
    public static function restore(array $document, string $fingerprint): self
    {
        self::keys($document, ['version', 'state', 'dispatch', 'fee_authority', 'fx_requirement',
            'currency_scales', 'evidence_references', 'terms']);
        if ($document['version'] !== self::VERSION || $document['state'] !== FinancialLifecycleState::Candidate->value
            || $document['dispatch'] !== 'DENIED' || $document['fee_authority'] !== 'UNVERIFIED') self::invalid();
        $terms = $document['terms'];
        self::keys($terms, ['scope', 'amount_mode', 'input_amount', 'instruction_sha256', 'principal',
            'provider_instruction', 'fees', 'origin_service_fee_usd', 'origin_fx_markup', 'fx',
            'total_usd_debit', 'recipient_gross', 'recipient_net', 'fee_configuration', 'evidence', 'valid_until']);
        if (! is_array($document['evidence_references']) || ! array_is_list($document['evidence_references'])
            || ! is_array($terms['evidence']) || ! array_is_list($terms['evidence'])) self::invalid();
        // Reconstruct at a historical usable instant, then recheck actual time only
        // at comparison/admission. Retained records remain readable after expiry.
        $at = new DateTimeImmutable('1970-01-01T00:00:00Z');
        foreach ($document['evidence_references'] as $reference) {
            self::keys($reference, ['id', 'stage', 'response_sha256', 'provenance', 'scope_sha256',
                'observed_at', 'valid_from', 'valid_until']);
            if (self::instant($reference['observed_at']) > $at) $at = self::instant($reference['observed_at']);
        }
        foreach ($terms['evidence'] as $reference) {
            foreach (['observed_at', 'valid_from'] as $field) {
                if (($reference[$field] ?? null) !== null && self::instant($reference[$field]) > $at) $at = self::instant($reference[$field]);
            }
        }
        if ($terms['valid_until'] === null) {
            $model = self::unknown($terms['scope'], PayoutAmountMode::from($terms['amount_mode']),
                $terms['input_amount'], $terms['instruction_sha256'], $document['currency_scales'], $document['evidence_references'], $at);
        } else {
            $model = self::fromCandidate(new FinancialAuthorizationV2($terms, $at), $document['currency_scales'], $document['evidence_references'], $at);
        }
        self::digest($fingerprint);
        if (self::canonical($document) !== $model->document || ! hash_equals($model->fingerprint(), $fingerprint)) self::invalid();
        return $model;
    }

    public function snapshot(): array { return $this->document; }
    public function state(): FinancialLifecycleState { return FinancialLifecycleState::Candidate; }
    public function fingerprint(): string { return self::hash($this->document); }
    public function scope(): array { return $this->document['terms']['scope']; }
    public static function scopeFingerprint(array $scope): string { self::validateScope($scope); return self::hash($scope); }

    /** Exact locked identity + instruction + entire financial digest, not partial selectors. */
    public function assertBinding(array $scope, string $instructionSha256, string $fingerprint, DateTimeImmutable $at): void
    {
        self::validateScope($scope);
        if (self::canonical($scope) !== $this->scope()
            || $instructionSha256 !== $this->document['terms']['instruction_sha256']
            || ! hash_equals($this->fingerprint(), $fingerprint)) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        $until = $this->document['terms']['valid_until'];
        if ($until === null) throw new RuntimeException('dynamic_financial_validity_unverified');
        if (self::instant($until) <= $at) throw new RuntimeException('dynamic_confirmation_evidence_expired');
        $terms = $this->document['terms'];
        $candidate = new FinancialAuthorizationV2($terms, $at);
        $candidate->assertUnchanged($candidate->fingerprint(), $at);
    }

    /** Neither lifecycle labels nor persistence can promote a candidate. */
    public function assertExecutable(): never
    {
        throw new RuntimeException('dynamic_financial_authorization_unavailable');
    }

    private static function money(mixed $value, string $currency, array $scales): string
    {
        if (! is_string($value) || strlen($value) > 128 || ! isset($scales[$currency])
            || ! is_int($scales[$currency])) self::invalid();
        $amount = new Decimal($value);
        // Existing wallet, reservation and ledger numeric(20,8) boundary, exactly.
        if (! $amount->fitsScale($scales[$currency]) || ! $amount->fitsScale(8)
            || strlen(explode('.', $amount->value)[0]) > 12) {
            throw new RuntimeException('dynamic_amount_not_exactly_representable_in_wallet_ledger');
        }
        return $amount->value;
    }

    private static function validateScope(array $scope): void
    {
        self::keys($scope, ['owner_id', 'provider_id', 'provider_account_id', 'balance_id', 'beneficiary_id',
            'provider_origin', 'environment', 'client', 'customer', 'wallet', 'receiving_account_id',
            'receiving_account_sha256', 'source_currency', 'destination_country', 'destination_currency', 'payout_rail',
            ...array_keys(FinancialAuthorityV2Contract::countryBinding($scope))]);
        foreach (['owner_id', 'provider_id', 'provider_account_id', 'balance_id', 'beneficiary_id'] as $key) {
            if (! is_int($scope[$key]) || $scope[$key] < 1) self::invalid();
        }
        foreach (['client', 'customer', 'wallet', 'receiving_account_id', 'payout_rail'] as $key) self::text($scope[$key]);
        self::digest($scope['receiving_account_sha256']);
        $environment = match ($scope['provider_origin']) {
            'https://gateway.nium.com', 'https://api.spend.nium.com' => 'production',
            'https://gatewaysandbox.nium.com' => 'sandbox', default => null,
        };
        if ($environment === null || $scope['environment'] !== $environment || $scope['source_currency'] !== 'USD'
            || ! is_string($scope['destination_country']) || preg_match('/^[A-Z]{2}$/D', $scope['destination_country']) !== 1
            || ! is_string($scope['destination_currency']) || preg_match('/^[A-Z]{3}$/D', $scope['destination_currency']) !== 1
            || preg_match('/^[A-Z][A-Z0-9_]*$/D', $scope['payout_rail']) !== 1) self::invalid();
    }

    private static function keys(mixed $value, array $keys): void
    {
        if (! is_array($value) || array_diff(array_keys($value), $keys) !== [] || array_diff($keys, array_keys($value)) !== []) self::invalid();
    }
    private static function text(mixed $value): void
    {
        if (! is_string($value) || $value === '' || trim($value) !== $value || strlen($value) > 512
            || preg_match('/[\x00-\x1F\x7F]/', $value)) self::invalid();
    }
    private static function digest(mixed $value): void
    {
        if (! is_string($value) || preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) self::invalid();
    }
    private static function instant(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value) !== 1) self::invalid();
        try { $at = new DateTimeImmutable($value); } catch (\Throwable) { self::invalid(); }
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) self::invalid();
        return $at;
    }
    private static function utc(DateTimeImmutable $at): string { return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'); }
    private static function hash(array $value): string { return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)); }
    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) ksort($value, SORT_STRING);
        $copy = [];
        foreach ($value as $key => $item) $copy[$key] = is_array($item) ? self::canonical($item) : $item;
        return $copy;
    }
    private static function invalid(): never { throw new RuntimeException('dynamic_financial_snapshot_invalid'); }
}
