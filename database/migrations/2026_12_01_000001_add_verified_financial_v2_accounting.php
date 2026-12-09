<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        DB::unprepared(<<<'SQL'
CREATE TABLE nium_dynamic_v2_financial_observations (
 id uuid PRIMARY KEY, intent_id uuid NOT NULL REFERENCES nium_dynamic_intents(id) ON DELETE RESTRICT,
 fingerprint char(64) NOT NULL CHECK (fingerprint ~ '^[a-f0-9]{64}$'),
 verified boolean NOT NULL, observed_at timestamptz NOT NULL, document jsonb NOT NULL,
 UNIQUE(intent_id,fingerprint)
);
CREATE TABLE nium_dynamic_v2_financial_receipts (
 id uuid PRIMARY KEY, sequence bigserial UNIQUE, intent_id uuid NOT NULL REFERENCES nium_dynamic_intents(id) ON DELETE RESTRICT,
 kind text NOT NULL CHECK (kind IN ('settlement','release','refund')),
 amount numeric(20,8) NOT NULL CHECK (amount > 0),
 ledger_entry_id bigint NOT NULL UNIQUE REFERENCES ledger_entries(id) ON DELETE RESTRICT,
 observation_id uuid REFERENCES nium_dynamic_v2_financial_observations(id) ON DELETE RESTRICT,
 terms_fingerprint char(64) NOT NULL, provider_reference text, operation_key uuid,
 document jsonb NOT NULL, books_before jsonb NOT NULL, books_after jsonb NOT NULL, created_at timestamptz NOT NULL,
 CHECK ((kind = 'release' AND observation_id IS NULL) OR (kind <> 'release' AND observation_id IS NOT NULL))
);
CREATE UNIQUE INDEX nium_v2_one_financial_closure ON nium_dynamic_v2_financial_receipts(intent_id)
 WHERE kind IN ('settlement','release');
CREATE TABLE nium_dynamic_v2_financial_movements (
 id bigserial PRIMARY KEY, receipt_id uuid NOT NULL REFERENCES nium_dynamic_v2_financial_receipts(id) ON DELETE RESTRICT,
 intent_id uuid NOT NULL REFERENCES nium_dynamic_intents(id) ON DELETE RESTRICT,
 provider_id bigint NOT NULL REFERENCES integration_providers(id) ON DELETE RESTRICT,
 environment text NOT NULL, client text NOT NULL, customer text NOT NULL, wallet text NOT NULL, external_id text NOT NULL,
 direction text NOT NULL CHECK (direction IN ('DEBIT','CREDIT')), currency char(3) NOT NULL CHECK (currency = 'USD'),
 amount numeric(20,8) NOT NULL CHECK (amount >= 0), document jsonb NOT NULL,
 CHECK (amount > 0 OR (direction = 'DEBIT' AND document ? 'fee_id')),
 CONSTRAINT nium_v2_one_provider_financial_effect UNIQUE(provider_id,environment,client,customer,wallet,external_id)
);
CREATE INDEX nium_v2_observation_time ON nium_dynamic_v2_financial_observations(intent_id,observed_at);
CREATE INDEX nium_v2_receipt_intent ON nium_dynamic_v2_financial_receipts(intent_id);
CREATE INDEX nium_v2_movement_receipt ON nium_dynamic_v2_financial_movements(receipt_id);
CREATE OR REPLACE FUNCTION nium_v2_assert_graph(intent_id uuid, require_fresh boolean) RETURNS void LANGUAGE plpgsql AS $$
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
  AND r.balance_id = i.balance_id AND r.currency = 'USD' AND r.amount = i.total_debit
  AND r.released_by IS NULL
  AND ((r.state = 'held' AND r.release_entry_id IS NULL AND r.debit_entry_id IS NULL AND r.released_at IS NULL)
   OR (NOT require_fresh AND r.state = 'consumed' AND r.release_entry_id IS NULL AND r.debit_entry_id IS NOT NULL
    AND r.released_at IS NULL
    AND EXISTS (SELECT 1 FROM nium_dynamic_v2_financial_receipts f WHERE f.intent_id = i.id AND f.kind = 'settlement' AND f.ledger_entry_id = r.debit_entry_id))
   OR (NOT require_fresh AND r.state = 'released' AND r.release_entry_id IS NOT NULL AND r.debit_entry_id IS NULL
    AND r.released_at IS NOT NULL
    AND EXISTS (SELECT 1 FROM nium_dynamic_v2_financial_receipts f WHERE f.intent_id = i.id AND f.kind = 'release' AND f.ledger_entry_id = r.release_entry_id)))
  AND NOT o.dispatchable AND (NOT require_fresh OR (o.state = 'held' AND o.attempts = 0))
  AND h.user_id = i.user_id AND h.provider_id = i.provider_id AND h.balance_id = i.balance_id
  AND h.currency = 'USD' AND h.entry_type = 'hold' AND h.status = 'posted' AND h.amount = -i.total_debit
  AND h.source_type = 'nium_dynamic_reservation' AND h.source_id = r.id::text
  AND h.reference = 'dynamic:' || r.id::text || ':hold'
  AND h.raw_data->>'intent_id' = i.id::text AND h.raw_data->>'terms_fingerprint' = i.terms_fingerprint
  AND h.raw_data->>'execution_contract_version' = '2', false)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = a.id)
  OR (SELECT count(*) FROM ledger_entries WHERE source_type = 'nium_dynamic_reservation'
      AND raw_data->>'intent_id' = i.id::text) <> 1 + (SELECT count(*) FROM nium_dynamic_v2_financial_receipts f WHERE f.intent_id = i.id) THEN
  RAISE EXCEPTION 'Incomplete or inconsistent V2 financial graph';
 END IF;
 RETURN;
