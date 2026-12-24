# VA02A — External Nium Virtual Account Discovery

Status: **IMPLEMENTED_PENDING_TEST**. Source implementation and regression preparation complete; PHPUnit, migrations, Artisan operational commands and live provider calls have **not** been executed. Production evidence in the request is operator-supplied evidence, not an independently repeated verification in this task.

## Result and root cause

Wallet-data sync previously retrieved transactions/balances, detail enrichment required an existing assigned VA, and assignment reconciliation required causal assignment evidence. None independently imported Portal-created VAs. The new inventory service fills this gap without granting assignment, funding or accounting authority.

Manual execution defaults to dry-run. Apply imports a complete validated Active listing into the existing VA/detail models. Repeated discovery preserves ownership, enriches missing non-conflicting facts, records last observation and never deletes/deactivates missing records. Original assignment records and their requested rail/category remain unchanged.

## Changed files (VA02A only)

New:

- `app/Console/Commands/DiscoverNiumVirtualAccounts.php`
- `app/Services/Nium/NiumVirtualAccountDiscoveryService.php`
- `app/Services/Nium/NiumVirtualAccountDiscoveryRetry.php`
- `app/Services/Nium/NiumVirtualAccountFacts.php`
- `config/nium_va_discovery.php`
- `database/migrations/2026_12_21_000001_add_nium_va_discovery.php`
- `tests/Concerns/CreatesNiumVirtualAccountDiscoveryFixtures.php`
- `tests/Feature/NiumVirtualAccountDiscoveryTest.php`
- `tests/Feature/NiumVirtualAccountDiscoveryPostgresTest.php`
- This report.

Modified:

- `app/Models/NiumVirtualAccount.php`: hidden encrypted observations/binding and safe external-inventory serialization.
- `app/Services/Nium/NiumVirtualAccountDetailService.php`: delegates the existing pure banking-field parser to `NiumVirtualAccountFacts`; parsing behavior preserved.
- `app/Services/Nium/NiumVirtualAccountDetailEnrichmentService.php`: exposes its existing origin/client GET budget and monotonic cooldown for reuse. Enrolled task claim, eligibility, retry and assignment ownership checks remain in place. No discovery task enrollment or queue publication.
- `app/Http/Controllers/Api/User/ProviderAccountController.php`: local-only exact binding check before returning discovered inventory.
- `app/Http/Controllers/Api/Admin/UserIntegrationLinkController.php`: read alias using the same projection and the existing manageable-user check.
- `routes/admin.php`: Admin inventory read alias under `users.view`, with existing Admin authentication/RBAC.
- `routes/console.php`: separately gated ten-minute discovery schedule.

No frontend, financial authority, payout, fee/FX, beneficiary, ledger, reservation, KYC/onboarding or assignment admission implementation was edited. Existing dirty BF37.12 work was preserved. SHA256 comparison against the saved H.4 application manifest found exactly the five existing application files listed above changed; all other 617 baseline application files matched. Four application files are new. H.4 test source still hashes to `c6f7d5622fb24785af61d19ed9f7df66a3fdb421bfae165ff8fa5057e7b4b450`.

## Trust boundary and request sequence

Eligibility requires an active Nium provider/account, clear provider status without a sub-status, reconciled account, all three verification timestamps, existing local user, valid canonical customer/wallet/client identifiers, and no security conflict. Duplicate local ownership of the same provider wallet is rejected. IDs come from the persisted verified account and trusted configuration, never request-supplied customer/wallet IDs.

The discovery scope binds local account/user/provider, configured HTTPS origin and client, customer/wallet IDs and verification timestamps. Existing discovered bindings and frozen Origin request/legacy targets must still match. The exact scope is rechecked immediately before each GET and under the account lock before persistence.

For page `0..totalPages-1`:

```text
GET {configured HTTPS origin}/api/v2/client/{clientHashId}/customer/{customerHashId}/wallet/{walletHashId}/paymentIds
status=Active&page={page}&size=20&order=DESC&property=createdAt
```

There is no currencyCode/uniquePaymentId filter and no USD/bank/corridor allowlist. Any syntactically valid uppercase three-letter currency can be inventoried; this grants no permission to assign that currency.

Each page consumes the existing shared VA enrichment GET budget (default 30/minute per origin/client). `ProviderHttpClient` uses authenticated `readOnlyVirtualAccountReconciliation=true`; it rejects token-acquisition authentication and HTTP inside transactions, disables redirects and uses a single attempt. A final callback verifies method, exact origin/path/query and current identity. No POST/PUT/DELETE path exists in discovery. Sanitized API logs and encrypted raw exchange evidence are reused. Import additionally requires the corresponding persisted GET exchange and matching response SHA256.

