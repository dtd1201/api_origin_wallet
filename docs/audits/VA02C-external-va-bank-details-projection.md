# VA02C — External VA Bank Details Projection

Status: **IMPLEMENTED_PENDING_TEST**. The receiving-bank projection is implemented. Customer component tests passed **25/25**; PHP lint passed. PHPUnit, PostgreSQL tests, migrations, live Nium calls and deployment were **not** run.

## Root cause and correction

VA02A correctly validated authenticated GET observations and stored the bank facts. `NiumVirtualAccount::toArray()` then unconditionally replaced account name, bank address and both routing pairs with null for every `authenticated_provider_discovery` row. That restriction coupled bank-detail visibility to unresolved funding-category/rail semantics. No existing workflow could remove it.

VA02C removes only that blanket detail redaction. The existing `detail` relation now exposes authenticated facts in the same fields used for Origin-created VAs. Previously imported records with stored details become readable through the existing authorized read endpoints without a new import, approval or provider inquiry.

The existing ownership filter remains authoritative: revoked eligibility, changed client/environment/customer/wallet, verification revocation or security conflict hides the discovered record before serialization. Ordinary list requests remain local reads with no provider HTTP.

## Separate authorities

| Concept | Evidence / behavior |
| --- | --- |
| Verified external VA ownership | VA02A authenticated customer/wallet-scoped GET, verified persisted provider account, frozen discovery binding and collision checks; exact current binding checked on reads |
| Authenticated receiving-bank facts | The validated GET fields stored by the established bank-detail mapper; display each available fact without deriving another field |
| Verified funding category/rail | Not established by missing category, GLOBAL, an account name or a routing code; no enum conversion |
| Authorization for financial operations | Remains with existing financial/admission services and their consent/accounting safeguards; reading bank details grants no authority |

External metadata is deliberately unchanged: `funding_ready=false`, `funding_rail=null`, `funding_instructions=null`, `funding_unavailable_reason=discovery_funding_semantics_unverified`. These fields continue to describe unestablished financial eligibility. They no longer suppress the independent receiving-bank `detail` fields. No authorized funding-instruction object, transfer action or financial permission is fabricated.

`accountCategory=null`, `accountType=GLOBAL` and `accountName=NIUM PTE LTD CMA` remain exact provider facts. Neither SELF_FUNDING_ACCOUNT nor WIRES is inferred. No accountNumber field is introduced.

## Established mapping and source evidence

Inspected repository evidence:

- `docs/nium-va-details-phase3c.md`, Provider contract / Storage sections: records the previously inspected official Nium GET V2/OpenAPI `virtualAccountDetailsV2`, `VirtualAccountResponseDTO.content` / `WalletPaymentIdsResponseDTO` mapping. This is existing repository evidence, not a fresh external documentation verification.
- `docs/nium-va-details-phase3c2.md`: explicitly separates provider GLOBAL from requested WIRES; preserves nonempty verified facts and rejects incomplete routing pairs atomically.
- `tests/Fixtures/nium/virtual-account-details-v2.json`: existing Origin enrichment fixture includes the same bank fields and GLOBAL provider type.
- `NiumVirtualAccountFacts::parse()` is shared by Origin detail enrichment and external discovery. VA02C does not change the mapper or its validation.
- `NiumVirtualAccountSafetyLedger` and legacy `NiumVirtualAccountReconciliationService` already store the Payment ID as the VA reference. `NiumVirtualAccountDetailServiceTest` asserts exact numbered routing pairs and the independent provider GLOBAL/local requested WIRES values.
- VA02A's operator-supplied authenticated Production response confirms the external GET item shape, null category and GLOBAL/name/bank values. Actual routing values and addresses are shown only when actually returned and validated, never copied from documentation examples.

| Provider field | Existing receiving projection | Limits retained |
| --- | --- | --- |
| uniquePaymentId | provider_payment_id / virtual_account_reference | Existing VA-reference mapping; not a newly asserted accountNumber contract |
| currencyCode | currency | Exact currency; no currency/corridor authorization inferred |
| accountName | detail.account_name | Exact observed account name, including NIUM PTE LTD CMA |
| fullBankName | detail.bank_name | Exact full display name |
| bankName | detail.provider_bank_name | Exact provider bank identifier; established bank_name fallback when full name is absent |
| bankAddress | detail.bank_address | Exact observed address, including stored line breaks |
| routingCodeType1 / routingCodeValue1 | detail.routing_code_type / routing_code_value | Both observed values required; no invented routing type |
| routingCodeType2 / routingCodeValue2 | detail.routing_code_type_2 / routing_code_value_2 | Actual second pair; not automatically an intermediary |
| accountType | External account_type and detail.provider_account_type | GLOBAL remains GLOBAL; funding_rail remains null |
| accountCategory | account_category and detail.provider_account_category | Null remains null |

There is **no additional provider-contract blocker for displaying these authenticated facts through the established mapping**. Display does not certify that every field needed for a particular incoming transfer rail is present or that the VA permits a particular funding category. Such operation-specific instructions remain unestablished and are not synthesized.

