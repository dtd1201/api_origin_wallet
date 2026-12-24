# VA02E.1B — Consolidated PostgreSQL Regression Stabilization

Status: **IMPLEMENTED_PENDING_TEST**.

The regression fixtures now use the production-compatible PostgreSQL contracts. No application runtime, migration, BF37.12 regression, frontend or financial workflow source was changed. PHP lint passed for 21 changed/new PHP files; whitespace checks are clean. No PHPUnit, migration, database reset, live provider request, commit/push or deployment was executed during this task. Behavioral results remain pending the operator runs below.

## Complete log classification

Read `/tmp/va02e1-regression.log` directly, including all 90 numbered errors and all 189 numbered failures, their exception chains and assertion differences. Log: 3,415 lines; SHA256 `20d639369856eb3ad663cfd6f09854107025f020d0ba410f2320fb73bbf9da1e`. The operator result is 635 tests / 4,386 assertions / 90 errors / 189 failures. The appendix maps every numbered error/failure to a classification; none is omitted or counted twice.

| Classification | Errors | Failures | Source-supported cause / correction |
| --- | ---: | ---: | --- |
| EVIDENCE_PG | 56 | 0 | Direct `NiumEvidencePersistenceException` with `OwnerLockContractViolation` caused by SQLite. `ProviderHttpClient::logNiumRequest()` calls `OwnerFirst::users()`; `PostgresOwnerFirstTransactions::run()` correctly requires PostgreSQL. Use guarded BF36 fixtures. |
| PREFLIGHT_EVIDENCE | 16 | 0 | Legacy `captureBaseline()` catches failed authenticated GET/evidence persistence and marks preflight incomplete; `NiumPaymentIdService` correctly refuses POST. Use PostgreSQL; retain preflight and evidence checks. |
| MISSING_LOG | 13 | 0 | Single-dispatch transport cannot commit its API/evidence log on SQLite, so contradictory-response tests cannot retrieve `ApiRequestLog`. Correct the database fixture, not the response acceptance rules. |
| HELD_SCOPE | 2 | 0 | First assignment remains unresolved after failed evidence persistence; a second sequential assignment correctly cannot take its scope. Preserve scope fencing. |
| MISSING_DETAIL | 2 | 0 | Enrichment GET evidence fails before detail persistence; overlapping/expired-worker tests then cannot find the expected detail. Preserve worker fencing and use PostgreSQL. |
| SESSION_LOCK | 1 | 0 | Historical webhook processing explicitly requires PostgreSQL session advisory locks. SQLite cannot exercise this contract. |
| EVIDENCE_DOWNSTREAM | 0 | 84 | Command errors, pagination stopping at page one, manual-review/pending differences, zero persisted exchanges, enrichment `pending`/`read_failed`, and 429 retry scheduling. These paths depend on successfully persisted authenticated GET/POST evidence; SQLite stops them earlier. |
| MFA_FIXTURE | 0 | 100 | Independently outdated authentication fixtures: tokens have only hash/expiry, without audience, confirmed factor, epoch/version and MFA verification. Real `AuthenticateApiToken` / `AuthTokenEligibility` reject them with 401 before VA code. PostgreSQL alone would not fix these. |
| OWNER_GUARD_MESSAGE | 0 | 2 | Recovery now reaches `OwnerFirst::outside()` before the old VA-specific guard. Assert the specific current owner-contract exception/message while retaining rollback, unchanged receipt/assignment, no HTTP and successful later top-level recovery assertions. |
| ALLOCATION_GUARD_MESSAGE | 0 | 3 | Existing allocation admission now reports distinct production-disabled, account/corridor and worker-cutover reasons instead of the old generic `inactive` text. Assert the exact current rejection and preserve zero request/HTTP assertions. |
| **Total** | **90** | **189** | **279 classified entries** |

The 84 downstream failures are classified from their actual assertion locations and the source paths that precede them, not merely from the exception name. In particular, 429 cooldown scheduling cannot be checked until the authenticated 429 exchange survives evidence persistence; without it the worker enters generic read-failure backoff. A PostgreSQL rerun is still necessary to expose any later assertion failure masked by this environment failure. This report does not claim that source inspection establishes all 635 cases will pass.

Additional PostgreSQL porting issues found by inspection, beyond the original SQLite log: the audit test's synthetic `CREATE TRIGGER ... RAISE(ABORT)` is SQLite-only; whole-schema cleanup must include trigger functions and append-only tables; a test-wide transaction cannot enclose OwnerFirst roots/provider I/O; Production-mode test switches must be restored before guarded test cleanup. All are addressed in test source.

No genuine VA02A/VA02C runtime defect is demonstrated by this log/source review. The 100 MFA and five message-contract failures are existing fixture/baseline incompatibilities independent of external VA bank projection. Runtime was consequently left intact.

## Fixture changes and preserved assertions

All 17 database-backed suites from the failed 18-suite command now use `Tests\Support\Bf36DisposablePostgres`. Sixteen use its full migration lifecycle. `NiumVirtualAccountSafetyLedgerMigrationTest` uses the same exact guarded reset method but deliberately builds its minimal legacy schema and applies the two historical migrations in the test body; applying the entire migration history first would invalidate that additive-upgrade scenario. The eighteenth suite, `NiumVirtualAccountAssignmentContractTest`, remains a pure PHPUnit unit test with no database lifecycle.

All hardcoded SQLite connection overrides in these suites are removed. The eligibility read suite also replaces `RefreshDatabase`: that trait's ambient transaction would conflict with the consolidated production-compatible execution model. The shared BF36 harness itself is unchanged, including its destructive-operation guards.

`CreatesNiumVirtualAccountApiTokens` builds synthetic local authenticated sessions using a real persisted TOTP factor and correctly bound API token. The token uses the database user's epoch, factor ID/version, verified timestamp and correct portal audience; it does not mock authentication or disable any middleware. Its synthetic secret uses the established string-encryption format. The shared VA ledger/discovery fixtures and standalone VA API suites use it. The separate VA-ledger PostgreSQL suite changes only its one Admin API token fixture; its cluster guard and concurrency implementation are unchanged.

Permission-denied actors now reach authorization as authenticated Admins: the webhook retry fixture uses `support_agent` without `providers.sync`; the discovery read fixture uses a recognized, unprivileged test Admin role without `users.view`. The meaningful 403 expectations remain. Anonymous requests retain 401; cross-customer banking reads retain 403. No status expectation was changed to mask a defect.

The selective POST-log failure is now a PostgreSQL function/BEFORE trigger, installed with `DB::unprepared()` because it contains multiple DDL statements. GET logs can still persist, POST-log insertion still fails, and the existing UNKNOWN/no-repost assertions remain. Cleanup drops that test-only function/trigger with the guarded schema.

Commit-uncertainty tests now additionally reconnect to PostgreSQL and verify the durable dispatch attempt count and CLAIMED/SUBMITTING state on either side of the commit, while retaining zero HTTP assertions. There is no SQLite-specific disappearance of the in-memory database to hide those rows.

All 635 existing reported cases are retained: no test method, dataset, meaningful status/ownership/financial assertion or race scenario was deleted or skipped. Existing tracked test-method inventories and static data-provider bodies were compared with repository source; no methods or datasets were removed/changed. VA02A/VA02C untracked tests were edited only at their setup/auth fixtures, with all case methods/providers retained. The only replaced diagnostic-message assertions are the five independently identified baseline mismatches above; their replacements are more specific, and the safety assertions remain. Runtime discovery ownership, Payment ID collision checks, null category, GLOBAL type, authenticated banking visibility and financial-authorization separation remain unchanged.

