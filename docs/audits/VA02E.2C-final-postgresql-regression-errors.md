# VA02E.2C — Final PostgreSQL Regression Errors

Status: **IMPLEMENTED_PENDING_TEST**

## Scope and evidence

Read the complete 559-line operator log directly from `/tmp/va02e2a-postgres-regression.log`, including both exception chains. Its SHA256 is `254bb842a33ed11cc5555650a6e02341e67dcbd3504a947cc67d42aa0290c24e`. The reported result is 1005 tests, 11006 assertions, two errors and zero failures. This report addresses only those two errors.

Changes are confined to four test/fixture files and this report. Existing working-tree VA02A/VA02C/BF37.12 implementation is preserved. No runtime defect is demonstrated by these two errors; no runtime, schema, financial accounting, frontend or Production configuration source changed.

## Error 1: embedded NUL fixture versus raw evidence storage

`NiumVirtualAccountSafetyLedgerTest::test_malformed_payment_id_retains_evidence_and_blocks_further_dispatch`, dataset `embedded NUL`, failed before ledger resolution. The shared fixture inserted the entire provider array into `api_request_logs.response_body`. That column is JSONB (`2026_03_12_000017_create_api_request_logs_table.php:26`). Encoding `"VA\0INVALID"` produces valid JSON containing `\u0000`, but PostgreSQL JSONB rejects the decoded U+0000 text with SQLSTATE 22P05. The exception is a fixture-storage error, not evidence that the runtime accepts the identifier or cannot preserve the response.

The inspected production contracts separate diagnostic projection from original evidence:

| Source | Existing contract |
| --- | --- |
| `ProviderHttpClient::logNiumRequest()` (`app/Services/Integrations/ProviderHttpClient.php:676`) | Pass decoded response through `apiResponseBody()`, add response-received flags, persist safe log and raw exchange together under OwnerFirst; raw response comes from `Response::body()`. |
| `NiumSafeValueProjector::apiResponseBody()` (`:527`) and `providerIdentifier()` (`:301`) | Diagnostic `payment_id` is allowlisted; the embedded NUL cannot pass its identifier pattern. The raw provider `uniquePaymentId` object is not stored in JSONB. |
| `NiumApiExchangeEvidenceStore::persist()` (`:33`) | Preserve raw request/response strings, SHA256 and byte lengths; bind the request UUID and encrypted exact assignment target; exclude authentication secrets from captured headers. |
| `NiumApiExchangeEvidence::casts()` | Raw response, request body, headers and assignment target are encrypted. PostgreSQL receives ciphertext in the existing text storage, not a JSONB object containing U+0000. |
| `NiumPaymentIdValidator::isValid()` | Reject every control byte from 0x00 through 0x1f and DEL; do not strip NUL or turn it into an acceptable identifier. |
| `NiumVirtualAccountSafetyLedger::verifyPostResponse()` (`:302`) | Verify immutable owner/provider/client/operation/target, UUID, frozen payload and body hashes using the encrypted raw exchange. Resolution reads the original response, not the diagnostic projection. |
| `NiumVirtualAccountAssignmentService::assign()` | An invalid ID produces UNKNOWN; the durable attempt remains consumed. Persistence/transport exceptions cannot restore dispatch authorization. |

The fixture now has an explicit `currentCapture: true` mode using the existing production projector and evidence store. The malformed-response dataset uses that mode. Its raw JSON is encoded once for storage without altering the decoded Payment ID. The fixture retains exact provider/user/client/operation correlation, request UUID, payload and encrypted exact target; it does not inject any new authentication/verification flag. It remains synthetic test evidence. An actual application transport capture is covered separately below.

The default historical fixture path remains unchanged for existing legacy-evidence and tampered-target tests, including those which intentionally mutate `request_url` to test rejection of insufficient target proof. A raw historical JSONB projection containing NUL is unrepresentable on PostgreSQL. That limitation does not justify deleting the malformed response scenario or changing column types: the same original response is now represented with the current safe diagnostic/encrypted raw storage contract.

### Preserved security scenario and added coverage

