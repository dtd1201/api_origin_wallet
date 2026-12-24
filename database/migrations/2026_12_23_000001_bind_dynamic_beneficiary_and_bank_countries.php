<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Country-only extension of the existing LOCAL/SWIFT authority validators. No record rewrites. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;
        foreach (['nium_v2_assert_swift_authority(nium_dynamic_verified_authorities)', 'nium_v2_authority_insert()'] as $signature) {
            $row = DB::selectOne('SELECT pg_get_functiondef(to_regprocedure(?)) AS definition', [$signature]);
            if (! is_string($row?->definition)) throw new RuntimeException('BF38.03 authority validator is missing.');
            $sql = $row->definition;
            // Each replacement must match once. Unrecognized installed validators require review.
            $sql = $this->replaceOnce($sql,
                "'source_currency','destination_country','destination_currency','payout_rail']) = '{}'::jsonb",
                "'source_currency','destination_country','destination_currency','payout_rail',\n"
                    ."    'country_binding_version','beneficiary_country','bank_country']) = '{}'::jsonb");
            $sql = $this->replaceOnce($sql,
                '  FOR k, v IN SELECT key, value FROM jsonb_each(s) LOOP',
                <<<'SQL'
  -- Missing extension means historical V1. Any extension requires the entire V2 tuple.
  IF s ?| ARRAY['country_binding_version','beneficiary_country','bank_country'] THEN
   IF NOT COALESCE(s ?& ARRAY['country_binding_version','beneficiary_country','bank_country']
    AND jsonb_typeof(s->'country_binding_version') = 'number' AND s->>'country_binding_version' = '2'
    AND jsonb_typeof(s->'beneficiary_country') = 'string' AND s->>'beneficiary_country' ~ '^[A-Z]{2}$'
    AND ((s->'bank_country' = 'null'::jsonb) OR
      (jsonb_typeof(s->'bank_country') = 'string' AND s->>'bank_country' ~ '^[A-Z]{2}$'))
    AND s->>'destination_country' = COALESCE(s->>'bank_country', s->>'beneficiary_country'), false) THEN
    RAISE EXCEPTION 'Invalid Dynamic V2 country binding';
   END IF;
  END IF;
  FOR k, v IN SELECT key, value FROM jsonb_each(s) LOOP
SQL);
            $sql = $this->replaceOnce($sql,
                "   IF k = ANY(ARRAY['owner_id','provider_id','provider_account_id','balance_id','beneficiary_id']) THEN",
                <<<'SQL'
   IF k = 'country_binding_version' THEN
    IF jsonb_typeof(v) IS DISTINCT FROM 'number' OR v#>>'{}' IS DISTINCT FROM '2' THEN RAISE EXCEPTION 'Invalid Dynamic country version'; END IF;
   ELSIF k = 'bank_country' AND v = 'null'::jsonb THEN
    NULL; -- Preserve the documented raw-null destination fallback.
   ELSIF k = ANY(ARRAY['owner_id','provider_id','provider_account_id','balance_id','beneficiary_id']) THEN
SQL);
            $sql = $this->replaceOnce($sql,
                "AND b.country_code = s->>'destination_country'",
                <<<'SQL'
AND ((NOT (s ? 'country_binding_version') AND b.country_code = s->>'destination_country')
    OR (s->'country_binding_version' = '2'::jsonb AND b.country_code = s->>'beneficiary_country'
      AND b.bank_country_code IS NOT DISTINCT FROM s->>'bank_country'
      AND COALESCE(b.bank_country_code, b.country_code) = s->>'destination_country'))
SQL);
            DB::unprepared($sql);
        }
        // Candidate snapshots and CONTROLLED preparation have independent identity triggers too.
        foreach (['nium_fin_v2_snapshot_insert()' => "NEW.snapshot#>'{terms,scope}'",
            'nium_live_grant_insert()' => 'NEW.scope'] as $signature => $scope) {
            $row = DB::selectOne('SELECT pg_get_functiondef(to_regprocedure(?)) AS definition', [$signature]);
            if (! is_string($row?->definition)) throw new RuntimeException('BF38.03 country identity validator is missing.');
            $sql = $this->replaceOnce($row->definition, "BEGIN\n", "DECLARE s jsonb := {$scope};\nBEGIN\n".<<<'SQL'
 IF s ?| ARRAY['country_binding_version','beneficiary_country','bank_country'] THEN
  IF NOT COALESCE(s ?& ARRAY['country_binding_version','beneficiary_country','bank_country']
   AND jsonb_typeof(s->'country_binding_version') = 'number' AND s->>'country_binding_version' = '2'
   AND jsonb_typeof(s->'beneficiary_country') = 'string' AND s->>'beneficiary_country' ~ '^[A-Z]{2}$'
   AND ((s->'bank_country' = 'null'::jsonb) OR
     (jsonb_typeof(s->'bank_country') = 'string' AND s->>'bank_country' ~ '^[A-Z]{2}$'))
   AND s->>'destination_country' = COALESCE(s->>'bank_country', s->>'beneficiary_country'), false) THEN
   RAISE EXCEPTION 'Invalid Dynamic V2 country binding';
  END IF;
 END IF;

SQL);
            $sql = $this->replaceOnce($sql, $signature === 'nium_fin_v2_snapshot_insert()'
                ? "AND b.country_code = (NEW.snapshot#>>'{terms,scope,destination_country}')"
                : "AND b.country_code = NEW.scope->>'destination_country'", <<<'SQL'
AND ((NOT (s ? 'country_binding_version') AND b.country_code = s->>'destination_country')
    OR (s->'country_binding_version' = '2'::jsonb AND b.country_code = s->>'beneficiary_country'
      AND b.bank_country_code IS NOT DISTINCT FROM s->>'bank_country'
      AND COALESCE(b.bank_country_code, b.country_code) = s->>'destination_country'))
SQL);
            DB::unprepared($sql);
        }
    }

    private function replaceOnce(string $source, string $before, string $after): string
    {
        if (substr_count($source, $before) !== 1) throw new RuntimeException('BF38.03 authority validator differs; review required.');
        return str_replace($before, $after, $source);
    }

    public function down(): void
    {
        throw new RuntimeException('Dynamic country bindings are forward-only; retain historical readers and recovery.');
    }
};
