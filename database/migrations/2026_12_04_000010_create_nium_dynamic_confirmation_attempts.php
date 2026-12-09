<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return; // As with the existing V2 guards, executable paths require PostgreSQL.
        DB::unprepared(<<<'SQL'
CREATE TABLE nium_dynamic_confirmation_attempts (
 id uuid PRIMARY KEY,
 user_id bigint NOT NULL REFERENCES users(id),
 client_reference text NOT NULL CHECK (client_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'),
 reference_sha256 char(64) NOT NULL,
 authority_id uuid NOT NULL REFERENCES nium_dynamic_verified_authorities(id),
 authority_fingerprint char(64) NOT NULL,
 review_fingerprint char(64) NOT NULL,
 confirmation_request_sha256 char(64) NOT NULL,
 canonical_request text NOT NULL,
 outcome text NOT NULL CHECK (outcome IN ('PENDING','COMMITTED','DEFINITIVELY_REJECTED')),
 intent_id uuid UNIQUE REFERENCES nium_dynamic_intents(id) DEFERRABLE INITIALLY DEFERRED,
 reason_code text NOT NULL CHECK (reason_code IN ('dynamic_confirmation_pending','dynamic_confirmation_committed',
   'dynamic_financial_terms_changed','dynamic_confirmation_evidence_expired','dynamic_quote_expired',
   'dynamic_financial_authority_revoked','dynamic_insufficient_available_funds','dynamic_confirmation_operator_closed')),
 operator_reference text,
 approval_reference text,
 created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 UNIQUE(user_id,reference_sha256),
 CHECK (reference_sha256 = encode(sha256(convert_to(client_reference,'UTF8')),'hex')),
 CHECK (confirmation_request_sha256 = encode(sha256(convert_to(canonical_request,'UTF8')),'hex')),
 CHECK ((outcome = 'COMMITTED') = (intent_id IS NOT NULL)),
 CHECK ((reason_code = 'dynamic_confirmation_operator_closed') = (operator_reference IS NOT NULL)),
 CHECK ((outcome = 'PENDING') = (reason_code = 'dynamic_confirmation_pending')),
 CHECK ((outcome = 'COMMITTED') = (reason_code = 'dynamic_confirmation_committed')),
 CHECK ((operator_reference IS NULL) = (approval_reference IS NULL)),
 CHECK (operator_reference IS NULL OR (operator_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'
   AND approval_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'))
);
CREATE INDEX nium_confirmation_authority ON nium_dynamic_confirmation_attempts(authority_id);

-- Conservative full-graph absence test. Any obligation, wire marker or orphan is uncertainty.
-- It never changes books or infers absence from the customer transfer projection.
CREATE FUNCTION nium_confirmation_has_obligation(owner_key bigint, authority_key uuid, reference_key text)
RETURNS boolean LANGUAGE sql STABLE AS $$
 SELECT
 EXISTS (SELECT 1 FROM nium_dynamic_intents i WHERE i.financial_authority_id = authority_key
   OR (i.user_id = owner_key AND i.reference_sha256 = reference_key)
   OR i.quote_consumption_key = (SELECT quote_consumption_key FROM nium_dynamic_verified_authorities WHERE id = authority_key))
 OR EXISTS (SELECT 1 FROM nium_dynamic_verified_consumptions x WHERE x.authority_id = authority_key
   OR x.quote_consumption_key = (SELECT quote_consumption_key FROM nium_dynamic_verified_authorities WHERE id = authority_key)
   OR x.consent_id IN (SELECT id FROM nium_dynamic_verified_consents WHERE authority_id = authority_key
      OR (user_id = owner_key AND reference_sha256 = reference_key)))
 OR EXISTS (SELECT 1 FROM nium_dynamic_general_consumptions WHERE authority_id = authority_key)
 OR EXISTS (SELECT 1 FROM nium_dynamic_live_consumptions x JOIN nium_dynamic_live_authorizations a USING(grant_id)
   WHERE a.authority_id = authority_key)
 OR EXISTS (SELECT 1 FROM nium_dynamic_reservations r LEFT JOIN nium_dynamic_intents i ON i.id = r.intent_id
   WHERE i.id IS NULL OR i.financial_authority_id = authority_key OR (i.user_id = owner_key AND i.reference_sha256 = reference_key))
 OR EXISTS (SELECT 1 FROM nium_dynamic_payout_outbox o LEFT JOIN nium_dynamic_intents i ON i.id = o.intent_id
   WHERE i.id IS NULL OR i.financial_authority_id = authority_key OR (i.user_id = owner_key AND i.reference_sha256 = reference_key))
 OR EXISTS (SELECT 1 FROM ledger_entries h LEFT JOIN nium_dynamic_intents i ON i.id::text = h.raw_data->>'intent_id'
   WHERE h.source_type = 'nium_dynamic_reservation' AND (i.financial_authority_id = authority_key
    OR (h.user_id = owner_key AND (i.id IS NULL OR i.reference_sha256 = reference_key))))
$$;

CREATE FUNCTION nium_confirmation_attempt_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE a nium_dynamic_verified_authorities%ROWTYPE; r jsonb; i nium_dynamic_intents%ROWTYPE;
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Confirmation attempts are permanent'; END IF;
 IF TG_OP = 'UPDATE' THEN
  IF OLD.outcome <> 'PENDING' OR NEW.outcome = 'PENDING'
    OR (to_jsonb(NEW) - ARRAY['outcome','intent_id','reason_code','operator_reference','approval_reference','recorded_at'])
      IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['outcome','intent_id','reason_code','operator_reference','approval_reference','recorded_at']) THEN
   RAISE EXCEPTION 'Confirmation identity and terminal outcomes are immutable';
  END IF;
 ELSIF NEW.outcome <> 'PENDING' THEN RAISE EXCEPTION 'Confirmation must begin pending'; END IF;
 -- Fresh statement snapshots after an owner-lock wait are required; never admit a stale isolation snapshot.
 IF current_setting('transaction_isolation') <> 'read committed' THEN
  RAISE EXCEPTION 'Dynamic confirmation writes require READ COMMITTED owner serialization';
 END IF;
 -- Same owner -> authority order as all application paths. No provider I/O.
 PERFORM 1 FROM users WHERE id = NEW.user_id FOR UPDATE;
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id FOR UPDATE;
 r := NEW.canonical_request::jsonb;
 IF NOT COALESCE(a.user_id = NEW.user_id AND a.fingerprint = NEW.authority_fingerprint
  AND r->>'contract_version' = 'nium-dynamic-confirmation-outcome-v1'
  AND r->>'authenticated_owner_id' = NEW.user_id::text
  AND (r#>>'{request,authority_id}')::uuid = NEW.authority_id
  AND r#>>'{request,authority_fingerprint}' = NEW.authority_fingerprint
  AND r#>>'{request,review_fingerprint}' = NEW.review_fingerprint
  AND r#>>'{request,client_reference}' = NEW.client_reference
  AND r#>>'{request,provider_account_id}' = a.provider_account_id::text
  AND r#>>'{request,balance_id}' = a.balance_id::text AND r#>>'{request,beneficiary_id}' = a.beneficiary_id::text
  AND r#>>'{request,destination_country}' = a.request#>>'{scope,destination_country}'
  AND r#>>'{request,destination_currency}' = a.request#>>'{scope,destination_currency}'
  AND r#>>'{request,payout_rail}' = a.request#>>'{scope,payout_rail}'
  AND r#>>'{request,amount_mode}' = a.request->>'amount_mode'
  AND jsonb_typeof(r#>'{request,entered_amount}') = 'string'
  AND (r#>>'{request,entered_amount}')::numeric = (a.request->>'input_amount')::numeric
  AND r#>'{request,accepted}' IN ('true'::jsonb,'1'::jsonb,'"1"'::jsonb,'"true"'::jsonb,'"yes"'::jsonb,'"on"'::jsonb)
  AND jsonb_build_object('purposeCode',r#>'{request,instruction,purpose_code}',
    'sourceOfFunds',r#>'{request,instruction,source_of_funds}',
    'customerComments',r#>'{request,instruction,comment}') = a.request->'remittance'
  AND NEW.review_fingerprint = encode(sha256(convert_to('{"authority_fingerprint":"' || a.fingerprint
    || '","authority_id":"' || a.id::text || '","request_fingerprint":"' || a.request_fingerprint || '"}','UTF8')),'hex'), false) THEN
  RAISE EXCEPTION 'Confirmation archive binding mismatch';
 END IF;
 IF NEW.outcome = 'DEFINITIVELY_REJECTED' THEN
  IF nium_confirmation_has_obligation(NEW.user_id,NEW.authority_id,NEW.reference_sha256)
   OR NOT EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = NEW.authority_id AND user_id = NEW.user_id)
   OR EXISTS (SELECT 1 FROM nium_dynamic_verified_consents WHERE
      (authority_id = NEW.authority_id OR (user_id = NEW.user_id AND reference_sha256 = NEW.reference_sha256))
      AND (authority_id <> NEW.authority_id OR user_id <> NEW.user_id OR reference_sha256 <> NEW.reference_sha256
       OR authority_fingerprint <> NEW.authority_fingerprint)) THEN
   RAISE EXCEPTION 'Confirmation closure is not proven safe';
  END IF;
 END IF;
 IF NEW.outcome = 'COMMITTED' THEN
  SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = NEW.intent_id;
  IF i.execution_contract_version <> 2 OR i.user_id <> NEW.user_id OR i.financial_authority_id <> NEW.authority_id
    OR i.reference_sha256 <> NEW.reference_sha256 THEN RAISE EXCEPTION 'Committed confirmation graph mismatch'; END IF;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_confirmation_attempt_guard BEFORE INSERT OR UPDATE OR DELETE ON nium_dynamic_confirmation_attempts
 FOR EACH ROW EXECUTE FUNCTION nium_confirmation_attempt_guard();

-- These guards also protect an old/in-flight V2 writer that has no attempt-service call.
CREATE FUNCTION nium_confirmation_execution_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE owner_key bigint; authority_key uuid; reference_key text;
BEGIN
 IF TG_TABLE_NAME = 'nium_dynamic_intents' THEN
  IF NEW.execution_contract_version <> 2 THEN RETURN NEW; END IF;
  owner_key := NEW.user_id; authority_key := NEW.financial_authority_id; reference_key := NEW.reference_sha256;
 ELSIF TG_TABLE_NAME = 'nium_dynamic_verified_consents' THEN
  owner_key := NEW.user_id; authority_key := NEW.authority_id; reference_key := NEW.reference_sha256;
 ELSE
  owner_key := NEW.user_id; authority_key := NEW.authority_id;
  SELECT reference_sha256 INTO reference_key FROM nium_dynamic_verified_consents WHERE id = NEW.consent_id;
 END IF;
 IF current_setting('transaction_isolation') <> 'read committed' THEN
  RAISE EXCEPTION 'Dynamic confirmation writes require READ COMMITTED owner serialization';
 END IF;
 PERFORM 1 FROM users WHERE id = owner_key FOR UPDATE;
 PERFORM 1 FROM nium_dynamic_verified_authorities WHERE id = authority_key FOR UPDATE;
 IF EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = authority_key)
  OR EXISTS (SELECT 1 FROM nium_dynamic_confirmation_attempts WHERE outcome = 'DEFINITIVELY_REJECTED'
   AND (authority_id = authority_key OR (user_id = owner_key AND reference_sha256 = reference_key))) THEN
  RAISE EXCEPTION 'Definitively rejected confirmation is permanently fenced';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_v2_00_confirmation_fence BEFORE INSERT ON nium_dynamic_verified_consents
 FOR EACH ROW EXECUTE FUNCTION nium_confirmation_execution_guard();
CREATE TRIGGER nium_v2_00_confirmation_fence BEFORE INSERT ON nium_dynamic_verified_consumptions
 FOR EACH ROW EXECUTE FUNCTION nium_confirmation_execution_guard();
CREATE TRIGGER nium_v2_00_confirmation_fence BEFORE INSERT ON nium_dynamic_intents
 FOR EACH ROW EXECUTE FUNCTION nium_confirmation_execution_guard();

-- A pending registered attempt cannot coexist with a newly committed graph.
CREATE FUNCTION nium_confirmation_commit_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.execution_contract_version = 2 AND EXISTS (
  SELECT 1 FROM nium_dynamic_confirmation_attempts a WHERE a.user_id = NEW.user_id AND a.reference_sha256 = NEW.reference_sha256
    AND (a.outcome <> 'COMMITTED' OR a.intent_id IS DISTINCT FROM NEW.id OR a.authority_id <> NEW.financial_authority_id)) THEN
  RAISE EXCEPTION 'Confirmation outcome must commit atomically with the financial graph';
 END IF;
 RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER nium_confirmation_commit_guard AFTER INSERT ON nium_dynamic_intents
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_confirmation_commit_guard();
SQL);
    }

    public function down(): void { throw new RuntimeException('Confirmation receipts and execution fences are forward-only.'); }
};
