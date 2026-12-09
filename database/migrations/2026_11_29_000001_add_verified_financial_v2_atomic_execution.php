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
        // D3.3 receipts are Candidate-bound and permanently blocked. Preserve them.
        Schema::create('nium_dynamic_verified_authorities', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            foreach (['user_id' => 'users', 'provider_id' => 'integration_providers',
                'provider_account_id' => 'user_provider_accounts', 'balance_id' => 'balances',
                'beneficiary_id' => 'beneficiaries'] as $column => $table) {
                $t->foreignId($column)->constrained($table)->restrictOnDelete();
            }
            $t->char('fingerprint', 64);
            $t->char('request_fingerprint', 64);
            $t->char('quote_consumption_key', 64);
            $t->jsonb('document');
            $t->jsonb('request');
            $t->timestampTz('financial_valid_until', 6);
            $t->timestampTz('quote_expires_at', 6);
            $t->timestampTz('created_at', 6);
            $t->unique(['user_id', 'fingerprint'], 'nium_v2_authority_owner_digest');
            $t->unique(['id', 'user_id', 'fingerprint'], 'nium_v2_authority_binding');
        });
        Schema::create('nium_dynamic_verified_consents', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('authority_id')->unique('nium_v2_one_consent');
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->char('authority_fingerprint', 64);
            $t->char('reference_sha256', 64);
            $t->char('fingerprint', 64);
            $t->jsonb('binding');
            $t->timestampTz('consented_at', 6);
            $t->unique(['user_id', 'reference_sha256'], 'nium_v2_consent_owner_reference');
            $t->unique(['id', 'authority_id', 'user_id', 'authority_fingerprint', 'fingerprint'], 'nium_v2_consent_binding');
        });
        Schema::create('nium_dynamic_verified_revocations', function (Blueprint $t): void {
            $t->uuid('authority_id')->primary();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->timestampTz('revoked_at', 6);
        });
        Schema::create('nium_dynamic_verified_consumptions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('authority_id')->unique('nium_v2_single_authority_consumption');
            $t->uuid('consent_id')->unique('nium_v2_single_consent_consumption');
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->char('authority_fingerprint', 64);
            $t->char('consent_fingerprint', 64);
            $t->char('quote_consumption_key', 64)->unique('nium_v2_single_quote_consumption');
            $t->uuid('intent_id')->unique('nium_v2_consumption_intent');
            $t->uuid('reservation_id')->unique('nium_v2_consumption_reservation');
            $t->uuid('outbox_id')->unique('nium_v2_consumption_outbox');
            $t->timestampTz('consumed_at', 6);
        });
        Schema::table('nium_dynamic_intents', function (Blueprint $t): void {
            $t->unsignedSmallInteger('execution_contract_version')->default(1);
            foreach (['authority', 'consent', 'consumption', 'reservation', 'outbox'] as $link) {
                $t->uuid('financial_'.$link.'_id')->nullable()->unique('nium_v2_intent_'.$link);
            }
            $t->timestampTz('financial_valid_until', 6)->nullable();
        });
        if (DB::getDriverName() !== 'pgsql') return; // Admitting service refuses all other drivers.
        DB::unprepared(<<<'SQL'
ALTER TABLE nium_dynamic_verified_consents ADD CONSTRAINT nium_v2_consent_authority_fk
FOREIGN KEY (authority_id,user_id,authority_fingerprint)
REFERENCES nium_dynamic_verified_authorities(id,user_id,fingerprint) ON DELETE RESTRICT;
ALTER TABLE nium_dynamic_verified_revocations ADD CONSTRAINT nium_v2_revocation_authority_fk
FOREIGN KEY (authority_id) REFERENCES nium_dynamic_verified_authorities(id) ON DELETE RESTRICT;
ALTER TABLE nium_dynamic_verified_consumptions ADD CONSTRAINT nium_v2_consumption_consent_fk
FOREIGN KEY (consent_id,authority_id,user_id,authority_fingerprint,consent_fingerprint)
REFERENCES nium_dynamic_verified_consents(id,authority_id,user_id,authority_fingerprint,fingerprint) ON DELETE RESTRICT;
ALTER TABLE nium_dynamic_verified_consumptions ADD CONSTRAINT nium_v2_consumption_intent_fk
FOREIGN KEY (intent_id) REFERENCES nium_dynamic_intents(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_verified_consumptions ADD CONSTRAINT nium_v2_consumption_reservation_fk
FOREIGN KEY (reservation_id) REFERENCES nium_dynamic_reservations(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_verified_consumptions ADD CONSTRAINT nium_v2_consumption_outbox_fk
FOREIGN KEY (outbox_id) REFERENCES nium_dynamic_payout_outbox(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_authority_fk
FOREIGN KEY (financial_authority_id) REFERENCES nium_dynamic_verified_authorities(id);
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_consent_fk
FOREIGN KEY (financial_consent_id) REFERENCES nium_dynamic_verified_consents(id);
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_consumption_fk
FOREIGN KEY (financial_consumption_id) REFERENCES nium_dynamic_verified_consumptions(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_reservation_fk
FOREIGN KEY (financial_reservation_id) REFERENCES nium_dynamic_reservations(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_outbox_fk
FOREIGN KEY (financial_outbox_id) REFERENCES nium_dynamic_payout_outbox(id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE nium_dynamic_intents ADD CONSTRAINT nium_v2_intent_version CHECK (
 (execution_contract_version = 1 AND financial_authority_id IS NULL AND financial_consent_id IS NULL
  AND financial_consumption_id IS NULL AND financial_reservation_id IS NULL AND financial_outbox_id IS NULL
  AND financial_valid_until IS NULL
  AND (confirmed_terms->>'version') IS DISTINCT FROM 'nium-dynamic-execution-intent-v2')
 OR
 (execution_contract_version = 2 AND financial_authority_id IS NOT NULL AND financial_consent_id IS NOT NULL
  AND financial_consumption_id IS NOT NULL AND financial_reservation_id IS NOT NULL AND financial_outbox_id IS NOT NULL
  AND financial_valid_until IS NOT NULL AND financial_valid_until <= quote_expires_at AND source_currency = 'USD'
  AND destination_currency <> 'USD' AND consent_actor_id = user_id
  AND (confirmed_terms->>'version') IS NOT DISTINCT FROM 'nium-dynamic-execution-intent-v2'));
CREATE UNIQUE INDEX nium_v2_one_ledger_hold ON ledger_entries ((raw_data->>'intent_id'))
WHERE source_type = 'nium_dynamic_reservation' AND entry_type = 'hold' AND raw_data->>'execution_contract_version' = '2';

CREATE FUNCTION nium_v2_authority_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE d jsonb := NEW.document; s jsonb := d#>'{terms,scope}'; t jsonb := d->'terms';
BEGIN
 IF NOT COALESCE(NEW.fingerprint ~ '^[a-f0-9]{64}$' AND NEW.request_fingerprint ~ '^[a-f0-9]{64}$'
  AND NEW.quote_consumption_key ~ '^[a-f0-9]{64}$'
  AND d->>'version' = 'nium-verified-financial-authority-v2' AND d->>'authority' = 'VERIFIED'
  AND d->>'execution' = 'NOT_INTEGRATED' AND d->>'fx_requirement' = 'REQUIRED'
  AND d->>'fx_fee_treatment' = 'INCORPORATED_IN_QUOTED_RATE'
  AND d->>'request_sha256' = NEW.request_fingerprint
  AND s->>'owner_id' = NEW.user_id::text AND s->>'provider_id' = NEW.provider_id::text
  AND s->>'provider_account_id' = NEW.provider_account_id::text AND s->>'balance_id' = NEW.balance_id::text
  AND s->>'beneficiary_id' = NEW.beneficiary_id::text AND s->>'source_currency' = 'USD'
  AND s->>'destination_currency' <> 'USD' AND s->>'payout_rail' = 'LOCAL'
  AND NEW.request->'scope' = s AND NEW.request->>'instruction_sha256' = t->>'instruction_sha256'
  AND NEW.request->>'amount_mode' = t->>'amount_mode' AND NEW.request->>'input_amount' = t->>'input_amount'
  AND NEW.financial_valid_until = (t->>'valid_until')::timestamptz
  AND NEW.quote_expires_at = (t#>>'{fx,expires_at}')::timestamptz
  AND (d->>'issued_at')::timestamptz < NEW.financial_valid_until
  AND NEW.financial_valid_until <= NEW.quote_expires_at
  AND (t->>'origin_service_fee_usd')::numeric = 0 AND (t->>'origin_fx_markup')::numeric = 0
  AND jsonb_array_length(t->'fees') > 0 AND (t->>'principal')::numeric > 0
  AND (t->>'total_usd_debit')::numeric = (t->>'principal')::numeric +
      (SELECT sum((f->>'amount')::numeric) FROM jsonb_array_elements(t->'fees') f)
  AND (t->>'recipient_net')::numeric = (t->>'recipient_gross')::numeric
  AND (t->>'recipient_net')::numeric = (t->>'principal')::numeric * (t#>>'{fx,rate}')::numeric
  AND ((t->>'amount_mode' = 'SOURCE_AMOUNT' AND (t->>'input_amount')::numeric = (t->>'total_usd_debit')::numeric)
    OR (t->>'amount_mode' = 'DESTINATION_AMOUNT' AND (t->>'input_amount')::numeric = (t->>'recipient_net')::numeric)), false) THEN
  RAISE EXCEPTION 'Invalid verified V2 authority projection';
 END IF;
 IF NOT EXISTS (SELECT 1 FROM user_provider_accounts a, balances w, beneficiaries b
  WHERE a.id = NEW.provider_account_id AND w.id = NEW.balance_id AND b.id = NEW.beneficiary_id
  AND a.user_id = NEW.user_id AND w.user_id = NEW.user_id AND b.user_id = NEW.user_id
  AND a.provider_id = NEW.provider_id AND w.provider_id = NEW.provider_id AND b.provider_id = NEW.provider_id
  AND w.currency = 'USD' AND a.external_account_id = w.external_account_id
  AND a.external_customer_id = s->>'customer' AND w.external_account_id = s->>'wallet'
  AND b.external_beneficiary_id = s->>'receiving_account_id' AND b.country_code = s->>'destination_country'
  AND b.currency = s->>'destination_currency' AND b.payout_method = s->>'payout_rail') THEN
  RAISE EXCEPTION 'Verified V2 authority identity mismatch';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_authority_insert BEFORE INSERT ON nium_dynamic_verified_authorities
FOR EACH ROW EXECUTE FUNCTION nium_v2_authority_insert();

CREATE FUNCTION nium_v2_consent_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE a nium_dynamic_verified_authorities%ROWTYPE; b jsonb := NEW.binding;
BEGIN
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id FOR UPDATE;
 IF NOT COALESCE(NEW.fingerprint ~ '^[a-f0-9]{64}$' AND NEW.reference_sha256 ~ '^[a-f0-9]{64}$'
  AND b->>'version' = 'nium-durable-financial-consent-v2' AND b->>'authority_id' = a.id::text
  AND b->>'actor' = NEW.user_id::text AND NEW.user_id = a.user_id
  AND b->>'authority_fingerprint' = a.fingerprint AND NEW.authority_fingerprint = a.fingerprint
  AND b->>'reference_sha256' = NEW.reference_sha256 AND b->'financial_authority' = a.document
  AND (b->>'consented_at')::timestamptz = NEW.consented_at
  AND NEW.consented_at >= (a.document->>'issued_at')::timestamptz
  AND NEW.consented_at < a.financial_valid_until, false)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = a.id) THEN
  RAISE EXCEPTION 'Invalid or revoked verified V2 consent';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_consent_insert BEFORE INSERT ON nium_dynamic_verified_consents
FOR EACH ROW EXECUTE FUNCTION nium_v2_consent_insert();

CREATE FUNCTION nium_v2_consumption_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 PERFORM 1 FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id FOR UPDATE;
 IF EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = NEW.authority_id) THEN
  RAISE EXCEPTION 'Revoked V2 authority cannot be consumed';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_consumption_insert BEFORE INSERT ON nium_dynamic_verified_consumptions
FOR EACH ROW EXECUTE FUNCTION nium_v2_consumption_insert();

-- All graph checks run at commit: circular immutable links can be inserted without UPDATE.
CREATE FUNCTION nium_v2_graph_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE intent_key text; row_data jsonb := to_jsonb(NEW); i nium_dynamic_intents%ROWTYPE;
 a nium_dynamic_verified_authorities%ROWTYPE; c nium_dynamic_verified_consents%ROWTYPE;
 x nium_dynamic_verified_consumptions%ROWTYPE; r nium_dynamic_reservations%ROWTYPE;
 o nium_dynamic_payout_outbox%ROWTYPE; h ledger_entries%ROWTYPE; d jsonb;
BEGIN
 IF TG_TABLE_NAME = 'nium_dynamic_intents' THEN intent_key := NEW.id::text;
 ELSIF TG_TABLE_NAME = 'ledger_entries' THEN
  IF NEW.source_type <> 'nium_dynamic_reservation' THEN RETURN NULL; END IF;
  intent_key := NEW.raw_data->>'intent_id';
 ELSE intent_key := NEW.intent_id::text; END IF;
 SELECT * INTO i FROM nium_dynamic_intents WHERE id::text = intent_key;
 IF i.id IS NULL THEN
  IF TG_TABLE_NAME = 'nium_dynamic_verified_consumptions'
    OR (TG_TABLE_NAME = 'ledger_entries' AND row_data#>>'{raw_data,execution_contract_version}' = '2') THEN
   RAISE EXCEPTION 'Orphan V2 financial graph';
  END IF;
  RETURN NULL;
 END IF;
 IF i.execution_contract_version <> 2 THEN
  IF TG_TABLE_NAME = 'nium_dynamic_verified_consumptions'
    OR (TG_TABLE_NAME = 'ledger_entries' AND row_data#>>'{raw_data,execution_contract_version}' = '2') THEN
   RAISE EXCEPTION 'V2 financial graph requires V2 intent';
  END IF;
  RETURN NULL;
 END IF;
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = i.financial_authority_id;
 SELECT * INTO STRICT c FROM nium_dynamic_verified_consents WHERE id = i.financial_consent_id;
 SELECT * INTO STRICT x FROM nium_dynamic_verified_consumptions WHERE id = i.financial_consumption_id;
 SELECT * INTO STRICT r FROM nium_dynamic_reservations WHERE id = i.financial_reservation_id;
 SELECT * INTO STRICT o FROM nium_dynamic_payout_outbox WHERE id = i.financial_outbox_id;
 SELECT * INTO STRICT h FROM ledger_entries WHERE id = r.hold_entry_id;
 d := i.confirmed_terms::jsonb;
 IF NOT COALESCE(x.authority_id = a.id AND x.consent_id = c.id AND c.authority_id = a.id
  AND x.user_id = i.user_id AND c.user_id = i.user_id AND a.user_id = i.user_id
  AND a.provider_id = i.provider_id AND a.provider_account_id = i.provider_account_id
  AND a.balance_id = i.balance_id AND a.beneficiary_id = i.beneficiary_id
  AND x.authority_fingerprint = a.fingerprint AND c.authority_fingerprint = a.fingerprint
  AND x.consent_fingerprint = c.fingerprint AND x.quote_consumption_key = a.quote_consumption_key
  AND x.quote_consumption_key = i.quote_consumption_key AND x.intent_id = i.id
  AND x.reservation_id = r.id AND x.outbox_id = o.id AND r.intent_id = i.id AND o.intent_id = i.id
  AND o.reservation_id = r.id AND o.terms_fingerprint = i.terms_fingerprint
  AND i.consent_binding = c.binding AND i.consented_at = c.consented_at AND i.consent_actor_id = i.user_id
  AND i.reference_sha256 = c.reference_sha256
  AND i.customer = a.document#>>'{terms,scope,customer}' AND i.source_wallet = a.document#>>'{terms,scope,wallet}'
  AND i.destination_currency = a.document#>>'{terms,scope,destination_currency}'
  AND i.amount_mode = a.document#>>'{terms,amount_mode}' AND i.quote_id = a.document#>>'{terms,fx,quote_id}'
  AND i.financial_valid_until = a.financial_valid_until AND i.quote_expires_at = a.quote_expires_at
  AND i.total_debit = (a.document#>>'{terms,total_usd_debit}')::numeric
  AND d->>'version' = 'nium-dynamic-execution-intent-v2' AND d->>'execution' = 'HELD_NON_DISPATCHABLE'
  AND d->>'authority_id' = a.id::text AND d->>'consent_id' = c.id::text AND d->>'consumption_id' = x.id::text
  AND d->>'authority_fingerprint' = a.fingerprint AND d->'financial_authority' = a.document
  AND d#>'{provider_instruction,financial}' = a.document#>'{terms,provider_instruction}'
  AND d#>'{provider_instruction,remittance}' = a.request->'remittance'
  AND d#>>'{provider_instruction,quote_id}' = i.quote_id
  AND x.consumed_at >= c.consented_at AND x.consumed_at < a.financial_valid_until
  AND clock_timestamp() < a.financial_valid_until AND clock_timestamp() < a.quote_expires_at
  AND r.balance_id = i.balance_id AND r.currency = 'USD' AND r.amount = i.total_debit AND r.state = 'held'
  AND r.release_entry_id IS NULL AND r.debit_entry_id IS NULL
  AND o.state = 'held' AND NOT o.dispatchable AND o.attempts = 0
  AND h.user_id = i.user_id AND h.provider_id = i.provider_id AND h.balance_id = i.balance_id
  AND h.currency = 'USD' AND h.entry_type = 'hold' AND h.status = 'posted' AND h.amount = -i.total_debit
  AND h.source_type = 'nium_dynamic_reservation' AND h.source_id = r.id::text
  AND h.reference = 'dynamic:' || r.id::text || ':hold'
  AND h.raw_data->>'intent_id' = i.id::text AND h.raw_data->>'terms_fingerprint' = i.terms_fingerprint
  AND h.raw_data->>'execution_contract_version' = '2', false)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = a.id)
  OR (SELECT count(*) FROM ledger_entries WHERE source_type = 'nium_dynamic_reservation'
      AND raw_data->>'intent_id' = i.id::text) <> 1 THEN
  RAISE EXCEPTION 'Incomplete or inconsistent V2 financial graph';
 END IF;
 RETURN NULL;
END;
$$;
CREATE CONSTRAINT TRIGGER nium_v2_intent_graph AFTER INSERT ON nium_dynamic_intents
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_graph_check();
CREATE CONSTRAINT TRIGGER nium_v2_consumption_graph AFTER INSERT ON nium_dynamic_verified_consumptions
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_graph_check();
CREATE CONSTRAINT TRIGGER nium_v2_reservation_graph AFTER INSERT ON nium_dynamic_reservations
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_graph_check();
CREATE CONSTRAINT TRIGGER nium_v2_outbox_graph AFTER INSERT ON nium_dynamic_payout_outbox
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_graph_check();
CREATE CONSTRAINT TRIGGER nium_v2_hold_graph AFTER INSERT ON ledger_entries
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.source_type = 'nium_dynamic_reservation')
EXECUTE FUNCTION nium_v2_graph_check();

CREATE FUNCTION nium_v2_execution_fence() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE old_row jsonb := '{}'::jsonb; new_row jsonb := '{}'::jsonb; old_key text; new_key text; v integer;
BEGIN
 IF TG_OP <> 'INSERT' THEN old_row := to_jsonb(OLD); END IF;
 IF TG_OP <> 'DELETE' THEN new_row := to_jsonb(NEW); END IF;
 IF TG_TABLE_NAME = 'ledger_entries' THEN
  IF old_row->>'source_type' IS DISTINCT FROM 'nium_dynamic_reservation'
   AND new_row->>'source_type' IS DISTINCT FROM 'nium_dynamic_reservation' THEN
   IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
   RETURN NEW;
  END IF;
  old_key := old_row#>>'{raw_data,intent_id}'; new_key := new_row#>>'{raw_data,intent_id}';
 ELSE old_key := old_row->>'intent_id'; new_key := new_row->>'intent_id'; END IF;
 SELECT max(execution_contract_version) INTO v FROM nium_dynamic_intents WHERE id::text IN (old_key,new_key);
 IF TG_TABLE_NAME = 'ledger_entries' AND v IS DISTINCT FROM 2
  AND (old_row#>>'{raw_data,execution_contract_version}' = '2' OR new_row#>>'{raw_data,execution_contract_version}' = '2') THEN
  RAISE EXCEPTION 'Orphan V2 HOLD is forbidden';
 END IF;
 IF v = 2 THEN
  IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'D4.4 V2 financial execution remains held and immutable'; END IF;
  IF TG_TABLE_NAME = 'nium_dynamic_payout_outbox' THEN
   IF NEW.state <> 'held' OR NEW.dispatchable OR NEW.attempts <> 0 OR NEW.claim_token IS NOT NULL
    OR NEW.claimed_at IS NOT NULL OR NEW.submission_started_at IS NOT NULL OR NEW.provider_reference IS NOT NULL
    OR NEW.operation_key IS NOT NULL OR NEW.request_json IS NOT NULL OR NEW.request_sha256 IS NOT NULL
    OR NEW.provider_status IS NOT NULL OR NEW.cancelled_at IS NOT NULL OR NEW.exception_code IS NOT NULL
    OR NEW.reconciliation_attempts <> 0 OR NEW.reconciliation_token IS NOT NULL
    OR NEW.reconciliation_claimed_at IS NOT NULL OR NEW.next_reconciliation_at IS NOT NULL
    OR NEW.reconciled_at IS NOT NULL OR NEW.financial_evidence IS NOT NULL
    OR NEW.financial_state <> 'pending' OR NEW.financial_risk_state <> 'PROVIDER_ACCOUNTING_UNVERIFIED' THEN
    RAISE EXCEPTION 'D4.4 V2 outbox cannot dispatch or reconcile';
   END IF;
  ELSIF TG_TABLE_NAME = 'nium_dynamic_reservations' THEN
   IF NEW.state <> 'held' OR NEW.release_entry_id IS NOT NULL OR NEW.debit_entry_id IS NOT NULL
    OR NEW.released_at IS NOT NULL OR NEW.released_by IS NOT NULL THEN
    RAISE EXCEPTION 'D4.4 V2 reservation cannot settle or release';
   END IF;
  ELSIF NEW.entry_type <> 'hold' THEN RAISE EXCEPTION 'D4.4 V2 ledger only permits HOLD'; END IF;
 END IF;
 IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_outbox_fence BEFORE INSERT OR UPDATE OR DELETE ON nium_dynamic_payout_outbox
FOR EACH ROW EXECUTE FUNCTION nium_v2_execution_fence();
CREATE TRIGGER nium_v2_reservation_fence BEFORE INSERT OR UPDATE OR DELETE ON nium_dynamic_reservations
FOR EACH ROW EXECUTE FUNCTION nium_v2_execution_fence();
CREATE TRIGGER nium_v2_ledger_fence BEFORE INSERT OR UPDATE OR DELETE ON ledger_entries
FOR EACH ROW EXECUTE FUNCTION nium_v2_execution_fence();

CREATE FUNCTION nium_v2_revocation_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 PERFORM 1 FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id FOR UPDATE;
 IF NOT EXISTS (SELECT 1 FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id AND user_id = NEW.user_id)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_consumptions WHERE authority_id = NEW.authority_id) THEN
  RAISE EXCEPTION 'V2 authority cannot be revoked for another owner or after consumption';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_revocation_insert BEFORE INSERT ON nium_dynamic_verified_revocations
FOR EACH ROW EXECUTE FUNCTION nium_v2_revocation_insert();
SQL);
        foreach (['authorities', 'consents', 'consumptions', 'revocations'] as $suffix) {
            DB::unprepared("CREATE TRIGGER nium_v2_{$suffix}_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_verified_{$suffix}
                FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable()");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('D4.4 verified financial history is forward-only; removal requires Technical Lead review.');
    }
};
