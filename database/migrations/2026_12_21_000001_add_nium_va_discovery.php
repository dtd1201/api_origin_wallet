<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nium_virtual_accounts', function (Blueprint $table): void {
            $table->string('provenance', 50)->default('origin_assignment');
            $table->text('discovery_scope')->nullable();
            $table->text('discovery_item')->nullable();
            $table->char('discovery_digest', 64)->nullable();
            $table->timestamp('discovered_at')->nullable();
            $table->timestamp('last_discovered_at')->nullable();
            $table->index('provider_payment_id', 'nium_va_discovery_payment_lookup');
        });
        Schema::create('nium_va_discovery_runs', function (Blueprint $table): void {
            $table->foreignId('user_provider_account_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('attempted_at')->index();
        });
        if (DB::getDriverName() === 'pgsql') {
            // Protect discovered IDs even against non-participating legacy/raw writers.
            // Existing Origin/Origin collisions remain quarantined by existing reconciliation.
            DB::unprepared(<<<'SQL'
ALTER TABLE nium_virtual_accounts ADD CONSTRAINT nium_va_discovery_provenance_check CHECK (
    provenance IN ('origin_assignment', 'authenticated_provider_discovery') AND
    (provenance <> 'authenticated_provider_discovery' OR
     (provider_payment_id IS NOT NULL AND discovery_scope IS NOT NULL AND discovery_item IS NOT NULL AND
      discovery_digest IS NOT NULL AND discovered_at IS NOT NULL AND last_discovered_at IS NOT NULL))
);
CREATE FUNCTION nium_va_discovery_ownership_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.provenance = 'authenticated_provider_discovery' AND
       (NEW.provenance IS DISTINCT FROM OLD.provenance OR
        NEW.id IS DISTINCT FROM OLD.id OR
        NEW.user_provider_account_id IS DISTINCT FROM OLD.user_provider_account_id OR
        NEW.provider_payment_id IS DISTINCT FROM OLD.provider_payment_id OR
        NEW.virtual_account_reference IS DISTINCT FROM OLD.virtual_account_reference OR
        NEW.currency IS DISTINCT FROM OLD.currency OR
        NEW.discovery_scope IS DISTINCT FROM OLD.discovery_scope) THEN
        RAISE EXCEPTION 'Discovered VA ownership is immutable';
    END IF;
    IF NEW.provider_payment_id IS NOT NULL THEN
        IF current_setting('transaction_isolation') <> 'read committed' THEN
            RAISE EXCEPTION 'VA Payment ID writes require PostgreSQL READ COMMITTED';
        END IF;
        PERFORM pg_advisory_xact_lock(('x' || substr(encode(sha256(convert_to('nium-va-collision:' || NEW.provider_payment_id, 'UTF8')), 'hex'), 1, 15))::bit(60)::bigint);
        IF EXISTS (SELECT 1 FROM nium_virtual_accounts v
            WHERE v.provider_payment_id = NEW.provider_payment_id AND v.id IS DISTINCT FROM NEW.id
            AND (NEW.provenance = 'authenticated_provider_discovery' OR v.provenance = 'authenticated_provider_discovery')) THEN
            RAISE EXCEPTION 'Discovered VA Payment ID ownership collision';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER nium_va_discovery_ownership BEFORE INSERT OR UPDATE ON nium_virtual_accounts
FOR EACH ROW EXECUTE FUNCTION nium_va_discovery_ownership_guard();
SQL);
        }
    }

    public function down(): void
    {
        // Imported ownership must not silently lose its provenance on rollback.
        throw new RuntimeException('VA discovery rollback requires an explicit data-preservation plan.');
    }
};