Validation requires `content`, integer `totalPages` and `totalElements`; stable totals; exact page cardinality; consistent optional page metadata; bounded pages (default/hard maximum 20, 400 items); valid unique Payment IDs; Active status; matching optional identity/currency/account-reference echoes; valid scalar banking facts and complete routing pairs. Duplicate IDs, partial pages, malformed responses, identity contradictions, changing counts/pages and HTTP failures reject the entire account's listing.

All provider HTTP and complete-list validation finish before the atomic persistence transaction. Empty listings perform no VA lifecycle changes. Dry-run performs the same validation/planning and existing-row locks, but writes no VA/detail/assignment-scope records. Operational evidence and GET budget/cooldown state can be written in dry-run.

## Persistence, provenance and concurrency

The additive migration is necessary because the existing VA tables had no discovery provenance or frozen observation binding. Existing nullable category/type columns already support the observed null/GLOBAL combination; no conversion or schema relaxation is needed.

Added VA fields:

- `provenance`, default `origin_assignment` for the existing managed path; this historical default does not manufacture POST evidence or claim independent verification of old rows.
- Encrypted, hidden `discovery_scope` and `discovery_item`. The latter stores observed fields and the authenticated page log IDs.
- Hidden observation digest, `discovered_at`, `last_discovered_at`.
- Non-unique Payment ID lookup index; existing per-account/Payment ID unique constraint remains.

New `nium_va_discovery_runs` stores only account ID/last scheduled attempt for fairness. Rate budget/cooldown reuse `nium_va_detail_rate_limits`; no duplicate limiter table was added.

Apply locks the provider account first, then sorted established wallet/currency assignment coordination scopes, then sorted Payment ID advisory locks using the existing safety-ledger primitive. Coordination rows have no active operation; they are lock registries, not assignment requests or synthetic assignment evidence. An active Origin scope, any same-account/currency unresolved legacy/enrolled operation, or a Payment ID claimed by a different operation blocks import atomically. Listing alone never resolves an Origin operation.

Same-owner existing Origin VAs are checked for identity/category/banking contradictions and left unchanged. New external VAs have `status=active`, explicit discovery provenance and no fabricated `assigned_at`, assignment operation, request, approval, dispatch attempt or enrichment task. Existing provider facts can only fill missing fields; null cannot erase a stored fact and a different nonempty fact requires review. Observation digest/last seen can advance separately from retained banking facts.

PostgreSQL additionally installs an ownership trigger sharing the exact Payment ID advisory key. It prevents a second row whenever either side is discovered inventory, including nonparticipating/raw writers, and makes discovered owner, Payment ID, local ID, reference, currency, scope and provenance immutable. A CHECK requires discovery evidence/binding fields. Non-null Payment ID writes require READ COMMITTED, matching the existing ledger's conflict-read requirement. Existing Origin/Origin collision fixtures/history are not silently repaired or globally reclassified; discovery detects/quarantines those IDs. SQLite tests exercise logical checks and the existing unique constraint; PostgreSQL is required to verify independent-session and trigger guarantees.

Migration is source-only and forward-only. `down()` refuses to erase imported ownership provenance. Apply this migration through the approved release process before using discovery. No database/data change was performed here.

## Provider mapping and funding gate

Established source mapping: both existing enrolled assignment and legacy reconciliation persist `uniquePaymentId` as `provider_payment_id` and `virtual_account_reference`. Existing UI displays the same reference as the VA/account reference. Discovery reuses that mapping; suffix evidence alone is not promoted to a new accountNumber contract.

| Provider field | Stored fact / behavior |
| --- | --- |
| uniquePaymentId | Payment ID and existing VA reference mapping; no fabricated `accountNumber` column/value |
| currencyCode | VA currency, unchanged |
| status=Active | local active inventory observation; not assigned/approved by an Origin operation |
| accountCategory=null | local and provider category remain null; no SELF_FUNDING inference |
| accountType=GLOBAL | exact local/provider observed type; funding rail remains unknown, no GLOBAL→WIRES conversion |
| accountName | exact detail `account_name`, e.g. NIUM PTE LTD CMA |
| fullBankName | detail `bank_name` |
| bankName | detail `provider_bank_name`; existing display fallback preserved |
| bankAddress | detail `bank_address` |
| routingCodeType/Value1,2 | exact paired primary/secondary detail columns, no invented labels |
| uniquePayerType/Id, tags, walletName, network, other observed fields | hidden encrypted observation; raw authenticated JSON retained by existing exchange evidence infrastructure |