The original dataset entry remains exactly `['uniquePaymentId' => "VA\0INVALID"]`. Every original malformed-response assertion remains: UNKNOWN state/version, no terminal outcome or Payment ID, no VA, scope still owned by the original operation, exact decoded response/raw evidence preservation, consumed dispatch authorization, stale-version rejection, same-key idempotency, new-key ownership fence and one operation/attempt. The suite-wide `Http::assertNothingSent()` remains intact.

Additional assertions check the persisted diagnostic status/response flags, absence of raw `uniquePaymentId` and escaped NUL in JSONB, exact raw JSON, hash, byte length and encrypted target. They do not depend on JSONB object-key ordering. Authoritative classification still uses the unmodified raw response.

A separate new test in `NiumVirtualAccountSingleDispatchTest` exercises real `NiumPaymentIdService` → assignment service → `ProviderHttpClient` → production projector/evidence store, with a strict HTTP fake returning the exact escaped-NUL JSON bytes. It checks:

- Exact POST endpoint from the frozen client/customer/wallet scope, original payload, request UUID and configured synthetic authentication header; no transaction is held during the fake wire call.
- Safe persisted diagnostic projection, original encrypted raw body, exact round-trip decoded `"VA\0INVALID"`, hash/length/capture version, encrypted target and retained UUID; the API key is excluded from persisted evidence headers.
- Validator rejection, UNKNOWN version 2, no attachment/resolution or released ownership, same-key state replay and refusal of a different operation key.
- Exactly one provider request, operation, dispatch attempt, log and raw exchange; zero VAs or enrichment tasks. Raw evidence remains unchanged after replay/fencing.

The existing transport-persistence-failure/no-repost test remains unchanged and covers the fail-closed path if evidence storage itself fails. Runtime handling has been inspected and new behavioral coverage prepared; it has not been executed in this task.

## Error 2: Production environment leaked into guarded teardown

The recovery test set `app()->instance('env', 'production')` and four allocation settings, then returned without restoration. Its `tearDown()` checks GET-only traffic and calls the parent. Laravel then invokes `beforeApplicationDestroyed` callbacks, including `Bf36DisposablePostgres::resetDisposablePostgresSchema()`.

The exact demonstrably failing guard predicate is `! $this->app->environment('testing')` (`tests/Support/Bf36DisposablePostgres.php:33`). It is true after the un-restored Production switch. The log places the exception in teardown, through the callback at line 24, not in the recovery HTTP path. The database/role/socket/port guard must remain strict.

The test now saves its original application environment and the four overridden config values before switching. The complete original test body executes inside `try`, with `finally` restoring all four settings and the original environment before control can reach test teardown. Restoration runs on success, assertion failure or a worker exception. Successful completion additionally asserts the saved environment/config were restored.

The fake GET now explicitly asserts that Production mode and all four disabled/paused allocation settings are still active at the actual read. All original assertions remain: only scoped v2 GET recovery of the v1 assignment, queued recovery delivery, completed detail, unchanged assignment/operation/owner attributes, one durable attempt and one HTTP request. Both existing GET-only traffic checks in the helper and teardown remain unchanged; no provider POST is permitted.

Other actual environment switches in VA tests were inspected. `NiumVirtualAccountCorridorTest`, `NiumVirtualAccountSingleDispatchTest` and `NiumVirtualAccountV1AdapterTest` already restore `testing` before parent teardown. The unsupported-environment enrichment test already restores in `finally`. The safety-ledger identity test changes `config('app.env')`, not the application environment binding checked by the guard. No other demonstrated lifecycle leak requires a correction. Neither PostgreSQL guard was changed.

## Changed files

- `tests/Concerns/CreatesNiumVirtualAccountLedgerFixtures.php`: explicit current evidence-capture fixture mode; retain historical default and clarify its comment.
- `tests/Feature/NiumVirtualAccountSafetyLedgerTest.php`: use current capture for all existing malformed datasets; add storage-integrity assertions.
- `tests/Feature/NiumVirtualAccountSingleDispatchTest.php`: add one independent NUL transport/persistence/no-repost regression.
- `tests/Feature/NiumVirtualAccountDetailEnrichmentTest.php`: scoped `try/finally` environment/config restoration and assertions at the Production GET.
- `docs/audits/VA02E.2C-final-postgresql-regression-errors.md`: this report.

