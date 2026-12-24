# SEC06B — Encrypted configuration update

Date: 2026-12-24 (Asia/Bangkok).

Status: **SEC06B_VALIDATION_BLOCKED**. Local source implementation is complete;
privileged preparation/confinement verification is unavailable in this session.
This document is not authorization to install tooling, enable V3, migrate or cut over.

## Confirmed cause and retained baseline

`simple_workflow.prepare()` previously always copied the active ciphertext;
`validate()` always passed `[]` to `controller.compare_snapshots()`. The existing
comparator supports exact top-level configuration fingerprints, but separately
requires equality of all protected fingerprints. Thus its old approved-change
records cannot authorize a leaf inside a protected `nium_*` section. Exempting
the entire Nium section would lose protection for authorization V2 and siblings.

Local source inspection confirms all four supplied hotfixes are present:

| Hotfix | Local implementation retained |
| --- | --- |
| SEC06A.3 | `Tree.active_cache_directory()` and active-only read traversal accept the documented runtime-owned `0775` cache directory; candidates retain their stricter policy. |
| SEC06A.4 | `safety.secret()` opens a write-only terminal prompt, uses `getpass` and refuses visible-input fallback. |
| SEC06A.5 | `mount_namespace.py` maps filesystem-relative subtrees and permits only disjoint tmpfs alias views, retaining protected-path overlap checks. |
| SEC06A.6 | `fingerprint()` normalizes only release-prefixed `filesystems.links` keys, checks collisions and retains target comparisons. |

`safety.py`, `mount_namespace.py`, `build_config.php`, backup/recovery adapters and
the entrypoint shell script were not edited. Existing legacy top-level approvals
retain their old comparator behavior. Old simple settings need no new field;
old SOURCE_ONLY operation journals without mode/receipt fields remain supported.

The supplied Production baseline is active release
`/var/www/origin_wallet_releases/sec06-encrypted-20261223-04`, tooling beneath
`/opt/origin-wallet-deploy/sec06-20261223`. No VPS access occurred. Presence of
local hotfix source does **not** prove byte-for-byte equivalence with that
installed tooling. The operator must compare the installed files, retained
hotfix behavior and deliberate SEC06B differences before installation.

## Files changed in this task

| File | Change |
| --- | --- |
| `deploy/lib/simple_workflow.py` | Optional policy, preparation modes, bound receipt, RAM transform/re-encryption/persisted round-trip, reviewed validation, extended exact cleanup inventory, explicit current-DB validation scope. |
| `deploy/lib/configuration_update.py` | New private-input/receipt validation and reusable exact-path policy. |
| `deploy/lib/update_dotenv.php` | New pure Laravel dotenv transformer with nonroot/private-capture CLI. |
| `deploy/lib/encrypted_environment.php` | Existing `encrypt-verified` can emit verified ciphertext to the same protected anonymous capture used for decryption. Existing file-output behavior remains. |
| `deploy/lib/controller.py` | Exact leaf approvals compare presence/value hashes plus full remaining protected/config fingerprints; existing comparator still handles every other check. |
| `deploy/lib/validate_release.php` | Presence-aware leaf receipts and remaining-section fingerprints; preserve unaffected effective protected hashes and filesystem normalization. |
| `deploy/tests/config_update_cases.py` | Parser, approval, fingerprint, actual Laravel-library round-trip and key rejection tests; optional unprivileged existing-test subset. |
| `deploy/tests/config_preparation_cases.py` | Privileged disposable preparation/failure/cleanup/tampering and fresh-process cases, plus a real selected-backend PHP helper pipeline. |
| `deploy/tests/run.py` | Register both new suites without removing/skipping previous tests. |
| `deploy/templates/simple-settings.json.example` | Optional generic dotenv-to-config policy for the two requested BF38 paths; disabled template uses the supplied active-release name. |
| `deploy/templates/config-update.json.example` | Non-executable placeholder input; contains no real or fabricated Production authorization. |
| `docs/encrypted-environment-deployment.md` | Mode distinction and link to this report; retain earlier operating safeguards. |
| `docs/audits/SEC06B-encrypted-configuration-update.md` | This report and runbook. |

No application/payment, migration, dependency, vendor, Frontend Customer/Admin,
real dotenv, service or Production configuration file was edited. All existing
BF37.12, VA02 and BF38 source changes were retained.

## Operator usage

Commands below are forms for later separately authorized execution. Resolve
`/REVIEWED/TOOLING` to the reviewed installed tree beneath the supplied tooling
directory; confirm its actual layout. Use a new lowercase operation ID and an
unused final inactive release path. Keep the same private settings unchanged
through preparation, validation and any recovery. The key uses the existing
hidden terminal prompt, or existing `--key-fd N` with a protected input FD;
never put a key or update value in argv or exported environment.

