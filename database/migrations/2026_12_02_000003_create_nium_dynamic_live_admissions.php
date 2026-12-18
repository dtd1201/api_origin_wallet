<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Additive, forward-only release restriction. No financial rows are backfilled. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        DB::unprepared(<<<'SQL'
CREATE TABLE nium_dynamic_live_grants (
 id uuid PRIMARY KEY, user_id bigint NOT NULL REFERENCES users(id),
 scope jsonb NOT NULL, scope_sha256 char(64) NOT NULL CHECK (scope_sha256 ~ '^[a-f0-9]{64}$'),
 provider_id bigint GENERATED ALWAYS AS ((scope->>'provider_id')::bigint) STORED NOT NULL REFERENCES integration_providers(id),
 provider_account_id bigint GENERATED ALWAYS AS ((scope->>'provider_account_id')::bigint) STORED NOT NULL REFERENCES user_provider_accounts(id),
 balance_id bigint GENERATED ALWAYS AS ((scope->>'balance_id')::bigint) STORED NOT NULL REFERENCES balances(id),
 beneficiary_id bigint GENERATED ALWAYS AS ((scope->>'beneficiary_id')::bigint) STORED NOT NULL REFERENCES beneficiaries(id),
 registration jsonb NOT NULL,
 registration_log_id bigint GENERATED ALWAYS AS ((registration->>'registration_log_id')::bigint) STORED NOT NULL REFERENCES api_request_logs(id),
 amount_mode text NOT NULL CHECK (amount_mode IN ('SOURCE_AMOUNT','DESTINATION_AMOUNT')),
 input_amount text NOT NULL CHECK (input_amount ~ '^(0|[1-9][0-9]*)(\.[0-9]{1,8})?$' AND input_amount::numeric > 0),
 max_total_usd_debit text NOT NULL CHECK (max_total_usd_debit ~ '^(0|[1-9][0-9]*)(\.[0-9]{1,2})?$' AND max_total_usd_debit::numeric > 0),
 expires_at timestamptz NOT NULL, operator_reference text NOT NULL CHECK (operator_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 CHECK (expires_at > created_at),
 CHECK (amount_mode <> 'SOURCE_AMOUNT' OR input_amount::numeric <= max_total_usd_debit::numeric),
 CHECK (COALESCE(scope->>'environment' = 'production' AND scope->>'provider_origin' IN ('https://gateway.nium.com','https://api.spend.nium.com')
  AND scope->>'source_currency' = 'USD' AND scope->>'payout_rail' = 'LOCAL'
  AND scope->>'destination_currency' ~ '^[A-Z]{3}$' AND scope->>'destination_currency' <> 'USD'
  AND scope->>'destination_country' ~ '^[A-Z]{2}$' AND (scope->>'owner_id')::bigint = user_id
  AND scope ?& ARRAY['provider_id','provider_account_id','balance_id','beneficiary_id','client','customer','wallet',
   'receiving_account_id','receiving_account_sha256'], false)),
 CHECK (COALESCE(registration ?& ARRAY['registration_log_id','registration_request_sha256','registration_response_sha256',
  'current_receiving_record_sha256'], false))
);
CREATE INDEX nium_live_grant_owner ON nium_dynamic_live_grants(user_id, scope_sha256);
CREATE TABLE nium_dynamic_live_authorizations (
 grant_id uuid PRIMARY KEY REFERENCES nium_dynamic_live_grants(id),
 authority_id uuid NOT NULL UNIQUE REFERENCES nium_dynamic_verified_authorities(id),
 authority_fingerprint char(64) NOT NULL CHECK (authority_fingerprint ~ '^[a-f0-9]{64}$'),
 review_fingerprint char(64) NOT NULL CHECK (review_fingerprint ~ '^[a-f0-9]{64}$'),
 operator_reference text NOT NULL CHECK (operator_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE nium_dynamic_live_disables (
 grant_id uuid PRIMARY KEY REFERENCES nium_dynamic_live_grants(id),
 operator_reference text NOT NULL CHECK (operator_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$'),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE nium_dynamic_live_consumptions (
 grant_id uuid PRIMARY KEY REFERENCES nium_dynamic_live_authorizations(grant_id),
 intent_id uuid NOT NULL UNIQUE REFERENCES nium_dynamic_intents(id),
 outbox_id uuid NOT NULL UNIQUE REFERENCES nium_dynamic_payout_outbox(id),
 created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE FUNCTION nium_live_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'Live admission audit is append-only'; END $$;
CREATE TRIGGER nium_live_grant_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_live_grants FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TRIGGER nium_live_auth_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_live_authorizations FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TRIGGER nium_live_disable_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_live_disables FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();
CREATE TRIGGER nium_live_consume_immutable BEFORE UPDATE OR DELETE ON nium_dynamic_live_consumptions FOR EACH ROW EXECUTE FUNCTION nium_live_immutable();

-- Every admission mutation and wire authorization serialize on the same users row.
CREATE FUNCTION nium_live_assert_active(gid uuid) RETURNS void LANGUAGE plpgsql AS $$
DECLARE g nium_dynamic_live_grants;
BEGIN
 SELECT * INTO STRICT g FROM nium_dynamic_live_grants WHERE id = gid;
 PERFORM 1 FROM users WHERE id = g.user_id FOR UPDATE;
 IF g.expires_at <= clock_timestamp() OR EXISTS (SELECT 1 FROM nium_dynamic_live_disables WHERE grant_id = gid) THEN
  RAISE EXCEPTION 'Live admission disabled or expired';
 END IF;
END $$;
CREATE FUNCTION nium_live_grant_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 PERFORM 1 FROM users WHERE id = NEW.user_id FOR UPDATE;
 IF NOT EXISTS (SELECT 1 FROM user_provider_accounts a WHERE a.id = (NEW.scope->>'provider_account_id')::bigint
   AND a.user_id = NEW.user_id AND a.provider_id = (NEW.scope->>'provider_id')::bigint
   AND a.external_customer_id = NEW.scope->>'customer' AND a.external_account_id = NEW.scope->>'wallet')
  OR NOT EXISTS (SELECT 1 FROM balances b WHERE b.id = (NEW.scope->>'balance_id')::bigint AND b.user_id = NEW.user_id
   AND b.provider_id = (NEW.scope->>'provider_id')::bigint AND b.currency = 'USD' AND b.external_account_id = NEW.scope->>'wallet')
  OR NOT EXISTS (SELECT 1 FROM beneficiaries b WHERE b.id = (NEW.scope->>'beneficiary_id')::bigint AND b.user_id = NEW.user_id
   AND b.provider_id = (NEW.scope->>'provider_id')::bigint AND b.external_beneficiary_id = NEW.scope->>'receiving_account_id'
   AND b.country_code = NEW.scope->>'destination_country' AND b.currency = NEW.scope->>'destination_currency' AND b.payout_method = 'LOCAL')
  OR NOT EXISTS (SELECT 1 FROM api_request_logs l JOIN nium_api_exchange_evidence e ON e.api_request_log_id = l.id
   WHERE l.id = (NEW.registration->>'registration_log_id')::bigint AND l.user_id = NEW.user_id
    AND l.provider_id = (NEW.scope->>'provider_id')::bigint AND l.is_success
    AND l.client_hash_id = NEW.scope->>'client' AND e.response_received AND e.capture_version = 1
    AND e.request_body_sha256 = NEW.registration->>'registration_request_sha256'
    AND e.response_body_sha256 = NEW.registration->>'registration_response_sha256')
  OR NOT COALESCE(NEW.registration->>'current_receiving_record_sha256' = NEW.scope->>'receiving_account_sha256'
   AND NEW.registration->>'registration_request_sha256' ~ '^[a-f0-9]{64}$'
   AND NEW.registration->>'registration_response_sha256' ~ '^[a-f0-9]{64}$', false)
 THEN RAISE EXCEPTION 'Live grant local scope mismatch'; END IF;
 IF NEW.expires_at <= clock_timestamp() OR NEW.created_at > clock_timestamp() OR EXISTS (
  SELECT 1 FROM nium_dynamic_live_grants g WHERE g.user_id = NEW.user_id AND g.scope = NEW.scope
   AND g.expires_at > clock_timestamp() AND NOT EXISTS (SELECT 1 FROM nium_dynamic_live_disables d WHERE d.grant_id = g.id)
 ) THEN RAISE EXCEPTION 'Overlapping or expired live admission'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_live_grant_insert BEFORE INSERT ON nium_dynamic_live_grants FOR EACH ROW EXECUTE FUNCTION nium_live_grant_insert();
CREATE FUNCTION nium_live_authorization_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE g nium_dynamic_live_grants; a nium_dynamic_verified_authorities;
BEGIN
 PERFORM nium_live_assert_active(NEW.grant_id);
 SELECT * INTO STRICT g FROM nium_dynamic_live_grants WHERE id = NEW.grant_id;
 SELECT * INTO STRICT a FROM nium_dynamic_verified_authorities WHERE id = NEW.authority_id;
 IF NOT COALESCE(a.user_id = g.user_id AND a.document#>'{terms,scope}' = g.scope
  AND a.fingerprint = NEW.authority_fingerprint
  AND NEW.review_fingerprint = encode(sha256(convert_to('{"authority_fingerprint":"' || a.fingerprint
   || '","authority_id":"' || a.id::text || '","request_fingerprint":"' || a.request_fingerprint || '"}', 'UTF8')), 'hex') AND a.document#>>'{terms,amount_mode}' = g.amount_mode
  AND (a.document#>>'{terms,input_amount}')::numeric = g.input_amount::numeric
  AND (a.document#>>'{terms,total_usd_debit}')::numeric <= g.max_total_usd_debit::numeric
  AND a.created_at >= g.created_at AND a.financial_valid_until > clock_timestamp()
  AND a.financial_valid_until <= g.expires_at AND a.quote_expires_at > clock_timestamp(), false)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_revocations WHERE authority_id = a.id)
  OR EXISTS (SELECT 1 FROM nium_dynamic_verified_consumptions WHERE authority_id = a.id)
 THEN RAISE EXCEPTION 'Live authorization authority mismatch'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_live_authorization_insert BEFORE INSERT ON nium_dynamic_live_authorizations FOR EACH ROW EXECUTE FUNCTION nium_live_authorization_insert();
CREATE FUNCTION nium_live_disable_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE owner_id bigint;
BEGIN
 SELECT user_id INTO STRICT owner_id FROM nium_dynamic_live_grants WHERE id = NEW.grant_id;
 PERFORM 1 FROM users WHERE id = owner_id FOR UPDATE;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_live_disable_insert BEFORE INSERT ON nium_dynamic_live_disables FOR EACH ROW EXECUTE FUNCTION nium_live_disable_insert();
CREATE FUNCTION nium_live_consumption_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE g nium_dynamic_live_grants; a nium_dynamic_live_authorizations; i nium_dynamic_intents; o nium_dynamic_payout_outbox;
BEGIN
 PERFORM nium_live_assert_active(NEW.grant_id);
 SELECT * INTO STRICT g FROM nium_dynamic_live_grants WHERE id = NEW.grant_id;
 SELECT * INTO STRICT a FROM nium_dynamic_live_authorizations WHERE grant_id = NEW.grant_id;
 SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = NEW.intent_id;
 SELECT * INTO STRICT o FROM nium_dynamic_payout_outbox WHERE id = NEW.outbox_id;
 IF NOT COALESCE(i.execution_contract_version = 2 AND i.user_id = g.user_id AND i.financial_authority_id = a.authority_id
  AND i.financial_outbox_id = o.id AND o.intent_id = i.id AND o.attempts = 0
  AND i.total_debit <= g.max_total_usd_debit::numeric AND i.financial_valid_until > clock_timestamp(), false)
 THEN RAISE EXCEPTION 'Live consumption graph mismatch'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_live_consumption_insert BEFORE INSERT ON nium_dynamic_live_consumptions FOR EACH ROW EXECUTE FUNCTION nium_live_consumption_insert();
-- New Production V2 graphs must include the release restriction in the same commit.
CREATE FUNCTION nium_live_graph_check() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.execution_contract_version = 2 AND NEW.confirmed_terms#>>'{financial_authority,terms,scope,environment}' = 'production'
  AND NOT EXISTS (SELECT 1 FROM nium_dynamic_live_consumptions WHERE intent_id = NEW.id AND outbox_id = NEW.financial_outbox_id)
 THEN RAISE EXCEPTION 'Production graph requires live admission consumption'; END IF;
 RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER nium_live_graph_check AFTER INSERT ON nium_dynamic_intents
 DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION nium_live_graph_check();
-- This trigger guards only the first application POST marker. Recovery writes remain available.
CREATE FUNCTION nium_live_wire_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE i nium_dynamic_intents; gid uuid;
BEGIN
 IF OLD.attempts = 0 AND NEW.attempts = 1 THEN
  SELECT * INTO STRICT i FROM nium_dynamic_intents WHERE id = NEW.intent_id;
  IF i.confirmed_terms#>>'{financial_authority,terms,scope,environment}' = 'production'
   OR i.confirmed_terms#>>'{context,corridor,environment}' = 'production' THEN
   IF i.execution_contract_version IS DISTINCT FROM 2 THEN RAISE EXCEPTION 'Historical Production dispatch denied'; END IF;
   SELECT c.grant_id INTO STRICT gid FROM nium_dynamic_live_consumptions c
    JOIN nium_dynamic_live_authorizations a ON a.grant_id = c.grant_id
    WHERE c.intent_id = i.id AND c.outbox_id = NEW.id AND a.authority_id = i.financial_authority_id;
   PERFORM nium_live_assert_active(gid);
   IF i.financial_valid_until <= clock_timestamp() OR i.quote_expires_at <= clock_timestamp() THEN
    RAISE EXCEPTION 'Live wire financial authority expired';
   END IF;
  END IF;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER nium_live_wire_check BEFORE UPDATE ON nium_dynamic_payout_outbox FOR EACH ROW EXECUTE FUNCTION nium_live_wire_check();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Live admission audit is forward-only; disable grants and deploy a reviewed forward repair.');
    }
};