All previous test methods and static data-provider bodies in the edited suites were compared against copies taken before this task: none were removed or changed. Original meaningful assertions remain. The previous 1005 cases are retained; the new independent transport case should add one case to an otherwise identical consolidated discovery. This is an expected count, not an executed test result.

## Permitted verification and source preservation

PHP lint completed successfully for all four changed PHP files. `git diff --check` completed with no whitespace errors. No PHPUnit, database cleanup/reset, migration, live provider call, VPS command, commit/push or deployment was executed.

Before/after SHA256 snapshots cover all existing files under `app`, `config`, `database`, `routes`, `resources`, `tests` and `docs/audits`. Only the four stated PHP files differ from that snapshot (plus this new report). Config, migrations, routes and frontend resources are unchanged. The BF37.12 sources/tests and both independent PostgreSQL concurrency suites remain intact.

All 626 `app/**/*.php` files have identical before/after hashes. The manifest consists of sorted relative paths, one `sha256  path\n` entry per file. Its SHA256 is unchanged:

`ef91e327a67a4293b7602c81ca3795c2c4d5fb05bbd46589dc966466eb587215`

Inspected runtime files have the following identical before/after SHA256 values:

| File | SHA256 |
| --- | --- |
| `app/Services/Integrations/ProviderHttpClient.php` | `cc1c1995c629172d022f8d85fd26eb43e1a688ec7baaaeab4e7dfbaa95c2c5c6` |
| `app/Services/Nium/NiumSafeValueProjector.php` | `77e569e9e4d1320683192b825624d6d7b85c169d6cdb663ea8bcf358a07ec4a5` |
| `app/Services/Nium/NiumApiExchangeEvidenceStore.php` | `4e24553f7b96b15ad0a891ca1d31f831a1b17a8ce465aaaca85ae469fe69bc47` |
| `app/Models/NiumApiExchangeEvidence.php` | `611bce2545ce3cacac72068807db5ef87693092ce155c064aa16dbfa1a3d3b97` |
| `app/Services/Nium/NiumPaymentIdValidator.php` | `4ec2b0c6635469f160e7e8f7dc81a6718464e74d948408884b2f71ca00a80833` |
| `app/Services/Nium/NiumVirtualAccountSafetyLedger.php` | `3dd371d03e0948e4b99c16f37e2e4ec606eeeea9980079197e8788a4e1b39f09` |
| `app/Services/Nium/NiumVirtualAccountAssignmentService.php` | `914a3c051d505f9108b36d158c742e4f5c55ec0f013a5e25383e59f7b9173d67` |
| `app/Services/Nium/NiumVirtualAccountDetailEnrichmentService.php` | `4c74efc000fb0613fa505edea6ea842409b8647b631e060f8e1d26d19513642b` |

Guard preservation:

- `tests/Support/Bf36DisposablePostgres.php`: `d4030e0feff8b13882a14eece8063d0e2b7bde78ada8e851a60432cff94970ef`, unchanged.
- `tests/Feature/NiumVirtualAccountSafetyLedgerPostgresTest.php`, including its separate VA-ledger cluster guard: `7e556483f90de50d6ca99ed73ba1fcce81abac2531abcb1ccbb321f89d52c25d`, unchanged.

## Operator commands — prepared, not executed

Use the already provisioned dedicated BF36 disposable PostgreSQL target with exclusive runner access. No parallel schema-resetting runners. These commands retain all guard opt-ins and the established socket/role/database/port; they do not use or reconfigure the separate VA-ledger PostgreSQL cluster. Its existing guarded command remains separate and unchanged.

Two affected suites:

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
 tests/Feature/NiumVirtualAccountSafetyLedgerTest.php \
 tests/Feature/NiumVirtualAccountDetailEnrichmentTest.php
```

Final consolidated regression, preserving all 25 suites from the existing command, including independent discovery concurrency and all six BF37.12 suites. It also runs the newly added transport NUL case in `NiumVirtualAccountSingleDispatchTest`:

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

## Remaining blockers

No additional source or provider-contract blocker was found for these two errors. Operator PostgreSQL execution is pending. PHP lint and static review do not establish behavioral PASS; the corrected fixtures, cleanup and new transport case must be validated with the commands above.
