<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Additive SWIFT semantics; LOCAL history, graph triggers and admission state remain intact. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION nium_v2_swift_json(v jsonb) RETURNS text LANGUAGE plpgsql IMMUTABLE STRICT AS $$
DECLARE result text;
BEGIN
 CASE jsonb_typeof(v)
 WHEN 'object' THEN SELECT '{' || COALESCE(string_agg(to_json(key)::text || ':' || nium_v2_swift_json(value), ',' ORDER BY key COLLATE "C"),'') || '}' INTO result FROM jsonb_each(v);
 WHEN 'array' THEN SELECT '[' || COALESCE(string_agg(nium_v2_swift_json(value), ',' ORDER BY ord),'') || ']' INTO result FROM jsonb_array_elements(v) WITH ORDINALITY a(value,ord);
 ELSE result := v::text;
 END CASE;
 RETURN result;
END $$;
CREATE OR REPLACE FUNCTION nium_v2_swift_hash(v jsonb) RETURNS text LANGUAGE plpgsql IMMUTABLE STRICT AS $$
DECLARE result text := ''; ch text; cp integer;
BEGIN
 FOR ch IN SELECT regexp_split_to_table(nium_v2_swift_json(v), '') LOOP
  cp := ascii(ch);
  IF cp < 128 THEN result := result || ch;
  ELSIF cp <= 65535 THEN result := result || chr(92) || 'u' || lpad(to_hex(cp),4,'0');
  ELSE
   cp := cp - 65536;
   result := result || chr(92) || 'u' || to_hex(55296 + cp / 1024) || chr(92) || 'u' || to_hex(56320 + cp % 1024);
  END IF;
 END LOOP;
 RETURN encode(sha256(convert_to(result,'UTF8')),'hex');
END $$;

CREATE OR REPLACE FUNCTION nium_v2_swift_php_string(v text) RETURNS text LANGUAGE plpgsql IMMUTABLE STRICT AS $$
DECLARE result text := ''; ch text; cp integer;
BEGIN
 FOR ch IN SELECT regexp_split_to_table(replace(to_json(v)::text, '/', chr(92) || '/'), '') LOOP
  cp := ascii(ch);
  IF cp < 128 THEN result := result || ch;
  ELSIF cp <= 65535 THEN result := result || chr(92) || 'u' || lpad(to_hex(cp),4,'0');
  ELSE
   cp := cp - 65536;
   result := result || chr(92) || 'u' || to_hex(55296 + cp / 1024) || chr(92) || 'u' || to_hex(56320 + cp % 1024);
  END IF;
 END LOOP;
 RETURN result;
END $$;
CREATE OR REPLACE FUNCTION nium_v2_swift_hash_instruction(v jsonb) RETURNS text LANGUAGE sql IMMUTABLE STRICT AS $$
 SELECT encode(sha256(convert_to('{"purposeCode":' || nium_v2_swift_php_string(v->>'purposeCode')
  || ',"sourceOfFunds":' || nium_v2_swift_php_string(v->>'sourceOfFunds')
  || ',"customerComments":' || nium_v2_swift_php_string(v->>'customerComments') || '}', 'UTF8')),'hex');
$$;
CREATE OR REPLACE FUNCTION nium_v2_assert_swift_authority(NEW nium_dynamic_verified_authorities) RETURNS void LANGUAGE plpgsql AS $$
DECLARE d jsonb := NEW.document; s jsonb := d#>'{terms,scope}'; t jsonb := d->'terms';
 calculation text := d->>'calculation'; v jsonb; r jsonb; q jsonb; p jsonb; cfg jsonb; assignment jsonb;
 absence jsonb := t->'fee_absence'; fx_only boolean := t ? 'fee_absence';
 k text; scope_json text; scope_ascii text := ''; scope_digest text; ch text; cp integer;
 seen_ids text[] := '{}'; seen_kinds text[] := '{}'; projected_evidence jsonb;
