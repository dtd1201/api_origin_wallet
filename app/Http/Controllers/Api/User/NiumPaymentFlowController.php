<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Nium\NiumPaymentFlowResolver;
use Illuminate\Http\{JsonResponse, Request};

final class NiumPaymentFlowController extends Controller
{
    public function __invoke(Request $request, User $user, NiumPaymentFlowResolver $resolver): JsonResponse
    {
        abort_unless((string) $request->user()?->id === (string) $user->id, 403);
        $input = $request->validate([
            'beneficiary_id' => ['required', 'integer', 'min:1'],
            'balance_id' => ['sometimes', 'integer', 'min:1'],
            'source_currency' => ['sometimes', 'in:USD'],
            'pipeline' => ['sometimes', 'in:AUTO,STANDARD,DYNAMIC_VERIFIED'],
            'transfer_id' => ['sometimes', 'integer', 'min:1'],
            'client_reference' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D'],
        ]);
        return response()->json($resolver->resolve($user, $input))
            ->header('Cache-Control', 'no-store, private');
    }
}