Imported inventory does not provide a verified funding authorization/rail contract, even if some provider fields happen to be populated. External serialization therefore returns `funding_ready=false`, `funding_rail=null`, `funding_instructions=null` and `discovery_funding_semantics_unverified`. Stored account name, bank address and routing instructions are withheld in the existing `detail` projection; bank display/provider type/category and VA reference remain visible. This prevents the current frontend's unconditional banking-detail renderer from exposing unverified instructions. Origin serialization is not subject to this external funding gate.

No new funding-verification or funding-action workflow was introduced. Frontend changes are not required for inventory visibility/safety. A later UI improvement may display the unavailability reason instead of the current dashes; no frontend edits were made.

## Customer/Admin compatibility and refresh audit

Customer endpoint remains:

```text
GET /api/user/users/{user}/provider-accounts/{provider}/virtual-accounts
```

It retains existing authentication, same-user/profile checks and optional local provider-account filter. Discovered rows are visible only while their current verified binding matches; revoked/changed bindings are hidden. Ordinary lists perform local database checks only.

There was no dedicated Admin VA-list route in this working tree. The new read-only alias uses the same controller projection:

```text
GET /api/admin/users/{user}/provider-accounts/{provider}/virtual-accounts
```

It requires existing Admin authentication and `users.view`, retains the manageable-user exclusion for staff/admin target users and restricts provider/account ownership through the existing projection.

Inspected `useVirtualAccountOperation` / `VirtualAccountLifecycle.readStatus`: Refresh and Check status also drive automatic polling and read saved operation/list state. They are not compatible with silently adding provider GET/import to those ordinary reads. They remain unchanged. Existing account/balance/transaction sync entrypoints keep their authority and behavior. Discovery uses its explicit manual command and independent schedule; a failed discovery never becomes a prerequisite for balance/transaction synchronization or a new assignment worker.

## Commands, scheduling and activation

Exact manual commands (examples supplied by the request; no account-specific runtime branch):

```bash
cd /home/dtd1201/projects/api_origin_wallet
php artisan nium:discover-virtual-accounts --provider-account-id=10
php artisan nium:discover-virtual-accounts --provider-account-id=10 --apply
```

Output contains DRY_RUN/APPLY and only counters: eligible accounts, discovered/new/existing/updated VAs, conflicts, skipped records and failed accounts. Provider bodies, exception text, Payment IDs, customer/wallet IDs and credentials are never printed by the command. HTTP/transport failures count as failed accounts; recognized ownership/identity conflicts also increment conflicts. An account failure publishes no partial import counts.

Configuration defaults:

```ini
NIUM_VA_DISCOVERY_ENABLED=false
```

`nium_va_discovery.account_limit=20` (clamped 1..200), `max_pages=20` (clamped 1..20). The enabled scheduler invokes `nium:discover-virtual-accounts --scheduled --apply` every ten minutes, with `onOneServer()` and `withoutOverlapping(30)`. The command also holds a 30-minute shared cache mutex. Use a central persistent cache for multi-server scheduling. At default provider timeout 30 seconds, page and run limits keep ordinary runs within that lease; operator timeout overrides must remain compatible with the lease. Database ownership locks remain authoritative if a worker lease expires.

Scheduled processing chooses never-attempted/oldest-attempted accounts first, advances attempt state even on an account failure, bounds account/page counts, and stops starting further accounts after 600 seconds. Account failures are isolated and return a failure summary. A 429 sets a monotonic durable origin/client cooldown, honors numeric or HTTP-date Retry-After (minimum 60 seconds), does not retry immediately, and is shared with enrolled detail reads. Quota exhaustion also stops retrieval without importing partial pages. Manual runs can operate with the periodic gate off; `--scheduled` remains gated and requires explicit `--apply`.

## Prepared regression matrix — not executed

`D` = `NiumVirtualAccountDiscoveryTest`; `PG` = `NiumVirtualAccountDiscoveryPostgresTest`.