Missing optional facts remain null while available facts are readable. A new half routing pair continues to fail the existing atomic discovery validation; the prior authenticated facts remain intact and readable. This preserves VA02A's incomplete-response coverage instead of importing ambiguous routing data. No existing fact is cleared by a later null observation.

## Customer frontend compatibility — inspected and tested

Customer repository: `/home/dtd1201/projects/origin-wallet-platform`.

- `src/services/providerAccountService.ts:getVirtualAccounts` calls the existing Customer VA endpoint and returns its data.
- `src/lib/virtualAccountLifecycle.ts:readStatus` stores returned accounts without translating active to an assignment outcome.
- `src/pages/account/AccountVirtualAccounts.tsx:55` includes `assigned`, `active` and `approved` in the default/Approved view. The Pending view selects pending records only.
- The existing receiving modal reads the returned account name, reference, currency, bank name/address and both routing pairs directly. It does not gate those fields on `funding_ready`. The existing label “Virtual Account Number” displays the Payment ID/reference; VA02C does not create an accountNumber value or claim a new semantic mapping.
- The selected modal resolves its record from the current accounts by ID. A refreshed empty/filtered list removes the modal and its bank fields.

**No Customer frontend runtime change was needed.** Added component regressions render the actual page with API-shaped external inventory, null category, GLOBAL and false/null financial metadata. They cover both default and explicit Approved URLs, exact receiving-bank values, missing fields, exclusion from Pending and removal after the record disappears. All existing cases in that component suite remain present.

Executed command:

```bash
cd /home/dtd1201/projects/origin-wallet-platform
./node_modules/.bin/vitest run src/pages/account/AccountVirtualAccounts.test.tsx
```

Result: **1 test file passed, 25 tests passed**, including five added cases. This is component-level evidence with mocked API/lifecycle data, not a Production browser or live API verification.

## Admin frontend compatibility — API availability is not UI visibility

Admin repository: `/home/dtd1201/projects/admin_origin_wallet`.

`src/pages/admin/AdminProviderAccounts.tsx` calls `getAdminProviderAccountSubmissions`, backed by KYC provider submissions, and links to historical assignment evidence. `src/lib/api.ts` has no consumer for the VA02A `/admin/users/{user}/provider-accounts/{provider}/virtual-accounts` endpoint. The page currently says live VA inventory is unavailable from its API integration.

Therefore **Admin UI inventory/bank-detail visibility is not implemented or claimed**. The authorized Admin API reuses the corrected projection and its existing RBAC/manageable-user checks; new PHP regressions cover readable bank facts and hiding after revocation. Connecting an Admin inventory screen would be a separate frontend integration; it is unnecessary for the requested Customer receiving-details outcome. No Admin frontend file was changed.

## Migration and PostgreSQL compatibility review

VA02C requires **no new migration**. The VA02A migration and all discovery/assignment/concurrency runtime services are byte-for-byte unchanged by VA02C.

Reviewed `2026_12_21_000001_add_nium_va_discovery.php` against the existing VA schema and Origin write paths:

- Existing nullable Payment IDs, category/type columns, requested rails, assigned status/timestamps and detail rows retain their schema/values. Existing records receive the default `origin_assignment` marker; no discovery evidence or verified assignment proof is backfilled.
- Origin writers that omit all new columns keep that default. Pending legacy inserts with a null Payment ID are allowed; later non-null identity updates use the existing PostgreSQL READ COMMITTED requirement.
- The lookup index is non-unique; existing Origin/Origin collision history is not silently rewritten or made impossible to migrate. Existing per-account Payment ID uniqueness remains. Discovery rejects ambiguous existing ownership.
- The PostgreSQL provenance CHECK requires scope/observation metadata only for discovered rows. Discovery's scope/item remain encrypted and hidden. Discovered identity/provenance cannot be reassigned through UPDATE.
- Trigger and application use the same positive 60-bit key from the first 15 hex characters of SHA256(`nium-va-collision:` + Payment ID), held with `pg_advisory_xact_lock`. The trigger's SQL hash uses PostgreSQL built-ins; no new extension is required on the existing PostgreSQL 14 test target.
- Application persistence keeps provider-account-first locking, established wallet/currency coordination and sorted Payment ID locks. The database trigger protects discovered IDs against a second row even from a legacy/raw writer. No global claim is made that it repairs old Origin/Origin collisions.
- The non-null writer READ COMMITTED guard matches `NiumVirtualAccountSafetyLedger::lockPaymentIdForWriter`; it intentionally fails closed under an incompatible isolation level. Existing ledger rejection coverage remains.
- Forward-only migration recovery/provenance retention is unchanged. There is no migration/deployment/data manipulation in this task.

Two additional PostgreSQL regressions prepare compatibility verification: an old-style Origin writer omitting new fields (including pending null Payment ID and later assigned/readable banking details), and inspection of the actual advisory key held by the trigger in `pg_locks` before the application lock primitive is called. All five existing independent discovery/ownership race tests remain intact.