END;
$$;

CREATE OR REPLACE FUNCTION nium_v2_outbox_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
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
  'next_reconciliation_at','reconciliation_token','reconciliation_claimed_at','reconciled_at','financial_evidence','financial_state','financial_risk_state'])
 IS DISTINCT FROM
 (after_row - ARRAY['state','attempts','claim_token','claimed_at','operation_key','request_json','request_sha256',
  'submission_started_at','provider_reference','provider_status','exception_code','reconciliation_attempts',
  'next_reconciliation_at','reconciliation_token','reconciliation_claimed_at','reconciled_at','financial_evidence','financial_state','financial_risk_state']) THEN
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
      AND NEW.provider_status IS DISTINCT FROM OLD.provider_status AND NEW.provider_status IS DISTINCT FROM 'RETURNED')
  OR (OLD.provider_status = 'PAID' AND NEW.provider_status IS DISTINCT FROM 'PAID'
      AND COALESCE(NEW.provider_status,'') NOT IN ('RETURNED','REJECTED','DECLINED','FAILED','ERROR','BLOCKED','CANCELLED','REVERSAL'))
  OR NEW.reconciliation_attempts < OLD.reconciliation_attempts
  OR NEW.reconciliation_attempts > OLD.reconciliation_attempts + 1 THEN
  RAISE EXCEPTION 'Invalid V2 attempt or observation history';
 END IF;
 PERFORM nium_v2_assert_graph(NEW.intent_id, false);
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION nium_v2_execution_fence() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE old_row jsonb := '{}'::jsonb; new_row jsonb := '{}'::jsonb; old_key text; new_key text; v integer;
BEGIN
 IF TG_OP <> 'INSERT' THEN old_row := to_jsonb(OLD); END IF;
 IF TG_OP <> 'DELETE' THEN new_row := to_jsonb(NEW); END IF;
 IF TG_TABLE_NAME = 'ledger_entries' THEN
  IF old_row->>'source_type' IS DISTINCT FROM 'nium_dynamic_reservation'
   AND new_row->>'source_type' IS DISTINCT FROM 'nium_dynamic_reservation'
   AND NOT EXISTS (SELECT 1 FROM nium_dynamic_intents WHERE execution_contract_version = 2
    AND financial_reservation_id::text IN (old_row->>'source_id',new_row->>'source_id')) THEN
   IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
   RETURN NEW;
  END IF;
  old_key := old_row#>>'{raw_data,intent_id}'; new_key := new_row#>>'{raw_data,intent_id}';
 ELSE old_key := old_row->>'intent_id'; new_key := new_row->>'intent_id'; END IF;
 IF TG_TABLE_NAME = 'ledger_entries' THEN
  SELECT max(i.execution_contract_version) INTO v FROM nium_dynamic_intents i
   WHERE i.id::text IN (old_key,new_key) OR i.financial_reservation_id::text IN (old_row->>'source_id',new_row->>'source_id');
 ELSE
  SELECT max(execution_contract_version) INTO v FROM nium_dynamic_intents WHERE id::text IN (old_key,new_key);
 END IF;
 IF TG_TABLE_NAME = 'ledger_entries' AND v IS DISTINCT FROM 2
  AND (old_row#>>'{raw_data,execution_contract_version}' = '2' OR new_row#>>'{raw_data,execution_contract_version}' = '2') THEN
  RAISE EXCEPTION 'Orphan V2 HOLD is forbidden';
 END IF;
 IF v = 2 THEN
  IF TG_TABLE_NAME = 'ledger_entries' AND TG_OP = 'INSERT' THEN
   IF NEW.source_type IS DISTINCT FROM 'nium_dynamic_reservation'
    OR NEW.raw_data->>'execution_contract_version' IS DISTINCT FROM '2'
    OR NOT EXISTS (SELECT 1 FROM nium_dynamic_intents WHERE id::text = NEW.raw_data->>'intent_id'
     AND financial_reservation_id::text = NEW.source_id) THEN
    RAISE EXCEPTION 'V2 ledger effect requires exact financial graph identity';
   END IF;
  END IF;
  IF TG_OP <> 'INSERT' THEN
   IF TG_TABLE_NAME = 'nium_dynamic_reservations' AND TG_OP = 'UPDATE' THEN
    IF (to_jsonb(NEW) - ARRAY['state','debit_entry_id','release_entry_id','released_at'])
       IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['state','debit_entry_id','release_entry_id','released_at'])
     OR OLD.state <> 'held' OR NEW.state NOT IN ('consumed','released') THEN
     RAISE EXCEPTION 'Illegal V2 reservation financial transition';
    END IF;
    RETURN NEW; -- Deferred financial graph requires the exact immutable receipt and ledger effect.
   END IF;
   RAISE EXCEPTION 'V2 financial history remains immutable';
  END IF;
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
  ELSIF NEW.entry_type NOT IN ('hold','debit','release','credit') THEN
   RAISE EXCEPTION 'Unsupported V2 financial ledger effect';
  ELSIF NEW.entry_type <> 'hold' AND NEW.raw_data->>'financial_receipt_id' IS NULL THEN
   RAISE EXCEPTION 'V2 financial ledger effect requires receipt';
  END IF;
 END IF;
 IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END;
