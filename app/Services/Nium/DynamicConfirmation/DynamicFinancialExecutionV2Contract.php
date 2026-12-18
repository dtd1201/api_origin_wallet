<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityV2Contract as C, VerifiedFinancialAuthorityV2};
use App\Models\NiumDynamicIntent;
use Illuminate\Support\Facades\DB;

/** Exact held-intent vocabulary. This contract cannot grant dispatch/settlement admission. */
final class DynamicFinancialExecutionV2Contract
{
    public const VERSION = 'nium-dynamic-execution-intent-v2';
    public const CONSENT = 'nium-durable-financial-consent-v2';

    public static function consent(string $authorityId, array $authority, string $actor, string $reference, string $at): array
    {
        return C::canonical(['version' => self::CONSENT, 'authority_id' => $authorityId,
            'authority_fingerprint' => C::hash($authority), 'actor' => $actor,
            'reference_sha256' => hash('sha256', $reference), 'consented_at' => $at,
            'financial_authority' => $authority]);
    }

    public static function intent(string $authorityId, string $consentId, string $consumptionId,
        array $authority, array $instruction): array
    {
        return C::canonical(['version' => self::VERSION, 'execution' => 'HELD_NON_DISPATCHABLE',
            'authority_id' => $authorityId, 'consent_id' => $consentId, 'consumption_id' => $consumptionId,
            'authority_fingerprint' => C::hash($authority), 'financial_authority' => $authority,
            'provider_instruction' => ['financial' => $authority['terms']['provider_instruction'],
                'remittance' => $instruction, 'quote_id' => $authority['terms']['fx']['quote_id']]]);
    }

    /** Shared reservation writer only; historical release/settlement readers still refuse V2. */
    public static function reservationDebit(NiumDynamicIntent $intent): array
    {
        $d = $intent->confirmed_terms;
        $a = $d['financial_authority'] ?? null;
        if ((int) $intent->execution_contract_version !== 2 || ! is_array($a)
            || ($d['version'] ?? null) !== self::VERSION || ($d['execution'] ?? null) !== 'HELD_NON_DISPATCHABLE'
            || ($a['version'] ?? null) !== VerifiedFinancialAuthorityV2::VERSION
            || ($a['authority'] ?? null) !== 'VERIFIED' || ($a['fx_requirement'] ?? null) !== 'REQUIRED'
            || ($d['authority_id'] ?? null) !== $intent->financial_authority_id
            || ($d['consent_id'] ?? null) !== $intent->financial_consent_id
            || ($d['consumption_id'] ?? null) !== $intent->financial_consumption_id
            || ($d['authority_fingerprint'] ?? null) !== C::hash($a)
            || C::hash($d) !== $intent->terms_fingerprint
            || ($a['terms']['scope']['owner_id'] ?? null) !== (int) $intent->user_id
            || ($a['terms']['scope']['balance_id'] ?? null) !== (int) $intent->balance_id
            || ($a['terms']['scope']['beneficiary_id'] ?? null) !== (int) $intent->beneficiary_id
            || ($a['terms']['total_usd_debit'] ?? null) === null) {
            C::refuse('dynamic_v2_reservation_contract_invalid');
        }
        $consumed = DB::table('nium_dynamic_verified_consumptions')->where('id', $intent->financial_consumption_id)
            ->where('intent_id', $intent->id)->where('authority_id', $intent->financial_authority_id)
            ->where('consent_id', $intent->financial_consent_id)->where('reservation_id', $intent->financial_reservation_id)
            ->where('outbox_id', $intent->financial_outbox_id)->where('user_id', $intent->user_id)
            ->where('authority_fingerprint', C::hash($a))->exists();
        if (! $consumed) C::refuse('dynamic_v2_financial_consumption_missing');
        return ['currency' => 'USD', 'amount' => $a['terms']['total_usd_debit']];
    }
}