Production's installed schema, process versions and session isolation were not queried. Compatibility is assessed from repository schema/write paths; it is not a claim that the deployed runtime was independently verified. VA02C is a projection-only update on VA02A. If VA02A has not yet been fully deployed, its migration/runtime prerequisites still apply: deploy all ownership-aware readers/writers before enabling/importing discovery. Old runtimes do not implement the discovered-binding read filter. Keep the periodic gate at its existing disabled default until the normal approved rollout; no new manual approval workflow is added for viewing bank facts.

## Files changed by VA02C

Backend `/home/dtd1201/projects/api_origin_wallet`:

1. `app/Models/NiumVirtualAccount.php` — remove external bank-fact redaction; preserve financial metadata and hidden provenance/evidence fields.
2. `tests/Feature/NiumVirtualAccountDiscoveryTest.php` — replace the superseded blanket-redaction expectations with exact authenticated bank values; retain financial, ownership, GET-only and all other VA02A coverage.
3. `tests/Feature/NiumVirtualAccountBankDetailsProjectionTest.php` — new projection/ownership/financial-separation regressions.
4. `tests/Feature/NiumVirtualAccountDiscoveryPostgresTest.php` — add legacy-writer/actual-lock compatibility cases; existing concurrency tests unchanged.
5. This report. VA02A's report remains the historical implementation record; its bank-redaction restriction is superseded by VA02C.

Customer frontend `/home/dtd1201/projects/origin-wallet-platform`:

6. `src/pages/account/AccountVirtualAccounts.test.tsx` — tests only; no frontend runtime change.

No financial/admission, ledger, reservation, fee/FX, assignment, transport, discovery, migration or Admin frontend implementation changed. Pre-edit hashes confirm that all other VA02A/BF37.12 source changes remain intact.

Runtime SHA256 (`app/Models/NiumVirtualAccount.php`): `4dd535e8c0ad3095bab777d4d7e2fc177f29ad51003d1b3e3a07f76ac5696839`.

Unchanged VA02A migration SHA256: `5b4c5b61a4b30d4a638dd61972c2da4e8febb12b221a7cdf422b2f0d9ab4b00f`.

## Regression preparation and checks

New PHP projection coverage prepares complete external banking values, both routing pairs, null category/GLOBAL, unknown financial rail without permission, individually missing facts and established bank-name fallback, rejected incomplete observations, invalid/revoked bindings, cross-customer denial, unchanged Origin bank fields/requested WIRES, Admin API ownership and no read-time provider/financial writes. Existing VA02A import accounting sentinels and concurrency assertions remain.

Executed: PHP lint on the four changed/new PHP files; no syntax errors. Backend/Customer `git diff --check` and explicit trailing-whitespace checks on new files: clean. The Customer component result above is the only executed behavioral test suite. **No PHPUnit or PostgreSQL PASS is claimed.**

## Consolidated VA02A + VA02C operator commands

Prepared commands below are not executed in this task. PHP test fixtures run migrations only on their disposable test databases when the operator executes them.

SQLite discovery/projection plus retained assignment/reconciliation suites:

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' \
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
 tests/Unit/NiumVirtualAccountAssignmentContractTest.php
```

VA02A independent PostgreSQL races plus VA02C compatibility cases (pcntl/posix required; existing guarded harness resets only the specified disposable schema):

```bash
cd /home/dtd1201/projects/api_origin_wallet
env -u DB_CACHE_CONNECTION -u DB_CACHE_LOCK_CONNECTION \
 APP_ENV=testing CACHE_STORE=array NIUM_BF36_PG_TESTS=1 \
 DB_CONNECTION=pgsql DB_HOST=/tmp/nium-bf36-pg.operator DB_PORT=55483 \
 DB_DATABASE=nium_bf36_test DB_USERNAME=bf36_test \
 DB_PASSWORD="${BF36_TEST_PASSWORD:-}" DB_URL='' \
 php vendor/bin/phpunit tests/Feature/NiumVirtualAccountDiscoveryPostgresTest.php
```

Retained assignment PostgreSQL suite on its separate, already migrated disposable VA-ledger cluster (including VA02A migration; not BF36 or Production):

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

Customer receiving view plus existing lifecycle/store/hook regressions (only the first file was executed here):

```bash
cd /home/dtd1201/projects/origin-wallet-platform
./node_modules/.bin/vitest run \
 src/pages/account/AccountVirtualAccounts.test.tsx \
 src/lib/virtualAccountLifecycle.test.ts \
 src/lib/virtualAccountOperation.test.ts \
 src/hooks/useVirtualAccountOperation.test.tsx
```

No provider-contract blocker remains for factual receiving-bank display. Operation-specific funding eligibility/rail semantics remain unasserted, with existing safeguards unchanged. Remaining validation is the operator's PHP/PostgreSQL regression and normal release verification, not a new provider inquiry or approval step for bank-detail visibility.