$$;

CREATE FUNCTION nium_v2_assert_financial(intent_key uuid) RETURNS void LANGUAGE plpgsql AS $$
DECLARE i nium_dynamic_intents%ROWTYPE; r nium_dynamic_reservations%ROWTYPE; o nium_dynamic_payout_outbox%ROWTYPE;
 w balances%ROWTYPE; f record; m record; e ledger_entries%ROWTYPE; a nium_dynamic_v2_financial_observations%ROWTYPE;
 s jsonb; t jsonb; b jsonb; z jsonb; actual jsonb; closure record; debit_sum numeric; refund_sum numeric;
BEGIN
 SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = intent_key;
 IF i.execution_contract_version <> 2 THEN RETURN; END IF;
 SELECT * INTO STRICT r FROM nium_dynamic_reservations WHERE id = i.financial_reservation_id;
 SELECT * INTO STRICT o FROM nium_dynamic_payout_outbox WHERE id = i.financial_outbox_id;
 SELECT * INTO STRICT w FROM balances WHERE id = i.balance_id;
 s := i.confirmed_terms#>'{financial_authority,terms,scope}';
 t := i.confirmed_terms#>'{financial_authority,terms}';
 IF w.user_id <> i.user_id OR w.provider_id <> i.provider_id OR w.currency <> 'USD'
  OR w.external_account_id <> i.source_wallet THEN RAISE EXCEPTION 'V2 financial wallet binding mismatch'; END IF;
 SELECT * INTO closure FROM nium_dynamic_v2_financial_receipts WHERE intent_id = i.id AND kind IN ('settlement','release');
 FOR f IN SELECT * FROM nium_dynamic_v2_financial_receipts WHERE intent_id = i.id LOOP
  SELECT * INTO STRICT e FROM ledger_entries WHERE id = f.ledger_entry_id;
  IF NOT COALESCE(f.terms_fingerprint = i.terms_fingerprint
   AND f.provider_reference IS NOT DISTINCT FROM o.provider_reference AND f.operation_key IS NOT DISTINCT FROM o.operation_key
   AND e.source_type = 'nium_dynamic_reservation' AND e.source_id = r.id::text
   AND e.user_id = i.user_id AND e.provider_id = i.provider_id AND e.balance_id = i.balance_id
   AND e.currency = 'USD' AND e.status = 'posted' AND e.raw_data->>'intent_id' = i.id::text
   AND e.raw_data->>'terms_fingerprint' = i.terms_fingerprint AND e.raw_data->>'execution_contract_version' = '2'
   AND e.raw_data->>'financial_receipt_id' = f.id::text AND e.raw_data->>'origin_revenue_recognized' = 'false'
   AND ((f.kind = 'settlement' AND e.entry_type = 'debit' AND e.amount = -f.amount
      AND e.reference = 'dynamic:' || r.id::text || ':debit' AND r.state = 'consumed' AND r.debit_entry_id = e.id)
    OR (f.kind = 'release' AND e.entry_type = 'release' AND e.amount = f.amount
      AND e.reference = 'dynamic:' || r.id::text || ':release' AND r.state = 'released' AND r.release_entry_id = e.id)
    OR (f.kind = 'refund' AND e.entry_type = 'credit' AND e.amount = f.amount
      AND e.reference = 'dynamic:' || r.id::text || ':refund:' || f.id::text AND r.state = 'consumed')), false) THEN
   RAISE EXCEPTION 'Invalid V2 financial receipt or ledger effect';
  END IF;
  b := f.books_before; z := f.books_after;
  IF NOT COALESCE((b->>'ledger')::numeric - (b->>'reserved')::numeric = (b->>'available')::numeric
   AND (z->>'ledger')::numeric - (z->>'reserved')::numeric = (z->>'available')::numeric
   AND (z->>'ledger')::numeric >= 0 AND (z->>'reserved')::numeric >= 0 AND (z->>'available')::numeric >= 0
   AND (z->>'ledger')::numeric = (b->>'ledger')::numeric + CASE f.kind WHEN 'settlement' THEN -f.amount WHEN 'refund' THEN f.amount ELSE 0 END
   AND (z->>'reserved')::numeric = (b->>'reserved')::numeric - CASE WHEN f.kind IN ('settlement','release') THEN r.amount ELSE 0 END
   AND e.balance_after = CASE WHEN f.kind = 'release' THEN (z->>'available')::numeric ELSE (z->>'ledger')::numeric END, false) THEN
   RAISE EXCEPTION 'Inconsistent V2 receipt book changes';
  END IF;
  IF f.kind = 'release' THEN
   IF o.attempts <> 0 OR o.submission_started_at IS NOT NULL OR o.provider_reference IS NOT NULL
    OR o.state <> 'exception' OR f.amount <> i.total_debit OR f.observation_id IS NOT NULL
    OR f.document->>'proof' IS DISTINCT FROM 'DURABLE_EXCEPTION_WITHOUT_WIRE_START'
    OR EXISTS (SELECT 1 FROM nium_dynamic_v2_financial_movements WHERE receipt_id = f.id) THEN
    RAISE EXCEPTION 'V2 release requires durable non-submission proof';
   END IF;
  ELSE
   SELECT * INTO STRICT a FROM nium_dynamic_v2_financial_observations WHERE id = f.observation_id;
   IF NOT COALESCE(a.verified AND a.intent_id = i.id AND o.attempts = 1 AND o.submission_started_at IS NOT NULL
    AND o.provider_reference IS NOT NULL AND a.document->'complete' = 'true'::jsonb
    AND a.document->>'version' = 'nium-internal-financial-observation-v2'
    AND a.observed_at = (a.document->>'observed_at')::timestamptz AND a.observed_at >= o.submission_started_at
    AND a.document#>>'{binding,intent_id}' = i.id::text
    AND a.document#>>'{binding,outbox_id}' = o.id::text
    AND a.document#>>'{binding,reservation_id}' = r.id::text
    AND a.document#>>'{binding,provider_reference}' = o.provider_reference
    AND a.document#>>'{binding,operation_key}' = o.operation_key::text
    AND a.document#>>'{binding,request_sha256}' = o.request_sha256
    AND a.document#>>'{binding,terms_fingerprint}' = i.terms_fingerprint
    AND a.document#>'{binding,scope}' = s, false) THEN
    RAISE EXCEPTION 'V2 financial receipt requires verified bound observation';
   END IF;
   IF f.kind = 'settlement' THEN
    actual := f.document->'actual';
    IF NOT COALESCE(f.amount = i.total_debit AND f.document->'authorized' = t
     AND actual = a.document->'debit' AND actual->'complete' = 'true'::jsonb
     AND jsonb_typeof(actual#>'{destination,amount}') = 'string'
     AND (actual#>>'{principal,amount}')::numeric = (t->>'principal')::numeric
     AND actual#>>'{destination,currency}' = i.destination_currency
     AND (actual#>>'{destination,amount}')::numeric = (t->>'recipient_net')::numeric
     AND jsonb_array_length(actual->'fees') = jsonb_array_length(t->'fees')
     AND f.document->>'origin_revenue' = '0'
     AND (SELECT count(*) FROM nium_dynamic_v2_financial_movements WHERE receipt_id = f.id)
       = 1 + jsonb_array_length(actual->'fees')
     AND (SELECT sum(amount) FROM nium_dynamic_v2_financial_movements WHERE receipt_id = f.id) = f.amount, false)
     OR EXISTS (SELECT 1 FROM jsonb_array_elements(t->'fees') fee
      WHERE (SELECT count(*) FROM jsonb_array_elements(actual->'fees') observed
       WHERE observed->>'fee_id' = fee->>'id' AND (observed->>'amount')::numeric = (fee->>'amount')::numeric) <> 1) THEN
     RAISE EXCEPTION 'V2 settlement must equal complete exact customer consent';
    END IF;
   ELSE
    IF closure.kind IS DISTINCT FROM 'settlement' OR f.document->>'original_settlement_id' IS DISTINCT FROM closure.id::text
     OR f.document->>'origin_revenue' IS DISTINCT FROM '0'
     OR (SELECT count(*) FROM nium_dynamic_v2_financial_movements WHERE receipt_id = f.id) <> 1
     OR NOT COALESCE((f.document#>>'{actual_credit,amount}')::numeric = f.amount
      AND a.document->'credits' @> jsonb_build_array(f.document->'actual_credit'), false) THEN
     RAISE EXCEPTION 'V2 refund requires correlated credit and original settlement';
    END IF;
   END IF;
  END IF;
 END LOOP;
 FOR m IN SELECT * FROM nium_dynamic_v2_financial_movements WHERE intent_id = i.id LOOP
  SELECT * INTO STRICT f FROM nium_dynamic_v2_financial_receipts WHERE id = m.receipt_id;
  IF NOT COALESCE(f.intent_id = i.id AND m.provider_id = i.provider_id AND m.environment = s->>'environment'
   AND m.client = s->>'client' AND m.customer = i.customer AND m.wallet = i.source_wallet AND m.currency = 'USD'
   AND m.external_id = m.document->>'id' AND m.direction = m.document->>'direction'
   AND m.external_id ~ '^[A-Za-z0-9_-]{1,100}$' AND jsonb_typeof(m.document->'amount') = 'string'
   AND m.document->>'currency' = 'USD' AND m.amount = (m.document->>'amount')::numeric
   AND m.document->>'original_reference' = o.provider_reference
   AND ((f.kind = 'settlement' AND m.direction = 'DEBIT'
     AND (m.document = f.document#>'{actual,principal}' OR f.document#>'{actual,fees}' @> jsonb_build_array(m.document)))
    OR (f.kind = 'refund' AND m.direction = 'CREDIT' AND m.document = f.document->'actual_credit')), false) THEN
   RAISE EXCEPTION 'V2 provider financial identity mismatch';
  END IF;
 END LOOP;
 SELECT COALESCE(sum(amount),0) INTO refund_sum FROM nium_dynamic_v2_financial_receipts WHERE intent_id = i.id AND kind = 'refund';
 IF refund_sum > COALESCE(closure.amount,0) THEN RAISE EXCEPTION 'V2 refund exceeds original debit'; END IF;
 IF (SELECT count(*) FROM ledger_entries WHERE source_type = 'nium_dynamic_reservation' AND source_id = r.id::text)
   <> 1 + (SELECT count(*) FROM nium_dynamic_v2_financial_receipts WHERE intent_id = i.id) THEN
  RAISE EXCEPTION 'Orphan V2 financial ledger effect';
 END IF;
 IF NOT COALESCE(
  (o.financial_state = 'pending' AND r.state = 'held' AND o.financial_risk_state = 'PROVIDER_ACCOUNTING_UNVERIFIED')
  OR (o.financial_state = 'discrepancy' AND o.state = 'exception' AND o.financial_risk_state = 'V2_FINANCIAL_DISCREPANCY')
  OR (o.financial_state = 'released' AND closure.kind = 'release' AND o.financial_risk_state = 'NO_PROVIDER_SUBMISSION')
  OR (closure.kind = 'settlement' AND o.financial_risk_state = 'V2_AUTHENTICATED_ACCOUNTING'
    AND ((o.financial_state = 'settled' AND refund_sum = 0)
     OR (o.financial_state = 'return_pending' AND refund_sum = 0 AND o.provider_status = 'RETURNED')
     OR (o.financial_state = 'partially_refunded' AND refund_sum > 0 AND refund_sum < closure.amount)
     OR (o.financial_state = 'refunded' AND refund_sum = closure.amount))), false) THEN
  RAISE EXCEPTION 'Invalid V2 financial projection';
 END IF;
 -- For new receipts, their final declared books must equal this transaction's actual wallet result.
 SELECT * INTO f FROM nium_dynamic_v2_financial_receipts WHERE intent_id = i.id
  AND xmin::text = pg_current_xact_id()::text ORDER BY sequence DESC LIMIT 1;
 IF FOUND AND NOT COALESCE((f.books_after->>'ledger')::numeric = w.ledger_balance
  AND (f.books_after->>'reserved')::numeric = w.reserved_balance
  AND (f.books_after->>'available')::numeric = w.available_balance, false) THEN
  RAISE EXCEPTION 'V2 receipt does not match committed wallet books';
 END IF;
END;
$$;

CREATE FUNCTION nium_v2_fin_record_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM nium_dynamic_intents WHERE id = NEW.intent_id AND execution_contract_version = 2) THEN
  RAISE EXCEPTION 'V2 financial records require V2 intent';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER nium_v2_fin_observation_insert BEFORE INSERT ON nium_dynamic_v2_financial_observations
 FOR EACH ROW EXECUTE FUNCTION nium_v2_fin_record_insert();
CREATE TRIGGER nium_v2_fin_receipt_insert BEFORE INSERT ON nium_dynamic_v2_financial_receipts
 FOR EACH ROW EXECUTE FUNCTION nium_v2_fin_record_insert();
CREATE TRIGGER nium_v2_fin_movement_insert BEFORE INSERT ON nium_dynamic_v2_financial_movements
 FOR EACH ROW EXECUTE FUNCTION nium_v2_fin_record_insert();

CREATE FUNCTION nium_v2_financial_graph_trigger() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE key uuid;
BEGIN
 IF TG_TABLE_NAME = 'nium_dynamic_reservations' OR TG_TABLE_NAME = 'nium_dynamic_payout_outbox' THEN key := NEW.intent_id;
 ELSIF TG_TABLE_NAME = 'ledger_entries' THEN
  IF NEW.source_type <> 'nium_dynamic_reservation' THEN RETURN NULL; END IF;
  SELECT intent_id INTO key FROM nium_dynamic_reservations WHERE id::text = NEW.source_id;
 ELSE key := NEW.intent_id; END IF;
 IF EXISTS (SELECT 1 FROM nium_dynamic_intents WHERE id = key AND execution_contract_version = 2) THEN
  PERFORM nium_v2_assert_graph(key, false);
  PERFORM nium_v2_assert_financial(key);
 END IF;
 RETURN NULL;
END;
$$;
CREATE CONSTRAINT TRIGGER nium_v2_fin_reservation AFTER UPDATE ON nium_dynamic_reservations
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_financial_graph_trigger();
CREATE CONSTRAINT TRIGGER nium_v2_fin_outbox AFTER UPDATE ON nium_dynamic_payout_outbox
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_financial_graph_trigger();
CREATE CONSTRAINT TRIGGER nium_v2_fin_ledger AFTER INSERT ON ledger_entries
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_financial_graph_trigger();
CREATE CONSTRAINT TRIGGER nium_v2_fin_receipt AFTER INSERT ON nium_dynamic_v2_financial_receipts
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_financial_graph_trigger();
CREATE CONSTRAINT TRIGGER nium_v2_fin_movement AFTER INSERT ON nium_dynamic_v2_financial_movements
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_v2_financial_graph_trigger();

CREATE OR REPLACE FUNCTION nium_v2_graph_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE intent_key text; row_data jsonb := to_jsonb(NEW); i nium_dynamic_intents%ROWTYPE;
 a nium_dynamic_verified_authorities%ROWTYPE; c nium_dynamic_verified_consents%ROWTYPE;
 x nium_dynamic_verified_consumptions%ROWTYPE; r nium_dynamic_reservations%ROWTYPE;
 o nium_dynamic_payout_outbox%ROWTYPE; h ledger_entries%ROWTYPE; d jsonb;
BEGIN
 IF TG_TABLE_NAME = 'ledger_entries' THEN
 IF NEW.entry_type <> 'hold' AND NEW.source_type = 'nium_dynamic_reservation'
  AND NEW.raw_data->>'execution_contract_version' = '2' THEN
  PERFORM nium_v2_assert_graph((NEW.raw_data->>'intent_id')::uuid, false);
  PERFORM nium_v2_assert_financial((NEW.raw_data->>'intent_id')::uuid);
  RETURN NULL;
 END IF;
 END IF;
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

SQL);
        foreach (['observations','receipts','movements'] as $suffix) {
            DB::unprepared("CREATE TRIGGER nium_v2_fin_{$suffix}_immutable BEFORE UPDATE OR DELETE
                ON nium_dynamic_v2_financial_{$suffix} FOR EACH ROW EXECUTE FUNCTION nium_fin_v2_immutable()");
        }
    }

    public function down(): void
    { throw new RuntimeException('D4.6 financial history is forward-only; disable workers for rollback.'); }
};
