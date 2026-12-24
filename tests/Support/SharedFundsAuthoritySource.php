<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Nium\DynamicMultiCurrency\{CorridorIdentity, EvidenceState};
use App\Domain\Nium\DynamicMultiCurrency\Financial\{DynamicPayoutFinancialSemantics as S, FinancialAuthorityRequestV2,
    FinancialAuthorityV2Contract as C, FinancialSnapshotV2, PayoutAmountMode, PayoutQuoteContext, PayoutQuoteRequest, PayoutRateQuote};
use App\Domain\Nium\DynamicMultiCurrency\Options\{BeneficiarySnapshot, CustomerAccountScope};
use App\Domain\Nium\DynamicMultiCurrency\Registry\RevocationStatus;
use App\Models\{Balance, User, UserProviderAccount};
use App\Services\Nium\DynamicConfirmation\{DynamicFinancialAuthorityEvidenceSource, DynamicPayoutWalletSnapshot};
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Synthetic fee/corridor/quote provider port for real V2 service/SQL graph tests.
 * Wallet evidence is captured by the REAL wallet service over fake authenticated HTTP.
 * This fixture grants no provider inclusion: all open holds stay conservatively protected.
 */
final class SharedFundsAuthoritySource implements DynamicFinancialAuthorityEvidenceSource
{
    private array $retained = [];

    public function loadAuthenticated(FinancialAuthorityRequestV2 $request, DateTimeImmutable $at): array
    {
        $s = $request->scope;
        $user = User::query()->findOrFail($s['owner_id']);
        $wallet = Balance::query()->where('user_id', $user->id)->findOrFail($s['balance_id']);
        $account = UserProviderAccount::query()->where('user_id', $user->id)->findOrFail($s['provider_account_id']);
        if (! isset($this->retained[$request->fingerprint()])) {
            $snapshot = $wallet->raw_data['dynamic_authenticated_availability'];
            app(DynamicPayoutWalletSnapshot::class)->current($user, $wallet, $account);
            $this->retained[$request->fingerprint()] = [$snapshot, $this->evidence($request, $snapshot)];
        }
        [$snapshot, $evidence] = $this->retained[$request->fingerprint()];
        app(DynamicPayoutWalletSnapshot::class)->retained($user, $wallet, $account, $snapshot);
        return $evidence;
    }