| # | Required regression | Prepared coverage |
| --- | --- | --- |
| 1 | Production-shaped import | D production-shaped test, exact scope/query/auth fake and authenticated evidence assertions |
| 2 | Dry-run no domain persistence | D dry-run/default-command tests, complete domain snapshots |
| 3 | Idempotent repeat | D dry-run/idempotency test, one VA/detail, no duplicate detail update |
| 4 | Preserve Origin VA | D actual enrolled POST-evidence fixture and unchanged domain snapshot |
| 5 | No synthetic assignment operation | D production-shaped test, zero operations/requests; no enrichment enrollment |
| 6 | Multi-currency | D 23 records / two complete pages / four currencies, no currency filter |
| 7 | Null category | D production-shaped exact null assertions |
| 8 | GLOBAL retained | D raw/detail/API GLOBAL assertions, unknown funding rail |
| 9 | Missing accountNumber | D Payment ID reference mapping, no accountNumber invention, funding gate |
| 10 | Complete multi-page | D 23-record multi-page test |
| 11 | Incomplete/changing pages | D malformed-list data provider, count/page changes and failed second page |
| 12 | Duplicate Payment IDs | D malformed-list duplicate case |
| 13 | Invalid IDs | D control-character/INITIALIZED cases |
| 14 | Wrong customer/wallet/client | D response-identity cases and mid-GET account identity change |
| 15 | Cross-customer ownership | D atomic collision case and PG concurrent collision |
| 16 | Concurrent discovery | PG same-owner two-session race, exactly one VA/detail |
| 17 | Assignment/discovery race | PG actual POST-evidence resolver racing discovery; Origin remains sole assignment authority |
| 18 | Unverified account | D missing verification timestamp cases, zero HTTP |
| 19 | Security conflict | D conflicted-account case; read projection hides revoked binding |
| 20 | HTTP errors | D 301/401/403/500/503 and connection failure; no domain mutations/retries |
| 21 | HTTP 429 | D durable cooldown across accounts; shared per-page budget test |
| 22 | Empty listing | D unchanged existing VA/detail/scope snapshots |
| 23 | Customer/Admin reads | D Customer/Admin authorized reads, cross-customer/non-Admin denial and gated instructions |
| 24 | Scheduler gate/overlap/fairness | D disabled gate, cache mutex, bounded oldest-attempt selection, schedule source assertion and per-account failure isolation |
| 25 | No provider writes | Strict fake validates every allowed GET method/origin/path/scope/query; token-auth rejection; no non-GET recorded |
| 26 | No financial mutation | D exact balance/ledger sentinel snapshots and reservation/assignment table snapshots |
| 27 | Existing reconciliation intact | Existing assignment/reconciliation/legacy/webhook suites retained; operator command below |

Additional prepared coverage: contradictory stored currency/category/bank facts, null-preserving detail enrichment, environment/client change after import, failed authenticated evidence persistence, PostgreSQL raw-writer collision protection and immutable discovered ownership. Forked workers use independent connections, start barriers, server statement/lock timeouts and bounded cleanup; no live provider calls.

## Exact operator test commands — not run

Run only in disposable test environments. These tests contain fixture migration/setup code; executing them is a later operator action, not a check performed in this task.

SQLite discovery plus existing assignment/reconciliation regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' \
 php vendor/bin/phpunit \
 tests/Feature/NiumVirtualAccountDiscoveryTest.php \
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
 tests/Unit/NiumVirtualAccountAssignmentContractTest.php
```

Independent PostgreSQL discovery races/guards on the existing explicitly guarded BF36 disposable target (pcntl/posix required; harness resets only that target's schema):

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array NIUM_BF36_PG_TESTS=1 \
 DB_CONNECTION=pgsql DB_HOST=/tmp/nium-bf36-pg.operator DB_PORT=55483 \
 DB_DATABASE=nium_bf36_test DB_USERNAME=bf36_test \
 DB_PASSWORD="${BF36_TEST_PASSWORD:-}" DB_URL='' \
 php vendor/bin/phpunit tests/Feature/NiumVirtualAccountDiscoveryPostgresTest.php
```

Retain the existing assignment PostgreSQL suite's separate guard/cluster. It expects an already migrated disposable `nium_va_ledger_test` database on a `/tmp/nium-va-ledger-pg.*` Unix socket, including the new additive migration. Supply that cluster's local values; do not point this at BF36 or Production:

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array NIUM_VA_LEDGER_PG_TESTS=1 \
 DB_CONNECTION=pgsql DB_DATABASE=nium_va_ledger_test DB_URL='' \
 DB_HOST="${VA_LEDGER_PG_HOST:?set the disposable /tmp/nium-va-ledger-pg.* socket}" \
 DB_PORT="${VA_LEDGER_PG_PORT:?set the disposable cluster port}" \
 DB_USERNAME="${VA_LEDGER_PG_USER:?set the disposable test role}" \
 DB_PASSWORD="${VA_LEDGER_PG_PASSWORD:-}" \
 php vendor/bin/phpunit tests/Feature/NiumVirtualAccountSafetyLedgerPostgresTest.php
