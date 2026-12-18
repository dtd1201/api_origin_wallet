<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\TransactionDetailResource;
use App\Http\Resources\Admin\TransactionListResource;
use App\Models\Transaction;
use App\Support\PrimaryProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function index(): JsonResponse
    {
        return TransactionListResource::collection(Transaction::latest('id')->paginate(15))->response();
    }

    public function store(Request $request): JsonResponse
    {
        abort_if($request->has('raw_data.dynamic_wallet_mapping'), 422, 'Dynamic mapping is owned by authenticated synchronization.');
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'provider_id' => ['sometimes', 'nullable', 'exists:integration_providers,id'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],
            'transfer_id' => ['nullable', 'exists:transfers,id'],
            'external_transaction_id' => ['required', 'string', 'max:255'],
            'transaction_type' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'string', 'max:10'],
            'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'numeric'],
            'fee_amount' => ['nullable', 'numeric'],
            'description' => ['nullable', 'string'],
            'reference_text' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:30'],
            'booked_at' => ['nullable', 'date'],
            'value_date' => ['nullable', 'date'],
            'raw_data' => ['nullable', 'array'],
        ]);

        $validated['provider_id'] = PrimaryProvider::resolveForRequest($validated['provider_id'] ?? null)->id;

        abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord(new Transaction($validated)), 422,
            'Dynamic provider observations are owned by authenticated synchronization.');

        $transaction = $this->guardedWrite([$validated['user_id']], [$validated['provider_id']], function () use ($validated): Transaction {
            abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord(new Transaction($validated)), 422,
                'Dynamic provider observations are owned by authenticated synchronization.');
            return Transaction::create($validated);
        });

        return response()->json((new TransactionDetailResource($transaction))->resolve($request), 201);
    }

    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        return response()->json((new TransactionDetailResource($transaction))->resolve($request));
    }

    public function update(Request $request, Transaction $transaction): JsonResponse
    {
        abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord($transaction)
            || $request->has('raw_data.dynamic_wallet_mapping'), 422,
            'Dynamic provider observations are owned by authenticated synchronization.');
        $validated = $request->validate([
            'user_id' => ['sometimes', 'exists:users,id'],
            'provider_id' => ['sometimes', 'nullable', 'exists:integration_providers,id'],
            'bank_account_id' => ['sometimes', 'nullable', 'exists:bank_accounts,id'],
            'transfer_id' => ['sometimes', 'nullable', 'exists:transfers,id'],
            'external_transaction_id' => ['sometimes', 'string', 'max:255'],
            'transaction_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'direction' => ['sometimes', 'nullable', 'string', 'max:10'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'amount' => ['sometimes', 'numeric'],
            'fee_amount' => ['sometimes', 'numeric'],
            'description' => ['sometimes', 'nullable', 'string'],
            'reference_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'string', 'max:30'],
            'booked_at' => ['sometimes', 'nullable', 'date'],
            'value_date' => ['sometimes', 'nullable', 'date'],
            'raw_data' => ['sometimes', 'nullable', 'array'],
        ]);

        if (array_key_exists('provider_id', $validated)) {
            $validated['provider_id'] = PrimaryProvider::resolveForRequest($validated['provider_id'])->id;
        }

        $candidate = clone $transaction;
        $candidate->fill($validated);
        abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord($candidate), 422,
            'Dynamic provider observations are owned by authenticated synchronization.');

        $transaction = $this->guardedWrite([$transaction->user_id, $validated['user_id'] ?? $transaction->user_id],
            [$transaction->provider_id, $validated['provider_id'] ?? $transaction->provider_id], function () use ($transaction, $validated): Transaction {
            $discovered = $transaction;
            $transaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            abort_unless((string) $transaction->user_id === (string) $discovered->user_id
                && (string) $transaction->provider_id === (string) $discovered->provider_id, 409, 'Transaction binding changed.');
            $candidate = clone $transaction;
            $candidate->fill($validated);
            abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord($transaction)
                || \App\Services\Nium\NiumTransactionWriter::isDynamicRecord($candidate), 422,
                'Dynamic provider observations are owned by authenticated synchronization.');
            $transaction->update($validated);

            return $transaction->fresh();
        });

        return response()->json((new TransactionDetailResource($transaction))->resolve($request));
    }

    public function destroy(Transaction $transaction): JsonResponse
    {
        abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord($transaction), 422,
            'Dynamic provider observations cannot be deleted through generic CRUD.');
        $this->guardedWrite([$transaction->user_id], [$transaction->provider_id], function () use ($transaction): void {
            $discovered = $transaction;
            $transaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            abort_unless((string) $transaction->user_id === (string) $discovered->user_id
                && (string) $transaction->provider_id === (string) $discovered->provider_id, 409, 'Transaction binding changed.');
            abort_if(\App\Services\Nium\NiumTransactionWriter::isDynamicRecord($transaction), 422,
                'Dynamic provider observations cannot be deleted through generic CRUD.');
            $transaction->delete();
        });

        return response()->json(status: 204);
    }

    private function guardedWrite(array $owners, array $providers, \Closure $write): mixed
    {
        return \App\Services\Wallet\Concurrency\OwnerFirst::users($owners, function () use ($providers, $write): mixed {
            $providers = array_values(array_unique(array_filter($providers)));
            sort($providers, SORT_NUMERIC);
            foreach ($providers as $provider) DB::selectOne('SELECT pg_advisory_xact_lock(?, ?)', [1313428820, (int) $provider], false);
            return $write();
        });
    }
}
