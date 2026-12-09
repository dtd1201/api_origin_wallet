<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** No backfill/reinterpretation. Existing authorities without provenance remain CONTROLLED. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        DB::unprepared(<<<'SQL'
CREATE TABLE nium_dynamic_admission_modes (
 id bigserial PRIMARY KEY, mode text NOT NULL CHECK (mode IN ('DISABLED','CONTROLLED','GENERAL')),
 operator_reference text NOT NULL CHECK (operator_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TRIGGER nium_admission_modes_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_admission_modes
 FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TABLE nium_dynamic_admission_control (
 id integer PRIMARY KEY CHECK (id = 1), revision bigint NOT NULL REFERENCES nium_dynamic_admission_modes(id)
);
WITH initial AS (INSERT INTO nium_dynamic_admission_modes(mode,operator_reference)
 VALUES ('DISABLED','D52D-FAIL-CLOSED') RETURNING id)
INSERT INTO nium_dynamic_admission_control SELECT 1,id FROM initial;
CREATE FUNCTION nium_admission_control_update() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_OP <> 'UPDATE' THEN RAISE EXCEPTION 'Admission control cannot be deleted'; END IF;
 IF NEW.id IS DISTINCT FROM OLD.id OR NEW.revision <= OLD.revision THEN
  RAISE EXCEPTION 'Admission revision must advance';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_admission_control_update BEFORE UPDATE OR DELETE ON nium_dynamic_admission_control
 FOR EACH ROW EXECUTE FUNCTION nium_admission_control_update();
CREATE FUNCTION nium_admission_no_truncate() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'Admission audit/control cannot be truncated'; END $$;
CREATE TRIGGER nium_admission_modes_no_truncate BEFORE TRUNCATE ON nium_dynamic_admission_modes
 EXECUTE FUNCTION nium_admission_no_truncate();
CREATE TRIGGER nium_admission_control_no_truncate BEFORE TRUNCATE ON nium_dynamic_admission_control
 EXECUTE FUNCTION nium_admission_no_truncate();

-- Shared row lock survives until root commit; the global transition takes only this
-- row FOR UPDATE and never takes users locks. Concurrent customers share the lock.
CREATE FUNCTION nium_admission_assert(expected_mode text, expected_revision bigint DEFAULT NULL)
 RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE rev bigint; actual_mode text;
BEGIN
 IF expected_mode NOT IN ('CONTROLLED','GENERAL') OR expected_mode IS NULL THEN
  RAISE EXCEPTION 'Admission mode denied';
 END IF;
 SELECT revision INTO STRICT rev FROM nium_dynamic_admission_control WHERE id = 1 FOR SHARE;
 SELECT mode INTO STRICT actual_mode FROM nium_dynamic_admission_modes WHERE id = rev;
 IF actual_mode <> expected_mode OR (expected_revision IS NOT NULL AND rev <> expected_revision) THEN
  RAISE EXCEPTION 'Admission disabled, changed or stale';
 END IF;
 RETURN rev;
END $$;
CREATE TABLE nium_dynamic_admission_provenance (
 authority_id uuid PRIMARY KEY REFERENCES nium_dynamic_verified_authorities(id),
 mode text NOT NULL CHECK (mode IN ('CONTROLLED','GENERAL')),
 revision bigint NOT NULL REFERENCES nium_dynamic_admission_modes(id),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE nium_dynamic_general_consumptions (
 authority_id uuid PRIMARY KEY REFERENCES nium_dynamic_admission_provenance(authority_id),
 intent_id uuid NOT NULL UNIQUE REFERENCES nium_dynamic_intents(id),
 outbox_id uuid NOT NULL UNIQUE REFERENCES nium_dynamic_payout_outbox(id),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TRIGGER nium_admission_provenance_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_admission_provenance
 FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TRIGGER nium_general_consumption_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_general_consumptions
 FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TRIGGER nium_admission_provenance_no_truncate BEFORE TRUNCATE ON nium_dynamic_admission_provenance
 EXECUTE FUNCTION nium_admission_no_truncate();
CREATE TRIGGER nium_general_consumption_no_truncate BEFORE TRUNCATE ON nium_dynamic_general_consumptions
 EXECUTE FUNCTION nium_admission_no_truncate();

-- Provenance can only be recorded in the authority INSERT trigger, in the same
-- transaction. An old CONTROLLED authority cannot acquire GENERAL provenance later.
CREATE FUNCTION nium_admission_provenance_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE a nium_dynamic_verified_authorities;
BEGIN
 IF pg_trigger_depth() <> 2 THEN RAISE EXCEPTION 'Admission provenance is server captured'; END IF;
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id;
 PERFORM 1 FROM users WHERE id = a.user_id FOR UPDATE;
 PERFORM nium_admission_assert(NEW.mode,NEW.revision);
 IF a.document#>>'{terms,scope,environment}' IS DISTINCT FROM 'production'
  OR a.financial_valid_until <= clock_timestamp() OR a.quote_expires_at <= clock_timestamp() THEN
  RAISE EXCEPTION 'Admission authority invalid';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_admission_provenance_insert BEFORE INSERT ON nium_dynamic_admission_provenance
 FOR EACH ROW EXECUTE FUNCTION nium_admission_provenance_insert();
CREATE FUNCTION nium_admission_authority_capture() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE rev bigint; admitted_mode text;
BEGIN
 IF NEW.document#>>'{terms,scope,environment}' = 'production' THEN
  PERFORM 1 FROM users WHERE id = NEW.user_id FOR UPDATE;
  SELECT revision INTO STRICT rev FROM nium_dynamic_admission_control WHERE id = 1 FOR SHARE;
  SELECT mode INTO STRICT admitted_mode FROM nium_dynamic_admission_modes WHERE id = rev;
  PERFORM nium_admission_assert(admitted_mode,rev);
  INSERT INTO nium_dynamic_admission_provenance(authority_id,mode,revision) VALUES (NEW.id,admitted_mode,rev);
 END IF;
 RETURN NULL;
END $$;
CREATE TRIGGER nium_admission_authority_capture AFTER INSERT ON nium_dynamic_verified_authorities
 FOR EACH ROW EXECUTE FUNCTION nium_admission_authority_capture();

-- New consent is admission work; receipt retrieval and recovery never insert it.
CREATE FUNCTION nium_admission_consent_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE a nium_dynamic_verified_authorities; p nium_dynamic_admission_provenance;
BEGIN
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id;
 IF a.document#>>'{terms,scope,environment}' = 'production' THEN
  PERFORM 1 FROM users WHERE id = a.user_id FOR UPDATE;
  SELECT * INTO p FROM nium_dynamic_admission_provenance WHERE authority_id = a.id;
  IF FOUND AND p.mode = 'GENERAL' THEN PERFORM nium_admission_assert('GENERAL',p.revision);
  ELSE PERFORM nium_admission_assert('CONTROLLED'); END IF;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_admission_consent_insert BEFORE INSERT ON nium_dynamic_verified_consents
 FOR EACH ROW EXECUTE FUNCTION nium_admission_consent_insert();
CREATE FUNCTION nium_admission_controlled_grant() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 PERFORM 1 FROM users WHERE id = NEW.user_id FOR UPDATE;
 PERFORM nium_admission_assert('CONTROLLED');
 RETURN NEW;
END $$;
CREATE TRIGGER nium_admission_controlled_grant BEFORE INSERT ON nium_dynamic_live_grants
 FOR EACH ROW EXECUTE FUNCTION nium_admission_controlled_grant();

CREATE FUNCTION nium_general_consumption_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p nium_dynamic_admission_provenance; i nium_dynamic_intents; o nium_dynamic_payout_outbox;
BEGIN
 SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = NEW.intent_id;
 PERFORM 1 FROM users WHERE id = i.user_id FOR UPDATE;
 SELECT * INTO STRICT p FROM nium_dynamic_admission_provenance WHERE authority_id = NEW.authority_id;
 IF p.mode <> 'GENERAL' THEN RAISE EXCEPTION 'General provenance required'; END IF;
 PERFORM nium_admission_assert('GENERAL',p.revision);
 SELECT * INTO STRICT o FROM nium_dynamic_payout_outbox WHERE id = NEW.outbox_id;
 IF NOT COALESCE(i.execution_contract_version = 2 AND i.financial_authority_id = p.authority_id
  AND i.financial_outbox_id = o.id AND o.intent_id = i.id AND o.attempts = 0
  AND i.confirmed_terms#>>'{financial_authority,terms,scope,environment}' = 'production'
  AND i.financial_valid_until > clock_timestamp() AND i.quote_expires_at > clock_timestamp(),false)
  OR EXISTS (SELECT 1 FROM nium_dynamic_live_consumptions WHERE intent_id = i.id) THEN
  RAISE EXCEPTION 'General admission graph mismatch';
 END IF;
 -- The existing deferred financial graph still verifies exact authority/consent,
 -- consumption, reservation, ledger HOLD and outbox links, amounts and uniqueness.
 PERFORM nium_v2_assert_graph(i.id,false);
 RETURN NEW;
END $$;
CREATE TRIGGER nium_general_consumption_insert BEFORE INSERT ON nium_dynamic_general_consumptions
 FOR EACH ROW EXECUTE FUNCTION nium_general_consumption_insert();

-- Retain the complete original controlled-grant checks, adding the shared mode
-- ceiling. Old CONTROLLED records remain unchanged and never become GENERAL.
CREATE FUNCTION nium_controlled_assert_active(gid uuid) RETURNS void LANGUAGE plpgsql AS $$
DECLARE g nium_dynamic_live_grants;
BEGIN
 SELECT * INTO STRICT g FROM nium_dynamic_live_grants WHERE id = gid;
 PERFORM 1 FROM users WHERE id = g.user_id FOR UPDATE;
 IF g.expires_at <= clock_timestamp() OR EXISTS (SELECT 1 FROM nium_dynamic_live_disables WHERE grant_id = gid) THEN
  RAISE EXCEPTION 'Live admission disabled or expired';
 END IF;
END $$;
CREATE OR REPLACE FUNCTION nium_live_assert_active(gid uuid) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
 PERFORM nium_controlled_assert_active(gid);
 PERFORM nium_admission_assert('CONTROLLED');
END $$;
CREATE FUNCTION nium_admission_controlled_consumption() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF EXISTS (SELECT 1 FROM nium_dynamic_admission_provenance
   WHERE authority_id = (SELECT authority_id FROM nium_dynamic_live_authorizations WHERE grant_id = NEW.grant_id)
    AND mode <> 'CONTROLLED')
  OR EXISTS (SELECT 1 FROM nium_dynamic_general_consumptions WHERE intent_id = NEW.intent_id) THEN
  RAISE EXCEPTION 'Controlled admission provenance mismatch';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_admission_controlled_consumption BEFORE INSERT ON nium_dynamic_live_consumptions
 FOR EACH ROW EXECUTE FUNCTION nium_admission_controlled_consumption();

CREATE OR REPLACE FUNCTION nium_live_graph_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p nium_dynamic_admission_provenance;
BEGIN
 IF NEW.execution_contract_version = 2 AND NEW.confirmed_terms#>>'{financial_authority,terms,scope,environment}' = 'production' THEN
  SELECT * INTO p FROM nium_dynamic_admission_provenance WHERE authority_id = NEW.financial_authority_id;
  IF FOUND AND p.mode = 'GENERAL' THEN
   PERFORM nium_admission_assert('GENERAL',p.revision);
   IF NOT EXISTS (SELECT 1 FROM nium_dynamic_general_consumptions
    WHERE authority_id = p.authority_id AND intent_id = NEW.id AND outbox_id = NEW.financial_outbox_id)
    OR EXISTS (SELECT 1 FROM nium_dynamic_live_consumptions WHERE intent_id = NEW.id) THEN
    RAISE EXCEPTION 'Production graph requires exact General admission';
   END IF;
  ELSE
   PERFORM nium_admission_assert('CONTROLLED');
   IF NOT EXISTS (SELECT 1 FROM nium_dynamic_live_consumptions WHERE intent_id = NEW.id AND outbox_id = NEW.financial_outbox_id)
    OR EXISTS (SELECT 1 FROM nium_dynamic_general_consumptions WHERE intent_id = NEW.id) THEN
    RAISE EXCEPTION 'Production graph requires controlled consumption';
   END IF;
  END IF;
 END IF;
 RETURN NULL;
END $$;
CREATE OR REPLACE FUNCTION nium_live_wire_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE i nium_dynamic_intents; gid uuid; p nium_dynamic_admission_provenance;
BEGIN
 IF OLD.attempts = 0 AND NEW.attempts = 1 THEN
  SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = NEW.intent_id;
  IF i.confirmed_terms#>>'{financial_authority,terms,scope,environment}' = 'production'
   OR i.confirmed_terms#>>'{context,corridor,environment}' = 'production' THEN
   IF i.execution_contract_version IS DISTINCT FROM 2 THEN RAISE EXCEPTION 'Historical Production dispatch denied'; END IF;
   PERFORM 1 FROM users WHERE id = i.user_id FOR UPDATE;
   SELECT * INTO p FROM nium_dynamic_admission_provenance WHERE authority_id = i.financial_authority_id;
   IF FOUND AND p.mode = 'GENERAL' THEN
    PERFORM nium_admission_assert('GENERAL',p.revision);
    IF NOT EXISTS (SELECT 1 FROM nium_dynamic_general_consumptions c WHERE c.authority_id = p.authority_id
      AND c.intent_id = i.id AND c.outbox_id = NEW.id) THEN RAISE EXCEPTION 'General wire provenance mismatch'; END IF;
   ELSE
    SELECT c.grant_id INTO STRICT gid FROM nium_dynamic_live_consumptions c
     JOIN nium_dynamic_live_authorizations a ON a.grant_id = c.grant_id
     WHERE c.intent_id = i.id AND c.outbox_id = NEW.id AND a.authority_id = i.financial_authority_id;
    PERFORM nium_live_assert_active(gid);
   END IF;
   IF i.financial_valid_until <= clock_timestamp() OR i.quote_expires_at <= clock_timestamp() THEN
    RAISE EXCEPTION 'Live wire financial authority expired';
   END IF;
  END IF;
 END IF;
 RETURN NEW;
END $$;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('General admission is forward-only; disable admission and preserve recovery and audit.');
    }
};