```

## Static validation and runtime hashes

Executed: PHP lint on all 16 changed/new PHP files; no syntax errors. `git diff --check` and explicit trailing-whitespace checks including new untracked source files: clean. No PHPUnit result is claimed. PostgreSQL trigger SQL and behavioral assertions still require the operator runs above.

Runtime manifest follows (`sha256sum`, lexicographic relative paths, LF terminators). Manifest SHA256: `7e025ec6f9600dba877e55e3728eb64ba6b16cfc2f313d9e683595c0a8e3e111`.

```text
98c81cca437ad59768a26162942ac85b84152160cf39b0247eb713dc7dd9306a  app/Console/Commands/DiscoverNiumVirtualAccounts.php
dbf1cf31f098117c2206a80923c0ea08ad2d9e6d1f6857b580f235ffbdabcbbf  app/Http/Controllers/Api/Admin/UserIntegrationLinkController.php
93d9c3b71d2446f1e130459a6a84de25ebd6b3398cbe8f220353a8cb883a0623  app/Http/Controllers/Api/User/ProviderAccountController.php
89c9bc07a82e5afe2364e34e600131bfafcadf903d704f15557a78978a8c7963  app/Models/NiumVirtualAccount.php
4c74efc000fb0613fa505edea6ea842409b8647b631e060f8e1d26d19513642b  app/Services/Nium/NiumVirtualAccountDetailEnrichmentService.php
7501c92a0dfc495f2f69dd01723c4bfa847dc053891f9d29386e2c44b335bf14  app/Services/Nium/NiumVirtualAccountDetailService.php
a08cdf7c305e55d78826c332e88f01a4fc527fd66ce44aaf40a456539e7858a7  app/Services/Nium/NiumVirtualAccountDiscoveryRetry.php
226243dc3b72dac03d2c68855f0e0965a79c16068099347790250ef90fa6e908  app/Services/Nium/NiumVirtualAccountDiscoveryService.php
c2c3ccb7c2e5adcd3ba9616ca2fec7f5d1c13e339376f81506d754f16cb334e8  app/Services/Nium/NiumVirtualAccountFacts.php
75bae900393a9a3f4df05870deeab4df799585c9c5e92947ccfdf31f942d031c  config/nium_va_discovery.php
05d584139ed319fa3d4be4961ae377720bcabf8d73d6adcd374101e93d02208e  routes/admin.php
05d57b0e5d7b7d517d128460819f539542a1f04916eebef7ec237b56f7e69830  routes/console.php
```

## Remaining limits and proposed rollout

There is no implementation blocker for authenticated inventory discovery. Activation is pending regression results, review and the normal Production release/migration approval. Funding semantics remain unverified and funding stays disabled for discovered inventory; that is a contained limitation, not a prerequisite for importing/displaying inventory.

Provider pagination has no demonstrated point-in-time snapshot token. The implementation rejects observable count/page/identity contradictions; it does not claim to detect every provider mutation that preserves all observed metadata. Missing records never drive deactivation, assignment resolution or financial decisions. More than the configured page bound fails closed rather than importing a prefix. Binding changes or conflicting nonempty facts require review, with no force-import/rebind option.

Proposed sequence, not executed:

1. Operator runs the prepared SQLite and both applicable PostgreSQL regressions; review trigger/locking behavior and preserved assignment behavior. Keep the discovery schedule off.
2. Review the scoped source/migration and hashes, preserve current uncommitted BF work, and deploy through the approved release process. Apply the additive migration with backup/change controls. No manual balance/ledger repair is involved.
3. Run the explicit provider-account dry-run. Inspect sanitized counts and authorized local/API projection; investigate any conflict rather than bypassing it.
4. Run explicit apply for the approved account, then repeat dry-run/apply to confirm stable counts and no duplicate VA/assignment operations. Verify Customer/Admin ownership and funding gating.
5. After separate activation approval, set `NIUM_VA_DISCOVERY_ENABLED=true`, rebuild configuration through the usual release process, verify shared scheduler/cache configuration and observe the ten-minute worker, rate-limit state and independent balance/transaction sync.
6. If needed, disable the gate to stop periodic discovery. Retain imported ownership/evidence; do not erase provenance with a migration rollback or alter financial state.
