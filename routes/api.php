<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MandatoryAuthController;
use App\Http\Middleware\AuthNoStore;
use App\Http\Controllers\Api\BankRateController;
use App\Http\Controllers\Api\ChatbotController;
use App\Http\Controllers\Api\ContactSubmissionController;
use App\Http\Controllers\Api\NiumComplianceCallbackController;
use App\Http\Controllers\Api\ProviderController;
use App\Http\Controllers\Api\ProviderWebhookController;
use App\Http\Controllers\Api\PublicProviderRateController;
use App\Http\Controllers\Api\User\IdentityVerificationController;
use App\Http\Controllers\Api\User\KycSubmissionController;
use Illuminate\Support\Facades\Route;

Route::get('/test', function () {
    return response()->json([
        'message' => 'API working',
    ]);
});

Route::get('/providers', [ProviderController::class, 'index']);
Route::get('/provider-rates', [PublicProviderRateController::class, 'index']);
Route::get('/bank-rates', [BankRateController::class, 'index']);
Route::post('/contact', [ContactSubmissionController::class, 'store']);

Route::middleware('auth.token')->prefix('member')->group(function (): void {
    Route::get('provider-rates', [PublicProviderRateController::class, 'authenticated']);
    Route::get('bank-rates', [BankRateController::class, 'authenticated']);
});

Route::prefix('auth')->middleware(AuthNoStore::class)->group(function (): void {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('register/verify', [AuthController::class, 'verifyRegistration']);
    Route::get('register/activate', [AuthController::class, 'activateRegistration'])
        ->name('auth.register.activate');
    Route::post('login', [AuthController::class, 'login']);
    Route::post('login/verify', [AuthController::class, 'verifyLogin']);
    Route::post('login/resend', [AuthController::class, 'resendLogin']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
    Route::post('google', [AuthController::class, 'googleLogin']);

    Route::middleware('auth.token')->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::put('profile', [AuthController::class, 'updateProfile']);
        Route::post('chatbot/message', [ChatbotController::class, 'message']);
    });
});

Route::middleware('auth.token')
    ->get('identity-verification-sessions/{identityVerificationSession}/evidence/{artifactHash}', [IdentityVerificationController::class, 'showEvidence'])
    ->name('identity-verification.evidence.show');

Route::middleware('auth.token')
    ->get('kyc-documents/{user}/{artifactHash}', [KycSubmissionController::class, 'showDocument'])
    ->name('kyc-documents.show');

Route::prefix('admin/auth')->middleware(AuthNoStore::class)->group(function (): void {
    Route::post('login', [AdminAuthController::class, 'login']);
    Route::post('login/verify', [AdminAuthController::class, 'verifyLogin']);
    Route::post('login/resend', [AdminAuthController::class, 'resendLogin']);
    Route::post('login/email/request', [AdminAuthController::class, 'requestEmailMfa']);
    Route::post('login/email/verify', [AdminAuthController::class, 'verifyEmailMfa']);

    Route::middleware(['auth.token', 'auth.admin'])->group(function (): void {
        Route::post('logout', [AdminAuthController::class, 'logout']);
        Route::get('me', [AdminAuthController::class, 'me']);
    });
});

foreach (['auth', 'admin/auth'] as $authPrefix) {
    Route::prefix($authPrefix)->middleware(AuthNoStore::class)->group(function () use ($authPrefix): void {
        foreach ([
            'enrollment/identity/request' => 'identityRequest', 'enrollment/identity/verify' => 'identityVerify',
            'enrollment/setup' => 'setup', 'enrollment/confirm' => 'confirm', 'challenges/cancel' => 'cancel',
            'recovery/start' => 'recoveryStart', 'recovery/verify' => 'recoveryVerify', 'recovery/request' => 'recoveryRequest',
            'totp/replacement/setup' => 'replacementSetup', 'totp/replacement/confirm' => 'replacementConfirm',
        ] as $path => $method) {
            Route::post($path, [MandatoryAuthController::class, $method]);
        }
        $middleware = $authPrefix === 'admin/auth' ? ['auth.token', 'auth.admin'] : ['auth.token'];
        Route::middleware($middleware)->group(function (): void {
            Route::get('security', [MandatoryAuthController::class, 'security']);
            Route::post('security/step-up', [MandatoryAuthController::class, 'stepUp']);
            Route::post('security/step-up/verify', [MandatoryAuthController::class, 'stepUpVerify']);
            Route::post('recovery-codes/regenerate', [MandatoryAuthController::class, 'regenerate']);
        });
    });
}

Route::post('webhooks/providers/{provider}', ProviderWebhookController::class)
    ->name('webhooks.providers.handle');

Route::post('callbacks/nium/transaction-compliance', NiumComplianceCallbackController::class)
    ->name('callbacks.nium.transaction-compliance');

Route::prefix('user')
    ->as('user.')
    ->middleware(['auth.token', 'auth.user'])
    ->group(base_path('routes/user.php'));

Route::prefix('admin')
    ->as('admin.')
    ->middleware(['auth.token', 'auth.admin'])
    ->group(base_path('routes/admin.php'));
