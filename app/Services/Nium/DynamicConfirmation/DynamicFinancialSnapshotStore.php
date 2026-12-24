<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialSnapshotV2;
use App\Models\Balance;
use App\Models\Beneficiary;
use App\Models\NiumDynamicFinancialSnapshot;
use App\Models\User;
use App\Models\UserProviderAccount;
use App\Services\Wallet\Concurrency\OwnerFirst;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Internal archive; no routes, issuer, wallet writes, jobs or provider dependencies. */
final class DynamicFinancialSnapshotStore
{
    public function retain(User $owner, string $reference, FinancialSnapshotV2 $snapshot): NiumDynamicFinancialSnapshot
    {
        if (DB::connection()->getDriverName() !== 'pgsql') throw new RuntimeException('dynamic_financial_store_requires_postgres');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $reference) !== 1) {
            throw new RuntimeException('dynamic_client_reference_invalid');
        }
        $scope = $snapshot->scope();
        if ($scope['owner_id'] !== (int) $owner->id) throw new RuntimeException('dynamic_financial_terms_changed');
        return OwnerFirst::users([$owner->id], function () use ($owner, $reference, $snapshot, $scope): NiumDynamicFinancialSnapshot {
            $hash = hash('sha256', $reference);
            $existing = NiumDynamicFinancialSnapshot::query()->where('user_id', $owner->id)
                ->where('reference_sha256', $hash)->lockForUpdate()->first();
            if ($existing !== null) {
                // Exact archival replay is read-only, including after expiry or a
                // subsequent receiving-record change. It never grants admission.
                if (! hash_equals($existing->financialSnapshot()->fingerprint(), $snapshot->fingerprint())) {
                    throw new RuntimeException('dynamic_financial_idempotency_conflict');
                }
                return $existing;
            }
            $account = UserProviderAccount::query()->where('user_id', $owner->id)->lockForUpdate()->find($scope['provider_account_id']);
            $wallet = Balance::query()->where('user_id', $owner->id)->lockForUpdate()->find($scope['balance_id']);
            $beneficiary = Beneficiary::query()->where('user_id', $owner->id)->lockForUpdate()->find($scope['beneficiary_id']);
            if ($account === null || $wallet === null || $beneficiary === null
                || $scope['provider_id'] !== (int) $account->provider_id || $scope['provider_id'] !== (int) $wallet->provider_id
                || $scope['provider_id'] !== (int) $beneficiary->provider_id
                || $wallet->currency !== 'USD' || $scope['wallet'] !== $wallet->external_account_id
                || $scope['wallet'] !== $account->external_account_id || $scope['customer'] !== $account->external_customer_id
                || $scope['receiving_account_id'] !== $beneficiary->external_beneficiary_id
                || DynamicReceivingAccountBinding::matchesCountries($beneficiary, $scope) === false
                || $scope['destination_currency'] !== $beneficiary->currency || $scope['payout_rail'] !== $beneficiary->payout_method
                || $scope['receiving_account_sha256'] !== DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $scope)) {
                throw new RuntimeException('dynamic_financial_terms_changed');
            }
            $row = new NiumDynamicFinancialSnapshot;
            $row->forceFill(['id' => (string) Str::uuid(), 'user_id' => $owner->id,
                'provider_id' => $scope['provider_id'], 'provider_account_id' => $scope['provider_account_id'],
                'balance_id' => $scope['balance_id'], 'beneficiary_id' => $scope['beneficiary_id'],
                'reference_sha256' => $hash, 'schema_version' => FinancialSnapshotV2::VERSION,
                'state' => $snapshot->state()->value, 'fingerprint' => $snapshot->fingerprint(),
                'financial_valid_until' => $snapshot->snapshot()['terms']['valid_until'],
                'snapshot' => $snapshot->snapshot(), 'created_at' => now()]);
            if (! $row->save()) throw new RuntimeException('dynamic_financial_snapshot_not_persisted');
            return $row;
        });
    }

    /** Owned read revalidates the entire document; JSONB order is immaterial. */
    public function read(User $owner, string $id): NiumDynamicFinancialSnapshot
    {
        $row = NiumDynamicFinancialSnapshot::query()->where('user_id', $owner->id)->findOrFail($id);
        $row->financialSnapshot();
        return $row;
    }

    /** Future boundary shape only. No receipt can be issued by D3.3. */
    public function consent(FinancialSnapshotV2 $snapshot, array $lockedScope, string $instructionSha256,
        string $fingerprint, DateTimeImmutable $at): never
    {
        $snapshot->assertBinding($lockedScope, $instructionSha256, $fingerprint, $at);
        $snapshot->assertExecutable();
    }

    /** No candidate can consume authorization, create an intent or enqueue work. */
    public function consume(FinancialSnapshotV2 $snapshot, array $lockedScope, string $instructionSha256,
        string $fingerprint, DateTimeImmutable $at): never
    {
        $snapshot->assertBinding($lockedScope, $instructionSha256, $fingerprint, $at);
        $snapshot->assertExecutable();
    }
}
