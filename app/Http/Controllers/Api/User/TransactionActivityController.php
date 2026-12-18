<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Wallet\UnifiedPaymentActivity;
use Illuminate\Http\{JsonResponse, Request};

final class TransactionActivityController extends Controller
{
    public function index(Request $request, User $user, UnifiedPaymentActivity $activity): JsonResponse
    {
        abort_unless((string) $request->user()?->id === (string) $user->id, 403);
        return response()->json($activity->transactions($request, $user))->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, User $user, string $activityId, UnifiedPaymentActivity $activity): JsonResponse
    {
        abort_unless((string) $request->user()?->id === (string) $user->id, 403);
        return response()->json($activity->detail($request, $activityId, $user))->header('Cache-Control', 'no-store, private');
    }
}
