<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Models\{NiumDynamicIntent, NiumDynamicPayoutOutbox};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Brick\Math\BigDecimal;

/** Strict parser of an authenticated internal financial receipt; never infers semantics from status. */
final readonly class DynamicFinancialV2EvidenceIssuer
{
    private DynamicFinancialV2EvidenceSource $source;
    public function __construct(?DynamicFinancialV2EvidenceSource $source = null)
    { $this->source = $source ?? new NiumFinancialV2EvidenceSource; }

    public function issue(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, array $batch): VerifiedFinancialV2Observation
    { return VerifiedFinancialV2Observation::issueUsing($this, $i, $o, $batch); }

    public static function binding(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o): array
    {
        $s = DynamicFinancialExecutionV2Request::scope($i);
        if ($o->intent_id !== $i->id || $i->financial_outbox_id !== $o->id || $o->attempts !== 1
            || $o->submission_started_at === null || $o->provider_reference === null
            || $o->reservation_id !== $i->financial_reservation_id || $o->terms_fingerprint !== $i->terms_fingerprint
            || ! is_string($o->request_json) || hash('sha256', $o->request_json) !== $o->request_sha256
            || $o->request_json !== DynamicFinancialExecutionV2Request::json($i, $o->operation_key)) {
            C::refuse('dynamic_v2_financial_execution_unbound');
        }
        return C::canonical(['intent_id' => $i->id, 'outbox_id' => $o->id, 'reservation_id' => $o->reservation_id,
            'terms_fingerprint' => $i->terms_fingerprint, 'operation_key' => $o->operation_key,
            'request_sha256' => $o->request_sha256, 'provider_reference' => $o->provider_reference,
            'scope' => $s]);
    }

    public function evaluate(NiumDynamicIntent $i, NiumDynamicPayoutOutbox $o, array $batch): array
    {
        OwnerFirst::outside();
        $binding = self::binding($i, $o);
        $d = $this->source->attest($i, $o, $batch);
        try {
            return self::parse($d, $binding, $batch, $o->submission_started_at->toDateTimeImmutable(), now()->toDateTimeImmutable());
        } catch (\Throwable $e) { throw new RejectedFinancialV2Evidence($d, $e); }
    }

    /** Pure structural parser; its returned audit array cannot construct a posting capability. */
    public static function parse(array $d, array $binding, array $batch, \DateTimeImmutable $started, \DateTimeImmutable $now): array
    {
        C::keys($d, ['version', 'binding', 'observed_at', 'contract_reference', 'response_sha256',
            'batch_sha256', 'complete', 'provider_status', 'debit', 'credits']);
        if ($d['version'] !== 'nium-internal-financial-observation-v2' || C::canonical($d['binding']) !== $binding
            || $d['complete'] !== true || ($batch['complete'] ?? null) !== true
            || $d['batch_sha256'] !== C::hash($batch) || $d['response_sha256'] !== ($batch['response_sha256'] ?? null)
            || ! is_array($d['response_sha256']) || ! array_is_list($d['response_sha256']) || $d['response_sha256'] === []
            || ! is_array($batch['records'] ?? null) || ! array_is_list($batch['records'])) {
            C::refuse('dynamic_v2_financial_provenance_incomplete');
        }
        C::text($d['contract_reference']);
        foreach ($d['response_sha256'] as $hash) C::digest($hash);
        $at = C::instant($d['observed_at']);
        if ($at > $now || $at < $started) {
            C::refuse('dynamic_v2_financial_observation_time_invalid');
        }
        if (! in_array($d['provider_status'], ['PENDING','APPROVED','PAID','RETURNED','REJECTED','FAILED','CANCELLED'], true)) {
            C::refuse('dynamic_v2_financial_status_unsupported');
        }
        C::keys($d['debit'], ['complete', 'principal', 'fees', 'destination']);
        if (! is_bool($d['debit']['complete']) || ! is_array($d['debit']['fees']) || ! array_is_list($d['debit']['fees'])
            || ! is_array($d['credits']) || ! array_is_list($d['credits'])) C::refuse('dynamic_v2_financial_receipt_invalid');
        $ids = [];
        if ($d['debit']['principal'] !== null) self::movement($d['debit']['principal'], 'DEBIT', $binding['provider_reference'], $ids, false);
        foreach ($d['debit']['fees'] as $fee) self::movement($fee, 'DEBIT', $binding['provider_reference'], $ids, true);
        foreach ($d['credits'] as $credit) self::movement($credit, 'CREDIT', $binding['provider_reference'], $ids, false);
        if ($d['debit']['complete'] && ($d['debit']['principal'] === null || $d['debit']['destination'] === null)) {
            C::refuse('dynamic_v2_financial_debit_incomplete');
        }
        if ($d['debit']['destination'] !== null) {
            C::keys($d['debit']['destination'], ['currency','amount']);
            C::text($d['debit']['destination']['currency']);
            self::money($d['debit']['destination']['amount']);
        }
        // Keep exact incoming amount strings. Comparisons use decimal arithmetic, never float casts.
        return C::canonical($d);
    }

    private static function movement(mixed $m, string $direction, string $reference, array &$ids, bool $fee): void
    {
        C::keys($m, ['id','original_reference','direction','currency','amount', ...($fee ? ['fee_id'] : [])]);
        foreach (['id','original_reference','currency'] as $key) C::text($m[$key]);
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $m['id']) !== 1 || isset($ids[$m['id']])
            || $m['original_reference'] !== $reference || $m['direction'] !== $direction
            || $m['currency'] !== 'USD') C::refuse('dynamic_v2_financial_movement_unbound');
        if ($fee) C::text($m['fee_id']);
        self::money($m['amount'], ! $fee); $ids[$m['id']] = true;
    }

    private static function money(mixed $amount, bool $positive = true): void
    {
        if (! is_string($amount) || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $amount) !== 1) {
            C::refuse('dynamic_v2_financial_amount_invalid');
        }
        C::decimal($amount, $positive);
        DynamicReservationLedger::storage($amount, $positive);
        if ($positive && BigDecimal::of($amount)->isLessThanOrEqualTo(0)) C::refuse('dynamic_v2_financial_amount_invalid');
    }
}
