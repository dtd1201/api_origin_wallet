<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{Decimal, FinancialEvidenceStage, FinancialSnapshotV2, PayoutAmountMode, PayoutInstruction};
use App\Models\{Balance, Beneficiary, IntegrationProvider, KycProfile, NiumDynamicFinancialSnapshot, User, UserProviderAccount};
use App\Services\Nium\FeeEvidence\DynamicFeeCalculation;
use App\Services\Nium\{NiumDynamicFeeEvidenceService, NiumProviderAccountStateService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use RuntimeException;

/** Versioned nonexecutable Quote -> Review -> Confirm boundary. No transport or money writer. */
final class DynamicFinancialPreparationService
{
    public const VERSION = 'nium-dynamic-financial-preparation-v2';

    public function __construct(private readonly DynamicFinancialSnapshotStore $snapshots,
        private readonly DynamicPayoutEligibility $eligibility,
        private readonly NiumProviderAccountStateService $accounts,
        private readonly DynamicPayoutWalletSnapshot $wallets,
        private readonly NiumDynamicFeeEvidenceService $fees,
        private readonly NiumService $nium) {}

    /** Local selectors for preparation only. Never acquires provider evidence or execution authority. */
    public function options(User $actor, Beneficiary $beneficiary): array
    {
        return OwnerFirst::users([$actor->id], function () use ($actor, $beneficiary): array {
            $wallets = Balance::query()->where('user_id', $actor->id)->where('provider_id', $beneficiary->provider_id)
                ->where('currency', 'USD')->limit(2)->get();
            if ($wallets->count() !== 1) throw new RuntimeException('dynamic_usd_wallet_unavailable');
            $account = $this->accounts->assertEligibleForWallet($actor, $wallets->sole());
            [, $payee, , , $scope, $binding] = $this->current($actor, [
                'provider_account_id' => $account->id, 'balance_id' => $wallets->sole()->id,
                'beneficiary_id' => $beneficiary->id, 'destination_country' => $beneficiary->destinationCountry(),
                'destination_currency' => $beneficiary->currency, 'payout_rail' => $beneficiary->payout_method]);
            $retained = $this->eligibility->retainedOptions($binding, $actor, $payee);
            // Exactly the Quote ingress fallback. This does not assert same-currency execution support.
            $scales = $retained['currency_scales'] ?? ($payee->currency === 'USD' ? ['USD' => 2] : []);
            $modes = $retained['supported_amount_modes'] ?? ($payee->currency === 'USD'
                ? ['SOURCE_AMOUNT', 'DESTINATION_AMOUNT'] : []);
            $ready = isset($scales['USD'], $scales[$payee->currency]) && $modes !== [];
            return ['contract_version' => self::VERSION, 'status' => $ready ? 'CANDIDATE_ONLY' : 'UNAVAILABLE',
                'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED',
                ...array_intersect_key($scope, array_flip(['provider_account_id', 'balance_id', 'beneficiary_id',
                    'country_binding_version', 'beneficiary_country', 'bank_country', 'source_currency', 'destination_country', 'destination_currency', 'payout_rail'])),
                'currency_scales' => $ready ? $scales : [], 'supported_amount_modes' => $ready ? $modes : [],
                'reason_codes' => $ready ? [] : ['dynamic_payout_amount_precision_unsupported']];
        });
    }

    public function quote(User $actor, array $request, PayoutInstruction $instruction): array
    {
        return OwnerFirst::users([$actor->id], function () use ($actor, $request, $instruction): array {
            [$user, $beneficiary, $wallet, $account, $scope, $binding] = $this->current($actor, $request);
            $options = $this->eligibility->retainedOptions($binding, $user, $beneficiary);
            // Existing USD ingress precision is two decimals. Destination precision
            // must come from an existing scoped schema, never a guessed currency map.
            $scales = $options['currency_scales'] ?? ($beneficiary->currency === 'USD' ? ['USD' => 2] : null);
            if (! is_array($scales) || ! isset($scales['USD'], $scales[$beneficiary->currency])) {
                throw new RuntimeException('dynamic_payout_amount_precision_unsupported');
            }
            $mode = PayoutAmountMode::from($request['amount_mode']);
            if ($options !== null && ! in_array($mode->value, $options['supported_amount_modes'] ?? [], true)) {
                throw new RuntimeException($mode === PayoutAmountMode::Source
                    ? 'dynamic_payout_source_amount_contract_unverified' : 'dynamic_payout_destination_amount_contract_unverified');
            }
            $feeObservation = $this->fees->retained($user, $beneficiary, $binding);
            $references = $feeObservation === null ? [] : [['id' => 'fee-observation:'.$feeObservation['response_sha256'],
                'stage' => FinancialEvidenceStage::Observed->value, 'response_sha256' => $feeObservation['response_sha256'],
                'provenance' => 'nium-v2-client-fee-observation', 'scope_sha256' => FinancialSnapshotV2::scopeFingerprint($scope),
                'observed_at' => $feeObservation['observed_at'], 'valid_from' => null, 'valid_until' => null]];
            $snapshot = FinancialSnapshotV2::unknown($scope, $mode, $request['entered_amount'],
                self::instructionFingerprint($instruction), $scales, $references, now()->toDateTimeImmutable());
            $this->assertInput($snapshot, $request, $instruction);
            if ($mode === PayoutAmountMode::Source) {
                SharedWalletFundsPolicy::assertLocal($wallet, $snapshot->snapshot()['terms']['input_amount']);
            }
            // Unknown fees stop here: no FX, validation, wallet refresh or provider fee request.
            $row = $this->snapshots->retain($user, $request['client_reference'], $snapshot);
            return $this->project($row, $snapshot, $this->diagnostics($user, $wallet, $account, $options, $snapshot, $feeObservation));
        });
    }

    public function review(User $actor, array $request, PayoutInstruction $instruction): array
    {
        return OwnerFirst::users([$actor->id], function () use ($actor, $request, $instruction): array {
            [$user, $beneficiary, $wallet, $account, $scope, $binding] = $this->current($actor, $request);
            [$row, $snapshot] = $this->reviewed($user, $request, $instruction, $scope);
            $options = $this->eligibility->retainedOptions($binding, $user, $beneficiary);
            $feeObservation = $this->fees->retained($user, $beneficiary, $binding);
            $this->assertObservedFeesUnchanged($snapshot, $feeObservation);
            return $this->project($row, $snapshot, $this->diagnostics($user, $wallet, $account, $options, $snapshot, $feeObservation));
        });
    }

    /** Structural validation only; no successful executable response exists. */
    public function confirm(User $actor, array $request, PayoutInstruction $instruction): never
    {
        OwnerFirst::users([$actor->id], function () use ($actor, $request, $instruction): never {
            [$user, $beneficiary, $wallet, $account, $scope, $binding] = $this->current($actor, $request);
            [$row, $snapshot] = $this->reviewed($user, $request, $instruction, $scope);
            if (! hash_equals($row->reference_sha256, hash('sha256', $request['client_reference']))
                || ! hash_equals($snapshot->fingerprint(), $request['review_fingerprint'])) {
                throw new RuntimeException('dynamic_financial_idempotency_conflict');
            }
            // Revalidate the current local eligibility and observe remaining gaps,
            // then compare independent validity before the final unconditional refusal.
            $options = $this->eligibility->retainedOptions($binding, $user, $beneficiary);
            $feeObservation = $this->fees->retained($user, $beneficiary, $binding);
            $this->assertObservedFeesUnchanged($snapshot, $feeObservation);
            $this->diagnostics($user, $wallet, $account, $options, $snapshot, $feeObservation);
            $this->snapshots->consent($snapshot, $scope, self::instructionFingerprint($instruction),
                $request['financial_fingerprint'], now()->toDateTimeImmutable());
        });
        throw new RuntimeException('dynamic_payout_submission_disabled');
    }

    private function current(User $actor, array $request): array
    {
        OwnerFirst::current([$actor->id]);
        $user = User::query()->lockForUpdate()->findOrFail($actor->id);
        $account = UserProviderAccount::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($request['provider_account_id']);
        IntegrationProvider::query()->lockForUpdate()->findOrFail($account->provider_id);
        $beneficiary = Beneficiary::query()->where('user_id', $user->id)->where('provider_id', $account->provider_id)
            ->lockForUpdate()->findOrFail($request['beneficiary_id']);
        $wallet = Balance::query()->where('user_id', $user->id)->where('provider_id', $account->provider_id)
            ->lockForUpdate()->findOrFail($request['balance_id']);
        $user->setRelation('kycProfile', KycProfile::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail());
        if ((int) $this->accounts->assertEligibleForWallet($user, $wallet)->id !== (int) $account->id
            || ! DynamicReceivingAccountBinding::matchesTuple($beneficiary, [
                'destination_country' => $request['destination_country'], 'destination_currency' => $request['destination_currency'],
                'payout_method' => $request['payout_rail']])
            || ! in_array($user->kycProfile->applicant_type, ['individual', 'business'], true)
            || ! in_array($beneficiary->beneficiary_type, ['individual', 'business'], true)) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        $environment = DynamicPayoutEnvironment::configured();
        $scope = ['owner_id' => (int) $user->id, 'provider_id' => (int) $account->provider_id,
            'provider_account_id' => (int) $account->id, 'balance_id' => (int) $wallet->id,
            'beneficiary_id' => (int) $beneficiary->id, 'provider_origin' => $environment->origin,
            'environment' => $environment->identity, 'client' => $this->nium->clientId(),
            'customer' => $account->external_customer_id, 'wallet' => $wallet->external_account_id,
            'receiving_account_id' => $beneficiary->external_beneficiary_id,
            ...DynamicReceivingAccountBinding::countries($beneficiary),
            'receiving_account_sha256' => DynamicReceivingAccountBinding::fingerprintWithCountries($beneficiary),
            'source_currency' => 'USD', 'destination_country' => $beneficiary->destinationCountry(),
            'destination_currency' => $beneficiary->currency, 'payout_rail' => $beneficiary->payout_method];
        $binding = ['base_url' => $scope['provider_origin'], 'client' => $scope['client'], 'owner' => (string) $user->id,
            'provider_account_id' => $account->id, 'beneficiary_id' => $beneficiary->id, 'balance_id' => $wallet->id,
            'customer' => $scope['customer'], 'wallet' => $scope['wallet'],
            ...DynamicReceivingAccountBinding::countries($beneficiary),
            'destination_country' => $scope['destination_country'], 'destination_currency' => $scope['destination_currency'],
            'payout_method' => $scope['payout_rail']];
        $this->eligibility->assertLocalScope($binding, $user, $beneficiary);
        DynamicPayoutGate::assertWalletClear((int) $account->provider_id, $scope['wallet']);
        return [$user, $beneficiary, $wallet, $account, $scope, $binding];
    }

    private function reviewed(User $user, array $request, PayoutInstruction $instruction, array $scope): array
    {
        if ($request['snapshot_version'] !== FinancialSnapshotV2::VERSION) {
            throw new RuntimeException('dynamic_financial_snapshot_invalid');
        }
        $row = $this->snapshots->read($user, $request['financial_snapshot_id']);
        $snapshot = $row->financialSnapshot();
        if (FinancialSnapshotV2::scopeFingerprint($scope) !== FinancialSnapshotV2::scopeFingerprint($snapshot->scope())
            || ! hash_equals($snapshot->fingerprint(), $request['financial_fingerprint'])) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        $this->assertInput($snapshot, $request, $instruction);
        $terms = $snapshot->snapshot()['terms'];
        if ($terms['valid_until'] !== null) {
            $snapshot->assertBinding($scope, self::instructionFingerprint($instruction), $request['financial_fingerprint'], now()->toDateTimeImmutable());
        }
        return [$row, $snapshot];
    }

    private function assertInput(FinancialSnapshotV2 $snapshot, array $request, PayoutInstruction $instruction): void
    {
        $terms = $snapshot->snapshot()['terms'];
        if ($request['amount_mode'] !== $terms['amount_mode']
            || (new Decimal($request['entered_amount']))->value !== $terms['input_amount']
            || (isset($request['instruction_fingerprint'])
                && ! hash_equals($terms['instruction_sha256'], $request['instruction_fingerprint']))
            || ! hash_equals($terms['instruction_sha256'], self::instructionFingerprint($instruction))) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
    }

    public static function instructionFingerprint(PayoutInstruction $instruction): string
    {
        return hash('sha256', json_encode($instruction->snapshot(), JSON_THROW_ON_ERROR));
    }

    private function assertObservedFeesUnchanged(FinancialSnapshotV2 $snapshot, ?array $observation): void
    {
        foreach ($snapshot->snapshot()['evidence_references'] as $reference) {
            if ($reference['provenance'] === 'nium-v2-client-fee-observation'
                && ($reference['response_sha256'] !== ($observation['response_sha256'] ?? null)
                    || $reference['observed_at'] !== ($observation['observed_at'] ?? null))) {
                throw new RuntimeException('dynamic_financial_terms_changed');
            }
        }
    }

    private function diagnostics(User $user, Balance $wallet, UserProviderAccount $account, ?array $options,
        FinancialSnapshotV2 $snapshot, ?array $feeObservation): array
    {
        $reasons = (new DynamicFeeCalculation)->assess($feeObservation ?? [], $snapshot->scope()['destination_currency'])['reason_codes'];
        if ($options === null) $reasons[] = 'dynamic_candidate_eligibility_unverified';
        elseif (($options['currency_scales'] ?? null) !== $snapshot->snapshot()['currency_scales']) {
            // Object ordering is immaterial, but every currency and scale must match.
            $scales = $options['currency_scales'] ?? []; ksort($scales, SORT_STRING);
            if ($scales !== $snapshot->snapshot()['currency_scales']) $reasons[] = 'dynamic_payout_amount_precision_unsupported';
        }
        try { $this->wallets->current($user, $wallet, $account); }
        catch (RuntimeException) { $reasons[] = 'dynamic_wallet_authenticated_snapshot_unavailable'; }
        if ($snapshot->snapshot()['fx_requirement'] === 'REQUIRED' && $snapshot->snapshot()['terms']['fx'] === null) {
            $reasons[] = 'dynamic_candidate_fx_evidence_unavailable';
        }
        if ($snapshot->snapshot()['terms']['valid_until'] === null) $reasons[] = 'dynamic_financial_validity_unverified';
        if ($options !== null && ! in_array($snapshot->snapshot()['terms']['amount_mode'], $options['supported_amount_modes'] ?? [], true)) {
            $reasons[] = 'dynamic_payout_amount_modes_unverified';
        }
        return array_values(array_unique([...$reasons, 'dynamic_candidate_instruction_validation_unavailable',
            'dynamic_financial_authorization_unavailable']));
    }

    /** Explicit allowlist: no raw evidence, scope internals, rule locators or accepted fingerprint. */
    private function project(NiumDynamicFinancialSnapshot $row, FinancialSnapshotV2 $snapshot, array $reasons): array
    {
        $terms = $snapshot->snapshot()['terms']; $scope = $snapshot->scope();
        return ['contract_version' => self::VERSION, 'status' => 'UNAVAILABLE', 'candidate_state' => $snapshot->state()->value,
            'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED',
            'financial_snapshot_id' => $row->id, 'snapshot_version' => FinancialSnapshotV2::VERSION,
            'financial_fingerprint' => $snapshot->fingerprint(), 'instruction_fingerprint' => $terms['instruction_sha256'],
            'provider_account_id' => $scope['provider_account_id'], 'balance_id' => $scope['balance_id'],
            'beneficiary_id' => $scope['beneficiary_id'], 'source_currency' => 'USD',
            ...\App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::countryBinding($scope),
            'destination_country' => $scope['destination_country'], 'destination_currency' => $scope['destination_currency'],
            'payout_rail' => $scope['payout_rail'], 'amount_mode' => $terms['amount_mode'], 'entered_amount' => $terms['input_amount'],
            'fx_requirement' => $snapshot->snapshot()['fx_requirement'], 'financial_valid_until' => $terms['valid_until'],
            'financial_values' => ['status' => $terms['fees'] === null ? 'UNKNOWN' : 'ASSERTED_UNVERIFIED',
                'principal' => $terms['principal'], 'total_usd_debit' => $terms['total_usd_debit'],
                'recipient_gross' => $terms['recipient_gross'], 'recipient_net' => $terms['recipient_net'],
                'fees' => $terms['fees'] === null ? null : array_map(static fn (array $fee): array =>
                    array_intersect_key($fee, array_flip(['type', 'amount', 'currency', 'payer', 'collection'])), $terms['fees']),
                'fx' => $terms['fx'] === null ? null : array_intersect_key($terms['fx'], array_flip(['quote_id', 'rate', 'source_amount', 'destination_amount', 'expires_at'])),
                'origin_service_fee_usd' => '0', 'origin_fx_markup' => '0'],
            'reason_codes' => $reasons];
    }
}