    private function evidence(FinancialAuthorityRequestV2 $request, array $snapshot): array
    {
        $s = $request->scope;
        $from = C::instant($snapshot['observed_at']); $until = C::instant($snapshot['expires_at']);
        $c = new CorridorIdentity('nium', $s['environment'], $s['client'], 'HK', $s['customer'], $s['wallet'], $s['wallet'],
            'USD', $s['destination_country'], $s['destination_currency'], $s['payout_rail'], 'BUSINESS', 'BUSINESS',
            'SYNTHETIC_FUNDS_REGRESSION', hash('sha256', 'synthetic payout schema'));
        $owned = new CustomerAccountScope((string) $s['owner_id'], 'nium', $c->environment, $c->client, $c->legalEntity,
            $c->customer, $c->account, 'BUSINESS', $c->profileVersion, ['USD' => $s['wallet']],
            EvidenceState::Verified, $from, $until, RevocationStatus::NotRevoked);
        $payee = new BeneficiarySnapshot($owned, $c->destinationCountry, $c->destinationCurrency, $c->payoutMethod,
            'BUSINESS', EvidenceState::Verified, true, $from, $until, RevocationStatus::NotRevoked);
        $context = new PayoutQuoteContext($c, $payee, (string) $s['provider_id'], (string) $s['provider_account_id'],
            (string) $s['beneficiary_id'], $s['receiving_account_id'], $s['receiving_account_sha256'], $s['provider_origin'], C::countryBinding($s));
        if ($request->mode !== PayoutAmountMode::Source) throw new \LogicException('Fixture supports source budgets only.');
        $jpy = $s['destination_currency'] === 'JPY';
        $smallJpy = $jpy && BigDecimal::of($request->inputAmount)->isEqualTo('6.20');
        $destination = $smallJpy ? '1000' : (string) BigDecimal::of($request->inputAmount)->multipliedBy($jpy ? '100' : '1');
        $rate = $smallJpy ? '161.29032258' : ($jpy ? '100' : '1');
        $quoteRequest = new PayoutQuoteRequest($s['customer'], 'USD', $s['destination_currency'], $request->mode, $request->inputAmount);
        $body = json_encode(['id' => 'funds-'.substr($request->fingerprint(), 0, 40), 'quoteType' => 'payout',
            'customerHashId' => $s['customer'], 'sourceCurrencyCode' => 'USD', 'destinationCurrencyCode' => $s['destination_currency'],
            'conversionSchedule' => 'immediate', 'executionType' => 'at_conversion_time', 'quoteIntent' => 'EXECUTABLE',
            'lockPeriod' => '5_mins', 'sourceAmount' => $request->inputAmount, 'destinationAmount' => $destination,
            'netExchangeRate' => $rate, 'expiryTime' => C::utc($until)], JSON_THROW_ON_ERROR);
        $quote = PayoutRateQuote::fromJson($body, $quoteRequest, $context);
        $configuration = hash('sha256', 'synthetic explicit wallet-only no-separate-fee contract');
        $proof = ['version' => 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1', 'configuration_sha256' => $configuration,
            'plan_reference' => $configuration.'#response[0]', 'source_currency' => 'USD', 'destination_currency' => $s['destination_currency'],
            'payout_method' => $s['payout_rail'], 'clarification' => 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02',
            'selection_basis' => 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY', 'provider_customer_assignment' => 'UNVERIFIED'];
        $swift = $s['payout_rail'] === 'SWIFT';
        if ($swift) $proof = [...$proof, 'version' => S::FEE_PROOF, 'fee_scope' => 'WALLET_ONLY', 'swift_fee' => S::charge()];
        $references = [];
        foreach (['BUSINESS_POLICY','CONFIGURATION','COMPLETE_FEES','PROVIDER_AMOUNTS','QUOTE','ELIGIBILITY','WALLET','PRECISION','EXECUTION_VALIDITY'] as $kind) {
            $hash = match ($kind) {
                'CONFIGURATION', 'COMPLETE_FEES' => $configuration,
                'QUOTE', 'PROVIDER_AMOUNTS' => $quote->responseSha256,
                'WALLET' => $snapshot['response_sha256'],
                default => hash('sha256', 'synthetic funds '.$kind),
            };
            $references[] = ['id' => 'funds-'.$kind, 'kind' => $kind, 'response_sha256' => $hash,
                'contract_reference' => match ($kind) {
                    'BUSINESS_POLICY' => $proof['selection_basis'], 'COMPLETE_FEES' => $proof['clarification'],
                    default => 'SYNTHETIC_FUNDS_'.$kind,
                }, 'scope_sha256' => FinancialSnapshotV2::scopeFingerprint($s), 'request_sha256' => $request->fingerprint(),
                'observed_at' => C::utc($from), 'valid_from' => C::utc($from), 'valid_until' => C::utc($until)];
        }
        return ['scope' => $s, 'request_sha256' => $request->fingerprint(), 'context' => $context, 'quote' => $quote,
            'currency_scales' => ['USD' => 2, $s['destination_currency'] => $jpy ? 0 : 2],
            'plan' => ['id' => $proof['plan_reference'], 'version' => $configuration,
                'assignment_evidence_id' => 'funds-BUSINESS_POLICY', 'configuration_evidence_id' => 'funds-CONFIGURATION'],
            'fees' => [], 'complete_fee_ids' => [], 'fee_absence' => $proof,
            'calculation' => $swift ? S::CALCULATION : 'NIUM_PROVIDER_RETURNED_AMOUNTS_V1',
            'references' => $references, 'valid_until' => C::utc($until)];
    }
}
