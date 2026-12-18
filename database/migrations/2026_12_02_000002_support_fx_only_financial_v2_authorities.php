<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** D5.1H forward-only FX-only absence proof; all historical branches and graph triggers remain. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION nium_v2_authority_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE d jsonb := NEW.document; s jsonb := d#>'{terms,scope}'; t jsonb := d->'terms';
 calculation text := d->>'calculation'; v jsonb; r jsonb; q jsonb; p jsonb; cfg jsonb; assignment jsonb;
 absence jsonb := t->'fee_absence'; fx_only boolean := t ? 'fee_absence';
 k text; scope_json text; scope_ascii text := ''; scope_digest text; ch text; cp integer;
 seen_ids text[] := '{}'; seen_kinds text[] := '{}'; projected_evidence jsonb;
BEGIN
 IF fx_only THEN
  IF NOT COALESCE(calculation = 'NIUM_PROVIDER_RETURNED_AMOUNTS_V1'
   AND jsonb_typeof(absence) = 'object'
   AND absence ?& ARRAY['version','configuration_sha256','plan_reference','source_currency','destination_currency',
     'payout_method','clarification','selection_basis','provider_customer_assignment']
   AND (absence - ARRAY['version','configuration_sha256','plan_reference','source_currency','destination_currency',
     'payout_method','clarification','selection_basis','provider_customer_assignment']) = '{}'::jsonb
   AND absence->>'version' = 'NIUM_FX_ONLY_NO_SEPARATE_FEE_V1'
   AND absence->>'configuration_sha256' ~ '^[a-f0-9]{64}$'
   AND absence->>'configuration_sha256' = t#>>'{fee_configuration,fingerprint}'
   AND absence->>'plan_reference' ~ ('^' || (absence->>'configuration_sha256') || '#response\[[0-9]+\]$')
   AND d#>>'{fee_plan,version}' = absence->>'configuration_sha256'
   AND absence->>'plan_reference' = d#>>'{fee_plan,id}'
   AND absence->>'source_currency' = 'USD' AND absence->>'destination_currency' = s->>'destination_currency'
   AND absence->>'payout_method' = 'LOCAL' AND s->>'payout_rail' = 'LOCAL'
   AND absence->>'clarification' = 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02'
   AND absence->>'selection_basis' = 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY'
   AND absence->>'provider_customer_assignment' = 'UNVERIFIED'
   AND t->'fees' = '[]'::jsonb AND d->'complete_fee_ids' = '[]'::jsonb, false) THEN
   RAISE EXCEPTION 'Invalid FX-only V2 absence evidence';
  END IF;
 END IF;
 -- NULL and unknown calculation labels must never fall through to a permissive branch.
 IF NOT COALESCE(jsonb_typeof(d->'calculation') = 'string' AND calculation IN
  ('FIXED_USD_FEES_EXACT_QUOTED_RATE_V1','NIUM_PROVIDER_RETURNED_AMOUNTS_V1'), false) THEN
  RAISE EXCEPTION 'Invalid verified V2 authority calculation contract';
 END IF;

 IF calculation = 'NIUM_PROVIDER_RETURNED_AMOUNTS_V1' THEN
  IF NOT COALESCE(jsonb_typeof(s) = 'object' AND jsonb_typeof(t->'fx') = 'object'
   AND jsonb_typeof(t->'fees') = 'array' AND jsonb_typeof(d->'evidence_references') = 'array'
   AND jsonb_typeof(t->'evidence') = 'array' AND jsonb_typeof(d->'complete_fee_ids') = 'array', false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 authority structure';
  END IF;
  -- Validate tokens before numeric comparisons: no floats, exponents, NaN, NULL or coercion.
  FOR v IN SELECT value FROM jsonb_array_elements(jsonb_build_array(t->'principal', t->'recipient_gross',
   t->'recipient_net', t->'total_usd_debit', t->'input_amount', t#>'{fx,source_amount}',
   t#>'{fx,destination_amount}', t#>'{fx,rate}', t#>'{provider_instruction,amount}')) LOOP
   IF NOT COALESCE(jsonb_typeof(v) = 'string' AND length(v#>>'{}') <= 128
    AND (v#>>'{}') ~ '^(0|[1-9][0-9]*)(\.[0-9]+)?$', false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 decimal';
   END IF;
   IF (v#>>'{}')::numeric <= 0 THEN RAISE EXCEPTION 'Invalid provider-returned V2 decimal'; END IF;
  END LOOP;
  FOR v IN SELECT value FROM jsonb_array_elements(jsonb_build_array(d->'issued_at', t->'valid_until', t#>'{fx,expires_at}')) LOOP
   IF NOT COALESCE(jsonb_typeof(v) = 'string'
    AND (v#>>'{}') ~ '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.[0-9]{1,6})?Z$', false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 deadline';
   END IF;
  END LOOP;
  IF NOT COALESCE((t->>'principal')::numeric = (t#>>'{fx,source_amount}')::numeric
   AND (t->>'recipient_gross')::numeric = (t#>>'{fx,destination_amount}')::numeric
   AND (t->>'recipient_net')::numeric = (t#>>'{fx,destination_amount}')::numeric
   AND jsonb_typeof(t#>'{fx,quote_id}') = 'string' AND t#>>'{fx,quote_id}' ~ '^[A-Za-z0-9_-]{1,100}$'
   AND ((t->>'amount_mode' = 'SOURCE_AMOUNT' AND t#>>'{provider_instruction,currency}' = 'USD'
     AND (t#>>'{provider_instruction,amount}')::numeric = (t->>'principal')::numeric)
    OR (t->>'amount_mode' = 'DESTINATION_AMOUNT' AND t#>>'{provider_instruction,currency}' = s->>'destination_currency'
     AND (t#>>'{provider_instruction,amount}')::numeric = (t->>'recipient_net')::numeric)), false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 quote or instruction binding';
  END IF;

  -- Scope is the existing flat PHP contract. Compute its existing canonical digest
  -- without jsonb whitespace/key-order differences or a pgcrypto dependency.
  IF NOT COALESCE(s ?& ARRAY['owner_id','provider_id','provider_account_id','balance_id','beneficiary_id',
   'provider_origin','environment','client','customer','wallet','receiving_account_id','receiving_account_sha256',
   'source_currency','destination_country','destination_currency','payout_rail']
   AND (s - ARRAY['owner_id','provider_id','provider_account_id','balance_id','beneficiary_id',
    'provider_origin','environment','client','customer','wallet','receiving_account_id','receiving_account_sha256',
    'source_currency','destination_country','destination_currency','payout_rail']) = '{}'::jsonb, false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 scope';
  END IF;
  FOR k, v IN SELECT key, value FROM jsonb_each(s) LOOP
   IF k = ANY(ARRAY['owner_id','provider_id','provider_account_id','balance_id','beneficiary_id']) THEN
    IF NOT COALESCE(jsonb_typeof(v) = 'number' AND (v#>>'{}') ~ '^[1-9][0-9]*$', false) THEN
     RAISE EXCEPTION 'Invalid provider-returned V2 scope';
    END IF;
   ELSIF NOT COALESCE(jsonb_typeof(v) = 'string' AND octet_length(v#>>'{}') BETWEEN 1 AND 512
    AND btrim(v#>>'{}') = v#>>'{}' AND (v#>>'{}') !~ '[[:cntrl:]]', false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 scope';
   END IF;
  END LOOP;
  IF NOT COALESCE(s->>'receiving_account_sha256' ~ '^[a-f0-9]{64}$'
   AND s->>'destination_country' ~ '^[A-Z]{2}$' AND s->>'destination_currency' ~ '^[A-Z]{3}$'
   AND ((s->>'provider_origin' IN ('https://gateway.nium.com','https://api.spend.nium.com') AND s->>'environment' = 'production')
    OR (s->>'provider_origin' = 'https://gatewaysandbox.nium.com' AND s->>'environment' = 'sandbox')), false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 scope';
  END IF;
  SELECT '{' || string_agg(to_json(key)::text || ':' || value::text, ',' ORDER BY key COLLATE "C") || '}'
   INTO scope_json FROM jsonb_each(s);
  -- PHP JSON_UNESCAPED_SLASHES still escapes Unicode, including UTF-16 surrogate
  -- pairs. Escape only non-ASCII characters; ASCII JSON escapes remain untouched.
  FOR ch IN SELECT regexp_split_to_table(scope_json, '') LOOP
   cp := ascii(ch);
   IF cp < 128 THEN scope_ascii := scope_ascii || ch;
   ELSIF cp <= 65535 THEN scope_ascii := scope_ascii || chr(92) || 'u' || lpad(to_hex(cp),4,'0');
   ELSE
    cp := cp - 65536;
    scope_ascii := scope_ascii || chr(92) || 'u' || to_hex(55296 + cp / 1024)
     || chr(92) || 'u' || to_hex(56320 + cp % 1024);
   END IF;
  END LOOP;
  scope_digest := encode(sha256(convert_to(scope_ascii, 'UTF8')), 'hex');

  IF jsonb_array_length(d->'evidence_references') <> 9 THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 evidence';
  END IF;
  FOR r IN SELECT value FROM jsonb_array_elements(d->'evidence_references') LOOP
   IF NOT COALESCE(jsonb_typeof(r) = 'object' AND r ?& ARRAY['id','kind','response_sha256','contract_reference',
    'scope_sha256','request_sha256','observed_at','valid_from','valid_until']
    AND (r - ARRAY['id','kind','response_sha256','contract_reference','scope_sha256','request_sha256',
     'observed_at','valid_from','valid_until']) = '{}'::jsonb, false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 evidence';
   END IF;
   FOR k, v IN SELECT key, value FROM jsonb_each(r) LOOP
    IF NOT COALESCE(jsonb_typeof(v) = 'string' AND octet_length(v#>>'{}') BETWEEN 1 AND 512
     AND btrim(v#>>'{}') = v#>>'{}' AND (v#>>'{}') !~ '[[:cntrl:]]', false) THEN
     RAISE EXCEPTION 'Invalid provider-returned V2 evidence';
    END IF;
   END LOOP;
   IF NOT COALESCE(r->>'kind' = ANY(ARRAY[CASE WHEN fx_only THEN 'BUSINESS_POLICY' ELSE 'ASSIGNMENT' END,'CONFIGURATION','COMPLETE_FEES','PROVIDER_AMOUNTS',
    'QUOTE','ELIGIBILITY','WALLET','PRECISION','EXECUTION_VALIDITY'])
    AND NOT (r->>'id' = ANY(seen_ids)) AND NOT (r->>'kind' = ANY(seen_kinds))
    AND r->>'response_sha256' ~ '^[a-f0-9]{64}$' AND r->>'scope_sha256' = scope_digest
    AND r->>'request_sha256' = NEW.request_fingerprint
    AND r->>'observed_at' ~ '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.[0-9]{1,6})?Z$'
    AND r->>'valid_from' ~ '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.[0-9]{1,6})?Z$'
    AND r->>'valid_until' ~ '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.[0-9]{1,6})?Z$'
    AND (r->>'observed_at')::timestamptz <= (d->>'issued_at')::timestamptz
    AND (r->>'valid_from')::timestamptz <= (d->>'issued_at')::timestamptz
    AND (r->>'valid_until')::timestamptz > (d->>'issued_at')::timestamptz
    AND (r->>'valid_until')::timestamptz > (r->>'valid_from')::timestamptz
    AND NEW.financial_valid_until <= (r->>'valid_until')::timestamptz, false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 evidence binding or validity';
   END IF;
   IF fx_only AND ((r->>'kind' = 'BUSINESS_POLICY' AND r->>'contract_reference' <> absence->>'selection_basis')
    OR (r->>'kind' = 'COMPLETE_FEES' AND (r->>'contract_reference' <> absence->>'clarification'
     OR r->>'response_sha256' <> absence->>'configuration_sha256'))) THEN
    RAISE EXCEPTION 'Invalid FX-only V2 provenance';
   END IF;
   seen_ids := array_append(seen_ids, r->>'id'); seen_kinds := array_append(seen_kinds, r->>'kind');
   CASE r->>'kind'
    WHEN 'QUOTE' THEN q := r;
    WHEN 'PROVIDER_AMOUNTS' THEN p := r;
    WHEN 'CONFIGURATION' THEN cfg := r;
    WHEN 'ASSIGNMENT' THEN assignment := r;
    WHEN 'BUSINESS_POLICY' THEN assignment := r;
    ELSE NULL;
   END CASE;
  END LOOP;
  SELECT jsonb_agg(value - ARRAY['kind','scope_sha256','request_sha256'] ORDER BY (value->>'id') COLLATE "C")
   INTO projected_evidence FROM jsonb_array_elements(d->'evidence_references');
  IF NOT COALESCE(q->>'response_sha256' = p->>'response_sha256' AND t#>>'{fx,evidence_id}' = q->>'id'
   AND t->'evidence' = projected_evidence
   AND d#>>'{fee_plan,assignment_evidence_id}' = assignment->>'id'
   AND d#>>'{fee_plan,configuration_evidence_id}' = cfg->>'id'
   AND t#>>'{fee_configuration,evidence_id}' = cfg->>'id'
   AND t#>>'{fee_configuration,fingerprint}' = cfg->>'response_sha256'
   AND COALESCE((SELECT jsonb_agg(value->'id' ORDER BY (value->>'id') COLLATE "C") FROM jsonb_array_elements(t->'fees')), '[]'::jsonb) = d->'complete_fee_ids'
   AND (SELECT count(DISTINCT value->>'id') FROM jsonb_array_elements(t->'fees')) = jsonb_array_length(t->'fees'), false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 quote or fee evidence';
  END IF;
  FOR v IN SELECT value FROM jsonb_array_elements(t->'fees') LOOP
   IF NOT COALESCE(jsonb_typeof(v->'amount') = 'string' AND length(v->>'amount') <= 128
    AND v->>'amount' ~ '^(0|[1-9][0-9]*)(\.[0-9]+)?$' AND (v->>'amount')::numeric >= 0
    AND v->>'type' IN ('REMIT_BANK_FEE','REMIT_BANK_FEE_LOCAL','REMIT_BANK_FEE_SWIFT') AND v->>'calculation' = 'FIXED'
    AND v->>'currency' = 'USD' AND v->>'payer' = 'SENDER' AND v->>'collection' = 'USD_WALLET_ADDITIONAL'
    AND v->>'evidence_id' = cfg->>'id', false) THEN
    RAISE EXCEPTION 'Invalid provider-returned V2 authorized fee';
   END IF;
  END LOOP;
 ELSE
  -- Preserve the original contract's exact equation; no tolerance or rounding.
  IF NOT COALESCE((t->>'recipient_net')::numeric = (t->>'principal')::numeric * (t#>>'{fx,rate}')::numeric, false) THEN
   RAISE EXCEPTION 'Invalid verified V2 authority projection';
  END IF;
 END IF;

 -- All original D4.4 financial, request, deadline and identity checks remain.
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
  AND (jsonb_array_length(t->'fees') > 0 OR fx_only) AND (t->>'principal')::numeric > 0
  AND (t->>'total_usd_debit')::numeric = (t->>'principal')::numeric +
      COALESCE((SELECT sum((f->>'amount')::numeric) FROM jsonb_array_elements(t->'fees') f), 0)
  AND (t->>'recipient_net')::numeric = (t->>'recipient_gross')::numeric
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
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('D5.1H financial authority history is forward-only; restoring the old guard requires Technical Lead review.');
    }
};
