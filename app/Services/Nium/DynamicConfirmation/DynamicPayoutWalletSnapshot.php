<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\Balance;
use App\Models\IntegrationProvider;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Nium\NiumProviderAccountStateService;
use App\Services\Nium\NiumService;
use App\Services\Nium\NiumDynamicQuoteDiagnostics;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Request;
use RuntimeException;

/** Authenticated observation time is distinct from provider as-of time. Never imports a float. */
final class DynamicPayoutWalletSnapshot
{
    /** Pure raw-data change; callers persist it atomically with their locked wallet write. */
    public static function invalidatedRaw(array $raw): array
    {
        unset($raw['dynamic_authenticated_availability'], $raw['dynamic_authenticated_availability_sealed']);
        // An opaque revision catches even net-zero book changes during a GET.
        $raw['dynamic_availability_revision'] = (string) \Illuminate\Support\Str::uuid();
        return $raw;
    }

    private static function revision(array $raw): string
    {
        if (! array_key_exists('dynamic_availability_revision', $raw)) return 'unversioned';
        $revision = $raw['dynamic_availability_revision'];
        if (! is_string($revision) || ! \Illuminate\Support\Str::isUuid($revision)) {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        return $revision;
    }

    public function __construct(private readonly NiumService $nium,
        private readonly NiumProviderAccountStateService $accounts) {}

    /** Read existing server-captured evidence only. Never refresh or promote generic sync data. */
    public function current(User $user, Balance $wallet, UserProviderAccount $account): string
    {
        return $this->validated($this->scope($user, $wallet, $account),
            $wallet->raw_data['dynamic_authenticated_availability'] ?? null,
            $wallet->raw_data['provider_available_balance'] ?? null, self::revision($wallet->raw_data ?? []));
    }

    /** Preserve the exact request observation AND all current wallet availability constraints. */
    public function retained(User $user, Balance $wallet, UserProviderAccount $account, array $snapshot): void
    {
        $this->validated($this->scope($user, $wallet, $account), $snapshot, $snapshot['available'] ?? null,
            self::revision($wallet->raw_data ?? []));
        $available = $this->current($user, $wallet, $account);
        $latest = $wallet->raw_data['dynamic_authenticated_availability'];
        if (self::sameObservation($latest, $snapshot)) return;
        // A later authenticated refresh may replace the same shared wallet slot.
        // Its identity is not this authority's WALLET identity. Arbitrary edits,
        // older observations and lower availability still refuse.
        try {
            $authenticated = json_decode(\Illuminate\Support\Facades\Crypt::decryptString(
                $wallet->raw_data['dynamic_authenticated_availability_sealed'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) { throw new RuntimeException('dynamic_financial_terms_changed'); }
        if (! is_array($authenticated) || ! self::sameObservation($authenticated, $latest) || $latest['requested_at'] < $snapshot['requested_at']
            || $latest['observed_at'] < $snapshot['observed_at']
            || \Brick\Math\BigDecimal::of($available)->isLessThan($snapshot['available'])) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
    }

    private function validated(array $scope, mixed $snapshot, mixed $mirror, string $revision): string
    {
        DynamicPayoutEnvironment::configured()->assertContract('wallet');
        if (! is_array($snapshot) || ($snapshot['version'] ?? null) !== 'nium-dynamic-authenticated-wallet-v1') {
            throw new RuntimeException('dynamic_wallet_authenticated_snapshot_unavailable');
        }
        $snapshotRevision = array_key_exists('local_revision', $snapshot) ? $snapshot['local_revision'] : 'unversioned';
        if ($snapshotRevision !== $revision) {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        foreach ($scope as $key => $value) {
            if (($snapshot[$key] ?? null) !== $value) {
                throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            }
        }
        $times = [];
        foreach (['requested_at', 'observed_at', 'expires_at'] as $key) {
            $value = $snapshot[$key] ?? null;
            $time = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', $value) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, new \DateTimeZone('UTC')) : false;
            if ($time === false || $time->format('Y-m-d\TH:i:s.u\Z') !== $value) {
                throw new RuntimeException('dynamic_wallet_authenticated_snapshot_unavailable');
            }
            $times[$key] = $time;
        }
        $at = now()->toDateTimeImmutable();
        if ($times['requested_at'] > $times['observed_at'] || $times['observed_at'] > $at
            || $times['expires_at'] <= $at || $times['expires_at'] != $times['requested_at']->modify('+'.DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Wallet).' seconds')
            || ! is_string($snapshot['response_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $snapshot['response_sha256']) !== 1) {
            throw new RuntimeException('dynamic_wallet_authenticated_snapshot_unavailable');
        }
        $available = DynamicProviderBalance::normalize($mirror);
        // Snapshot amounts are canonical strings written by refresh(). Only the
        // generic mirror may have a legacy int representation; it must agree.
        if (($snapshot['available'] ?? null) !== $available) {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }

        return $available;
    }

    /** Called only with the original observation decrypted by the trusted financial source.
     * It validates historical provenance without granting it funds authority. Current funds
     * require their own valid revision, exact authenticated seal and independent final R guard.
     */
    public function forCommittedExecution(User $user, Balance $wallet, UserProviderAccount $account, array $original): void
    {
        OwnerFirst::current([$user->id]);
        $originalRevision = array_key_exists('local_revision', $original) ? $original['local_revision'] : 'unversioned';
        if (! is_string($originalRevision) || ($originalRevision !== 'unversioned'
            && ! \Illuminate\Support\Str::isUuid($originalRevision))) {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        $this->validated($this->scope($user, $wallet, $account), $original, $original['available'] ?? null, $originalRevision);
        $this->current($user, $wallet, $account); // Includes J's current local revision and TTL checks.
        $latest = $wallet->raw_data['dynamic_authenticated_availability'];
        try {
            $authenticated = json_decode(\Illuminate\Support\Facades\Crypt::decryptString(
                $wallet->raw_data['dynamic_authenticated_availability_sealed'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) { throw new RuntimeException('dynamic_financial_terms_changed'); }
        if (! is_array($authenticated) || ! self::sameObservation($authenticated, $latest)
            || $latest['requested_at'] < $original['requested_at'] || $latest['observed_at'] < $original['observed_at']) {
            throw new RuntimeException('dynamic_financial_terms_changed');
        }
        // A lower fresh P is allowed only if the unchanged final aggregate obligation guard passes.
        // Neither this observation nor the old one identifies reflected provider commitments.
    }

    public function refresh(User $user, Balance $wallet, ?string $exceptIntent = null,
        ?NiumDynamicQuoteDiagnostics $diagnostics = null, ?DynamicAcquisitionBudget $budget = null): array
    {
        $diagnostics?->stage('wallet_transport');
        OwnerFirst::outside();
        if (DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('dynamic_wallet_refresh_requires_network_outside_transaction');
        }
        $wallet = $wallet->fresh();
        $account = $this->accounts->assertEligibleForWallet($user, $wallet);
        $revision = self::revision($wallet->raw_data ?? []);
        $scope = $this->scope($user, $wallet, $account);
        $credential = $this->credential();
        DynamicPayoutEnvironment::configured()->assertContract('wallet');
        $path = $scope['request_path'];
        $started = now();
        $budget ??= DynamicAcquisitionBudget::start();
        $budget = $budget->boundedBy(DynamicEvidenceValidityPolicy::deadline(DynamicEvidenceKind::Wallet, $started));
        $assertScope = function () use ($user, $wallet, $account, $scope, $credential, $revision): void {
            if ($this->scope($user->fresh(), $wallet->fresh(), $account->fresh()) !== $scope
                || self::revision($wallet->fresh()->raw_data ?? []) !== $revision
                || ! hash_equals($credential, $this->credential())
                || $this->accounts->assertEligibleForWallet($user->fresh(), $wallet->fresh())->id !== $account->id) {
                throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            }
        };
        $response = DynamicPreparationGet::run('dynamic_wallet_availability', $path, [], $budget, $assertScope,
            function (DynamicPreparationGetAttempt $attempt) use ($path, $user, $wallet, $account, $scope, $credential) {
            $authenticated = false;
            $response = $this->nium->get(path: $path, query: [], user: $user, operation: 'dynamic_wallet_availability',
            externalReference: (string) $wallet->id,
            beforeDispatch: function (Request $request) use ($user, $wallet, $account, $scope, $credential, &$authenticated): void {
                OwnerFirst::outside();
                DynamicPayoutEnvironment::configured()->assertBinding($scope['origin']);
                DynamicPayoutEnvironment::configured()->assertContract('wallet');
                if ($authenticated || $this->scope($user->fresh(), $wallet->fresh(), $account->fresh()) !== $scope
                    || ! hash_equals($credential, $this->credential())
                    || $request->method() !== 'GET' || $request->url() !== $scope['origin'].$scope['request_path']
                    || $request->toPsrRequest()->getHeader('x-api-key') !== [$credential]) {
                    throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
                }
                $authenticated = true;
            }, preparationAttempt: $attempt);
            if (! $authenticated) throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            return $response;
        });
        $diagnostics?->stage($response->successful()
            ? 'wallet_response_validation' : 'wallet_transport');
        if (! $response->successful() || now()->greaterThanOrEqualTo($started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Wallet)))
            || strlen($response->body()) > 1048576) {
            throw new RuntimeException('dynamic_wallet_authenticated_snapshot_unavailable');
        }
        $snapshot = ['version' => 'nium-dynamic-authenticated-wallet-v1', ...$scope, 'local_revision' => $revision,
            'available' => DynamicWalletResponse::available($response->body(), $scope),
            'requested_at' => $started->toISOString(),
            'observed_at' => now()->toISOString(), 'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Wallet))->toISOString(),
            'response_sha256' => hash('sha256', $response->body())];

        $diagnostics?->stage('wallet_snapshot_persistence');
        return OwnerFirst::users([$user->id], function () use ($user, $wallet, $account, $scope, $credential, $snapshot, $exceptIntent, $revision): array {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $currentAccount = UserProviderAccount::query()->lockForUpdate()->findOrFail($account->id);
            $current = Balance::query()->lockForUpdate()->findOrFail($wallet->id);
            if ($this->scope($owner, $current, $currentAccount) !== $scope
                || self::revision($current->raw_data ?? []) !== $revision
                || ! hash_equals($credential, $this->credential())
                || $currentAccount->status !== 'active' || $currentAccount->security_conflict_at !== null
                || now()->greaterThanOrEqualTo($snapshot['expires_at'])) {
                throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            }
            if ((string) $this->accounts->assertEligibleForWallet($owner, $current)->id !== $scope['account_id']) {
                throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            }
            DynamicPayoutGate::assertWalletClear((int) $current->provider_id, $scope['wallet'], $exceptIntent);
            if (now()->greaterThanOrEqualTo($snapshot['expires_at'])) {
                throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
            }
            // Observations constrain admission, not journal balances. Persisting
            // a minimum here loses legitimate funds when a later observation rises.
            $raw = $current->raw_data ?? [];
            $raw['provider_available_balance'] = $snapshot['available'];
            $raw['dynamic_authenticated_availability'] = $snapshot;
            $raw['dynamic_authenticated_availability_sealed'] = \Illuminate\Support\Facades\Crypt::encryptString(
                json_encode($snapshot, JSON_THROW_ON_ERROR));
            DynamicPayoutDispatcher::persist($current->forceFill(['raw_data' => $raw]));
            return $snapshot;
        }, 3);
    }

    private function credential(): string
    {
        $credential = config('services.nium.auth.header_value');
        if (strtolower((string) config('services.nium.auth.mode')) !== 'header'
            || strtolower(trim((string) config('services.nium.auth.header_name'))) !== 'x-api-key'
            || ! is_string($credential) || trim($credential) === '') {
            throw new RuntimeException('dynamic_wallet_authenticated_credentials_unavailable');
        }

        return $credential;
    }

    private function scope(User $user, Balance $wallet, UserProviderAccount $account): array
    {
        $base = DynamicPayoutEnvironment::configured()->origin;
        $provider = IntegrationProvider::query()->find($account->provider_id);
        if ((string) $wallet->user_id !== (string) $user->id || (string) $account->user_id !== (string) $user->id
            || $provider === null || $provider->code !== 'nium' || $provider->status !== 'active'
            || (string) $wallet->provider_id !== (string) $account->provider_id || $wallet->currency !== 'USD'
            || $wallet->external_account_id !== $account->external_account_id
            || ! is_string($account->external_customer_id) || $account->external_customer_id === ''
            || ! is_string($wallet->external_account_id) || $wallet->external_account_id === '') {
            throw new RuntimeException('dynamic_wallet_snapshot_binding_changed');
        }
        $client = $this->nium->clientId();
        $path = $this->nium->path('/api/v1/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}',
            ['client' => $client, 'customer' => $account->external_customer_id, 'wallet' => $wallet->external_account_id]);

        return ['origin' => $base, 'client' => $client, 'customer' => $account->external_customer_id,
            'wallet' => $wallet->external_account_id, 'balance_id' => (string) $wallet->id,
            'account_id' => (string) $account->id, 'owner' => (string) $user->id,
            'provider_id' => (string) $account->provider_id, 'currency' => $wallet->currency, 'request_path' => $path];
    }

    private static function sameObservation(array $left, array $right): bool
    {
        // PostgreSQL jsonb may reorder object keys. Values, scalar types and all
        // observation fields remain exact; only object-member order is immaterial.
        return \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::canonical($left)
            === \App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract::canonical($right);
    }
}
