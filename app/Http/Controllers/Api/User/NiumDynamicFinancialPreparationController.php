<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\User;

use App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutInstruction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Nium\DynamicConfirmation\DynamicFinancialPreparationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\{Rule, ValidationException};
use InvalidArgumentException;
use Throwable;

/** Explicit V2 preparation contract; every result is nonexecutable. Existing API is unchanged. */
final class NiumDynamicFinancialPreparationController extends Controller
{
    public function __construct(private readonly DynamicFinancialPreparationService $preparation) {}

    public function quote(Request $request, User $user): JsonResponse { return $this->handle($request, $user, 'quote'); }
    public function review(Request $request, User $user): JsonResponse { return $this->handle($request, $user, 'review'); }
    public function confirm(Request $request, User $user): JsonResponse { return $this->handle($request, $user, 'confirm'); }

    private function handle(Request $request, User $user, string $operation): JsonResponse
    {
        abort_unless($request->user() !== null && (int) $request->user()->id === (int) $user->id, 403);
        $rules = [
            'provider_account_id' => ['required', 'integer', 'min:1'],
            'beneficiary_id' => ['required', 'integer', 'min:1'],
            'balance_id' => ['required', 'integer', 'min:1'],
            'destination_country' => ['required', 'string', 'regex:/^[A-Z]{2}$/D'],
            'destination_currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'payout_rail' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/D'],
            'amount_mode' => ['required', Rule::in(['SOURCE_AMOUNT', 'DESTINATION_AMOUNT'])],
            'entered_amount' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,8})?$/D'],
            'instruction' => ['required', 'array:purpose_code,source_of_funds,comment'],
            'instruction.purpose_code' => ['required', 'string', 'max:255'],
            'instruction.source_of_funds' => ['required', 'string', Rule::in([
                'Salary', 'Personal Savings', 'Personal Wealth', 'Retirement Funds',
                'Business Owner/Shareholder', 'Loan Facility', 'Personal Account', 'Corporate Account'])],
            'instruction.comment' => ['required', 'string', 'max:255'],
        ];
        if ($operation !== 'review') $rules['client_reference'] = ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D'];
        if ($operation !== 'quote') {
            $rules['financial_snapshot_id'] = ['required', 'uuid'];
            $rules['snapshot_version'] = ['required', 'string', 'max:64'];
            $rules['financial_fingerprint'] = ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
            $rules['instruction_fingerprint'] = ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
        }
        if ($operation === 'confirm') $rules['review_fingerprint'] = ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
        $top = array_filter(array_keys($rules), static fn (string $key): bool => ! str_contains($key, '.'));
        if (array_diff(array_keys($request->all()), $top) !== []) {
            throw ValidationException::withMessages(['request' => 'Only instruction and owned preparation selectors are accepted.']);
        }
        $input = $request->validate($rules);
        // Preserve exact instruction bytes through global TrimStrings middleware.
        if ($request->isJson()) {
            $raw = json_decode($request->getContent(), true);
            foreach (['instruction', 'entered_amount', 'amount_mode', 'destination_country', 'destination_currency',
                'payout_rail', 'client_reference', 'snapshot_version'] as $field) {
                if (array_key_exists($field, $input) && ($raw[$field] ?? null) !== $input[$field]) {
                    throw ValidationException::withMessages([$field => 'Use the exact value without surrounding whitespace.']);
                }
            }
        }
        try {
            $instruction = new PayoutInstruction($input['instruction']['purpose_code'],
                $input['instruction']['source_of_funds'], $input['instruction']['comment']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['instruction' => 'Instruction fields must be exact nonempty text of at most 255 bytes.']);
        }
        try {
            $result = $this->preparation->$operation($user, $input, $instruction);
            return $this->json($result, 503);
        } catch (ModelNotFoundException $exception) {
            throw $exception; // Owned records remain indistinguishable from absent records.
        } catch (Throwable $exception) {
            $reason = $exception->getMessage();
            $conflicts = ['dynamic_financial_terms_changed', 'dynamic_financial_idempotency_conflict',
                'dynamic_confirmation_evidence_expired', 'dynamic_eligibility_scope_changed',
                'dynamic_wallet_has_unresolved_payout', 'dynamic_insufficient_available_funds'];
            $invalid = ['dynamic_financial_snapshot_invalid', 'dynamic_amount_not_exactly_representable_in_wallet_ledger'];
            $unavailable = ['dynamic_financial_validity_unverified', 'dynamic_financial_authorization_unavailable',
                'dynamic_payout_amount_precision_unsupported', 'dynamic_payout_source_amount_contract_unverified',
                'dynamic_payout_destination_amount_contract_unverified', 'dynamic_provider_environment_unverified',
                'dynamic_provider_scope_unverified', 'dynamic_usd_wallet_unavailable', 'dynamic_provider_account_ineligible',
                'dynamic_financial_store_requires_postgres', 'dynamic_payout_submission_disabled'];
            $safe = in_array($reason, [...$conflicts, ...$invalid, ...$unavailable], true)
                ? $reason : 'dynamic_financial_preparation_unavailable';
            // Confirm retains the public submission-disabled boundary alongside
            // a safe structural diagnostic. Never an accepted/queued/created result.
            $reasons = $operation === 'confirm' ? array_values(array_unique(['dynamic_payout_submission_disabled', $safe])) : [$safe];
            return $this->json(['contract_version' => DynamicFinancialPreparationService::VERSION, 'status' => 'UNAVAILABLE',
                'financial_authority' => 'UNVERIFIED', 'confirmable' => false, 'dispatch' => 'DENIED', 'reason_codes' => $reasons],
                in_array($reason, $conflicts, true) ? 409 : (in_array($reason, $invalid, true) ? 422 : 503));
        }
    }

    private function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }
}
