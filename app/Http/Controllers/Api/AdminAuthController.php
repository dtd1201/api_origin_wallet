<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\Auth\ApiAuthService;
use App\Services\Auth\AdminEmailMfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminAuthController extends Controller
{
    public function __construct(
        private readonly ApiAuthService $apiAuthService,
    ) {}

    public function login(Request $request): JsonResponse
    {
        return app(MandatoryAuthController::class)->login($request);
    }

    public function verifyLogin(Request $request): JsonResponse
    {
        return app(MandatoryAuthController::class)->verify($request);
    }

    public function resendLogin(Request $request): JsonResponse
    {
        return app(MandatoryAuthController::class)->retired($request);
    }

    public function requestEmailMfa(Request $request): JsonResponse
    {
        [$data, $binding] = $this->emailMfaInput($request, false);

        return response()->json(app(AdminEmailMfaService::class)->request($data['challenge_token'], 'admin', $binding), 202);
    }

    public function verifyEmailMfa(Request $request): JsonResponse
    {
        [$data, $binding] = $this->emailMfaInput($request, true);

        return response()->json(app(AdminEmailMfaService::class)->verify($data['challenge_token'], 'admin', $binding, $data['email_code']));
    }

    private function emailMfaInput(Request $request, bool $verify): array
    {
        $capability = ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/D'];
        $binding = Validator::make(['client_binding' => $request->header('X-Auth-Client-Binding')],
            ['client_binding' => $capability])->validate()['client_binding'];
        $data = $request->validate(['challenge_token' => $capability,
            'email_code' => $verify ? ['required', 'string', 'regex:/\A[0-9]{6}\z/D'] : ['prohibited'],
            'email' => ['prohibited'], 'recipient' => ['prohibited'], 'audience' => ['prohibited'],
            'verification_code' => ['prohibited'], 'totp_code' => ['prohibited']]);

        return [$data, $binding];
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->load(['profile', 'providerAccounts.provider', 'roles']);

        abort_unless($user->isAdmin(), 403, 'You are not allowed to access admin resources.');

        return response()->json($this->apiAuthService->buildAuthPayload($user));
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var ApiToken|null $token */
        $token = $request->attributes->get('apiToken');

        $this->apiAuthService->logout($token);

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }
}
