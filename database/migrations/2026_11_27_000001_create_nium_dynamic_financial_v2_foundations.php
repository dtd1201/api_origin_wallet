<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nium_dynamic_financial_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('provider_id')->constrained('integration_providers')->restrictOnDelete();
            $table->foreignId('provider_account_id')->constrained('user_provider_accounts')->restrictOnDelete();
            $table->foreignId('balance_id')->constrained('balances')->restrictOnDelete();
            $table->foreignId('beneficiary_id')->constrained('beneficiaries')->restrictOnDelete();
            $table->char('reference_sha256', 64);
            $table->char('fingerprint', 64);
            $table->string('schema_version', 64);
            $table->string('state', 30);
            $table->jsonb('snapshot'); // All money and rates are canonical decimal STRINGS.
            $table->timestampTz('financial_valid_until', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->unique(['user_id', 'reference_sha256'], 'nium_fin_v2_owner_reference_unique');
            $table->unique(['id', 'user_id', 'balance_id', 'beneficiary_id', 'fingerprint'], 'nium_fin_v2_bound_snapshot_unique');
        });
        Schema::create('nium_dynamic_financial_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('snapshot_id');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('balance_id')->constrained('balances')->restrictOnDelete();
            $table->foreignId('beneficiary_id')->constrained('beneficiaries')->restrictOnDelete();
            $table->char('financial_fingerprint', 64);
            $table->char('instruction_sha256', 64);
            $table->char('reference_sha256', 64);
            $table->char('request_fingerprint', 64);
            $table->jsonb('binding');
            $table->timestampTz('consented_at', 6);
            $table->unique('snapshot_id', 'nium_fin_v2_one_consent');
            $table->unique(['user_id', 'reference_sha256'], 'nium_fin_v2_consent_owner_reference');
            $table->foreign(['snapshot_id', 'user_id', 'balance_id', 'beneficiary_id', 'financial_fingerprint'], 'nium_fin_v2_consent_binding')
                ->references(['id', 'user_id', 'balance_id', 'beneficiary_id', 'fingerprint'])->on('nium_dynamic_financial_snapshots')->restrictOnDelete();
            $table->unique(['id', 'snapshot_id', 'user_id'], 'nium_fin_v2_bound_consent_unique');
        });
        Schema::create('nium_dynamic_financial_consumptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('snapshot_id')->unique('nium_fin_v2_single_consumption');
            $table->uuid('consent_id')->unique('nium_fin_v2_single_consent_consumption');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            // Future linkage uses the existing intent/reservation/ledger/outbox,
            // never an independent wallet subsystem. No D3.3 insert is allowed.
            $table->foreignUuid('intent_id')->nullable()->unique()->constrained('nium_dynamic_intents')->restrictOnDelete();
            $table->timestampTz('consumed_at', 6);
            $table->foreign(['consent_id', 'snapshot_id', 'user_id'], 'nium_fin_v2_consumption_binding')
                ->references(['id', 'snapshot_id', 'user_id'])->on('nium_dynamic_financial_consents')->restrictOnDelete();
        });
        if (DB::getDriverName() !== 'pgsql') return; // Store refuses other drivers.
        DB::unprepared(<<<'SQL'
ALTER TABLE nium_dynamic_financial_snapshots ADD CONSTRAINT nium_fin_v2_candidate_only
CHECK (state = 'CANDIDATE_ONLY' AND schema_version = 'nium-financial-snapshot-v2'
    AND fingerprint ~ '^[a-f0-9]{64}$' AND reference_sha256 ~ '^[a-f0-9]{64}$'
    AND jsonb_typeof(snapshot) = 'object'
    AND (snapshot->>'version') IS NOT DISTINCT FROM schema_version
    AND (snapshot->>'state') IS NOT DISTINCT FROM state
    AND (snapshot->>'dispatch') IS NOT DISTINCT FROM 'DENIED'
    AND (snapshot->>'fee_authority') IS NOT DISTINCT FROM 'UNVERIFIED'
    AND (snapshot#>>'{terms,scope,owner_id}') IS NOT DISTINCT FROM user_id::text
    AND (snapshot#>>'{terms,scope,provider_id}') IS NOT DISTINCT FROM provider_id::text
    AND (snapshot#>>'{terms,scope,provider_account_id}') IS NOT DISTINCT FROM provider_account_id::text
    AND (snapshot#>>'{terms,scope,balance_id}') IS NOT DISTINCT FROM balance_id::text
    AND (snapshot#>>'{terms,scope,beneficiary_id}') IS NOT DISTINCT FROM beneficiary_id::text
    AND (snapshot#>>'{terms,scope,source_currency}') IS NOT DISTINCT FROM 'USD');
CREATE FUNCTION nium_fin_v2_snapshot_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.financial_valid_until IS DISTINCT FROM (NEW.snapshot#>>'{terms,valid_until}')::timestamptz THEN
        RAISE EXCEPTION 'Dynamic financial validity projection changed';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM user_provider_accounts a, balances w, beneficiaries b
        WHERE a.id = NEW.provider_account_id AND w.id = NEW.balance_id AND b.id = NEW.beneficiary_id
        AND a.user_id = NEW.user_id AND w.user_id = NEW.user_id AND b.user_id = NEW.user_id
        AND a.provider_id = NEW.provider_id AND w.provider_id = NEW.provider_id AND b.provider_id = NEW.provider_id
        AND w.currency = 'USD' AND a.external_account_id = w.external_account_id
        AND a.external_customer_id = (NEW.snapshot#>>'{terms,scope,customer}')
        AND w.external_account_id = (NEW.snapshot#>>'{terms,scope,wallet}')
        AND b.external_beneficiary_id = (NEW.snapshot#>>'{terms,scope,receiving_account_id}')
        AND b.country_code = (NEW.snapshot#>>'{terms,scope,destination_country}')
        AND b.currency = (NEW.snapshot#>>'{terms,scope,destination_currency}')
        AND b.payout_method = (NEW.snapshot#>>'{terms,scope,payout_rail}')) THEN
        RAISE EXCEPTION 'Dynamic financial snapshot identity mismatch';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER nium_fin_v2_snapshot_insert BEFORE INSERT ON nium_dynamic_financial_snapshots
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_snapshot_insert();
CREATE FUNCTION nium_fin_v2_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Dynamic V2 financial records are immutable';
END;
$$;
CREATE FUNCTION nium_fin_v2_execution_unavailable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'D3.3 financial consent and consumption are unavailable';
END;
$$;
CREATE TRIGGER nium_fin_v2_snapshot_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_financial_snapshots
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable();
CREATE TRIGGER nium_fin_v2_consent_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_financial_consents
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable();
CREATE TRIGGER nium_fin_v2_consumption_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_financial_consumptions
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable();
CREATE TRIGGER nium_fin_v2_consent_blocked BEFORE INSERT ON nium_dynamic_financial_consents
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_execution_unavailable();
CREATE TRIGGER nium_fin_v2_consumption_blocked BEFORE INSERT ON nium_dynamic_financial_consumptions
FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_execution_unavailable();
SQL);
    }

    public function down(): void
    {
        // Retained snapshots/consent must never disappear through a routine rollback.
        throw new RuntimeException('D3.3 financial foundations are forward-only; obtain Technical Lead review for data removal.');
    }
};
