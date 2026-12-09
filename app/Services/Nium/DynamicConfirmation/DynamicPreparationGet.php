<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use Illuminate\Http\Client\Response;

/** Retry only returned transient GET statuses. Parsing and POSTs stay outside this boundary. */
final class DynamicPreparationGet
{
    public static function assertEndpoint(string $operation, string $path, array $query): void
    {
        $segment = '[^/?#]+';
        $customer = '/api/v1/client/'.$segment.'/customer/'.$segment;
        $pattern = match ($operation) {
            'dynamic_beneficiary_binding_schema' => '/api/v2/client/'.$segment.'/customer/'.$segment.'/currency/[A-Z]{3}/validationSchemas',
            'dynamic_beneficiary_details' => '/api/v2/client/'.$segment.'/customer/'.$segment.'/beneficiaries/'.$segment,
            'dynamic_customer_corridor_listing', 'dynamic_customer_corridors' => $customer.'/supportedCorridors',
            'dynamic_client_corridor_listing' => '/api/v3/client/'.$segment.'/supportedCorridors',
            'dynamic_payout_schema' => $customer.'/currency/[A-Z]{3}/payout/schema',
            'dynamic_fee_configuration_observation' => '/api/v2/client/'.$segment.'/fees',
            'dynamic_wallet_availability' => $customer.'/wallet/'.$segment,
            default => null,
        };
        $keys = match ($operation) {
            'dynamic_beneficiary_binding_schema' => ['destinationCountry', 'destinationCurrency', 'payoutMethod', 'beneficiaryAccountType', 'customerType', 'routingCodeType'],
            'dynamic_client_corridor_listing' => ['destinationCountry', 'destinationCurrency', 'payoutMethod', 'customerType', 'beneficiaryAccountType', 'page', 'size', 'order'],
            'dynamic_payout_schema' => ['destinationCountry', 'payoutMethod'],
            default => [],
        };
        if ($pattern === null || preg_match('~\A'.$pattern.'\z~D', $path) !== 1 || array_keys($query) !== $keys) {
            throw new DynamicEvidenceFailure('integrity', 'dynamic_eligibility_scope_changed');
        }
    }

    /** $attempt creates a fresh request and fresh callback flag on every invocation. */
    public static function run(string $operation, string $path, array $query, DynamicAcquisitionBudget $budget,
        \Closure $assertScope, \Closure $attempt): Response
    {
        self::assertEndpoint($operation, $path, $query);
        $credential = DynamicFinancialV2BeneficiaryObservation::credentialScope();
        $check = static function () use ($budget, $assertScope, $credential): void {
            $budget->check();
            if ($credential !== DynamicFinancialV2BeneficiaryObservation::credentialScope()) {
                throw new DynamicEvidenceFailure('credential_mutation', 'dynamic_financial_terms_changed');
            }
            $assertScope();
        };
        try {
            for ($number = 1; $number <= 3; $number++) {
                $check();
                $response = $attempt(new DynamicPreparationGetAttempt($operation, $path, $query, $budget, $check));
                $check();
                $status = $response->status();
                if (! in_array($status, [429, 500, 502, 503, 504], true)) return $response;
                DynamicFinancialEvidenceDiagnostics::event($operation, $status === 429 ? 'upstream_429' : 'upstream_5xx', $budget, $number, $status);
                if ($number === 3) {
                    DynamicFinancialEvidenceDiagnostics::event($operation, 'retry_exhausted', $budget, $number, $status);
                    return $response; // Existing caller-specific safe refusal remains authoritative.
                }
                $delay = $number === 1 ? 500 : 1000;
                if ($status === 429 && ($retryAfter = self::retryAfterMs($response->header('Retry-After'))) !== null) {
                    $delay = max($delay, $retryAfter);
                }
                $budget->sleepMs($delay);
                $check();
            }
        } catch (\RuntimeException $failure) {
            DynamicFinancialEvidenceDiagnostics::event($operation, DynamicFinancialEvidenceDiagnostics::category($failure), $budget);
            throw $failure;
        }
        throw new \LogicException('dynamic_retry_unreachable');
    }

    private static function retryAfterMs(?string $header): ?int
    {
        if ($header === null) return null;
        $header = trim($header);
        if (preg_match('/\A[0-9]+\z/D', $header)) return (int) min((float) $header * 1000, PHP_INT_MAX);
        if (! preg_match('/\A[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/D', $header)) return null;
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $header) return null;
        return max(0, (int) ceil(((float) $date->format('U.u') - (float) now()->format('U.u')) * 1000));
    }
}
