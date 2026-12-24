# SEC06A.6 — Filesystem link key normalization

Date: 2026-12-23. Status: **IMPLEMENTED_PENDING_TEST**.

## Confirmed root cause and correction

The operator reports successful preparation and both snapshots, with the
filesystem fingerprint difference isolated to these link keys:

- Active: `/var/www/origin_wallet_releases/va02-discovery-20261221/public/storage`
- Candidate: `/var/www/origin_wallet_releases/sec06-encrypted-20261223-03/public/storage`

Both resolve shared storage to `/var/www/origin_wallet/storage`. Other protected
configuration, financial policies, routes/Scheduler, schema and runtime-version
comparisons were reported equivalent.

Source confirms the false positive: `normalized()` sorts associative arrays and
normalizes their **values**, but PHP `array_map` preserves these string keys.
The release names therefore survive in `filesystems.links` when `fingerprint()`
encodes the configuration. Sorting does not normalize a path key.

`fingerprint()` now has an optional filesystem-links context, enabled only for
the top-level `config.filesystems` hash and the protected `filesystems` hash.
Within that configuration's `links` map, a string key starting with the exact
current release root plus `/` becomes `{release}/<relative-link-path>`.
The two confirmed keys thus become `{release}/public/storage`. A neighboring
root-name prefix does not match, and different relative link paths stay distinct.

Every target still passes through the existing `normalized()` value handling.
Different normalized targets, disk fields, missing/additional links and missing
`links` fields remain differences. Before inserting each normalized key,
`array_key_exists` must be false; collisions throw the existing fixed validation
exception rather than overwriting a link. A non-array `links` value refuses.
The helper's existing catch prints only `FAIL release_validation` on failure.

`normalized()` itself, other map keys and all non-filesystem fingerprints are
unchanged. No global recursive key normalization or filesystem exemption was
added. The existing protected-path list, comparator, approval rules, APP_KEY,
financial checks, routes/Scheduler and DB validation remain unchanged. Only a
local copy of snapshot data is transformed; Laravel config, generated caches,
symlinks and application runtime behavior are not modified.

## Exact changed files

| File | Change |
| --- | --- |
| `deploy/lib/validate_release.php` | Scoped `filesystems.links` key normalization/collision check, enabled at both configuration and protected filesystem fingerprint call sites. |
| `deploy/tests/filesystem_cases.py` | New five-method synthetic-data suite using real PHP functions and production fingerprint loops, followed by the actual snapshot comparator. |
| `deploy/tests/run.py` | Import and register the additional suite; prior methods/assertions/leakage detection retained. |
| `docs/encrypted-environment-deployment.md` | Current status, expected counts, compatibility note and fresh full-suite commands. |
| `docs/audits/SEC06A.6-filesystem-link-normalization.md` | This report. |

No settings, environment/key, production journal, candidate state-machine,
confinement, application/financial or vendor file changed.

Source references: `deploy/lib/validate_release.php:24` retains value
normalization; `:40` implements scoped key normalization and collision refusal;
`:130` and `:135` enable it at the two filesystem fingerprint call sites.
`deploy/tests/filesystem_cases.py:161` begins the five regression methods;
`deploy/tests/run.py:685` registers them. The state restrictions are in
`deploy/lib/simple_workflow.py:720` (preparation), `:808` (validation), `:681`
(rejection) and `:846` (recovery).

## Regression source

`FilesystemLinks` in `deploy/tests/filesystem_cases.py` adds:

1. `test_filesystem_links_equivalent_release_maps_pass`: different release roots
   with identical shared targets, plus an equivalent release-local storage target
   under the existing value-normalization contract. Both filesystem fingerprint
   locations match and `compare_snapshots(..., [])` passes.
2. `test_filesystem_links_different_targets_fail`: changed storage target remains
   `candidate_compatibility` failure.
3. `test_filesystem_links_missing_or_additional_fail`: empty map, missing field,
   additional entry, changed relative link path and neighboring root-name prefix
   all remain incompatible.
4. `test_filesystem_links_normalization_collisions_fail`: absolute and already
   normalized keys collide and refuse in either insertion order.
5. `test_filesystem_links_protected_comparisons_unchanged`: disk values, disk map
   keys, unrelated link maps, APP_KEY, DB/queue/cache policies, wallet/admission,
   Nium/KYC and `nium_*` changes still fail the unchanged comparator.

The test harness extracts the actual helper definitions and both production
fingerprint loops at exact textual boundaries, refusing if those boundaries
change. PHP runs them with synthetic configuration and a minimal array-backed
config reader. No duplicate normalizer is used. It does not execute the helper's
CLI entry, vendor/application bootstrap or `boundedDatabase()`. PHP reads this
synthetic test program over stdin; output fingerprints remain privately captured
and failure assertions do not print raw buffers.

All prior tests remain. Based on the preceding SEC06A.5 source inventory of
194 Mount Namespace / 163 Landlock methods, five shared additions give expected
totals **199 Mount Namespace / 168 Landlock**. These are source counts, not new
executed results. No tests, skips or backend fallbacks were introduced as a
substitute for existing checks.

## Exact operator regression commands

Run only on the authorized disposable local host, with a fresh workspace per
attempt. None of these commands was executed here.

Targeted normalization regression through the existing sanitized/leakage-checking
harness; expected **5 methods**, including subcases:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_filesystem_links_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a6-20261223-target-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_filesystem_links_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a6-20261223-target-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

The targeted PHP/comparator cases are independent of the confinement backend;
they do not replace complete regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a6-20261223-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a6-20261223-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Require expected counts, zero failures/skips and synthetic leakage PASS.

## Existing rejected candidate assessment

No Production journal was inspected or changed. Under the current source:

- `simple_workflow.validate()` accepts only `built_unvalidated` through
  `bound_state()`. A compatibility rejection performs bound cleanup and records
  `rejected`, or `cleanup_failed` if cleanup cannot complete. Neither is accepted
  for validation. The existing rejected operation cannot simply retry `validate`.
- `recover()` cleans/rejects; it ends at `recovered_rejected` and never restores
  `built_unvalidated`. It is not a revalidation route.
- `prepare()` requires a new operation journal and a nonexistent candidate
  release destination. An existing rejected directory cannot be adopted under
  a new operation ID. SEC05 uses its own bound schema and also validates only
  `built_unvalidated`; legacy preparation rejects an existing destination. They
  are not import/revalidation routes for a rejected SEC06 candidate.

The already-supported route after operator testing/installation is to **prepare
a fresh, uniquely named inactive candidate under a fresh operation ID**, then
validate it normally with its bound settings/package/source checks. The existing
reviewed package and unchanged ciphertext/key can be reused when their bindings
remain valid. This does not require regeneration or alteration of APP_KEY.
Retain the rejected candidate/journal; no deletion, state relabeling, direct
snapshot bypass or new recovery workflow is implemented or authorized here.

Reusing the existing rejected candidate remains blocked by the existing state
contract; changing that would require the separate approval requested by the
operator. The normalization implementation itself has no identified source
blocker and awaits operator regression. Actual installed-tool and Production
retry work remain outside this source-only task.

Only local textual inspection and scoped source/document edits were performed.
No CLI tests, syntax checks/imports, Git operations, VPS, deployment, database
access/migration, service restart, secret/key reads or existing Production journal
changes occurred. Application/financial runtime logic remains unchanged.
