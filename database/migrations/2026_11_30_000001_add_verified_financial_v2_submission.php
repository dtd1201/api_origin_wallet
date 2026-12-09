<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Forward-only: preserve every populated D4.4 graph and every V1 execution row. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return; // Application continues to refuse non-PostgreSQL execution.
        DB::unprepared(<<<'SQL'
-- Original D4.4 deferred INSERT graph triggers remain untouched, including wall-clock expiry.
-- This stable graph function is for later lifecycle/pre-wire checks. Only freshness/initial outbox state differ.
CREATE FUNCTION nium_v2_assert_graph(intent_id uuid, require_fresh boolean) RETURNS void LANGUAGE plpgsql AS $$
DECLARE i nium_dynamic_intents%ROWTYPE; a nium_dynamic_verified_authorities%ROWTYPE;
 c nium_dynamic_verified_consents%ROWTYPE; x nium_dynamic_verified_consumptions%ROWTYPE;
 r nium_dynamic_reservations%ROWTYPE; o nium_dynamic_payout_outbox%ROWTYPE; h ledger_entries%ROWTYPE; d jsonb;
BEGIN
 SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = intent_id;
 IF i.execution_contract_version <> 2 THEN RAISE EXCEPTION 'V2 graph required'; END IF;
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
  AND (NOT require_fresh OR (clock_timestamp() < a.financial_valid_until AND clock_timestamp() < a.quote_expires_at))
  AND r.balance_id = i.balance_id AND r.currency = 'USD' AND r.amount = i.total_debit AND r.state = 'held'
  AND r.release_entry_id IS NULL AND r.debit_entry_id IS NULL
  AND NOT o.dispatchable AND (NOT require_fresh OR (o.state = 'held' AND o.attempts = 0))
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
 RETURN;
END;
$$;

ALTER TABLE nium_dynamic_payout_outbox DROP CONSTRAINT nium_dynamic_outbox_execution_state;
ALTER TABLE nium_dynamic_payout_outbox ADD CONSTRAINT nium_dynamic_outbox_execution_state CHECK (
 NOT dispatchable AND attempts BETWEEN 0 AND 1
 AND state IN ('held','eligible','cancelled','claimed','submitted','ambiguous','matched','exception'));

CREATE TABLE nium_dynamic_v2_execution_history (
 id bigserial PRIMARY KEY,
 outbox_id uuid NOT NULL REFERENCES nium_dynamic_payout_outbox(id) ON DELETE RESTRICT,
 recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 observation jsonb NOT NULL
);
CREATE INDEX nium_v2_history_outbox ON nium_dynamic_v2_execution_history(outbox_id,id);
CREATE TRIGGER nium_v2_history_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_v2_execution_history
 FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable();

-- Replaces only the outbox fence; reservation and ledger fences stay installed unchanged.
CREATE FUNCTION nium_v2_outbox_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE v integer; old_v integer; before_row jsonb; after_row jsonb;
BEGIN
 IF TG_OP <> 'INSERT' THEN
  SELECT execution_contract_version INTO old_v FROM nium_dynamic_intents WHERE id = OLD.intent_id;
 END IF;
 IF TG_OP <> 'DELETE' THEN
  SELECT execution_contract_version INTO v FROM nium_dynamic_intents WHERE id = NEW.intent_id;
 END IF;
 IF v IS DISTINCT FROM 2 AND old_v IS DISTINCT FROM 2 THEN
  IF TG_OP <> 'DELETE' AND NEW.state = 'eligible' THEN RAISE EXCEPTION 'V1 cannot enter V2 eligibility'; END IF;
  IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
  RETURN NEW;
 END IF;
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'V2 execution history cannot be deleted'; END IF;
 IF TG_OP = 'INSERT' THEN
  IF NEW.state <> 'held' OR NEW.dispatchable OR NEW.attempts <> 0 OR NEW.claim_token IS NOT NULL
   OR NEW.claimed_at IS NOT NULL OR NEW.operation_key IS NOT NULL OR NEW.request_json IS NOT NULL
   OR NEW.request_sha256 IS NOT NULL OR NEW.submission_started_at IS NOT NULL OR NEW.provider_reference IS NOT NULL
   OR NEW.provider_status IS NOT NULL OR NEW.cancelled_at IS NOT NULL OR NEW.exception_code IS NOT NULL
   OR NEW.reconciliation_attempts <> 0 OR NEW.reconciliation_token IS NOT NULL OR NEW.reconciliation_claimed_at IS NOT NULL
   OR NEW.next_reconciliation_at IS NOT NULL OR NEW.reconciled_at IS NOT NULL OR NEW.financial_evidence IS NOT NULL
   OR NEW.financial_state <> 'pending' OR NEW.financial_risk_state <> 'PROVIDER_ACCOUNTING_UNVERIFIED' THEN
   RAISE EXCEPTION 'V2 execution must be created held without wire authority';
  END IF;
  RETURN NEW;
 END IF;
 before_row := to_jsonb(OLD); after_row := to_jsonb(NEW);
 IF (before_row - ARRAY['state','attempts','claim_token','claimed_at','operation_key','request_json','request_sha256',
  'submission_started_at','provider_reference','provider_status','exception_code','reconciliation_attempts',
  'next_reconciliation_at','reconciliation_token','reconciliation_claimed_at','reconciled_at','financial_evidence'])
 IS DISTINCT FROM
 (after_row - ARRAY['state','attempts','claim_token','claimed_at','operation_key','request_json','request_sha256',
  'submission_started_at','provider_reference','provider_status','exception_code','reconciliation_attempts',
  'next_reconciliation_at','reconciliation_token','reconciliation_claimed_at','reconciled_at','financial_evidence']) THEN
  RAISE EXCEPTION 'V2 financial outbox bindings are immutable';
 END IF;
 IF NOT ((OLD.state = 'held' AND NEW.state IN ('eligible','exception'))
  OR (OLD.state = 'eligible' AND NEW.state IN ('claimed','exception'))
  OR (OLD.state = 'claimed' AND NEW.state IN ('claimed','submitted','ambiguous','exception'))
  OR (OLD.state = 'ambiguous' AND NEW.state IN ('ambiguous','submitted','exception'))
  OR (OLD.state = 'submitted' AND NEW.state IN ('submitted','exception'))
  OR (OLD.state = 'exception' AND NEW.state = 'exception')) THEN
  RAISE EXCEPTION 'Illegal V2 execution transition';
 END IF;
 IF OLD.claim_token IS NOT NULL THEN
  IF ROW(NEW.claim_token,NEW.claimed_at,NEW.operation_key,NEW.request_json,NEW.request_sha256)
   IS DISTINCT FROM ROW(OLD.claim_token,OLD.claimed_at,OLD.operation_key,OLD.request_json,OLD.request_sha256) THEN
   RAISE EXCEPTION 'Frozen V2 wire request cannot change';
  END IF;
 ELSIF NEW.state = 'claimed' AND OLD.state = 'eligible' THEN
  IF NEW.claim_token IS NULL OR NEW.claimed_at IS NULL OR NEW.operation_key IS NULL OR NEW.request_json IS NULL
   OR NEW.request_sha256 IS NULL OR NEW.request_sha256 !~ '^[a-f0-9]{64}$' THEN
   RAISE EXCEPTION 'V2 claim requires exact frozen request';
  END IF;
 ELSIF ROW(NEW.claim_token,NEW.claimed_at,NEW.operation_key,NEW.request_json,NEW.request_sha256)
  IS DISTINCT FROM ROW(OLD.claim_token,OLD.claimed_at,OLD.operation_key,OLD.request_json,OLD.request_sha256) THEN
  RAISE EXCEPTION 'V2 wire request can only be frozen at claim';
 END IF;
 IF NEW.attempts IS DISTINCT FROM OLD.attempts OR NEW.submission_started_at IS DISTINCT FROM OLD.submission_started_at THEN
  IF NOT (OLD.state = 'claimed' AND NEW.state = 'claimed' AND OLD.attempts = 0 AND NEW.attempts = 1
   AND OLD.submission_started_at IS NULL AND NEW.submission_started_at IS NOT NULL
   AND clock_timestamp() < (SELECT financial_valid_until FROM nium_dynamic_intents WHERE id = NEW.intent_id)
   AND clock_timestamp() < (SELECT quote_expires_at FROM nium_dynamic_intents WHERE id = NEW.intent_id)) THEN
   RAISE EXCEPTION 'V2 allows one durable submission start before deadlines';
  END IF;
 END IF;
 IF (NEW.attempts = 0 AND (NEW.submission_started_at IS NOT NULL OR NEW.provider_reference IS NOT NULL
    OR NEW.provider_status IS NOT NULL OR NEW.financial_evidence IS NOT NULL OR NEW.reconciliation_attempts <> 0
    OR NEW.reconciliation_token IS NOT NULL OR NEW.reconciliation_claimed_at IS NOT NULL
    OR NEW.reconciled_at IS NOT NULL OR NEW.next_reconciliation_at IS NOT NULL))
  OR (NEW.state IN ('submitted','ambiguous') AND (NEW.attempts <> 1 OR NEW.submission_started_at IS NULL))
  OR (NEW.state = 'submitted' AND NEW.provider_reference IS NULL)
  OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference)
  OR (NEW.provider_reference IS NOT NULL AND NEW.provider_reference !~ '^[A-Za-z0-9_-]{1,100}$')
  OR (OLD.provider_status IN ('RETURNED','REJECTED','DECLINED','FAILED','ERROR','BLOCKED','CANCELLED','REVERSAL')
      AND NEW.provider_status IS DISTINCT FROM OLD.provider_status)
  OR NEW.reconciliation_attempts < OLD.reconciliation_attempts
  OR NEW.reconciliation_attempts > OLD.reconciliation_attempts + 1 THEN
  RAISE EXCEPTION 'Invalid V2 attempt or observation history';
 END IF;
 PERFORM nium_v2_assert_graph(NEW.intent_id, false);
 RETURN NEW;
END;
$$;
DROP TRIGGER nium_v2_outbox_fence ON nium_dynamic_payout_outbox;
CREATE TRIGGER nium_v2_outbox_fence BEFORE INSERT OR UPDATE OR DELETE ON nium_dynamic_payout_outbox
 FOR EACH ROW EXECUTE FUNCTION nium_v2_outbox_lifecycle();

CREATE FUNCTION nium_v2_record_execution_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF EXISTS (SELECT 1 FROM nium_dynamic_intents WHERE id = NEW.intent_id AND execution_contract_version = 2) THEN
  -- Retain encrypted response evidence; never copy plaintext customer wire data or authentication secrets.
  INSERT INTO nium_dynamic_v2_execution_history(outbox_id,observation)
   VALUES(NEW.id, to_jsonb(NEW) - ARRAY['request_json','claim_token','reconciliation_token']);
 END IF;
 RETURN NULL;
END;
$$;
CREATE TRIGGER nium_v2_execution_history AFTER INSERT OR UPDATE ON nium_dynamic_payout_outbox
 FOR EACH ROW EXECUTE FUNCTION nium_v2_record_execution_history();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('D4.5 submission history is forward-only; disable workers for rollback.');
    }
};
