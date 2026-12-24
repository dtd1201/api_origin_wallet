<?php

namespace Tests\Concerns;

use App\Models\ApiToken;
use App\Models\User;
use App\Models\UserAuthFactor;
use Illuminate\Support\Facades\Crypt;

/** Persist a synthetic, fully authenticated session; retain the real API middleware. */
trait CreatesNiumVirtualAccountApiTokens
{
    protected function createVirtualAccountApiToken(array $attributes, ?string $audience = null): ApiToken
    {
        $user = User::query()->findOrFail($attributes['user_id']);
        $factor = UserAuthFactor::query()->where('user_id', $user->id)->where('type', 'totp')->first();
        if ($factor === null) {
            $factor = new UserAuthFactor;
            $factor->forceFill([
                'user_id' => $user->id, 'type' => 'totp',
                'secret_ciphertext' => Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
                'encryption_key_version' => 'app-v1', 'confirmed_at' => now()->subMinute(),
                'last_accepted_time_step' => -1, 'version' => 1, 'recovery_set_version' => 1,
            ])->save();
        }
        $token = new ApiToken;
        $token->forceFill(array_replace($attributes, [
            'audience' => $audience ?? ($user->isAdmin() ? 'admin' : 'user'),
            'auth_epoch' => $user->auth_epoch, 'factor_id' => $factor->id,
            'factor_version' => $factor->version, 'mfa_method' => 'totp',
            'mfa_verified_at' => now(), 'email_mfa_authorization_version' => null,
        ]))->save();

        return $token;
    }
}
