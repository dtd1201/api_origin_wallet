<?php

namespace App\Services\Auth;

use App\Exceptions\AuthenticationServiceUnavailable;
use App\Mail\AdminEmailMfaCodeMail;
use App\Models\AuthChallenge;
use App\Models\User;
use App\Models\UserAuthFactor;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailer;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

class AdminEmailMfaService
{
    public function __construct(private readonly AuthChallengeService $challenges, private readonly AuthSecurity $security) {}

    /** Configuration is deployment authority, never caller-supplied identity evidence. */
    public function authorization(User $user, string $audience): ?array
    {
        if ($audience !== 'admin' || ! $user->isAdmin() || config('admin_email_mfa.enabled') !== true) {
            return null;
        }
        $entry = config('admin_email_mfa.accounts.'.$user->id);
        $policy = config('admin_email_mfa.policy_reference');
        $version = config('admin_email_mfa.policy_version');
        if (! is_array($entry) || ! $this->reference($policy) || ! $this->reference($version)) {
            return null;
        }
        foreach (['account_email', 'recipient', 'version', 'authorization_reference', 'ownership_evidence_reference'] as $key) {
            if (! $this->reference($entry[$key] ?? null)) {
                return null;
            }
        }
        if ($entry['account_email'] !== $user->email
            || filter_var($entry['recipient'], FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $owned = $this->timestamp($entry['ownership_verified_at'] ?? null);
        $approved = $this->timestamp($entry['authorized_at'] ?? null);
        $expiry = $this->timestamp($entry['expires_at'] ?? null);
        if ($owned === null || $approved === null || $expiry === null || $owned->gt($approved)
            || $approved->gt(now()) || $expiry->lte(now()) || $expiry->lte($approved)) {
            return null;
        }
        // Bind all reviewed fields, including recipient/evidence changes even if
        // an operator accidentally forgets to rotate the entry's version.
        $context = [$policy, $version, (string) $user->id, $entry['account_email'], $entry['recipient'],
            $entry['version'], $entry['authorization_reference'], $entry['ownership_evidence_reference'],
            $owned->toIso8601String(), $approved->toIso8601String(), $expiry->toIso8601String()];

        return ['recipient' => $entry['recipient'], 'version' => hash('sha256', json_encode($context, JSON_THROW_ON_ERROR))];
    }

    public function request(#[\SensitiveParameter] string $token, string $audience, #[\SensitiveParameter] string $binding): array
    {
        $this->requireIsolatedWorker();

        return app(AdminEmailMfaDatabaseScope::class)->run(fn () => $this->requestInScope($token, $audience, $binding));
    }

    private function requestInScope(#[\SensitiveParameter] string $token, string $audience, #[\SensitiveParameter] string $binding): array
    {
        // An ambient transaction would turn our commit into a savepoint and
        // retain locks/budget writes across SMTP. Refuse that use, including raw PDO transactions.
        $this->assertOutsideTransaction();
        try {
            $mailer = Mail::isFake() ? null : $this->smtpMailer();
        } catch (Throwable) {
            throw new AuthenticationServiceUnavailable;
        }
        $snapshot = AuthChallenge::where('token_hash', hash('sha256', $token))->first();
        $this->security->limit('identity_send', (string) ($snapshot?->user_id ?? 'unknown'));
        $reservation = $this->challenges->run($token, $audience, $binding, ['login_totp'],
            function (User $user, ?UserAuthFactor $factor, AuthChallenge $challenge): array {
                $authorization = $this->authorization($user, $challenge->audience);
                if ($authorization === null || $factor?->confirmed_at === null || $factor->confirmed_at->gt(now())
                    || $challenge->credential_verified_at->addMinutes(5)->lte(now())) {
                    return $this->challenges->reject($user, $challenge, 'email_mfa_unavailable');
                }
                // Serialize account-wide reservations, not external delivery.
                // Committed reservations count even after failure/interruption.
                $sent = AuthChallenge::where('user_id', $user->id)->where('audience', 'admin')->where('purpose', 'login_totp')
                    ->where('proof_sent_at', '>', now()->subMinutes(20));
                $last = (clone $sent)->max('proof_sent_at');
                if ((int) (clone $sent)->sum('proof_send_count') >= 3) {
                    abort(429, 'Wait before requesting another sign-in code.', ['Retry-After' => '1200']);
                }
                $next = $last === null ? null : CarbonImmutable::parse($last)->addSeconds(120);
                if ($next?->gt(now())) {
                    abort(429, 'Wait before requesting another sign-in code.',
                        ['Retry-After' => (string) max(1, $next->getTimestamp() - now()->getTimestamp())]);
                }
                try {
                    $code = $this->generateCode();
                    // Ensure a resend cannot accidentally retain the same decimal code.
                    while ($challenge->identity_proof_hash !== null
                        && Hash::check(hash('sha256', $this->proofContext($user, $challenge).$code), $challenge->identity_proof_hash)) {
                        $code = $this->generateCode();
                    }
                    $challenge->forceFill(['identity_email_hash' => hash('sha256', $authorization['recipient']),
                        'email_mfa_authorization_version' => $authorization['version'],
                        'email_mfa_delivery_id' => bin2hex(random_bytes(32)), 'email_mfa_delivery_state' => 'pending']);
                    $hash = Hash::make(hash('sha256', $this->proofContext($user, $challenge).$code));
                } catch (Throwable) {
                    throw new AuthenticationServiceUnavailable;
                }
                AuthChallenge::where('user_id', $user->id)->where('audience', 'admin')->where('purpose', 'login_totp')
                    ->whereKeyNot($challenge->id)->whereNull('consumed_at')->whereNull('revoked_at')
                    ->update(['identity_proof_hash' => null, 'email_mfa_delivery_state' => null]);
                $challenge->forceFill(['identity_proof_hash' => $hash, 'proof_sent_at' => now(),
                    'proof_send_count' => $challenge->proof_send_count + 1])->save();
                $this->security->event('admin_email_mfa_requested', $user, ['challenge_id' => $challenge->id, 'audience' => 'admin']);
                // Private in-memory handoff only. Never serialize or return this to HTTP.
                return ['user_id' => $user->id, 'challenge_id' => $challenge->id,
                    'attempt' => $challenge->email_mfa_delivery_id, 'recipient' => $authorization['recipient'], 'code' => $code];
            });
        // Reservation has committed. Neither authentication row locks nor rate
        // limiter cache locks span this call. Never retry an ambiguous send.
        try {
            $delivered = $this->sendCode($reservation['recipient'], $reservation['code'], $mailer);
        } catch (Throwable) {
            $delivered = false;
        } finally {
            unset($reservation['code']);
        }
        $result = $this->completeDelivery($reservation, $token, $audience, $binding, $delivered);
        if ($result === null) {
            throw new AuthenticationServiceUnavailable;
        }

        return $result;
    }

    public function verify(string $token, string $audience, string $binding, #[\SensitiveParameter] string $code): array
    {
        $this->requireIsolatedWorker();

        return app(AdminEmailMfaDatabaseScope::class)->run(fn () => $this->verifyInScope($token, $audience, $binding, $code));
    }

    private function verifyInScope(#[\SensitiveParameter] string $token, string $audience, #[\SensitiveParameter] string $binding,
        #[\SensitiveParameter] string $code): array
    {
        return $this->challenges->run($token, $audience, $binding, ['login_totp'],
            function (User $user, ?UserAuthFactor $factor, AuthChallenge $challenge) use ($code): array {
                $authorization = $this->authorization($user, $challenge->audience);
                if ($challenge->email_mfa_delivery_state !== 'delivered' || $challenge->email_mfa_delivery_id === null
                    || $factor?->confirmed_at === null || $factor->confirmed_at->gt(now()) || $authorization === null
                    || $challenge->email_mfa_authorization_version !== $authorization['version']
                    || $challenge->identity_email_hash !== hash('sha256', $authorization['recipient'])
                    || $challenge->credential_verified_at->addMinutes(5)->lte(now())
                    || $challenge->proof_sent_at === null || $challenge->proof_sent_at->gt(now())
                    || $challenge->proof_sent_at->addMinutes(5)->lte(now()) || $challenge->identity_proof_hash === null
                    || preg_match('/\A[0-9]{6}\z/D', $code) !== 1
                    || ! Hash::check(hash('sha256', $this->proofContext($user, $challenge).$code), $challenge->identity_proof_hash)) {
                    return $this->challenges->reject($user, $challenge, 'email_mfa_invalid');
                }
                $this->challenges->consume($challenge, ['mfa_method' => 'admin_email_otp', 'mfa_verified_at' => now()]);
                $auth = app(ApiAuthService::class);
                $plain = $this->security->tokenIssuance(fn () => $auth->issueToken($user, $challenge, 'portal'));
                $this->security->event('admin_email_mfa_login_succeeded', $user, ['challenge_id' => $challenge->id, 'audience' => 'admin']);

                return ['message' => 'Login successful.', ...$auth->buildAuthPayload($user, $plain)];
            });
    }

    protected function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function requireIsolatedWorker(): void
    {
        if (PHP_SAPI === 'cli' && app()->environment('testing') && app()->runningUnitTests()) return;
        // local_only=true reads the FPM pool process environment, not a FastCGI
        // request parameter or client header. Configure only the dedicated pool.
        if (PHP_SAPI !== 'fpm-fcgi' || getenv('OW_ADMIN_EMAIL_MFA_POOL', true) !== 'auth08.7') {
            throw new AuthenticationServiceUnavailable;
        }
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new AuthenticationServiceUnavailable;
        }
    }

    /** On-demand construction does not resolve/cache/mutate any ordinary mailer. */
    protected function smtpMailer(): Mailer
    {
        $config = config('admin_email_mfa.smtp');
        if (! is_array($config)) {
            throw new AuthenticationServiceUnavailable;
        }
        if (isset($config['url']) && $config['url'] !== '') {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
            $driver = $config['driver'] ?? $config['transport'] ?? null;
            if (! in_array($driver, ['smtp', 'smtps'], true)) {
                throw new AuthenticationServiceUnavailable;
            }
            $config['transport'] = 'smtp';
            // Retain explicitly configured implicit TLS; an empty URL must
            // not replace it with a default SMTP scheme either.
            $config['scheme'] = $driver === 'smtps' ? 'smtps' : ($config['scheme'] ?? 'smtp');
        }
        if (($config['transport'] ?? null) !== 'smtp' || config('mail.to.address') !== null
            || isset($config['to'])) {
            throw new AuthenticationServiceUnavailable;
        }
        // URL query options must never override the socket timeout or select
        // failover/log transports. Global From is copied explicitly: build()
        // intentionally does not apply global recipient overrides.
        unset($config['url'], $config['driver']);
        $config['timeout'] = 10;
        $mailer = Mail::build([...$config, 'name' => 'admin-email-mfa']);
        $transport = $mailer->getSymfonyTransport();
        if (! ($transport instanceof EsmtpTransport) || ! ($transport->getStream() instanceof SocketStream)
            || $transport->getStream()->getTimeout() !== 10.0) {
            throw new AuthenticationServiceUnavailable;
        }
        $from = config('mail.from');
        if (! is_array($from) || ! filter_var($from['address'] ?? null, FILTER_VALIDATE_EMAIL)) {
            throw new AuthenticationServiceUnavailable;
        }
        $mailer->alwaysFrom($from['address'], $from['name'] ?? null);

        return $mailer;
    }

    protected function sendCode(string $recipient, #[\SensitiveParameter] string $code, ?Mailer $mailer): bool
    {
        $this->assertOutsideTransaction();
        if ($mailer === null && Mail::isFake()) {
            Mail::to($recipient)->send(new AdminEmailMfaCodeMail($code));

            return true;
        }

        return $mailer !== null
            && $mailer->to($recipient)->send(new AdminEmailMfaCodeMail($code)) instanceof \Illuminate\Mail\SentMessage;
    }

    /** No external I/O or rate-limit retry here; only the exact pending attempt may change. */
    protected function completeDelivery(array $reservation, #[\SensitiveParameter] string $token, string $audience,
        #[\SensitiveParameter] string $binding, bool $delivered): ?array
    {
        $this->assertOutsideTransaction();

        return DB::transaction(function () use ($reservation, $token, $audience, $binding, $delivered): ?array {
            $user = User::whereKey($reservation['user_id'])->lockForUpdate()->first();
            $factor = $user === null ? null : $this->challenges->lockFactor($user);
            $challenge = $user === null ? null : AuthChallenge::whereKey($reservation['challenge_id'])->lockForUpdate()->first();
            if ($challenge === null || $challenge->user_id !== $user->id
                || $challenge->email_mfa_delivery_id !== $reservation['attempt']
                || $challenge->email_mfa_delivery_state !== 'pending') {
                return null;
            }
            $authorization = $this->authorization($user, $audience);
            $valid = $delivered && $audience === 'admin' && $challenge->audience === $audience
                && $challenge->purpose === 'login_totp' && $challenge->mfa_method === 'totp'
                && hash_equals($challenge->token_hash, hash('sha256', $token))
                && hash_equals($challenge->client_binding_hash, hash('sha256', $binding))
                && $challenge->consumed_at === null && $challenge->revoked_at === null
                && $challenge->token_issued_at === null && $challenge->attempts < $challenge->max_attempts
                && $challenge->expires_at->gt(now()) && $challenge->ceremony_deadline->gt(now())
                && $challenge->credential_verified_at->lte(now()) && $challenge->credential_verified_at->addMinutes(5)->gt(now())
                && $challenge->proof_sent_at !== null && $challenge->proof_sent_at->lte(now())
                && $challenge->proof_sent_at->addMinutes(5)->gt(now())
                && $challenge->auth_epoch === $user->auth_epoch && $factor?->confirmed_at !== null
                && $factor->confirmed_at->lte(now()) && (int) $challenge->factor_id === $factor->id
                && $challenge->factor_version === $factor->version && $challenge->identity_proof_hash !== null
                && $authorization !== null && $challenge->email_mfa_authorization_version === $authorization['version']
                && $challenge->identity_email_hash === hash('sha256', $authorization['recipient']);
            if (! $valid) {
                $challenge->forceFill(['identity_proof_hash' => null, 'email_mfa_delivery_state' => null])->save();
                $this->security->event('admin_email_mfa_delivery_failed', $user, ['challenge_id' => $challenge->id]);

                return null;
            }
            $challenge->forceFill(['email_mfa_delivery_state' => 'delivered'])->save();
            $this->security->event('admin_email_mfa_delivered', $user, ['challenge_id' => $challenge->id, 'audience' => 'admin']);
            [$local, $domain] = explode('@', $authorization['recipient'], 2);

            return ['next_action' => 'email_otp_required', 'masked_recipient' => mb_substr($local, 0, 1).'***@'.$domain,
                'expires_in_seconds' => max(0, min(300, $challenge->expires_at->getTimestamp() - now()->getTimestamp(),
                    $challenge->ceremony_deadline->getTimestamp() - now()->getTimestamp(),
                    $challenge->credential_verified_at->addMinutes(5)->getTimestamp() - now()->getTimestamp(),
                    $challenge->proof_sent_at->addMinutes(5)->getTimestamp() - now()->getTimestamp())),
                // Preserve the existing Admin response contract (minimum 120).
                // The server budget still measures cooldown from reservation.
                'resend_after_seconds' => 120];
        });
    }

    private function proofContext(User $user, AuthChallenge $challenge): string
    {
        return implode('|', ['admin-login-email-v1', $user->id, $challenge->token_hash, $challenge->client_binding_hash,
            $challenge->audience, $challenge->purpose, $challenge->auth_epoch, $challenge->factor_id,
            $challenge->factor_version, $challenge->identity_email_hash, $challenge->email_mfa_authorization_version,
            $challenge->email_mfa_delivery_id]).'|';
    }

    private function reference(mixed $value): bool
    {
        return is_string($value) && trim($value) === $value && $value !== '' && strlen($value) <= 255;
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/D', $value) !== 1) {
            return null;
        }
        try {
            $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);

            return $parsed !== null && $parsed !== false && $parsed->format('Y-m-d\TH:i:sP') === $normalized ? $parsed : null;
        } catch (Throwable) {
            return null;
        }
    }
}
