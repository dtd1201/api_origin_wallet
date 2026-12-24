<?php

declare(strict_types=1);

namespace App\Services\Nium;

use App\Models\{Beneficiary, User};
use App\Services\Nium\DynamicConfirmation\{DynamicEvidenceValidityPolicy, DynamicEvidenceKind, DynamicAcquisitionBudget, DynamicPreparationGet};
use App\Services\Nium\DynamicConfirmation\{DynamicPayoutEligibility, DynamicPayoutEnvironment, DynamicReceivingAccountBinding};
use App\Services\Nium\FeeEvidence\DynamicFeeObservation;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Current, scoped authenticated read; never uses the offline audit collector. */
final class NiumDynamicFeeEvidenceService
{
    public function __construct(private readonly NiumService $nium,
        private readonly DynamicPayoutEligibility $eligibility) {}

    public function observe(User $user, Beneficiary $beneficiary, array $binding, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget ??= DynamicAcquisitionBudget::start();
        $assertScope = function () use ($user, $beneficiary, $binding): void {
            OwnerFirst::outside();
            if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
                throw new RuntimeException('dynamic_fee_evidence_scope_changed');
            }
            DynamicPayoutEnvironment::configured()->assertBinding($binding['base_url']);
            if ($this->nium->clientId() !== $binding['client']) {
                throw new RuntimeException('dynamic_fee_evidence_scope_changed');
            }
            $this->eligibility->assertDiscoveryScope($binding, $user, $beneficiary);
        };
        $assertScope();
        // Retained ClientFeeDetailsResponseDTO[] endpoint. No speculative customer
        // query parameters and no V2 -> V3 fallback on error/empty responses.
        $path = '/api/v2/client/'.urlencode($binding['client']).'/fees';
        $url = $binding['base_url'].$path;
        $observedAt = now()->toISOString();
        try {
            $response = DynamicPreparationGet::run('dynamic_fee_configuration_observation', $path, [], $budget,
                $assertScope, function (\App\Services\Nium\DynamicConfirmation\DynamicPreparationGetAttempt $attempt) use ($path, $user, $beneficiary, $assertScope, $url) {
                $dispatched = false;
                $response = $this->nium->get(path: $path, query: [], user: $user,
                operation: 'dynamic_fee_configuration_observation', externalReference: (string) $beneficiary->id,
                beforeDispatch: function (Request $outgoing) use ($assertScope, $url, &$dispatched): void {
                    $assertScope();
                    if ($dispatched || $outgoing->method() !== 'GET' || $outgoing->url() !== $url) {
                        throw new RuntimeException('dynamic_fee_evidence_scope_changed');
                    }
                    $dispatched = true;
                }, preparationAttempt: $attempt);
                if (! $dispatched) throw new RuntimeException('dynamic_fee_evidence_scope_changed');
                return $response;
            });
        } catch (ConnectionException $exception) {
            throw new RuntimeException('dynamic_fee_evidence_unavailable', 0, $exception);
        }
        $assertScope();
        if (! $response->successful()) {
            throw new RuntimeException('dynamic_fee_evidence_unavailable');
        }

        $observation = [...(new DynamicFeeObservation)->project($response->body(), 'V2', [
            'source_currency' => 'USD', ...\App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($binding),
            'destination_country' => $binding['destination_country'],
            'destination_currency' => $beneficiary->currency, 'payout_method' => $beneficiary->payout_method,
        ]),
            'scope_sha256' => hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR)),
            'observed_at' => $observedAt, 'received_at' => now()->toISOString(),
            // No fabricated fee TTL. Acquisition time is not financial validity.
            'valid_until' => null];
        // D51 policy selects the common active default configuration. This does
        // not promote the older Candidate assessment or establish a payable fee.
        $observation['common_plan'] = (new \App\Services\Nium\FeeEvidence\CommonNiumFeePlan)
            ->project($observation, $beneficiary->currency, $beneficiary->payout_method);
        // Retain only safe diagnostics and response identity, never raw fee plans.
        // This local reuse window is NOT provider financial validity.
        Cache::put(self::retainedKey($binding, $beneficiary),
            array_intersect_key($observation, array_flip(['response_sha256', 'reason_codes', 'observed_at', 'received_at', 'valid_until'])),
            (new \DateTimeImmutable($observedAt))->modify('+'.DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Fees).' seconds'));
        return $observation;
    }

    /** Read a prior admitted observation only. No refresh or transport on a miss. */
    public function retained(User $user, Beneficiary $beneficiary, array $binding): ?array
    {
        $this->eligibility->assertLocalScope($binding, $user, $beneficiary);
        return $this->validatedObservation(Cache::get(self::retainedKey($binding, $beneficiary)));
    }

    /** Financial V2 supplies its exact sealed observation instead of a mutable Candidate slot. */
    public function retainedObservation(User $user, Beneficiary $beneficiary, array $binding, mixed $value): ?array
    {
        $this->eligibility->assertLocalScope($binding, $user, $beneficiary);
        return $this->validatedObservation($value);
    }

    private function validatedObservation(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['response_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $value['response_sha256']) !== 1
            || ! is_string($value['observed_at'] ?? null) || ! is_string($value['received_at'] ?? null)
            || ! array_key_exists('valid_until', $value) || $value['valid_until'] !== null) return null;
        try {
            $observed = new \DateTimeImmutable($value['observed_at']);
            $received = new \DateTimeImmutable($value['received_at']);
        } catch (\Throwable) { return null; }
        $at = now()->toDateTimeImmutable();
        if ($observed > $received || $received > $at || $observed->modify('+'.DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Fees).' seconds') <= $at) return null;
        return $value;
    }

    private static function retainedKey(array $binding, Beneficiary $beneficiary): string
    {
        return 'nium:dynamic:candidate-fee-observation:v1:'.hash('sha256', json_encode([
            $binding['base_url'], $binding['client'], $binding['customer'], $binding['wallet'],
            (string) $binding['owner'], (int) $binding['provider_account_id'], (int) $binding['balance_id'],
            (int) $beneficiary->id, DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding),
        ], JSON_THROW_ON_ERROR));
    }
}
