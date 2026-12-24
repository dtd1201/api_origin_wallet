<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;

/** Fixed vocabulary and random invocation token only; no business or provider data. */
final class DynamicFinancialEvidenceDiagnostics
{
    private const CONTEXT = '_dynamic_evidence_diagnostic_invocation';
    private const OPERATIONS = ['quote', 'quoteOnly', 'review', 'confirm'];

    /** Request-local context, generated here; never trust a client correlation header. */
    public static function invocation(Request $request, string $operation, callable $action): mixed
    {
        $saved = null;
        $had = false;
        $installed = false;
        try {
            $had = $request->attributes->has(self::CONTEXT);
            $saved = $request->attributes->get(self::CONTEXT);
            $request->attributes->set(self::CONTEXT, [
                'operation' => in_array($operation, self::OPERATIONS, true) ? $operation : 'unknown',
                'correlation' => bin2hex(random_bytes(16)),
            ]);
            $installed = true;
        } catch (\Throwable) { /* Telemetry setup cannot alter or repeat the operation. */ }
        try { return $action(); }
        finally {
            if ($installed) {
                try {
                    if ($had) $request->attributes->set(self::CONTEXT, $saved);
                    else $request->attributes->remove(self::CONTEXT);
                } catch (\Throwable) {}
            }
        }
    }

