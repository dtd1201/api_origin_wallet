<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityRequestV2, FinancialAuthorityV2Contract as C, PayoutRateQuote};
use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutAmountMode;
use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction;
use App\Domain\Nium\DynamicMultiCurrency\Financial\Decimal;
use App\Models\Balance;
use App\Models\Beneficiary;
use App\Models\NiumDynamicPayoutQuote;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Documented non-settling validation of the exact customer/corridor instruction. Not payout authority or a price receipt. */
final class DynamicPayoutInstructionValidation
{
    public function __construct(private readonly NiumService $nium) {}

    public function validate(User $user, Beneficiary $beneficiary, NiumDynamicPayoutQuote $quote,
        PayoutInstruction $instruction, array $amounts, ?string $operationKey = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_instruction_validation_requires_network_outside_transaction');
        }
        $this->assertScope($user, $beneficiary, $quote);
        $binding = $quote->binding;
        $environment = DynamicPayoutEnvironment::configured();
        $path = $this->nium->path('/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/remittance/validate',
            ['client' => $binding['client'], 'customer' => $binding['customer'], 'wallet' => $binding['wallet']]);
        $environment->assertInstructionValidationEndpoint($path, $binding['client'], $binding['customer'], $binding['wallet']);
        $mode = PayoutAmountMode::from($binding['amount_mode']);
        $money = $amounts[$mode === PayoutAmountMode::Source ? 'quoted_principal' : 'quoted_destination_amount'];
        if (($money['currency'] ?? null) !== ($mode === PayoutAmountMode::Source ? 'USD' : $binding['destination_currency'])) {
            throw new RuntimeException('dynamic_instruction_validation_binding_changed');
        }
        $json = self::requestJson($mode, $money['amount'], $quote->quote_id,
            $beneficiary->external_beneficiary_id, $binding['payout_method'], $instruction, $operationKey);
        $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (ExactProviderJson::decode(json_encode($payload, JSON_THROW_ON_ERROR)) !== ExactProviderJson::decode($json)) {
            throw new RuntimeException('dynamic_instruction_request_precision_unavailable');
        }
        $budget ??= DynamicAcquisitionBudget::start();
        $budget = $budget->boundedBy($quote->expires_at);
        $budget->check();
        $started = now();
        $dispatched = false;
        $response = $this->nium->post(path: $path, payload: $payload, user: $user,
            operation: 'dynamic_remittance_validate', externalReference: $quote->id,
            beforeDispatch: function (Request $request) use ($user, $beneficiary, $quote, $binding, $path, $json, $budget, &$dispatched): void {
                $budget->check();
                $this->assertScope($user, $beneficiary, $quote);
                DynamicPayoutEnvironment::configured()->assertInstructionValidationEndpoint(
                    $path, $binding['client'], $binding['customer'], $binding['wallet']);
                if ($dispatched || $request->method() !== 'POST'
                    || $request->url() !== $binding['base_url'].$path
                    || ! hash_equals($json, $request->body())) {
                    throw new RuntimeException('dynamic_instruction_validation_binding_changed');
                }
                $dispatched = true;
            });
        $budget->check();
        $this->assertScope($user, $beneficiary, $quote);
        if (! $dispatched || $quote->binding !== $binding) {
            throw new RuntimeException('dynamic_instruction_validation_binding_changed');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 65536 || $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Instruction))->isPast()) {
            throw new RuntimeException('dynamic_payout_instruction_validation_unavailable');
        }
        self::assertAcceptedResponse($response->body(), $binding);
        return ['version' => 'nium-remittance-validation-v1', 'request_sha256' => hash('sha256', $json),
            'response_sha256' => hash('sha256', $response->body()), 'observed_at' => now()->toISOString(),
            'request_json' => $json, 'response_json' => $response->body(),
            'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Instruction))->toISOString(),
            'scope' => ['client' => $binding['client'], 'customer' => $binding['customer'], 'wallet' => $binding['wallet'],
                'beneficiary' => $beneficiary->external_beneficiary_id, 'quote' => $quote->quote_id]];
    }

    /** One deterministic instruction for authenticated dispatch and retained evidence checks. */
    public static function requestJson(PayoutAmountMode $mode, mixed $amount, string $quoteId,
        string $beneficiaryId, string $rail, PayoutInstruction $instruction, ?string $operationKey = null): string
    {
        if (! is_string($amount)) {
            throw new RuntimeException('dynamic_instruction_request_precision_unavailable');
        }
        $decimal = new Decimal($amount);
        if ($decimal->isZero() || ! $decimal->fitsScale(2)) {
            throw new RuntimeException('dynamic_instruction_request_precision_unavailable');
        }
        $amount = $decimal->value;
        $payout = json_encode(['sourceCurrency' => 'USD', 'quoteId' => $quoteId,
            ...($operationKey === null ? [] : ['tradeOrderID' => $operationKey])], JSON_THROW_ON_ERROR);
        $payout = substr($payout, 0, -1).',"'.$mode->quoteField().'":'.$amount.'}';
        if ($rail === 'SWIFT') {
            $semantics = \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicPayoutFinancialSemantics::class;
            $payout = $semantics::swiftPayout($mode, $amount, $quoteId, $operationKey, $semantics::charge());
        }
        $json = json_encode(['beneficiary' => ['id' => $beneficiaryId], ...$instruction->snapshot(),
            ...($operationKey === null ? [] : ['externalId' => $operationKey])], JSON_THROW_ON_ERROR);
        $json = substr($json, 0, -1).',"payout":'.$payout.'}';
        return $json;
    }

    /** Retained server evidence only; this method never calls the provider or creates authority. */
    public static function assertRetained(array $receipt, FinancialAuthorityRequestV2 $r, PayoutRateQuote $q,
        \DateTimeImmutable $at): void
    {
        $s = $r->scope;
        C::keys($receipt, ['version', 'request_sha256', 'response_sha256', 'observed_at', 'request_json',
            'response_json', 'expires_at', 'scope']);
        if (! is_array($receipt['scope'])) C::refuse('dynamic_instruction_validation_binding_changed');
        foreach (['request_json', 'response_json', 'request_sha256', 'response_sha256', 'observed_at', 'expires_at'] as $key) {
            if (! is_string($receipt[$key] ?? null)) C::refuse('dynamic_instruction_validation_binding_changed');
        }
        if (($receipt['version'] ?? null) !== 'nium-remittance-validation-v1'
            || $q->request->mode !== $r->mode || $q->request->amount->value !== $r->inputAmount
            || $q->request->customer !== $s['customer'] || $q->request->sourceCurrency !== 'USD'
            || $q->request->destinationCurrency !== $s['destination_currency']
            || C::canonical($receipt['scope'] ?? []) !== C::canonical(['client' => $s['client'],
                'customer' => $s['customer'], 'wallet' => $s['wallet'], 'beneficiary' => $s['receiving_account_id'], 'quote' => $q->id])) {
            C::refuse('dynamic_instruction_validation_binding_changed');
        }
        $expected = self::requestJson($r->mode,
            ($r->mode === PayoutAmountMode::Source ? $q->sourceAmount : $q->destinationAmount)->value,
            $q->id, $s['receiving_account_id'], $s['payout_rail'], $r->instruction);
        if ($receipt['request_json'] !== $expected || $receipt['request_sha256'] !== hash('sha256', $expected)
            || $receipt['response_sha256'] !== hash('sha256', $receipt['response_json']) || strlen($receipt['response_json']) > 65536) {
            C::refuse('dynamic_instruction_validation_binding_changed');
        }
        $observed = C::instant($receipt['observed_at']); $expires = C::instant($receipt['expires_at']);
        if ($observed > $at || $expires <= $at || $expires <= $observed
            || $expires > $observed->modify('+'.DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Instruction).' seconds') || $q->expiresAt <= $at) {
            C::refuse('dynamic_confirmation_evidence_expired');
        }
        self::assertAcceptedResponse($receipt['response_json'], $s);
    }

    private static function assertAcceptedResponse(string $json, array $binding): void
    {
        $body = ExactProviderJson::decode($json);
        $shape = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        // OpenAPI declares issues as an array and does not document nullable.
        // Approved compatibility exception: Production Evidence 14527 returned valid=true, issues=null.
        // Require the field explicitly; an omitted issues field is not an explicit null.
        if (($body['valid'] ?? null) !== true || ! array_key_exists('issues', $body)
            || ($body['issues'] !== null && ($body['issues'] !== [] || ! is_array($shape->issues ?? null)))) {
            throw new RuntimeException('dynamic_payout_instruction_rejected');
        }
        foreach (['clientHashId' => 'client', 'customerHashId' => 'customer', 'walletHashId' => 'wallet'] as $field => $key) {
            if (array_key_exists($field, $body) && $body[$field] !== $binding[$key]) {
                throw new RuntimeException('dynamic_instruction_validation_binding_changed');
            }
        }
    }

    private function assertScope(User $user, Beneficiary $beneficiary, NiumDynamicPayoutQuote $quote): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_instruction_validation_requires_network_outside_transaction');
        }
        $b = $quote->binding;
        DynamicPayoutEnvironment::configured()->assertBinding($b['base_url']);
        $account = UserProviderAccount::query()->find($b['provider_account_id'] ?? null);
        $wallet = Balance::query()->find($b['balance_id'] ?? null);
        $current = Beneficiary::query()->find($beneficiary->id);
        if ($account === null || $wallet === null || $current === null
            || $quote->expires_at === null || $quote->expires_at <= now()
            || (string) $quote->user_id !== (string) $user->id
            || (string) ($b['owner'] ?? '') !== (string) $user->id
            || (string) $quote->beneficiary_id !== (string) $current->id
            || (string) $quote->provider_account_id !== (string) $account->id
            || (string) $quote->balance_id !== (string) $wallet->id
            || (string) ($b['beneficiary_id'] ?? '') !== (string) $current->id
            || (string) $current->user_id !== (string) $user->id
            || (string) $account->user_id !== (string) $user->id || (string) $wallet->user_id !== (string) $user->id
            || (string) $quote->provider_id !== (string) $account->provider_id
            || (string) $current->provider_id !== (string) $account->provider_id
            || (string) $wallet->provider_id !== (string) $account->provider_id
            || $account->provider?->code !== 'nium' || $account->provider?->status !== 'active'
            || $this->nium->clientId() !== $b['client'] || $account->external_customer_id !== $b['customer']
            || $account->external_account_id !== $b['wallet'] || $wallet->external_account_id !== $b['wallet']
            || $wallet->currency !== 'USD' || $current->external_beneficiary_id !== $beneficiary->external_beneficiary_id
            || DynamicReceivingAccountBinding::matchesCountries($current, $b) === false
            || $current->currency !== ($b['destination_currency'] ?? null)
            || $current->payout_method !== ($b['payout_method'] ?? null)
            || DynamicReceivingAccountBinding::fingerprintForBinding($current, $b) !== ($b['current_receiving_record_sha256'] ?? null)) {
            throw new RuntimeException('dynamic_instruction_validation_binding_changed');
        }
    }
}