BEGIN
 IF NOT COALESCE(jsonb_typeof(d) = 'object'
  AND d ?& ARRAY['version','authority','execution','fx_requirement','issued_at','request_sha256','context_sha256','fee_plan','complete_fee_ids','calculation','fx_fee_treatment','currency_scales','evidence_references','terms']
  AND (d - ARRAY['version','authority','execution','fx_requirement','issued_at','request_sha256','context_sha256','fee_plan','complete_fee_ids','calculation','fx_fee_treatment','currency_scales','evidence_references','terms']) = '{}'::jsonb
  AND jsonb_typeof(d->'context_sha256') = 'string' AND d->>'context_sha256' ~ '^[a-f0-9]{64}$'
  AND jsonb_typeof(d->'fee_plan') = 'object' AND (d->'fee_plan') ?& ARRAY['id','version','assignment_evidence_id','configuration_evidence_id']
  AND ((d->'fee_plan') - ARRAY['id','version','assignment_evidence_id','configuration_evidence_id']) = '{}'::jsonb
  AND jsonb_typeof(NEW.request->'remittance') = 'object'
  AND (NEW.request->'remittance') ?& ARRAY['purposeCode','sourceOfFunds','customerComments']
  AND ((NEW.request->'remittance') - ARRAY['purposeCode','sourceOfFunds','customerComments']) = '{}'::jsonb, false) THEN
  RAISE EXCEPTION 'Invalid SWIFT authority envelope or remittance';
 END IF;
 FOR k, v IN SELECT key,value FROM jsonb_each(NEW.request->'remittance') LOOP
  IF NOT COALESCE(jsonb_typeof(v) = 'string' AND octet_length(v#>>'{}') BETWEEN 1 AND 255
   AND btrim(v#>>'{}') = v#>>'{}' AND (v#>>'{}') !~ '[[:cntrl:]]',false) THEN
   RAISE EXCEPTION 'Invalid SWIFT remittance field';
  END IF;
 END LOOP;
 -- Existing instruction hashing deliberately uses insertion order and PHP's escaped slashes.
 IF t->>'instruction_sha256' IS DISTINCT FROM nium_v2_swift_hash_instruction(NEW.request->'remittance') THEN
  RAISE EXCEPTION 'Invalid SWIFT remittance digest';
 END IF;
 IF NOT COALESCE(jsonb_typeof(t) = 'object' AND t ?& ARRAY['scope','amount_mode','input_amount','instruction_sha256','principal','provider_instruction','fees','origin_service_fee_usd','origin_fx_markup','fx','total_usd_debit','fee_configuration','evidence','valid_until','fee_absence','financial_semantics_version','quoted_destination_amount','destination_amount_semantics','recipient_net','net_amount_guarantee','intermediary_deductions','swift_fee','disclosure_version']
  AND (t - ARRAY['scope','amount_mode','input_amount','instruction_sha256','principal','provider_instruction','fees','origin_service_fee_usd','origin_fx_markup','fx','total_usd_debit','fee_configuration','evidence','valid_until','fee_absence','financial_semantics_version','quoted_destination_amount','destination_amount_semantics','recipient_net','net_amount_guarantee','intermediary_deductions','swift_fee','disclosure_version']) = '{}'::jsonb
  AND t->>'financial_semantics_version' = 'NIUM_SWIFT_SHA_PAYOUT_V1'
  AND calculation = 'NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1'
  AND s->>'payout_rail' = 'SWIFT' AND t->'recipient_net' = 'null'::jsonb
  AND t->>'destination_amount_semantics' = 'INSTRUCTED_PAYOUT'
  AND t->>'net_amount_guarantee' = 'NOT_GUARANTEED'
  AND t->>'intermediary_deductions' = 'UNKNOWN_MAY_REDUCE_PAYOUT'
  AND t->>'disclosure_version' = 'SWIFT_SHA_NET_UNCERTAIN_V1'
  AND t->'swift_fee' = '{"effective_type":"SHA","wire_mode":"OMIT_PROVIDER_DEFAULT","contract_reference":"NIUM_OPENAPI_2026_11_23#/components/schemas/Payout/properties/swiftFeeType","snapshot_sha256":"8c300162f0b71426bbb8ee6f03f05353ffb67ee326f47c07d57e26a751a5a084"}'::jsonb
  AND t->'fees' = '[]'::jsonb AND d->'complete_fee_ids' = '[]'::jsonb
  AND t->>'origin_service_fee_usd' = '0' AND t->>'origin_fx_markup' = '0'
  AND NEW.request->>'financial_semantics_version' = 'NIUM_SWIFT_SHA_PAYOUT_V1'
  AND NEW.request ?& ARRAY['scope','amount_mode','input_amount','instruction_sha256','remittance','financial_semantics_version']
  AND (NEW.request - ARRAY['scope','amount_mode','input_amount','instruction_sha256','remittance','financial_semantics_version']) = '{}'::jsonb
  AND NEW.quote_consumption_key = encode(sha256(convert_to('[' || (s->>'provider_id') || ','
   || nium_v2_swift_php_string(s->>'environment') || ',' || nium_v2_swift_php_string(s->>'client') || ','
   || nium_v2_swift_php_string(s->>'customer') || ',' || nium_v2_swift_php_string(t#>>'{fx,quote_id}') || ']', 'UTF8')),'hex')
  AND NEW.fingerprint = nium_v2_swift_hash(d)
  AND NEW.request_fingerprint = nium_v2_swift_hash(NEW.request - 'remittance')
  AND jsonb_typeof(d->'currency_scales') = 'object' AND d#>'{currency_scales,USD}' = '2'::jsonb
  AND ((d->'currency_scales') - ARRAY['USD',s->>'destination_currency']) = '{}'::jsonb
  AND jsonb_typeof((d->'currency_scales')->(s->>'destination_currency')) = 'number'
  AND ((d->'currency_scales')->>(s->>'destination_currency')) ~ '^[0-8]$'
  AND t->>'total_usd_debit' = t->>'principal'
  AND t#>>'{fx,source_amount}' = t->>'principal'
  AND t#>>'{fx,destination_amount}' = t->>'quoted_destination_amount'
  AND t->>'input_amount' = CASE t->>'amount_mode' WHEN 'SOURCE_AMOUNT' THEN t->>'principal' WHEN 'DESTINATION_AMOUNT' THEN t->>'quoted_destination_amount' ELSE NULL END
  AND t->>'instruction_sha256' ~ '^[a-f0-9]{64}$'
  AND jsonb_typeof(t->'provider_instruction') = 'object'
  AND (t->'provider_instruction') ?& ARRAY['currency','amount']
  AND ((t->'provider_instruction') - ARRAY['currency','amount']) = '{}'::jsonb
  AND jsonb_typeof(t->'fx') = 'object' AND (t->'fx') ?& ARRAY['quote_id','rate','source_amount','destination_amount','expires_at','evidence_id']
  AND ((t->'fx') - ARRAY['quote_id','rate','source_amount','destination_amount','expires_at','evidence_id']) = '{}'::jsonb
  AND jsonb_typeof(t->'fee_configuration') = 'object' AND (t->'fee_configuration') ?& ARRAY['evidence_id','fingerprint']
  AND ((t->'fee_configuration') - ARRAY['evidence_id','fingerprint']) = '{}'::jsonb, false) THEN
  RAISE EXCEPTION 'Invalid SWIFT financial semantics';
 END IF;
 FOR k IN SELECT unnest(ARRAY['principal','total_usd_debit','quoted_destination_amount','input_amount']) LOOP
  IF NOT COALESCE(jsonb_typeof(t->k) = 'string' AND t->>k ~ '^(0|[1-9][0-9]{0,11})(\.[0-9]{1,8})?$'
    AND (t->>k)::numeric > 0 AND trim_scale((t->>k)::numeric)::text = t->>k, false) THEN RAISE EXCEPTION 'Invalid SWIFT money token'; END IF;
 END LOOP;
 IF NOT COALESCE(scale(trim_scale((t->>'principal')::numeric)) <= 2
   AND scale(trim_scale((t->>'quoted_destination_amount')::numeric)) <= ((d->'currency_scales')->>(s->>'destination_currency'))::integer
   AND scale(trim_scale((t#>>'{provider_instruction,amount}')::numeric)) <= 2, false) THEN
  RAISE EXCEPTION 'Invalid SWIFT monetary precision';
 END IF;
 IF fx_only THEN
  IF NOT COALESCE(calculation = 'NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1'
   AND jsonb_typeof(absence) = 'object'
   AND absence ?& ARRAY['version','configuration_sha256','plan_reference','source_currency','destination_currency',
     'payout_method','clarification','selection_basis','provider_customer_assignment','fee_scope','swift_fee']
   AND (absence - ARRAY['version','configuration_sha256','plan_reference','source_currency','destination_currency',
     'payout_method','clarification','selection_basis','provider_customer_assignment','fee_scope','swift_fee']) = '{}'::jsonb
   AND absence->>'version' = 'NIUM_FX_ONLY_WALLET_FEES_V2' AND absence->>'fee_scope' = 'WALLET_ONLY' AND absence->'swift_fee' = '{"effective_type":"SHA","wire_mode":"OMIT_PROVIDER_DEFAULT","contract_reference":"NIUM_OPENAPI_2026_11_23#/components/schemas/Payout/properties/swiftFeeType","snapshot_sha256":"8c300162f0b71426bbb8ee6f03f05353ffb67ee326f47c07d57e26a751a5a084"}'::jsonb
   AND absence->>'configuration_sha256' ~ '^[a-f0-9]{64}$'
   AND absence->>'configuration_sha256' = t#>>'{fee_configuration,fingerprint}'
   AND absence->>'plan_reference' ~ ('^' || (absence->>'configuration_sha256') || '#response\[[0-9]+\]$')
   AND d#>>'{fee_plan,version}' = absence->>'configuration_sha256'
   AND absence->>'plan_reference' = d#>>'{fee_plan,id}'
   AND absence->>'source_currency' = 'USD' AND absence->>'destination_currency' = s->>'destination_currency'
   AND absence->>'payout_method' = 'SWIFT' AND s->>'payout_rail' = 'SWIFT'
   AND absence->>'clarification' = 'NIUM_SUPPORT_1199310_OPERATOR_SUPPLIED_2026_12_02'
   AND absence->>'selection_basis' = 'BUSINESS_OWNER_COMMON_DEFAULT_POLICY'
   AND absence->>'provider_customer_assignment' = 'UNVERIFIED'
   AND t->'fees' = '[]'::jsonb AND d->'complete_fee_ids' = '[]'::jsonb, false) THEN
   RAISE EXCEPTION 'Invalid FX-only V2 absence evidence';
  END IF;
 END IF;
 -- NULL and unknown calculation labels must never fall through to a permissive branch.
 IF NOT COALESCE(jsonb_typeof(d->'calculation') = 'string' AND calculation IN
  ('FIXED_USD_FEES_EXACT_QUOTED_RATE_V1','NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1'), false) THEN
  RAISE EXCEPTION 'Invalid verified V2 authority calculation contract';
 END IF;

 IF calculation = 'NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1' THEN
  IF NOT COALESCE(jsonb_typeof(s) = 'object' AND jsonb_typeof(t->'fx') = 'object'
   AND jsonb_typeof(t->'fees') = 'array' AND jsonb_typeof(d->'evidence_references') = 'array'
   AND jsonb_typeof(t->'evidence') = 'array' AND jsonb_typeof(d->'complete_fee_ids') = 'array', false) THEN
   RAISE EXCEPTION 'Invalid provider-returned V2 authority structure';
  END IF;
  -- Validate tokens before numeric comparisons: no floats, exponents, NaN, NULL or coercion.
  FOR v IN SELECT value FROM jsonb_array_elements(jsonb_build_array(t->'principal', t->'quoted_destination_amount', t->'total_usd_debit', t->'input_amount', t#>'{fx,source_amount}',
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
   AND (t->>'quoted_destination_amount')::numeric = (t#>>'{fx,destination_amount}')::numeric
   AND jsonb_typeof(t#>'{fx,quote_id}') = 'string' AND t#>>'{fx,quote_id}' ~ '^[A-Za-z0-9_-]{1,100}$'
   AND ((t->>'amount_mode' = 'SOURCE_AMOUNT' AND t#>>'{provider_instruction,currency}' = 'USD'
     AND (t#>>'{provider_instruction,amount}')::numeric = (t->>'principal')::numeric)
    OR (t->>'amount_mode' = 'DESTINATION_AMOUNT' AND t#>>'{provider_instruction,currency}' = s->>'destination_currency'
     AND (t#>>'{provider_instruction,amount}')::numeric = (t->>'quoted_destination_amount')::numeric)), false) THEN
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
  AND s->>'destination_currency' <> 'USD' AND s->>'payout_rail' = 'SWIFT'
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
  AND ((t->>'amount_mode' = 'SOURCE_AMOUNT' AND (t->>'input_amount')::numeric = (t->>'total_usd_debit')::numeric)
    OR (t->>'amount_mode' = 'DESTINATION_AMOUNT' AND (t->>'input_amount')::numeric = (t->>'quoted_destination_amount')::numeric)), false) THEN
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
 RETURN;
END;
$$;
CREATE OR REPLACE FUNCTION nium_v2_authority_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE d jsonb := NEW.document; s jsonb := d#>'{terms,scope}'; t jsonb := d->'terms';
 calculation text := d->>'calculation'; v jsonb; r jsonb; q jsonb; p jsonb; cfg jsonb; assignment jsonb;
 absence jsonb := t->'fee_absence'; fx_only boolean := t ? 'fee_absence';
 k text; scope_json text; scope_ascii text := ''; scope_digest text; ch text; cp integer;
 seen_ids text[] := '{}'; seen_kinds text[] := '{}'; projected_evidence jsonb;
BEGIN
 IF s->>'payout_rail' = 'SWIFT' THEN
  PERFORM nium_v2_assert_swift_authority(NEW);
  RETURN NEW;
 END IF;
 IF t ?| ARRAY['financial_semantics_version','quoted_destination_amount','destination_amount_semantics',
   'net_amount_guarantee','intermediary_deductions','swift_fee','disclosure_version']
  OR calculation = 'NIUM_PROVIDER_RETURNED_SWIFT_PAYOUT_V1' THEN
  RAISE EXCEPTION 'LOCAL cannot carry SWIFT semantics';
 END IF;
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
CREATE OR REPLACE FUNCTION nium_v2_assert_financial(intent_key uuid) RETURNS void LANGUAGE plpgsql AS $$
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
     AND (actual#>>'{destination,amount}')::numeric = (CASE WHEN t#>>'{scope,payout_rail}' = 'SWIFT' AND t->>'financial_semantics_version' = 'NIUM_SWIFT_SHA_PAYOUT_V1' THEN t->>'quoted_destination_amount' WHEN t#>>'{scope,payout_rail}' = 'LOCAL' AND NOT (t ? 'financial_semantics_version') THEN t->>'recipient_net' ELSE NULL END)::numeric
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
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Dynamic SWIFT financial history is forward-only; retain readers and recovery.');
    }
};