    private static function context(?string $failedStage = null, ?\Throwable $failure = null): array
    {
        try {
            $request = app('request');
            if (! $request instanceof Request) return [];
            $context = $request->attributes->get(self::CONTEXT);
            if (! is_array($context) || ! in_array($context['operation'] ?? null, [...self::OPERATIONS, 'unknown'], true)
                || ! is_string($context['correlation'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $context['correlation']) !== 1) return [];
            $sameChain = false;
            for ($cause = $failure, $depth = 0; $cause !== null && $depth < 8; $cause = $cause->getPrevious(), $depth++) {
                if (($context['failure_ref'] ?? null) instanceof \WeakReference && $cause === $context['failure_ref']->get()) { $sameChain = true; break; }
            }
            if ($failedStage !== null && ! $sameChain) {
                $context['failure_ref'] = $failure === null ? null : \WeakReference::create($failure);
                $context['failure_stage'] = $failedStage;
                $request->attributes->set(self::CONTEXT, $context);
            }
            $safe = ['operation' => $context['operation'], 'correlation' => $context['correlation']];
            if (($failure === null || $sameChain || $failedStage !== null) && in_array($context['failure_stage'] ?? null, self::STAGES, true)) $safe['failure_stage'] = $context['failure_stage'];
            return $safe;
        } catch (\Throwable) { return []; }
    }

    private const STAGES = ['beneficiary', 'corridors', 'fees', 'quote', 'options', 'validation', 'wallet', 'retained',
        'dynamic_beneficiary_binding_schema', 'dynamic_beneficiary_details', 'dynamic_customer_corridor_listing',
        'dynamic_customer_corridors', 'dynamic_client_corridor_listing', 'dynamic_payout_schema',
        'dynamic_fee_configuration_observation', 'dynamic_wallet_availability', 'amount_contract', 'authority', 'funds'];
    private const CATEGORIES = ['acquired', 'unavailable', 'cache_miss', 'expired', 'concurrent_refresh',
        'refresh_wait_exhausted', 'negative_cache', 'upstream_429', 'upstream_5xx', 'retry_exhausted',
        'acquisition_deadline', 'scope_mutation', 'credential_mutation', 'integrity', 'cache_persistence_failure',
        'insufficient_local_funds', 'insufficient_provider_funds', 'unverified_commitment_inclusion',
        'stale_provider_snapshot', 'inconsistent_wallet_accounting'];

    /** Exact fixed messages only; never log provider text, class names, IDs or amounts. */
    public static function failureCode(\Throwable $failure): string
    {
        $codes = [
            'dynamic_customer_corridors_unavailable', 'dynamic_customer_corridors_endpoint_unverified',
            'dynamic_payout_schema_endpoint_unverified', 'dynamic_provider_contract_unverified',
            'dynamic_provider_environment_unverified', 'dynamic_provider_scope_unverified',
            'dynamic_eligibility_scope_changed', 'dynamic_eligibility_network_requires_no_transaction',
            'dynamic_wallet_authenticated_credentials_unavailable', 'dynamic_quote_binding_changed',
            'dynamic_provider_duplicate_field', 'dynamic_provider_response_invalid', 'dynamic_provider_response_too_large',
            'dynamic_beneficiary_acquisition_too_slow', 'dynamic_retry_unreachable',
            'dynamic_authority_provider_evidence_incomplete', 'dynamic_financial_terms_changed',
            'dynamic_confirmation_evidence_expired', 'dynamic_acquisition_evidence_integrity_failure',
            'dynamic_customer_corridor_response_contract_unavailable', 'dynamic_customer_corridor_not_permitted',
            'dynamic_customer_corridor_ambiguous', 'dynamic_payout_schema_unavailable',
            'dynamic_payout_schema_contract_unavailable', 'dynamic_payout_schema_conditional_unsupported',
            'dynamic_payout_schema_destination_amount_unverified', 'dynamic_payout_amount_precision_unsupported',
            'dynamic_payout_amount_out_of_schema_bounds', 'dynamic_payout_schema_unsupported',
            'dynamic_payout_amount_precision_unverified', 'dynamic_payout_amount_out_of_bounds',
            'dynamic_payout_source_amount_contract_unverified', 'dynamic_payout_destination_amount_contract_unverified',
            'dynamic_instruction_validation_binding_changed', 'dynamic_instruction_validation_unavailable',
            'dynamic_instruction_validation_rejected', 'dynamic_instruction_request_precision_unavailable',
            'dynamic_fee_plan_missing', 'dynamic_fee_plan_ambiguous', 'dynamic_fee_configuration_incomplete',
            'dynamic_fee_completeness_unverified', 'dynamic_fee_rule_semantics_unverified',
            'dynamic_fee_customer_applicability_unverified', 'dynamic_source_budget_fee_unresolved',
            'dynamic_quote_expired', 'dynamic_quote_amount_precision_unavailable',
            'dynamic_authority_calculation_not_exact', 'dynamic_authority_currency_precision_unverified',
            'dynamic_amount_not_exactly_representable_in_wallet_ledger', 'dynamic_authority_rail_semantics_unsupported',
            'dynamic_wallet_authenticated_snapshot_unavailable', 'dynamic_wallet_snapshot_binding_changed',
            'dynamic_insufficient_available_funds', 'dynamic_reservation_balance_inconsistent',
            'dynamic_v2_wallet_accounting_inconsistent', 'dynamic_v2_financial_books_inconsistent',
            'dynamic_execution_provider_funds_unavailable',
            'dynamic_provider_quote_disabled', 'dynamic_quote_registration_evidence_unavailable',
        ];
        // Bound traversal even for an unexpected exception implementation.
        $cause = $failure;
        for ($depth = 0; $cause !== null && $depth < 8; $depth++, $cause = $cause->getPrevious()) {
            if (in_array($cause->getMessage(), $codes, true)) return $cause->getMessage();
        }
        $configuration = match ($failure->getMessage()) {
            'Nium integration configuration is incomplete or unsafe.' => 'provider_configuration_unavailable',
            'Nium client id is not configured.' => 'provider_client_scope_unavailable',
            'Nium endpoint must be a configured relative path.',
            'Nium endpoint contains an invalid scheme or whitespace.',
            'Nium endpoint contains an unresolved placeholder.' => 'provider_endpoint_unverified',
            default => null,
        };
        if ($configuration !== null) return $configuration;
        return match (true) {
            $failure instanceof \Illuminate\Http\Client\ConnectionException,
            $failure instanceof \Illuminate\Http\Client\RequestException => 'provider_transport_failure',
            $failure instanceof \Illuminate\Database\QueryException => 'local_database_failure',
            $failure instanceof \JsonException => 'invalid_json',
            $failure instanceof \TypeError => 'type_error',
            default => 'unclassified_failure',
        };
    }

    public static function report(string $operation, \Throwable $failure): void
    {
        try {
            $context = self::context(null, $failure);
            Log::notice('nium.dynamic_verified_payment.failed', [
                'operation' => in_array($operation, self::OPERATIONS, true) ? $operation : 'unknown',
                'stage' => $context['failure_stage'] ?? 'controller',
                ...$context,
                'internal_code' => self::failureCode($failure), 'category' => self::category($failure),
            ]);
        } catch (\Throwable) { /* Logging cannot change authority or the public response. */ }
    }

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
                'dynamic_reservation_balance_inconsistent', 'dynamic_v2_financial_books_inconsistent',
                'dynamic_v2_wallet_accounting_inconsistent' => 'inconsistent_wallet_accounting',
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
            self::context($stage, $failure);
            self::write($stage, self::category($failure), (int) ((hrtime(true) - $started) / 1000000), failureCode: self::failureCode($failure));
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
        self::write($stage, $remaining <= 0 ? 'acquisition_deadline' : 'acquired', 0, max(0, $remaining),
            failureCode: $remaining <= 0 ? 'dynamic_confirmation_evidence_expired' : null);
        if ($remaining <= 0) C::refuse('dynamic_confirmation_evidence_expired');
    }

    private static function assertStage(string $stage): void
    {
        if (! in_array($stage, self::STAGES, true)) throw new \LogicException('dynamic_evidence_diagnostic_stage_invalid');
    }

    private static function write(string $stage, string $category, int $elapsed, ?int $remaining = null,
        ?int $attempt = null, ?int $status = null, ?string $failureCode = null): void
    {
        self::assertStage($stage);
        self::assertCategory($category);
        if (($attempt !== null && ($attempt < 1 || $attempt > 3)) || ($status !== null && ($status < 100 || $status > 599))) {
            throw new \LogicException('dynamic_evidence_diagnostic_metadata_invalid');
        }
        try { Log::log($category === 'acquired' ? 'debug' : 'notice', 'nium.dynamic_financial_evidence.stage',
            array_filter([...self::context(), 'stage' => $stage, 'category' => $category, 'elapsed_ms' => max(0, $elapsed),
                'remaining_ms' => $remaining, 'attempt' => $attempt, 'status' => $status, 'internal_code' => $failureCode], static fn ($v) => $v !== null));
        } catch (\Throwable) {}
    }
}
