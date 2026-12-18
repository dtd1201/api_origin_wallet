<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Wallet\UnifiedPaymentActivity;
use Illuminate\Http\{JsonResponse, Request};

final class TransactionActivityController extends Controller
{
    public function index(Request $request, UnifiedPaymentActivity $activity): JsonResponse
    {
        return response()->json($activity->transactions($request))->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, string $activityId, UnifiedPaymentActivity $activity): JsonResponse
    {
        return response()->json($activity->detail($request, $activityId))->header('Cache-Control', 'no-store, private');
    }

    public function transfers(Request $request, UnifiedPaymentActivity $activity): JsonResponse
    {
        return response()->json($activity->transfers($request))->header('Cache-Control', 'no-store, private');
    }
}
