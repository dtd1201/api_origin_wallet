<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use Illuminate\Support\Facades\Log;

/** Fixed vocabulary only: no identifiers, hashes, provider bytes or exception messages. */
final class DynamicFinancialEvidenceDiagnostics
{
    private const STAGES = ['beneficiary', 'corridors', 'fees', 'quote', 'options', 'validation', 'wallet', 'retained',
        'dynamic_beneficiary_binding_schema', 'dynamic_beneficiary_details', 'dynamic_customer_corridor_listing',
        'dynamic_customer_corridors', 'dynamic_client_corridor_listing', 'dynamic_payout_schema',
        'dynamic_fee_configuration_observation', 'dynamic_wallet_availability'];
    private const CATEGORIES = ['acquired', 'unavailable', 'cache_miss', 'expired', 'concurrent_refresh',
        'refresh_wait_exhausted', 'negative_cache', 'upstream_429', 'upstream_5xx', 'retry_exhausted',
        'acquisition_deadline', 'scope_mutation', 'credential_mutation', 'integrity', 'cache_persistence_failure'];

    public static function assertCategory(string $category): void
    {
        if (! in_array($category, self::CATEGORIES, true)) throw new \LogicException('dynamic_evidence_diagnostic_category_invalid');
    }

    public static function category(\Throwable $failure): string
    {
        $category = 'unavailable';
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DynamicEvidenceFailure) return $cause->category;
            $category = match ($cause->getMessage()) {
                'dynamic_beneficiary_evidence_missing', 'dynamic_authority_provider_evidence_incomplete' => 'cache_miss',
                'dynamic_beneficiary_evidence_negative_cache' => 'negative_cache',
                'dynamic_beneficiary_evidence_refresh_in_progress' => 'concurrent_refresh',
                'dynamic_beneficiary_evidence_expired', 'dynamic_confirmation_evidence_expired' => 'expired',
                'dynamic_beneficiary_evidence_scope_changed', 'dynamic_eligibility_scope_changed',
                'dynamic_fee_evidence_scope_changed', 'dynamic_quote_binding_changed', 'dynamic_live_admission_denied',
                'dynamic_instruction_validation_binding_changed', 'dynamic_quote_local_eligibility_changed',
                'dynamic_financial_terms_changed', 'dynamic_wallet_snapshot_binding_changed' => 'scope_mutation',
                'dynamic_beneficiary_evidence_integrity_failure', 'dynamic_acquisition_evidence_integrity_failure' => 'integrity',
                'dynamic_beneficiary_acquisition_too_slow' => 'acquisition_deadline',
                'dynamic_wallet_authenticated_credentials_unavailable' => 'credential_mutation',
                default => $category,
            };
        }
        return $category;
    }

    public static function stage(string $stage, callable $operation): mixed
    {
        self::assertStage($stage);
        $started = hrtime(true);
        try {
            $result = $operation();
            self::write($stage, 'acquired', (int) ((hrtime(true) - $started) / 1000000));
            return $result;
        } catch (\Throwable $failure) {
            self::write($stage, self::category($failure), (int) ((hrtime(true) - $started) / 1000000));
            throw $failure;
        }
    }

    public static function event(string $stage, string $category, ?DynamicAcquisitionBudget $budget = null,
        ?int $attempt = null, ?int $status = null): void
    {
        self::write($stage, $category, $budget?->elapsedMs() ?? 0, $budget?->remainingMs(), $attempt, $status);
    }

    /** Every deadline is original; checking remaining time never changes an observation. */
    public static function deadline(string $stage, \DateTimeImmutable $deadline): void
    {
        self::assertStage($stage);
        $at = now()->toDateTimeImmutable();
        $remaining = (int) floor(((float) $deadline->format('U.u') - (float) $at->format('U.u')) * 1000);
        self::write($stage, $remaining <= 0 ? 'acquisition_deadline' : 'acquired', 0, max(0, $remaining));
        if ($remaining <= 0) C::refuse('dynamic_confirmation_evidence_expired');
    }

    private static function assertStage(string $stage): void
    {
        if (! in_array($stage, self::STAGES, true)) throw new \LogicException('dynamic_evidence_diagnostic_stage_invalid');
    }

    private static function write(string $stage, string $category, int $elapsed, ?int $remaining = null,
        ?int $attempt = null, ?int $status = null): void
    {
        self::assertStage($stage);
        self::assertCategory($category);
        if (($attempt !== null && ($attempt < 1 || $attempt > 3)) || ($status !== null && ($status < 100 || $status > 599))) {
            throw new \LogicException('dynamic_evidence_diagnostic_metadata_invalid');
        }
        try { Log::log($category === 'acquired' ? 'debug' : 'notice', 'nium.dynamic_financial_evidence.stage',
            array_filter(['stage' => $stage, 'category' => $category, 'elapsed_ms' => max(0, $elapsed),
                'remaining_ms' => $remaining, 'attempt' => $attempt, 'status' => $status], static fn ($v) => $v !== null));
        } catch (\Throwable) {}
    }
}