SOURCE_ONLY is backward compatible and requires no update file:

```bash
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh prepare \
  --settings /root/sec06b/settings.json \
  --operation-id bf38-source-20261224-a --release-id bf38-source-20261224-a \
  --package /root/sec06b/reviewed-source.tar --sha256 REVIEWED_PACKAGE_SHA256 \
  --mode SOURCE_ONLY
```

Omitting `--mode SOURCE_ONLY` has identical behavior. Candidate ciphertext must
equal the active bytes. Protected configuration changes still reject. A source
change introducing new protected defaults also needs explicit review; it is not
silently exempted by SOURCE_ONLY.

SOURCE_AND_CONFIG requires a canonical root-owned, single-link `0600` private
JSON file under root-controlled non-writable ancestors. Do not use a file under
sticky `/tmp`, pass values as arguments or enable shell tracing. The input is
at most 128 KiB. It is the operator-owned private input, not a generated dotenv.

```bash
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh prepare \
  --settings /root/sec06b/settings.json \
  --operation-id bf38-config-20261224-a --release-id bf38-config-20261224-a \
  --package /root/sec06b/reviewed-source.tar --sha256 REVIEWED_PACKAGE_SHA256 \
  --mode SOURCE_AND_CONFIG --config-update /root/sec06b/approved-update.json
```

Both modes use the same validation command, without an encryption key:

```bash
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh validate \
  --settings /root/sec06b/settings.json --operation-id bf38-config-20261224-a
```

Use the matching SOURCE_ONLY operation ID for a SOURCE_ONLY candidate.
Successful validation remains `prepared_only`; no migration, service restart,
financial dispatch or cutover is authorized. Failed candidates retain their
existing rejected/recovery lifecycle. Do not relabel journals or reuse rejected
candidate directories. The private input may be removed under operator policy
after preparation; validation uses its bound value-free receipt, not the input
file, key or plaintext.

## Exact input and review contract

The optional settings field is a map, with no implicit opt-ins:

```json
{
  "configuration_updates": {
    "NIUM_STANDARD_USD_SWIFT_POPULATION_ENABLED": "nium_standard_usd_swift.population_enabled",
    "NIUM_STANDARD_USD_SWIFT_POPULATION_AUTHORIZATION_JSON": "nium_standard_usd_swift.population_authorization"
  }
}
```

Without it SOURCE_AND_CONFIG rejects. The framework contains no country list or
BF38 business rule. Settings review controls subsequent reusable mappings.
Duplicate/overlapping targets, wildcard paths, infrastructure/credential dotenv
names and core application/database/provider-service/cache/queue/storage paths
cannot be opted into this phase. Existing APP_KEY, database/Nium credentials
and the environment encryption cipher remain unchanged.

The update file has exactly these fields:

| Field | Contract |
| --- | --- |
| `schema` | Exactly `sec06.config-update.v1`. |
| `active_identity` | Exact approved active-tree SHA256, using the existing identity format. |
| `package_sha256` | Exact approved candidate archive SHA256. |
| `updates` | Nonempty object of permitted dotenv key to **literal string**. Each UTF-8 string is at most 65,536 bytes, with no control characters. Boolean values are strings such as `"true"`; authorization JSON is a JSON-encoded string value. Removal is not supported. |
| `reviewed_changes` | Exactly one record per updated key's configured target; no extras, duplicate paths, overlaps or unused/no-op approvals. |

Each review record has exactly `key`, `from_present`, `from_sha256`,
`to_present`, `to_sha256`, `approval`. `approval` is an existing **nonsecret**
review reference of 1–100 ASCII letters/digits/period/underscore/colon/hyphen,
starting with a letter/digit. It is an operator declaration, not an automatically
issued business approval or a new signature/key-management system.

`key` is an exact dotted leaf path with an already-existing array parent.
Presence fields are JSON booleans; missing is `{present:false, sha256:null}`.
Present `null` and present `false` each have `present:true` and different hashes.
`to_present` must be true. Both state tuples cannot be identical.

The hashes are the existing PHP `fingerprint()` format: SHA256 of PHP
`json_encode(normalized(value, releaseRoot), JSON_THROW_ON_ERROR)`. Associative
arrays are recursively key-sorted; normal release/storage value normalization
is retained. For these BF38 leaves, hash the **effective boolean/decoded config
authorization object**, never the raw dotenv JSON string. For example, present
null hashes JSON bytes `null`; false hashes `false`; true hashes `true`.
Use the actual approved old state, including absence, rather than assuming the
template's illustrative missing state applies to Production. Review the target
object independently; never grant approval by copying whatever a candidate
happens to output after validation fails.

