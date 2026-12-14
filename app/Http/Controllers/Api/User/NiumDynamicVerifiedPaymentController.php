<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\User;

use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Nium\DynamicConfirmation\{DynamicVerifiedPaymentApplication, DynamicPaymentReadService};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\{Rule, ValidationException};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Explicit verified protocol. Candidate and historical endpoints retain their original contracts. */
final class NiumDynamicVerifiedPaymentController extends Controller
{
    public function __construct(private readonly DynamicVerifiedPaymentApplication $payments, private readonly DynamicPaymentReadService $reader) {}
    public function quote(Request $r, User $user): JsonResponse { return $this->handle($r, $user, 'quote'); }
    public function quoteOnly(Request $r, User $user): JsonResponse { return $this->handle($r, $user, 'quoteOnly'); }
    public function review(Request $r, User $user): JsonResponse { return $this->handle($r, $user, 'review'); }
    public function confirm(Request $r, User $user): JsonResponse { return $this->handle($r, $user, 'confirm'); }

    public function outcome(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()?->id === $user->id && $request->route()->originalParameter('user') === (string) $user->id, 403);
        $input = $request->validate(['client_reference' => ['required','string','regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D']]);
        return $this->json(app(\App\Services\Nium\DynamicConfirmation\DynamicConfirmationAttemptService::class)->outcome($user, $input['client_reference']));
    }

    private function handle(Request $request, User $user, string $operation): JsonResponse
    {
        abort_unless($request->user()?->id === $user->id && $request->route()->originalParameter('user') === (string) $user->id, 403);
        $rules = [
            'provider_account_id' => ['required','integer','min:1'], 'balance_id' => ['required','integer','min:1'], 'beneficiary_id' => ['required','integer','min:1'],
            'destination_country' => ['required','string','regex:/^[A-Z]{2}$/D'], 'destination_currency' => ['required','string','regex:/^[A-Z]{3}$/D'],
            'payout_rail' => ['required',Rule::in(['LOCAL','SWIFT'])], 'amount_mode' => ['required',Rule::in(['SOURCE_AMOUNT','DESTINATION_AMOUNT'])],
            'entered_amount' => ['required','string','regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,8})?$/D'],
            'instruction' => ['required','array:purpose_code,source_of_funds,comment'],
            'instruction.purpose_code' => ['required','string','max:255'], 'instruction.comment' => ['required','string','max:255'],
            'instruction.source_of_funds' => ['required','string',Rule::in(['Salary','Personal Savings','Personal Wealth','Retirement Funds','Business Owner/Shareholder','Loan Facility','Personal Account','Corporate Account'])],
        ];
        if ($operation === 'quoteOnly') {
            foreach (array_keys($rules) as $key) if ($key === 'instruction' || str_starts_with($key, 'instruction.')) unset($rules[$key]);
            $rules['entered_amount'][] = function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && preg_match('/^0(?:\.0+)?$/D', $value) === 1) $fail('Enter a positive amount.');
            };
        } elseif ($operation === 'quote') $rules['client_reference'] = ['sometimes','string','regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D'];
        else {
            $rules['authority_id'] = ['required','uuid']; $rules['authority_fingerprint'] = ['required','string','regex:/^[a-f0-9]{64}$/D'];
        }
        if ($operation === 'confirm') {
            $rules['client_reference'] = ['required','string','regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D'];
            $rules['review_fingerprint'] = ['required','string','regex:/^[a-f0-9]{64}$/D'];
            $rules['accepted'] = ['required','accepted'];
        }
        $top = array_filter(array_keys($rules), static fn ($key) => ! str_contains($key,'.'));
        if (array_diff(array_keys($request->all()), $top) !== []) throw ValidationException::withMessages(['request' => 'Financial authority and amounts must come from the server.']);
        $input = $request->validate($rules);
        if ($request->isJson()) {
            $raw = json_decode($request->getContent(), true);
            foreach (['instruction','entered_amount','amount_mode','destination_country','destination_currency','payout_rail','client_reference','accepted','authority_id','authority_fingerprint','review_fingerprint','provider_account_id','balance_id','beneficiary_id'] as $key)
                if (isset($input[$key]) && ($raw[$key] ?? null) !== $input[$key]) throw ValidationException::withMessages([$key => 'Use exact values without surrounding whitespace.']);
        }
        try { $instruction = $operation === 'quoteOnly' ? null : new PayoutInstruction($input['instruction']['purpose_code'], $input['instruction']['source_of_funds'], $input['instruction']['comment']); }
        catch (\InvalidArgumentException) { throw ValidationException::withMessages(['instruction' => 'Provide exact nonempty instruction text of at most 255 bytes.']); }
        return \App\Services\Nium\DynamicConfirmation\DynamicFinancialEvidenceDiagnostics::invocation($request, $operation, function () use ($user, $input, $instruction, $operation): JsonResponse {
            try {
                $result = $operation === 'quoteOnly' ? $this->payments->quoteOnly($user, $input) : $this->payments->$operation($user, $input, $instruction);
                if ($operation === 'confirm') return $this->json($this->reader->customer($user, $result->id), $result->wasRecentlyCreated ? 201 : 200);
                return $this->json($result);
            } catch (ModelNotFoundException|HttpExceptionInterface $e) { throw $e; }
            catch (Throwable $e) {
                \App\Services\Nium\DynamicConfirmation\DynamicFinancialEvidenceDiagnostics::report($operation, $e);
                if ($operation === 'confirm') {
                    try {
                        $receipt = app(\App\Services\Nium\DynamicConfirmation\DynamicConfirmationAttemptService::class)->outcome($user, $input['client_reference']);
                        if (($receipt['outcome'] ?? null) === 'DEFINITIVELY_REJECTED'
                            && hash_equals($receipt['confirmation_request_sha256'], \App\Domain\Nium\DynamicMultiCurrency\Financial\DynamicConfirmationOutcomeContract::digest((int) $user->id, $input))) {
                            return $this->json($receipt, 409);
                        }
                    } catch (Throwable) { /* Database/serialization uncertainty remains unresolved. */ }
                }
                $conflict = ['dynamic_financial_terms_changed','dynamic_confirmation_idempotency_conflict','dynamic_quote_already_consumed',
                    'dynamic_financial_authority_already_consumed','dynamic_wallet_has_unresolved_payout','dynamic_insufficient_available_funds','dynamic_confirmation_evidence_expired'];
                $safe = [...$conflict, 'dynamic_authority_provider_evidence_incomplete','dynamic_v2_production_execution_unavailable',
                    'dynamic_financial_validity_unverified','dynamic_authority_calculation_not_exact','dynamic_amount_not_exactly_representable_in_wallet_ledger',
                    'dynamic_automatic_dispatch_disabled','dynamic_dispatch_requires_reconciliation'];
                $safe = [...$safe, 'dynamic_source_budget_fee_unresolved','dynamic_fee_plan_missing','dynamic_fee_plan_ambiguous',
                    'dynamic_fee_configuration_incomplete','dynamic_fee_records_missing','dynamic_fee_rule_semantics_unverified',
                    'dynamic_quote_expired','dynamic_quote_amount_precision_unavailable','dynamic_provider_quote_unavailable',
                    'dynamic_payout_source_amount_contract_unverified','dynamic_payout_destination_amount_contract_unverified'];
                $reason = in_array($e->getMessage(), $safe, true) ? $e->getMessage() : 'dynamic_verified_payment_unavailable';
                return $this->json(['contract_version' => $operation === 'quoteOnly' ? 'nium-dynamic-quote-only-v1' : ($input['payout_rail'] === 'SWIFT' ? DynamicVerifiedPaymentApplication::SWIFT_VERSION : DynamicVerifiedPaymentApplication::VERSION), 'status' => 'UNAVAILABLE',
                    'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED', 'reason_codes' => [$reason]], in_array($reason,$conflict,true) ? 409 : 503);
            }
        });
    }
    private function json(array $body, int $status = 200): JsonResponse
    { return response()->json($body,$status)->header('Cache-Control','private, no-store'); }
}