`NiumVirtualAccountDiscoveryPostgresTest` is byte-for-byte unchanged, including all independent races and VA02C legacy-writer/advisory-key cases. No existing BF37.12 test source changed.

## PostgreSQL initialization, boundaries and isolation

- Use the exact BF36 opt-in target: testing / pgsql / `/tmp/nium-bf36-pg.operator` / port 55483 / `nium_bf36_test` / role and session role `bf36_test`, empty DB URL, public schema and no prefix. Existing harness checks configuration and actual write-session database, role, server port, socket and schema before destructive SQL; wrong targets fail, not skip.
- Hold exclusive operator use of that disposable cluster during the command. Do not run separate schema-resetting test runners concurrently or use ParaTest. Independent worker connections/forks inside the existing concurrency cases remain required.
- The harness drops/recreates the disposable public schema before/after each case and runs migrations in filename order. This also removes PostgreSQL trigger functions and restarts identities; rollback/down() is unsuitable for append-only safety migrations. No Production data or shared integration database is a valid target.
- No RefreshDatabase/DatabaseTransactions outer transaction wraps these VA cases. Short actual application transactions commit before fake provider HTTP. Real `ProviderHttpClient` and authenticated operational evidence persistence remain in use. Existing fake request/ownership checks and rejection of stray HTTP remain.
- Use PostgreSQL 14+ and READ COMMITTED, not REPEATABLE READ. The existing Payment ID writer and discovery trigger independently reject incompatible isolation. VA02A's trigger and app advisory key stay unchanged; no extension or trigger bypass is added.
- Real session locks remain required for webhook processing. Existing independent PostgreSQL cases continue to disconnect before fork, create their own sessions and synchronize workers; no single-connection simulation is substituted.
- Cache is explicitly `array` for these isolated tests; unset database cache connection/lock overrides. Client GET budgets and provider cooldowns remain real rows, removed only with disposable schema cleanup. No real shared cache or Production cooldown is cleared.
- Existing enrichment/API frozen time, travel/backoff tests and Laravel time cleanup are retained. Queue settings are retained, including database-queue cases. Restore test-only `app()->environment('production')` switches to testing in the three applicable suite teardowns before the existing guard runs.
- PostgreSQL sequences need not roll back with failed inserts. Assertions continue to use persisted IDs/relationships and actual row counts, not assume gapless identities. No runtime sequence repair or financial update is introduced.

## Changed files

- `tests/Concerns/CreatesNiumVirtualAccountApiTokens.php`
- `tests/Concerns/CreatesNiumVirtualAccountDiscoveryFixtures.php`
- `tests/Concerns/CreatesNiumVirtualAccountLedgerFixtures.php`
- `tests/Feature/NiumLegacyVirtualAccountEvidenceTest.php`
- `tests/Feature/NiumPaymentIdServiceTest.php`
- `tests/Feature/NiumVirtualAccountBankDetailsProjectionTest.php`
- `tests/Feature/NiumVirtualAccountCorridorTest.php`
- `tests/Feature/NiumVirtualAccountDetailEnrichmentTest.php`
- `tests/Feature/NiumVirtualAccountDetailServiceTest.php`
- `tests/Feature/NiumVirtualAccountDiscoveryTest.php`
- `tests/Feature/NiumVirtualAccountEligibilityProjectionTest.php`
- `tests/Feature/NiumVirtualAccountLedgerReconciliationTest.php`
- `tests/Feature/NiumVirtualAccountLedgerWebhookTest.php`
- `tests/Feature/NiumVirtualAccountOperationApiTest.php`
- `tests/Feature/NiumVirtualAccountSafetyAuditTest.php`
- `tests/Feature/NiumVirtualAccountSafetyLedgerIsolationTest.php`
- `tests/Feature/NiumVirtualAccountSafetyLedgerMigrationTest.php`
- `tests/Feature/NiumVirtualAccountSafetyLedgerPostgresTest.php`
- `tests/Feature/NiumVirtualAccountSafetyLedgerTest.php`
- `tests/Feature/NiumVirtualAccountSingleDispatchTest.php`
- `tests/Feature/NiumVirtualAccountV1AdapterTest.php`
- `docs/audits/VA02E.1B-postgresql-regression-stabilization.md` — this report and exhaustive classification.

The 21 PHP files are test/fixture source only. No new runtime service, migration, schema change, financial workflow or frontend change is introduced. The assignment-contract unit suite, discovery independent PostgreSQL suite and shared BF36 harness need no source edits; they remain in the execution plan.

## Runtime SHA256 preservation

Compared every application file with the pre-VA02E.1B snapshot: **626/626 runtime PHP files unchanged**, with no new application file. Configuration, routes and migrations are also unchanged. Complete app manifest (sorted relative paths, `sha256sum` format with LF): SHA256 `ef91e327a67a4293b7602c81ca3795c2c4d5fb05bbd46589dc966466eb587215`.

- BF37.12G.2 manifest: **22/22 runtime entries match**.
- H.4 pre-VA snapshot: the same five previously documented VA02A files differ (Admin/User provider controllers, VA model, detail service and enrichment service); the four VA02A application additions remain. All other 617 H.4 application files match. No further difference is introduced here.
- VA02A manifest: 11/12 entries match directly; the model's historical `89c9bc07a82e5afe2364e34e600131bfafcadf903d704f15557a78978a8c7963` is superseded by the documented VA02C model hash `4dd535e8c0ad3095bab777d4d7e2fc177f29ad51003d1b3e3a07f76ac5696839`, which still matches.
- VA02A discovery migration remains `5b4c5b61a4b30d4a638dd61972c2da4e8febb12b221a7cdf422b2f0d9ab4b00f`.
- H.4 Standard USD SWIFT regression source remains `c6f7d5622fb24785af61d19ed9f7df66a3fdb421bfae165ff8fa5057e7b4b450`. All six BF37.12 suites retain their pre-task hashes.

These are workspace source comparisons, not deployed Production verification.

## Consolidated operator execution plan — not executed here

Run the BF36 batch once, then prepare/run the separate VA-ledger batch once. Do not repeat the obsolete SQLite batch or rerun the same VA suites individually first. BF37.12's six retained suites are included in the same BF36 invocation, so no additional overlapping BF36 run is needed.

The operator needs the already provisioned disposable BF36 cluster/role, PHP pgsql, pcntl and posix, local Composer dependencies, and no configuration cache pointing to another environment. The guard will reject an incorrect target. This batch includes all 18 original suites, the independent discovery suite and the six existing BF37.12 suites:

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array QUEUE_CONNECTION=sync \
 NIUM_BF36_PG_TESTS=1 NIUM_VA_LEDGER_PG_TESTS=0 \
 NIUM_VA_ALLOCATION_PAUSED=false NIUM_VA_PRODUCTION_ADMISSION_ENABLED=false \
 DB_CONNECTION=pgsql DB_HOST=/tmp/nium-bf36-pg.operator DB_PORT=55483 \
 DB_DATABASE=nium_bf36_test DB_USERNAME=bf36_test \
 DB_PASSWORD="${BF36_TEST_PASSWORD:-}" DB_URL='' \
 php vendor/bin/phpunit \
 tests/Feature/NiumVirtualAccountDiscoveryTest.php \
 tests/Feature/NiumVirtualAccountBankDetailsProjectionTest.php \
 tests/Feature/NiumPaymentIdServiceTest.php \
 tests/Feature/NiumVirtualAccountCorridorTest.php \
 tests/Feature/NiumVirtualAccountEligibilityProjectionTest.php \
 tests/Feature/NiumVirtualAccountSafetyLedgerTest.php \
 tests/Feature/NiumVirtualAccountSafetyLedgerMigrationTest.php \
 tests/Feature/NiumVirtualAccountSafetyLedgerIsolationTest.php \
 tests/Feature/NiumVirtualAccountSafetyAuditTest.php \
 tests/Feature/NiumVirtualAccountLedgerReconciliationTest.php \
 tests/Feature/NiumVirtualAccountLedgerWebhookTest.php \
 tests/Feature/NiumVirtualAccountSingleDispatchTest.php \
 tests/Feature/NiumVirtualAccountV1AdapterTest.php \
 tests/Feature/NiumLegacyVirtualAccountEvidenceTest.php \
 tests/Feature/NiumVirtualAccountOperationApiTest.php \
 tests/Feature/NiumVirtualAccountDetailServiceTest.php \
 tests/Feature/NiumVirtualAccountDetailEnrichmentTest.php \
 tests/Unit/NiumVirtualAccountAssignmentContractTest.php \
 tests/Feature/NiumVirtualAccountDiscoveryPostgresTest.php \
 tests/Feature/SharedWalletFundsAdmissionTest.php \
 tests/Feature/SharedWalletReservationAccountingTest.php \
 tests/Feature/NiumPaymentFlowResolverTest.php \
 tests/Feature/NiumDynamicBeneficiaryOptionsTest.php \
 tests/Feature/NiumStandardUsdSwiftAdmissionTest.php \
 tests/Feature/NiumBeneficiaryRequirementsServiceTest.php