The [placeholder template](../../deploy/templates/config-update.json.example)
must be replaced from existing operator-reviewed artifacts. It deliberately
cannot be executed unchanged. No real authorization, evidence or evidence digest
has been created by this task.

The input's exact raw bytes receive a separate update SHA256. The journal keeps
that digest, schema, active/package identities, key names and reviewed path/hash
records only. It never stores `updates`, dotenv contents, authorization JSON,
credentials or the environment encryption key. The root-private journal and
unchanged settings bind validation to the same review receipt. Active/resource,
candidate/resource, archive, reference and settings drift checks still run.

Validation asks both fresh snapshot processes for the **same exact paths**.
The helper uses `array_key_exists`, not a null-coalescing lookup, for presence.
It fingerprints those values and removes only those leaves from copies used
for remaining-section fingerprints. All siblings, authorization V2, unrelated
top-level sections and effective post-bootstrap protected values still compare.
An effective approved value substituted during bootstrap rejects. Original full
config/protected hashes are retained in the private snapshots. The old strict
comparator then checks the remaining protected/config hashes, proxy, Scheduler,
routes, versions, current DB schema, database queue and persistent cache. No
protected section is globally skipped and no wildcard approval is supported.

## Encryption, cache and cleanup behavior

SOURCE_ONLY retains its byte-for-byte copy/decrypt/build behavior.
SOURCE_AND_CONFIG uses the same coordination lock, pinned candidate, RAM
allocation, Runner, runtime UID and hidden/protected-FD key input:

1. Read the active ciphertext; decrypt with `decrypt-capture` into a private
   root-owned anonymous output FD, under the selected confinement backend.
2. Place original plaintext and literal update values only in the existing
   checked tmpfs workspace. Run `update_dotenv.php` nonroot with **no filesystem
   write roots** and the same protected output-FD policy.
3. Parse using the installed Laravel-compatible `vlucas/phpdotenv` parser.
   Reject duplicate assignments and malformed/incomplete trailing multiline
   input. Replace only specified assignments and append new specified keys.
   Original entry syntax/order is retained for other assignments; comments and
   line endings may be normalized. No shell sourcing or evaluation occurs.
4. Quote updated values literally, escaping backslashes, double quotes and
   dollar signs. Parse old/new dotenv and require strict equality for every
   unlisted value. Reject indirect `${UPDATED_KEY}` changes outside the approved
   update. Require each updated parsed value to equal its requested literal.
5. Invoke the existing `encrypt-verified` with the **same key and configured
   cipher**. It performs the existing Laravel round-trip before returning
   ciphertext through private capture. The parent exclusively writes only the
   candidate `.env.encrypted` as root:root `0600`.
6. Read the candidate ciphertext back, require identical published bytes, and
   decrypt those exact bytes with `decrypt-capture` from RAM. Require equality
   with the updated dotenv; record the candidate ciphertext digest and verified
   round-trip result. No helper receives a persistent output write root.
7. Link the exact RAM dotenv, build caches using unchanged `build_config.php`
   and the existing runtime identity/cache-only write boundary, install checked
   caches as www-data:www-data `0600`, and clean up the bound link/workspace.
8. Verify ciphertext/cache inventory, candidate identity, active identity,
   references and settings before recording `built_unvalidated`. Separate
   validation boots from persistent caches with no dotenv or encryption key.

The runtime config cache remains necessary persistent plaintext secret material,
with its existing restrictive permissions. No persistent **plaintext dotenv**
is created. RAM input cleanup recognizes only the explicitly extended file
inventory; ownership, mode, device, inode, link and liveness checks are retained.
Ambiguity still produces cleanup failure rather than deleting uncertain files.
Key material is removed from working references after crypto operations; no
memory-zeroization or physical RAM-erasure guarantee is claimed.

## Local tests and actual results

Only synthetic fixture values were used. No application/bootstrap, DB, service,
external HTTP or Nium call was executed. Requiring `vendor/autoload.php` in pure
tests loads parser/encryption libraries; it does not load the actual environment.

Executed:

```bash
python3 -B - <<'PY'
import ast
from pathlib import Path
for path in Path('deploy').rglob('*.py'):
    ast.parse(path.read_text(), filename=str(path))
print('PASS Python source syntax')
PY

/usr/bin/python3 -I -B deploy/tests/config_update_cases.py --existing-pure
```

The selected existing `SourceSyntax` suite also lints **all deployment PHP
helpers** with `php -l` and **all deployment shell entrypoints** with `bash -n`.
Actual final results:

