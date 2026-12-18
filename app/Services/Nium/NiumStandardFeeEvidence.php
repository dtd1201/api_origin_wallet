<?php

namespace App\Services\Nium;

use App\Models\{Transaction, Transfer};
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** Reuse Nium's paired fee parser. Observation never authorizes another wallet debit. */
final class NiumStandardFeeEvidence
{
    public const KEY = 'nium_standard_fee';

    public static function exact(string $json): array
    {
        try {
            $payload = \App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode('{"payload":'.$json.'}')['payload'];
            return is_array($payload) ? $payload : [];
        }
        catch (Throwable) { return []; }
    }

    public static function observe(array $row, string $source, bool $final = false): ?array
    {
        if (! in_array($source, ['transaction_sync', 'remittance_response', 'status_sync', 'webhook'], true)) return null;
        // Preserve exact integer tokens; floats/undocumented markup aliases are not money evidence.
        foreach (['fee', 'feeAmount'] as $key) if (is_int($row[$key] ?? null)) $row[$key] = (string) $row[$key];
        $pair = NiumDynamicFeeObservation::providerPair($row);
        if ($pair === null) return null;
        return ['version' => 1, 'fee' => $pair, 'source' => $source, 'observed_at' => now()->toISOString(),
            'response_projection_sha256' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
            'final' => $final || in_array(strtoupper((string) ($row['status'] ?? '')), ['COMPLETED', 'PAID', 'SUCCESS', 'SUCCEEDED'], true)
                || ($row['settlementStatus'] ?? null) === 'Settled',
            'conflict' => false, 'wallet_posting_verified' => false];
    }

    public static function context(Transaction|Transfer $record): array
    {
        return ['kind' => $record instanceof Transfer ? 'transfer' : 'transaction', 'id' => (string) $record->getKey(),
            'owner' => (string) $record->user_id, 'provider' => (string) $record->provider_id];
    }

    public static function read(array $raw, array $context): ?array
    {
        try {
            $sealed = json_decode(Crypt::decryptString($raw[self::KEY] ?? ''), true, 32, JSON_THROW_ON_ERROR);
            $o = $sealed['observation'];
            if ($sealed['context'] !== $context || ($o['version'] ?? null) !== 1
                || NiumDynamicFeeObservation::providerPair(['fee' => $o['fee']['amount'] ?? null,
                    'feeCurrency' => $o['fee']['currency'] ?? null]) === null) return null;
            return $o;
        } catch (Throwable) { return null; }
    }

    public static function merge(array $raw, ?array $incoming, array $context): array
    {
        if ($incoming === null) return $raw; // Missing/invalid never erases evidence, including explicit zero.
        $old = self::read($raw, $context);
        if ($old !== null) {
            $equal = $old['fee']['currency'] === $incoming['fee']['currency']
                && BigDecimal::of($old['fee']['amount'])->isEqualTo($incoming['fee']['amount']);
            if (! $equal) {
                $incoming = [...$old, 'conflict' => true];
            } else {
                $incoming['final'] = $old['final'] || $incoming['final'];
                $incoming['conflict'] = $old['conflict'] || $incoming['conflict'];
            }
        }
        $raw[self::KEY] = Crypt::encryptString(json_encode(['context' => $context, 'observation' => $incoming], JSON_THROW_ON_ERROR));
        return $raw;
    }

    public static function publicRecord(Transaction|Transfer $record): ?array
    {
        $o = self::read($record->raw_data ?? [], self::context($record));
        if ($o === null) return null;
        return ['amount' => $o['fee']['amount'], 'currency' => $o['fee']['currency'], 'source' => $o['source'],
            'observed_at' => $o['observed_at'], 'final' => $o['final'], 'conflict' => $o['conflict'],
            'wallet_posting_verified' => false];
    }

    public static function scalar(Transaction $record): ?string
    {
        $o = self::publicRecord($record);
        return $o !== null && ! $o['conflict'] && $o['currency'] === $record->currency ? $o['amount'] : null;
    }

    /** Scoped read projection. No sum, inferred fee, wallet posting or recipient-credit claim. */
    public static function details(Transfer $transfer): array
    {
        $observations = [self::publicRecord($transfer)];
        foreach (Transaction::query()->where('user_id', $transfer->user_id)->where('provider_id', $transfer->provider_id)
            ->where('transfer_id', $transfer->id)->get() as $record) $observations[] = self::publicRecord($record);
        $fee = null; $final = false;
        foreach (array_filter($observations) as $o) {
            if ($o['conflict'] || ($fee !== null && ($fee['currency'] !== $o['currency']
                || ! BigDecimal::of($fee['amount'])->isEqualTo($o['amount'])))) {
                return ['actual' => null, 'basis' => 'conflicting_nium_fee_observations'];
            }
            $fee = ['amount' => $o['amount'], 'currency' => $o['currency']];
            $final = $final || $o['final'];
        }
        return ['actual' => $fee !== null && $final ? [$fee] : null,
            'basis' => $fee === null ? 'unavailable' : ($final ? 'authenticated_nium_fee' : 'nium_fee_observed_pending')];
    }
}