```

### Separate VA-ledger cluster preparation and run

Keep its independent guard: database must be `nium_va_ledger_test` or `nium_va_ledger_test_hardened`, with a Unix socket under `/tmp/nium-va-ledger-pg.*`. Never redirect this suite to BF36. Provision a fresh disposable database/cluster for this invocation; this suite intentionally does not reset/truncate between tests. A rerun should use a fresh disposable target rather than remove append-only safety history. Full current migrations, including VA02A, are required before running it; original safety migrations alone are insufficient.

The following operator-only block assumes that dedicated cluster/database/role have already been created. It verifies both configuration and actual session identity, rejects existing scenario data, applies pending test migrations once and runs only the separate suite. It performs no reset, truncation or migration rollback. It is not a Production command and was not executed during this task.

```bash
cd /home/dtd1201/projects/api_origin_wallet
(
 unset DB_CACHE_CONNECTION DB_CACHE_LOCK_CONNECTION
 export APP_ENV=testing CACHE_STORE=array QUEUE_CONNECTION=sync
 export NIUM_BF36_PG_TESTS=0 NIUM_VA_LEDGER_PG_TESTS=1
 export NIUM_VA_ALLOCATION_PAUSED=false NIUM_VA_PRODUCTION_ADMISSION_ENABLED=false
 export DB_CONNECTION=pgsql DB_DATABASE=nium_va_ledger_test DB_URL=''
 export DB_HOST="${VA_LEDGER_PG_HOST:?set the dedicated /tmp/nium-va-ledger-pg.* socket}"
 export DB_PORT="${VA_LEDGER_PG_PORT:?set the dedicated cluster port}"
 export DB_USERNAME="${VA_LEDGER_PG_USER:?set the dedicated test role}"
 export DB_PASSWORD="${VA_LEDGER_PG_PASSWORD:-}"
 php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
    throw new RuntimeException('Independent concurrency coverage requires pcntl and posix.');
}
$db = Illuminate\Support\Facades\DB::connection();
$host = (string) $db->getConfig('host');
if (! $app->environment('testing') || getenv('NIUM_VA_LEDGER_PG_TESTS') !== '1'
    || $db->getDriverName() !== 'pgsql' || ! str_starts_with($host, '/tmp/nium-va-ledger-pg.')
    || ! in_array($db->getConfig('database'), ['nium_va_ledger_test', 'nium_va_ledger_test_hardened'], true)
    || filled($db->getConfig('url')) || $db->getTablePrefix() !== ''
    || $db->getConfig('search_path') !== 'public' || $db->transactionLevel() !== 0) {
    throw new RuntimeException('Refusing non-disposable VA-ledger migration target.');
}
if ($db->getPdo()->inTransaction()) throw new RuntimeException('Active PDO transaction.');
$id = $db->selectOne("SELECT current_database() AS db, current_user AS role, session_user AS session_role,
    current_setting('port') AS port, current_setting('unix_socket_directories') AS sockets,
    current_setting('transaction_isolation') AS isolation, current_schemas(false)::text AS schemas", [], false);
if ($id->db !== $db->getConfig('database') || $id->role !== $db->getConfig('username')
    || $id->session_role !== $db->getConfig('username') || $id->sockets !== $host
    || $id->port !== (string) $db->getConfig('port') || $id->isolation !== 'read committed'
    || ! in_array($id->schemas, ['{public}', '{}'], true)) {
    throw new RuntimeException('Actual session is not the expected isolated VA-ledger target.');
}
foreach (['users', 'nium_virtual_accounts', 'nium_virtual_account_operations', 'api_request_logs', 'webhook_events'] as $table) {
    if (Illuminate\Support\Facades\Schema::hasTable($table) && $db->table($table)->exists()) {
        throw new RuntimeException('Use a fresh disposable VA-ledger database; existing scenario data found.');
    }
}
exit(Illuminate\Support\Facades\Artisan::call('migrate', ['--database' => 'pgsql', '--force' => true]));
PHP
 test "$?" -eq 0 || exit 1
 php vendor/bin/phpunit tests/Feature/NiumVirtualAccountSafetyLedgerPostgresTest.php
)
```

The original separate suite's guard is preserved verbatim. The preparation check above adds protection to the operator migration step, since that step runs before the suite's own guard. No database connection or migration was made to validate this prepared block here.

## Checks and remaining validation

Executed source-only checks: PHP lint on all 21 changed/new PHP files and the prepared operator PHP block, `bash -n` on both operator blocks, `git diff --check`, explicit trailing-whitespace checks including untracked files, test method/provider source preservation and runtime SHA256 comparisons. All completed cleanly. Syntax checking did not execute the operator blocks. No PHPUnit result or PostgreSQL PASS is claimed.

There is no demonstrated runtime/provider-contract blocker requiring a safeguard bypass. Remaining validation is the operator's two isolated PostgreSQL batches. If a later assertion still fails after successful evidence persistence and valid API authentication, classify that new result on its own evidence rather than relabeling it as SQLite fallout. No manual financial correction or external provider inquiry is required for this fixture stabilization.

## Appendix — every numbered log entry

`E` and `F` refer to the original log's separately numbered Error and Failure sections. Dataset labels are retained; argument dumps are omitted. Group names refer to the classification table above.

| Log ID | Original test / dataset | Classification |
| --- | --- | --- |
| E1 | `NiumVirtualAccountDiscoveryTest::test_production_shaped_external_inventory_preserves_facts_and_has_no_assignment_or_money_side_effects` | EVIDENCE_PG |
| E2 | `NiumVirtualAccountDiscoveryTest::test_dry_run_is_default_and_apply_is_idempotent` | EVIDENCE_PG |
| E3 | `NiumVirtualAccountDiscoveryTest::test_existing_origin_assignment_and_requested_rail_are_preserved_exactly` | EVIDENCE_PG |
| E4 | `NiumVirtualAccountDiscoveryTest::test_multicurrency_complete_pages_import_all_without_currency_filters` | EVIDENCE_PG |
| E5 | `NiumVirtualAccountDiscoveryTest::test_empty_valid_listing_retains_existing_va_and_banking_details` | EVIDENCE_PG |
| E6 | `NiumVirtualAccountDiscoveryTest::test_null_does_not_erase_fields_and_conflicting_fields_require_review` | EVIDENCE_PG |
| E7 | `NiumVirtualAccountDiscoveryTest::test_sparse_details_can_be_enriched_without_creating_an_assignment_task` | EVIDENCE_PG |
| E8 | `NiumVirtualAccountDiscoveryTest::test_rate_limit_sets_durable_client_cooldown_without_va_mutations` | EVIDENCE_PG |
| E9 | `NiumVirtualAccountDiscoveryTest::test_existing_customer_read_api_exposes_authenticated_details_without_granting_financial_eligibility_or_http` | EVIDENCE_PG |
| E10 | `NiumVirtualAccountDiscoveryTest::test_another_customer_cannot_read_discovered_inventory` | EVIDENCE_PG |
| E11 | `NiumVirtualAccountDiscoveryTest::test_admin_read_projection_requires_existing_user_permission` | EVIDENCE_PG |
| E12 | `NiumVirtualAccountDiscoveryTest::test_identity_or_environment_switch_after_import_is_rejected_even_when_listing_is_empty` | EVIDENCE_PG |
| E13 | `NiumVirtualAccountBankDetailsProjectionTest::test_authenticated_external_bank_details_are_readable_without_financial_authorization_or_state_changes` | EVIDENCE_PG |
| E14 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "account name only"` | EVIDENCE_PG |
| E15 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "bank address only"` | EVIDENCE_PG |
| E16 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "bank names only"` | EVIDENCE_PG |
| E17 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "display bank name with established identifier fallback"` | EVIDENCE_PG |
| E18 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "routing pairs only"` | EVIDENCE_PG |
| E19 | `NiumVirtualAccountBankDetailsProjectionTest::test_missing_bank_facts_do_not_hide_other_authenticated_fields with data set "all banking facts"` | EVIDENCE_PG |
| E20 | `NiumVirtualAccountBankDetailsProjectionTest::test_incomplete_new_routing_observation_preserves_readable_verified_banking_details` | EVIDENCE_PG |
| E21 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #0` | EVIDENCE_PG |
| E22 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #1` | EVIDENCE_PG |
| E23 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #2` | EVIDENCE_PG |
| E24 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #3` | EVIDENCE_PG |
| E25 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #4` | EVIDENCE_PG |
| E26 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #5` | EVIDENCE_PG |
| E27 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #6` | EVIDENCE_PG |
| E28 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #7` | EVIDENCE_PG |
| E29 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #8` | EVIDENCE_PG |
| E30 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #9` | EVIDENCE_PG |
| E31 | `NiumVirtualAccountBankDetailsProjectionTest::test_revoked_or_changed_binding_hides_the_entire_external_record with data set #10` | EVIDENCE_PG |
| E32 | `NiumVirtualAccountBankDetailsProjectionTest::test_another_customer_cannot_read_authenticated_external_banking_fields` | EVIDENCE_PG |
| E33 | `NiumVirtualAccountBankDetailsProjectionTest::test_admin_api_exposes_the_same_authenticated_fields_but_does_not_grant_financial_eligibility` | EVIDENCE_PG |
| E34 | `NiumPaymentIdServiceTest::test_assign_payment_id_uses_v2_contract_and_persists_safe_virtual_account_reference` | PREFLIGHT_EVIDENCE |
| E35 | `NiumPaymentIdServiceTest::test_initialized_response_creates_pending_virtual_account_without_persisting_the_sentinel` | PREFLIGHT_EVIDENCE |
| E36 | `NiumVirtualAccountCorridorTest::test_nonselected_corridors_preserve_legacy_v2_get_and_post with data set #0` | PREFLIGHT_EVIDENCE |
| E37 | `NiumVirtualAccountCorridorTest::test_nonselected_corridors_preserve_legacy_v2_get_and_post with data set #1` | PREFLIGHT_EVIDENCE |
| E38 | `NiumVirtualAccountCorridorTest::test_nonselected_corridors_preserve_legacy_v2_get_and_post with data set #2` | PREFLIGHT_EVIDENCE |
| E39 | `NiumVirtualAccountCorridorTest::test_nonselected_corridors_preserve_legacy_v2_get_and_post with data set #3` | PREFLIGHT_EVIDENCE |
| E40 | `NiumVirtualAccountSafetyAuditTest::test_two_intentional_usd_assignments_persist_distinct_payment_ids` | PREFLIGHT_EVIDENCE |
| E41 | `NiumVirtualAccountSafetyAuditTest::test_retry_of_same_logical_assignment_does_not_repeat_provider_post` | PREFLIGHT_EVIDENCE |
| E42 | `NiumVirtualAccountSafetyAuditTest::test_detail_sync_selects_the_requested_payment_id_when_it_is_not_first` | EVIDENCE_PG |
| E43 | `NiumVirtualAccountSafetyAuditTest::test_ambiguous_post_timeout_retains_manual_review_without_retry_post` | PREFLIGHT_EVIDENCE |
| E44 | `NiumVirtualAccountSafetyAuditTest::test_get_after_initialized_post_retains_manual_review_without_another_provider_post` | PREFLIGHT_EVIDENCE |
| E45 | `NiumVirtualAccountSafetyAuditTest::test_evidence_persistence_failure_enters_unknown_and_blocks_repost` | PREFLIGHT_EVIDENCE |
| E46 | `NiumVirtualAccountSafetyAuditTest::test_failed_preflight_can_be_retried_before_the_first_provider_post` | PREFLIGHT_EVIDENCE |
| E47 | `NiumVirtualAccountSafetyAuditTest::test_artisan_command_remains_compatible_without_operation_option` | PREFLIGHT_EVIDENCE |
| E48 | `NiumVirtualAccountLedgerWebhookTest::test_missing_raw_provenance_on_historical_receipt_cannot_resolve_a_ledger` | SESSION_LOCK |
| E49 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "currencyCode"` | MISSING_LOG |
| E50 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "currency alias"` | MISSING_LOG |
| E51 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "conflicting aliases"` | MISSING_LOG |
| E52 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "category"` | MISSING_LOG |
| E53 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "type"` | MISSING_LOG |
| E54 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "client"` | MISSING_LOG |
| E55 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "wallet"` | MISSING_LOG |
| E56 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "customer"` | MISSING_LOG |
| E57 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "bank"` | MISSING_LOG |
| E58 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "case is not normalized"` | MISSING_LOG |
| E59 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "whitespace is not trimmed"` | MISSING_LOG |
| E60 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "present null"` | MISSING_LOG |
| E61 | `NiumVirtualAccountSingleDispatchTest::test_contradictory_success_stays_unresolved_in_transport_and_direct_ledger_resolution with data set "present non-string"` | MISSING_LOG |
| E62 | `NiumVirtualAccountSingleDispatchTest::test_sequential_usd_assignments_and_terminal_guards` | HELD_SCOPE |
| E63 | `NiumVirtualAccountV1AdapterTest::test_multiple_intentional_usd_v1_assignments_release_scope_sequentially` | HELD_SCOPE |
| E64 | `NiumLegacyVirtualAccountEvidenceTest::test_future_legacy_post_uses_committed_frozen_target_and_request_id_once` | PREFLIGHT_EVIDENCE |
| E65 | `NiumLegacyVirtualAccountEvidenceTest::test_same_operation_key_for_distinct_customers_uses_isolated_frozen_targets` | PREFLIGHT_EVIDENCE |
| E66 | `NiumLegacyVirtualAccountEvidenceTest::test_timeout_replay_uses_only_get_and_cannot_assign_a_listing_candidate` | PREFLIGHT_EVIDENCE |
| E67 | `NiumVirtualAccountDetailServiceTest::test_documented_routing_pairs_and_provider_type_are_preserved_without_mapping with data set #0` | EVIDENCE_PG |
| E68 | `NiumVirtualAccountDetailServiceTest::test_documented_routing_pairs_and_provider_type_are_preserved_without_mapping with data set #1` | EVIDENCE_PG |
| E69 | `NiumVirtualAccountDetailServiceTest::test_routing_pair_two_keeps_its_actual_type_instead_of_an_intermediary_label` | EVIDENCE_PG |
| E70 | `NiumVirtualAccountDetailServiceTest::test_absent_secondary_routing_and_full_bank_name_are_not_invented` | EVIDENCE_PG |
| E71 | `NiumVirtualAccountDetailServiceTest::test_first_insert_returns_persisted_nullable_columns_and_bank_display_fallback` | EVIDENCE_PG |
| E72 | `NiumVirtualAccountDetailServiceTest::test_payment_id_mismatch_does_not_adopt_another_va_or_clear_stored_details` | EVIDENCE_PG |
| E73 | `NiumVirtualAccountDetailServiceTest::test_requested_payment_id_can_be_on_a_later_documented_page` | EVIDENCE_PG |
| E74 | `NiumVirtualAccountDetailServiceTest::test_partial_response_keeps_complete_existing_pairs_and_nonempty_fields` | EVIDENCE_PG |
| E75 | `NiumVirtualAccountDetailServiceTest::test_partial_response_can_add_facts_without_overwriting_other_facts` | EVIDENCE_PG |
| E76 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set #0` | EVIDENCE_PG |
| E77 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "timeout"` | EVIDENCE_PG |
| E78 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "redirect"` | EVIDENCE_PG |
| E79 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "malformed JSON"` | EVIDENCE_PG |
| E80 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "wrong content type"` | EVIDENCE_PG |
| E81 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "missing content"` | EVIDENCE_PG |
| E82 | `NiumVirtualAccountDetailServiceTest::test_unavailable_get_preserves_details_and_terminal_assignment with data set "scalar item"` | EVIDENCE_PG |
| E83 | `NiumVirtualAccountDetailServiceTest::test_duplicate_get_is_idempotent_and_preserves_row_and_version` | EVIDENCE_PG |
| E84 | `NiumVirtualAccountDetailServiceTest::test_conflicting_sequential_response_cannot_overwrite_verified_routing` | EVIDENCE_PG |
| E85 | `NiumVirtualAccountDetailServiceTest::test_incomplete_routing_pair_is_never_combined_with_the_other_response` | EVIDENCE_PG |
| E86 | `NiumVirtualAccountDetailServiceTest::test_enriching_an_old_assignment_does_not_release_a_new_unresolved_scope` | EVIDENCE_PG |
| E87 | `NiumVirtualAccountDetailServiceTest::test_legacy_non_jpm_account_and_existing_list_contract_remain_compatible` | EVIDENCE_PG |
| E88 | `NiumVirtualAccountDetailEnrichmentTest::test_overlapping_delivery_is_a_noop_and_completed_delivery_is_idempotent` | MISSING_DETAIL |
| E89 | `NiumVirtualAccountDetailEnrichmentTest::test_expired_worker_is_fenced_from_saving_after_recovery_wins` | MISSING_DETAIL |
| E90 | `NiumVirtualAccountDetailEnrichmentTest::test_legacy_sync_remains_direct_read_only_and_does_not_create_tasks` | EVIDENCE_PG |
| F1 | `NiumVirtualAccountDiscoveryTest::test_manual_command_defaults_to_dry_run_then_explicit_apply_prints_only_counters` | EVIDENCE_DOWNSTREAM |
| F2 | `NiumVirtualAccountDiscoveryTest::test_scheduled_command_gate_overlap_and_bounded_fair_processing` | EVIDENCE_DOWNSTREAM |
| F3 | `NiumVirtualAccountDiscoveryTest::test_scheduled_failure_is_isolated_and_does_not_prevent_the_next_account_import` | EVIDENCE_DOWNSTREAM |
| F4 | `NiumVirtualAccountBankDetailsProjectionTest::test_origin_assigned_detail_projection_and_requested_rail_are_unchanged` | MFA_FIXTURE |
| F5 | `NiumPaymentIdServiceTest::test_user_can_assign_virtual_account_through_provider_account_endpoint` | MFA_FIXTURE |
| F6 | `NiumPaymentIdServiceTest::test_virtual_account_endpoint_validates_nium_assignment_fields` | MFA_FIXTURE |
| F7 | `NiumPaymentIdServiceTest::test_virtual_account_endpoint_requires_caller_supplied_idempotency_key` | MFA_FIXTURE |
| F8 | `NiumPaymentIdServiceTest::test_virtual_accounts_endpoint_returns_only_matching_provider_accounts_records` | MFA_FIXTURE |
| F9 | `NiumPaymentIdServiceTest::test_virtual_accounts_endpoint_rejects_non_primary_provider` | MFA_FIXTURE |
| F10 | `NiumVirtualAccountCorridorTest::test_greentech_and_another_eligible_customer_use_v1_with_isolated_identities with data set #0` | MFA_FIXTURE |
| F11 | `NiumVirtualAccountCorridorTest::test_greentech_and_another_eligible_customer_use_v1_with_isolated_identities with data set #1` | MFA_FIXTURE |
| F12 | `NiumVirtualAccountCorridorTest::test_normal_api_selects_exact_v1_without_get_and_replays_frozen_contract` | MFA_FIXTURE |
| F13 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "testing timeout"` | MFA_FIXTURE |
| F14 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "testing unknown"` | MFA_FIXTURE |
| F15 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "testing server error"` | MFA_FIXTURE |
| F16 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "testing initialized"` | MFA_FIXTURE |
| F17 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "production timeout"` | MFA_FIXTURE |
| F18 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "production unknown"` | MFA_FIXTURE |
| F19 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "production server error"` | MFA_FIXTURE |
| F20 | `NiumVirtualAccountCorridorTest::test_uncertain_result_is_persisted_and_no_key_can_automatically_repost with data set "production initialized"` | MFA_FIXTURE |
| F21 | `NiumVirtualAccountCorridorTest::test_production_admission_and_independent_pause_control_new_dispatch with data set #0` | MFA_FIXTURE |
| F22 | `NiumVirtualAccountCorridorTest::test_production_admission_and_independent_pause_control_new_dispatch with data set #1` | MFA_FIXTURE |
| F23 | `NiumVirtualAccountCorridorTest::test_production_admission_and_independent_pause_control_new_dispatch with data set #2` | MFA_FIXTURE |
| F24 | `NiumVirtualAccountCorridorTest::test_production_admission_and_independent_pause_control_new_dispatch with data set #3` | MFA_FIXTURE |
| F25 | `NiumVirtualAccountCorridorTest::test_pause_blocks_new_post_without_changing_history_and_keeps_saved_state_readable` | MFA_FIXTURE |
| F26 | `NiumVirtualAccountCorridorTest::test_account_eligibility_and_allocation_admission_are_reported_separately` | MFA_FIXTURE |
| F27 | `NiumVirtualAccountCorridorTest::test_existing_enrolled_v2_operation_is_not_reversioned_by_new_selector` | MFA_FIXTURE |
| F28 | `NiumVirtualAccountCorridorTest::test_existing_legacy_key_is_not_enrolled_or_redispatched` | MFA_FIXTURE |
| F29 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #0` | MFA_FIXTURE |
| F30 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #1` | MFA_FIXTURE |
| F31 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #2` | MFA_FIXTURE |
| F32 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #3` | MFA_FIXTURE |
| F33 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #4` | MFA_FIXTURE |
| F34 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #5` | MFA_FIXTURE |
| F35 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #6` | MFA_FIXTURE |
| F36 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #7` | MFA_FIXTURE |
| F37 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #8` | MFA_FIXTURE |
| F38 | `NiumVirtualAccountCorridorTest::test_selected_corridor_does_not_bypass_safety_gates with data set #9` | MFA_FIXTURE |
| F39 | `NiumVirtualAccountCorridorTest::test_api_account_guard_and_idempotency_key_validation_remain_effective` | MFA_FIXTURE |
| F40 | `NiumVirtualAccountCorridorTest::test_unresolved_legacy_history_blocks_a_new_selected_operation` | MFA_FIXTURE |
| F41 | `NiumVirtualAccountCorridorTest::test_legacy_preflight_failure_in_confirmed_corridor_cannot_dispatch_v2_while_disabled` | MFA_FIXTURE |
| F42 | `NiumVirtualAccountCorridorTest::test_production_cannot_redispatch_an_unsupported_legacy_preflight_failure` | MFA_FIXTURE |
| F43 | `NiumVirtualAccountCorridorTest::test_authenticated_webhook_and_later_v2_get_do_not_invent_ownership_or_repost` | MFA_FIXTURE |
| F44 | `NiumVirtualAccountEligibilityProjectionTest::test_pending_and_under_review_accounts_are_ineligible` | MFA_FIXTURE |
| F45 | `NiumVirtualAccountEligibilityProjectionTest::test_clear_active_account_with_unverified_identifiers_is_ineligible` | MFA_FIXTURE |
| F46 | `NiumVirtualAccountEligibilityProjectionTest::test_missing_mismatched_and_conflicted_accounts_are_ineligible` | MFA_FIXTURE |
| F47 | `NiumVirtualAccountEligibilityProjectionTest::test_approved_clear_account_with_verified_identifiers_is_eligible` | MFA_FIXTURE |
| F48 | `NiumVirtualAccountSafetyLedgerIsolationTest::test_existing_assignment_keeps_baseline_and_payload_without_using_the_new_ledger with data set #0` | EVIDENCE_DOWNSTREAM |
| F49 | `NiumVirtualAccountSafetyAuditTest::test_http_503_outcome_remains_unresolved_and_is_never_reposted` | EVIDENCE_DOWNSTREAM |
| F50 | `NiumVirtualAccountSafetyAuditTest::test_incomplete_baseline_stops_before_provider_post` | EVIDENCE_DOWNSTREAM |
| F51 | `NiumVirtualAccountSafetyAuditTest::test_api_idempotency_key_reuses_the_same_assignment_operation` | MFA_FIXTURE |
| F52 | `NiumVirtualAccountLedgerReconciliationTest::test_complete_listing_with_unproven_tags_needs_manual_review_and_uses_frozen_v2_get` | EVIDENCE_DOWNSTREAM |
| F53 | `NiumVirtualAccountLedgerReconciliationTest::test_complete_multi_page_listing_never_selects_first_or_latest_id` | EVIDENCE_DOWNSTREAM |
| F54 | `NiumVirtualAccountLedgerReconciliationTest::test_page_limit_preserves_unknown_even_with_valid_ids` | EVIDENCE_DOWNSTREAM |
| F55 | `NiumVirtualAccountLedgerReconciliationTest::test_get_explicit_target_contradiction_requires_review` | EVIDENCE_DOWNSTREAM |
| F56 | `NiumVirtualAccountLedgerWebhookTest::test_enrolled_recovery_rejects_open_transactions_without_changing_its_claim with data set "Laravel transaction"` | OWNER_GUARD_MESSAGE |
| F57 | `NiumVirtualAccountLedgerWebhookTest::test_enrolled_recovery_rejects_open_transactions_without_changing_its_claim with data set "raw PDO transaction"` | OWNER_GUARD_MESSAGE |
| F58 | `NiumVirtualAccountLedgerWebhookTest::test_authorized_admin_retry_recovers_protected_receipt_without_changing_original_evidence` | MFA_FIXTURE |
| F59 | `NiumVirtualAccountLedgerWebhookTest::test_admin_retry_requires_authentication_and_provider_sync_permission` | MFA_FIXTURE |
| F60 | `NiumVirtualAccountLedgerWebhookTest::test_failed_processing_redelivery_and_admin_errors_do_not_claim_success` | MFA_FIXTURE |
| F61 | `NiumVirtualAccountLedgerWebhookTest::test_redelivery_and_admin_retry_preserve_unresolved_safety_barriers with data set #0` | MFA_FIXTURE |
| F62 | `NiumVirtualAccountLedgerWebhookTest::test_redelivery_and_admin_retry_preserve_unresolved_safety_barriers with data set #1` | MFA_FIXTURE |
| F63 | `NiumVirtualAccountLedgerWebhookTest::test_redelivery_and_admin_retry_preserve_unresolved_safety_barriers with data set #2` | MFA_FIXTURE |
| F64 | `NiumVirtualAccountLedgerWebhookTest::test_redelivery_and_admin_retry_preserve_unresolved_safety_barriers with data set #3` | MFA_FIXTURE |
| F65 | `NiumVirtualAccountLedgerWebhookTest::test_redelivery_and_admin_retry_preserve_unresolved_safety_barriers with data set #4` | MFA_FIXTURE |
| F66 | `NiumVirtualAccountLedgerWebhookTest::test_recovery_of_failed_notification_cannot_downgrade_terminal_assignment` | MFA_FIXTURE |
| F67 | `NiumVirtualAccountSingleDispatchTest::test_first_assignment_commits_authorization_before_one_v2_post_without_get` | EVIDENCE_DOWNSTREAM |
| F68 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "missing"` | EVIDENCE_DOWNSTREAM |
| F69 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "newline reproducer"` | EVIDENCE_DOWNSTREAM |
| F70 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "integer"` | EVIDENCE_DOWNSTREAM |
| F71 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "blank"` | EVIDENCE_DOWNSTREAM |
| F72 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "INITIALIZED"` | EVIDENCE_DOWNSTREAM |
| F73 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "mixed initialized"` | EVIDENCE_DOWNSTREAM |
| F74 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "contradictory initialized"` | EVIDENCE_DOWNSTREAM |
| F75 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "malformed JSON"` | EVIDENCE_DOWNSTREAM |
| F76 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "redirect"` | EVIDENCE_DOWNSTREAM |
| F77 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set #0` | EVIDENCE_DOWNSTREAM |
| F78 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set #1` | EVIDENCE_DOWNSTREAM |
| F79 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set #2` | EVIDENCE_DOWNSTREAM |
| F80 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set #3` | EVIDENCE_DOWNSTREAM |
| F81 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set #4` | EVIDENCE_DOWNSTREAM |
| F82 | `NiumVirtualAccountSingleDispatchTest::test_ambiguous_responses_retain_scope_and_never_repeat_http with data set "unreviewed 400"` | EVIDENCE_DOWNSTREAM |
| F83 | `NiumVirtualAccountSingleDispatchTest::test_valid_success_accepts_omitted_or_exact_optional_dimensions with data set #0` | EVIDENCE_DOWNSTREAM |
| F84 | `NiumVirtualAccountSingleDispatchTest::test_valid_success_accepts_omitted_or_exact_optional_dimensions with data set #1` | EVIDENCE_DOWNSTREAM |
| F85 | `NiumVirtualAccountSingleDispatchTest::test_controller_same_key_replay_uses_the_frozen_bank_after_profile_changes with data set #0` | MFA_FIXTURE |
| F86 | `NiumVirtualAccountSingleDispatchTest::test_controller_same_key_replay_uses_the_frozen_bank_after_profile_changes with data set #1` | MFA_FIXTURE |
| F87 | `NiumVirtualAccountSingleDispatchTest::test_timeout_after_hypothetical_acceptance_is_never_retried` | EVIDENCE_DOWNSTREAM |
| F88 | `NiumVirtualAccountSingleDispatchTest::test_generic_transport_exception_keeps_evidence_and_never_retries` | EVIDENCE_DOWNSTREAM |
| F89 | `NiumVirtualAccountSingleDispatchTest::test_late_http_response_cannot_overwrite_an_already_verified_terminal_assignment` | EVIDENCE_DOWNSTREAM |
| F90 | `NiumVirtualAccountSingleDispatchTest::test_unresolved_api_and_cli_calls_return_operation_state_without_fabricating_a_va` | MFA_FIXTURE |
| F91 | `NiumVirtualAccountSingleDispatchTest::test_failure_after_acceptance_rolls_back_assignment_and_attachment_together` | EVIDENCE_DOWNSTREAM |
| F92 | `NiumVirtualAccountSingleDispatchTest::test_existing_webhook_va_is_preserved_and_requires_phase3_resolution` | EVIDENCE_DOWNSTREAM |
| F93 | `NiumVirtualAccountSingleDispatchTest::test_gate_requires_test_environment_account_allowlist_and_old_worker_fence with data set #0` | ALLOCATION_GUARD_MESSAGE |
| F94 | `NiumVirtualAccountSingleDispatchTest::test_gate_requires_test_environment_account_allowlist_and_old_worker_fence with data set #1` | ALLOCATION_GUARD_MESSAGE |
| F95 | `NiumVirtualAccountSingleDispatchTest::test_gate_requires_test_environment_account_allowlist_and_old_worker_fence with data set #2` | ALLOCATION_GUARD_MESSAGE |
| F96 | `NiumVirtualAccountV1AdapterTest::test_exact_v1_body_frozen_identity_evidence_and_replay` | EVIDENCE_DOWNSTREAM |
| F97 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "initialized"` | EVIDENCE_DOWNSTREAM |
| F98 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "lowercase initialized"` | EVIDENCE_DOWNSTREAM |
| F99 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "initialized with contradictory bank"` | EVIDENCE_DOWNSTREAM |
| F100 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "initialized with contradictory client"` | EVIDENCE_DOWNSTREAM |
| F101 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "missing"` | EVIDENCE_DOWNSTREAM |
| F102 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "null"` | EVIDENCE_DOWNSTREAM |
| F103 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "integer"` | EVIDENCE_DOWNSTREAM |
| F104 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "blank"` | EVIDENCE_DOWNSTREAM |
| F105 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "control"` | EVIDENCE_DOWNSTREAM |
| F106 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "currency conflict"` | EVIDENCE_DOWNSTREAM |
| F107 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "currency alias conflict"` | EVIDENCE_DOWNSTREAM |
| F108 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "bank conflict"` | EVIDENCE_DOWNSTREAM |
| F109 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "null bank"` | EVIDENCE_DOWNSTREAM |
| F110 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "category conflict"` | EVIDENCE_DOWNSTREAM |
| F111 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "rail conflict"` | EVIDENCE_DOWNSTREAM |
| F112 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "wallet conflict"` | EVIDENCE_DOWNSTREAM |
| F113 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "customer conflict"` | EVIDENCE_DOWNSTREAM |
| F114 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "client conflict"` | EVIDENCE_DOWNSTREAM |
| F115 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "null client"` | EVIDENCE_DOWNSTREAM |
| F116 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "non-string client"` | EVIDENCE_DOWNSTREAM |
| F117 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "client is not trimmed"` | EVIDENCE_DOWNSTREAM |
| F118 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "malformed json"` | EVIDENCE_DOWNSTREAM |
| F119 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "202 without identifier"` | EVIDENCE_DOWNSTREAM |
| F120 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set "202 with identifier"` | EVIDENCE_DOWNSTREAM |
| F121 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set #0` | EVIDENCE_DOWNSTREAM |
| F122 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set #1` | EVIDENCE_DOWNSTREAM |
| F123 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set #2` | EVIDENCE_DOWNSTREAM |
| F124 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set #3` | EVIDENCE_DOWNSTREAM |
| F125 | `NiumVirtualAccountV1AdapterTest::test_unresolved_v1_responses_keep_scope_and_never_redispatch with data set #4` | EVIDENCE_DOWNSTREAM |
| F126 | `NiumVirtualAccountV1AdapterTest::test_matching_or_missing_v1_client_identity_resolves_and_replay_does_not_dispatch with data set #0` | EVIDENCE_DOWNSTREAM |
| F127 | `NiumVirtualAccountV1AdapterTest::test_matching_or_missing_v1_client_identity_resolves_and_replay_does_not_dispatch with data set #1` | EVIDENCE_DOWNSTREAM |
| F128 | `NiumVirtualAccountV1AdapterTest::test_supported_category_dispatches_once_with_the_unchanged_wire_contract with data set #0` | EVIDENCE_DOWNSTREAM |
| F129 | `NiumVirtualAccountV1AdapterTest::test_supported_category_dispatches_once_with_the_unchanged_wire_contract with data set #1` | EVIDENCE_DOWNSTREAM |
| F130 | `NiumVirtualAccountV1AdapterTest::test_supported_category_dispatches_once_with_the_unchanged_wire_contract with data set #2` | EVIDENCE_DOWNSTREAM |
| F131 | `NiumVirtualAccountV1AdapterTest::test_v2_body_and_snapshot_shape_remain_unchanged` | EVIDENCE_DOWNSTREAM |
| F132 | `NiumVirtualAccountV1AdapterTest::test_existing_cross_account_id_conflict_remains_unresolved with data set #0` | EVIDENCE_DOWNSTREAM |
| F133 | `NiumVirtualAccountV1AdapterTest::test_existing_cross_account_id_conflict_remains_unresolved with data set #1` | EVIDENCE_DOWNSTREAM |
| F134 | `NiumVirtualAccountOperationApiTest::test_owned_enrolled_operations_are_read_without_http_or_workflow_writes with data set #0` | MFA_FIXTURE |
| F135 | `NiumVirtualAccountOperationApiTest::test_owned_enrolled_operations_are_read_without_http_or_workflow_writes with data set #1` | MFA_FIXTURE |
| F136 | `NiumVirtualAccountOperationApiTest::test_owned_enrolled_operations_are_read_without_http_or_workflow_writes with data set #2` | MFA_FIXTURE |
| F137 | `NiumVirtualAccountOperationApiTest::test_owned_enrolled_operations_are_read_without_http_or_workflow_writes with data set #3` | MFA_FIXTURE |
| F138 | `NiumVirtualAccountOperationApiTest::test_owned_enrolled_operations_are_read_without_http_or_workflow_writes with data set #4` | MFA_FIXTURE |
| F139 | `NiumVirtualAccountOperationApiTest::test_assigned_operation_exposes_only_the_safe_persisted_projection` | MFA_FIXTURE |
| F140 | `NiumVirtualAccountOperationApiTest::test_legacy_failed_status_does_not_claim_provider_rejection_or_reconstruct_evidence` | MFA_FIXTURE |
| F141 | `NiumVirtualAccountOperationApiTest::test_enrolled_failed_operations_are_reported_but_excluded_from_unresolved_filter` | MFA_FIXTURE |
| F142 | `NiumVirtualAccountOperationApiTest::test_duplicate_keys_on_different_users_accounts_retain_owned_identity_and_allow_explicit_lookup` | MFA_FIXTURE |
| F143 | `NiumVirtualAccountOperationApiTest::test_cross_user_and_provider_filters_cannot_expose_foreign_operations_or_banking` | MFA_FIXTURE |
| F144 | `NiumVirtualAccountOperationApiTest::test_authentication_and_profile_middleware_still_guard_reads_and_create` | MFA_FIXTURE |
| F145 | `NiumVirtualAccountOperationApiTest::test_missing_and_unsupported_providers_are_rejected` | MFA_FIXTURE |
| F146 | `NiumVirtualAccountOperationApiTest::test_provider_with_no_account_has_empty_operation_and_va_collections` | MFA_FIXTURE |
| F147 | `NiumVirtualAccountOperationApiTest::test_201_and_202_create_metadata_and_optional_precondition_compatibility with data set #0` | MFA_FIXTURE |
| F148 | `NiumVirtualAccountOperationApiTest::test_201_and_202_create_metadata_and_optional_precondition_compatibility with data set #1` | MFA_FIXTURE |
| F149 | `NiumVirtualAccountOperationApiTest::test_201_and_202_create_metadata_and_optional_precondition_compatibility with data set #2` | MFA_FIXTURE |
| F150 | `NiumVirtualAccountOperationApiTest::test_201_and_202_create_metadata_and_optional_precondition_compatibility with data set #3` | MFA_FIXTURE |
| F151 | `NiumVirtualAccountOperationApiTest::test_incomplete_provider_configuration_preserves_existing_422_responses_without_dispatch with data set "single dispatch rejects configuration before preparing an operation"` | MFA_FIXTURE |
| F152 | `NiumVirtualAccountOperationApiTest::test_incomplete_provider_configuration_preserves_existing_422_responses_without_dispatch with data set "legacy baseline catches configuration failure before provider HTTP"` | MFA_FIXTURE |
| F153 | `NiumVirtualAccountOperationApiTest::test_account_precondition_mismatch_preserves_an_existing_unresolved_operation` | MFA_FIXTURE |
| F154 | `NiumVirtualAccountOperationApiTest::test_new_key_account_precondition_mismatch_creates_no_operation_or_dispatch_attempt` | MFA_FIXTURE |
| F155 | `NiumVirtualAccountOperationApiTest::test_create_replay_metadata_uses_the_selected_account_when_caller_keys_are_duplicated` | MFA_FIXTURE |
| F156 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #0` | MFA_FIXTURE |
| F157 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #1` | MFA_FIXTURE |
| F158 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #2` | MFA_FIXTURE |
| F159 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #3` | MFA_FIXTURE |
| F160 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #4` | MFA_FIXTURE |
| F161 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #5` | MFA_FIXTURE |
| F162 | `NiumVirtualAccountOperationApiTest::test_supplied_invalid_account_precondition_cannot_be_ignored with data set #6` | MFA_FIXTURE |
| F163 | `NiumVirtualAccountOperationApiTest::test_matching_precondition_preserves_server_side_eligibility_checks` | MFA_FIXTURE |
| F164 | `NiumVirtualAccountOperationApiTest::test_legacy_initialized_201_keeps_pending_operation_and_null_enrichment` | MFA_FIXTURE |
| F165 | `NiumVirtualAccountOperationApiTest::test_legacy_va_without_operation_does_not_fabricate_assignment_or_enrichment` | MFA_FIXTURE |
| F166 | `NiumVirtualAccountOperationApiTest::test_enrichment_is_safe_read_only_and_keeps_both_routing_code_pairs with data set #0` | MFA_FIXTURE |
| F167 | `NiumVirtualAccountOperationApiTest::test_enrichment_is_safe_read_only_and_keeps_both_routing_code_pairs with data set #1` | MFA_FIXTURE |
| F168 | `NiumVirtualAccountOperationApiTest::test_enrichment_is_safe_read_only_and_keeps_both_routing_code_pairs with data set #2` | MFA_FIXTURE |
| F169 | `NiumVirtualAccountOperationApiTest::test_enrichment_is_safe_read_only_and_keeps_both_routing_code_pairs with data set #3` | MFA_FIXTURE |
| F170 | `NiumVirtualAccountOperationApiTest::test_owned_account_can_read_operation_and_enrichment_history_when_no_longer_eligible` | MFA_FIXTURE |
| F171 | `NiumVirtualAccountOperationApiTest::test_discovery_is_bounded_and_ordered_by_immutable_id_even_with_equal_timestamps` | MFA_FIXTURE |
| F172 | `NiumVirtualAccountOperationApiTest::test_invalid_discovery_filters_are_rejected with data set #0` | MFA_FIXTURE |
| F173 | `NiumVirtualAccountOperationApiTest::test_invalid_discovery_filters_are_rejected with data set #1` | MFA_FIXTURE |
| F174 | `NiumVirtualAccountOperationApiTest::test_invalid_discovery_filters_are_rejected with data set #2` | MFA_FIXTURE |
| F175 | `NiumVirtualAccountOperationApiTest::test_invalid_discovery_filters_are_rejected with data set #3` | MFA_FIXTURE |
| F176 | `NiumVirtualAccountDetailServiceTest::test_envelope_target_contradiction_is_also_rejected` | EVIDENCE_DOWNSTREAM |
| F177 | `NiumVirtualAccountDetailServiceTest::test_duplicate_matching_identities_across_pages_require_review` | EVIDENCE_DOWNSTREAM |
| F178 | `NiumVirtualAccountDetailServiceTest::test_response_finishing_after_a_newer_save_cannot_overwrite_it` | EVIDENCE_DOWNSTREAM |
| F179 | `NiumVirtualAccountDetailServiceTest::test_unauthorized_users_cannot_read_banking_details with data set #1` | MFA_FIXTURE |
| F180 | `NiumVirtualAccountDetailEnrichmentTest::test_intent_is_transactional_and_get_runs_only_after_terminal_attachment_commit` | EVIDENCE_DOWNSTREAM |
| F181 | `NiumVirtualAccountDetailEnrichmentTest::test_get_unavailability_remains_retryable_and_preserves_assignment with data set #0` | EVIDENCE_DOWNSTREAM |
| F182 | `NiumVirtualAccountDetailEnrichmentTest::test_get_unavailability_remains_retryable_and_preserves_assignment with data set #1` | EVIDENCE_DOWNSTREAM |
| F183 | `NiumVirtualAccountDetailEnrichmentTest::test_get_unavailability_remains_retryable_and_preserves_assignment with data set #2` | EVIDENCE_DOWNSTREAM |
| F184 | `NiumVirtualAccountDetailEnrichmentTest::test_partial_facts_are_preserved_and_later_read_fills_missing_facts` | EVIDENCE_DOWNSTREAM |
| F185 | `NiumVirtualAccountDetailEnrichmentTest::test_lost_callback_or_queue_publish_is_recovered_without_assignment_post` | EVIDENCE_DOWNSTREAM |
| F186 | `NiumVirtualAccountDetailEnrichmentTest::test_worker_crash_consumes_a_durable_attempt_and_expired_lease_is_recoverable` | EVIDENCE_DOWNSTREAM |
| F187 | `NiumVirtualAccountDetailEnrichmentTest::test_automatic_worker_fails_closed_when_original_terminal_evidence_cannot_be_read` | EVIDENCE_DOWNSTREAM |
| F188 | `NiumVirtualAccountDetailEnrichmentTest::test_production_v1_detail_recovery_uses_only_v2_get_while_allocation_is_disabled_and_paused` | EVIDENCE_DOWNSTREAM |
| F189 | `NiumVirtualAccountDetailEnrichmentTest::test_provider_429_retry_after_blocks_other_enrichments_for_the_same_frozen_client` | EVIDENCE_DOWNSTREAM |