| Check | Actual result |
| --- | --- |
| Python AST syntax, all deployment Python sources/tests | PASS |
| PHP lint, all deployment PHP helpers | PASS through the existing syntax suite |
| Bash syntax, all deployment shell entrypoints | PASS through the existing syntax suite |
| Both JSON templates | PASS |
| New SEC06B pure tests | **16/16 PASS** |
| Existing independent tests: syntax 3, archive guards 4, configuration gates 4, filesystem links 5, terminal secrets 7 | **23/23 PASS** |
| Combined unprivileged run | **39 tests, 0 failures/errors/skips** |
| Synthetic secret leakage detection | PASS |
| Complete Mount Namespace suite | BLOCKED before tests: root required |
| Complete Landlock suite | BLOCKED before tests: root required |
| New privileged preparation/real selected-helper pipeline | NOT EXECUTED |

Suite registration was independently counted without execution: **230 Mount
Namespace / 199 Landlock** methods, comprising the previous 199/168 plus 16 pure
and 15 privileged SEC06B additions. These are inventory counts, not PASS counts.

New pure coverage includes exact input, bindings, malformed/duplicate JSON,
credential-policy rejection, JSON/dotenv quoting, literal shell characters,
indirect interpolation changes, missing/null/false distinction, exact/no-op/
wildcard/duplicate review rejection, unauthorized protected/V2 changes, effective
bootstrap differences, actual Laravel-library encryption round-trip and wrong
key refusal, protected output-capture refusal, unchanged SOURCE_ONLY comparator,
and fresh-process **comparator** execution without a key. PHP fixture programs
travel on stdin and must create no files in their disposable working directory.
Output contains booleans/hashes only; private failure buffers are never rendered.

The additional privileged preparation suite has 15 methods. It covers old
SOURCE_ONLY arguments/settings/journals, successful bound SOURCE_AND_CONFIG
orchestration, private input metadata, failed decrypt/update/encrypt/round-trip/
cache-build cleanup, candidate ciphertext tampering, active drift, unauthorized
V2 changes, a fresh validation process without the private input/key using
synthetic snapshots, and a real selected-backend PHP parser/encryption/capture
pipeline using the installed Laravel library. These methods are registered in
the complete harness and **were not run here**.

Attempted complete suites:

```bash
/usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06b-mount-20261224-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace

/usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06b-landlock-20261224-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Both exited 1 before fixture/test execution with
`FAIL disposable_harness_requires_root_for_ownership_cases`. Session evidence:
UID 1000, `CapEff=0`, `CapBnd=0`, `NoNewPrivs=1`. No root ownership, actual
mount namespace, runtime-UID cache build or privileged cleanup PASS is claimed.
No backend fallback, weakened ownership guard or synthetic replacement for
privileged runtime evidence was introduced.

An authorized disposable compatible host must run these same commands as root,
with **new workspace suffixes**, and require zero failures/skips plus leakage
PASS. Actual installed-library traversal, ownership and kernel restrictions
remain subject to those runs. A pure subset PASS does not satisfy this gate.

## BF38 authorization and migration runbook

The deployment framework does not generate/upgrade V2/V3 authorization, infer
Nium evidence, or approve business policy. Populate the private update only from
the business owner's existing approved V3 artifact. Its schema/mode/population,
principal-only policy, owner-approved fee basis and unverified customer-specific
provider-fee applicability remain the application contract. Its exact scope
comes from `NiumStandardUsdSwiftAdmission::genericBusinessScope()`; do not infer
it from country examples or copy V2 into V3. Authorization V2 remains outside
the two approved paths and is compared unchanged.

The unchanged forward-only migration is:
`database/migrations/2026_12_23_000001_bind_dynamic_beneficiary_and_bank_countries.php`.
Local SHA256:
`14f9e2cd8063593209dc4c72ed2902996858209dcac1d30e52f8a8ce6bbf13aa`.
It replaces four validator functions, without rewriting records. No migration
was run, modified, emulated or marked PASS by this task.

Proposed operator sequence, requiring the existing financial-safe maintenance,
writer coordination and backup approvals:

1. **Inspect exact installed definitions before changes.** In an approved
   read-only DB session resolve and privately capture `pg_get_functiondef` for
   `nium_v2_assert_swift_authority(nium_dynamic_verified_authorities)`,
   `nium_v2_authority_insert()`, `nium_fin_v2_snapshot_insert()` and
   `nium_live_grant_insert()`. Confirm each exists. Against each saved definition,
   check every exact `replaceOnce()` needle from the reviewed migration occurs
   **once**, without altering whitespace to force a match. The first two require
   four replacements each (scope allowlist, `FOR k, v ...` loop insertion,
   identifier branch, beneficiary-country predicate). The last two require two
   each (`BEGIN\n` insertion and the respective original destination predicate).
   If any differs, stop for source review; do not edit the Production migration
   or weaken its match check. Confirm pending migration history and schema.
2. **Backup and verify.** Use the existing independent encrypted source and DB
   backups, verify their bound journals/digests and the existing recovery/restore
   readiness. Retain old ciphertext, runtime cache and routine-definition
   evidence. Do not downgrade the established database TLS/authentication policy.
3. **Prepare and validate the candidate before migration.** Use the reviewed
   archive, active identity, input identity and settings above. Require clean
   `built_unvalidated` followed by `prepared_only`. This proves candidate config
   compatibility and bounded connectivity/schema compatibility **against the
   current database only**. Source identity, cache and ciphertext stay pinned.
4. **Apply only the approved migration.** Under separately approved maintenance
   and writer coordination, run the existing operator migration procedure for
   this exact file; do not run a blanket set of pending migrations. The SEC06B
   helper performs no migration and does not release writer/financial fences.
5. **Verify actual installed validators and history.** Independently read all
   four definitions back; verify the entire V2 country tuple checks, nullable
   raw bank-country handling, historical fallback and owner/provider/balance/
   beneficiary bindings against the reviewed replacement output. Verify the
   expected migration-history entry and retain private before/after definition
   digests. Unchanged old/new snapshot fingerprints of one shared DB are not
   evidence that this migration applied correctly.
6. **Verify candidate runtime after migration.** Perform a separately reviewed
   fresh, nonroot, confined read-only candidate runtime validation using the
   existing `validate_release.php`/Runner and final cache pins, without dotenv
   or environment key. Check current schema and the separately verified four
   validators; require the approved disposable DB/runtime regression evidence
   for new and historical country bindings. Do not insert financial records or
   call Nium on Production for a smoke test. `simple validate` intentionally
   accepts only `built_unvalidated`: do not relabel a `prepared_only` journal or
   reuse a rejected candidate to force another validation. The operator must
   review the standalone read-only validation invocation; SEC06B adds no new
   migration/revalidation orchestrator.
7. **Manual cutover.** Only after config, DB migration and post-migration runtime
   gates all pass, follow the existing separately approved manual cutover and
   worker/scheduler/drain procedures. Validate encrypted boot/reboot from final
   persistent caches without the environment key. A forward-only DB change is
   not undone by switching source; retain compatible historical readers and use
   the approved recovery procedure rather than attempting this migration's down.

Journals now explicitly record `database_validation_scope` as
`current_database_readonly_snapshot` and `post_migration_runtime_validated=false`.
The helper never asserts the latter gate or executes a migration/cutover.

## Tooling packaging and remaining blockers

After reviewing/testing, package the deployment tree only, preserving the
existing installed layout. Example **local packaging command**, not executed:

```bash
tar --exclude='__pycache__' --exclude='*.pyc' -czf /tmp/sec06b-tooling-20261224.tar.gz \
  deploy/lib deploy/scripts deploy/templates deploy/tests \
  docs/encrypted-environment-deployment.md \
  docs/audits/SEC06B-encrypted-configuration-update.md
sha256sum /tmp/sec06b-tooling-20261224.tar.gz
```

This includes existing helper dependencies and retained hotfixes, not application
packages, real settings/input, dotenv/ciphertext, caches, journals or backups.
Retain the current installed tooling for recovery. The operator must compare
the installed SEC06A.3–A.6 baseline and SEC06B delta, test in the disposable
compatible environment, review the archive digest, and install the complete
root-controlled library/entrypoint/template set under the existing tooling
location during coordinated operator maintenance. Do not replace individual
imports with an incomplete mixed version. The settings schema remains
`sec06.simple.v1`; add the optional policy only between bound operations, and
retain the original settings for older operations/recovery. No installation
command or automatic service change was executed here.

Remaining blockers: complete privileged regression and real helper/cache/build/
cleanup confinement evidence; exact Production installed-tool comparison;
operator-supplied approved V3 artifact and source/package/update review; actual
Production pattern preflight, backups, approved migration and post-migration
runtime checks before any manual cutover. These cannot be represented by a
synthetic PASS. The existing nonsecret `confirm()` terminal limitation noted
in SEC06A.4 remains outside this change; recovery must retain its established
operator handling.

No SSH, Production/Staging deployment/config/data change, service restart,
live Nium request, financial transaction, migration, Git commit/push/reset or
real secret-value read occurred.
