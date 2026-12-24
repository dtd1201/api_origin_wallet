# SEC06A.3 — Production cache permission compatibility

Date: 2026-12-23. Status: **IMPLEMENTED_PENDING_TEST**.

Operator baseline: Mount Namespace **170/170 PASS**, Landlock **148/148 PASS**;
VPS installation, settings and PHP-helper DAC checks PASS. This change is
unexecuted source, pending operator retest.

## Root cause and minimal correction

The reported active release is
`/var/www/origin_wallet_releases/va02-discovery-20261221`. Its real directory
`bootstrap/cache` is runtime-owned/grouped `0775` (reported UID/GID 33/33).
`Tree.inventory()` applied its blanket `mode & 0022 == 0` rule to this directory
and refused with `simple_path` before source backup could begin. This is an
implementation compatibility defect against the supplied existing topology,
not evidence of a broken file or encryption operation.

One predicate, `Tree.active_cache_directory()` at
`deploy/lib/simple_workflow.py:285`, recognizes only:

- The tree whose path equals the configured active release.
- Exact relative path `bootstrap/cache`.
- A real directory, configured runtime UID and GID, mode **exactly `0775`**.

`Tree.inventory()` at line 371 uses that predicate only as the directory mode
exception. No broad path prefix, owner-only exception or numeric UID assumption
is introduced. Symlinks are handled by the existing separate rejection branch;
`0777`, mismatched UID/GID and additional special mode bits cannot qualify.
Other non-writable layouts previously supported remain supported as before.

Related consumer inspection found one necessary matching correction:
`Tree.signature()` (line 405) reads cache files through `Tree.file()`, which
traverses parents through `Tree.directory()` (line 292). Its former blanket
directory mode check would reject the same active cache even after inventory
accepted it. File reads now enable a narrow read policy using the identical
predicate. File creation, directory creation and link mutation do not enable
that policy. The supported active cache does not become a privileged write
destination through this change.

This covers `active_state()` (line 421), source producer/backup (lines 860/892),
and preparation/validation consumers that hash or inspect the active tree.
No changes to their review, backup verification or activation contracts are
needed. The signature still includes actual directory owner/group/mode; the
hash format and exact bootstrap-review binding remain unchanged.

## Preserved safeguards

Device checks, mount rejection, descriptor-relative opens, `O_NOFOLLOW`, file
single-link/type checks, inventory-to-open directory identity comparisons,
expected file identity comparisons and ancestor drift checks remain. All other
directory/file mode rules remain, including safe descendants of the active
cache. No inherited permission exception applies to its files.

`active_state()` still requires `.env.encrypted` as root:root `0600` and
`bootstrap/cache/config.php` as runtime:runtime `0600`. Plaintext dotenv,
unexpected symlinks, hardlinked files and special files remain rejected.
Directory link count two is ordinary and is not a file hardlink exception.

Candidates cannot match the active-tree predicate. Extraction still creates
new cache directories with its existing `0750` policy; candidate cache checks,
publication, validation, confinement write roots, archive validation and
`trusted()` are unchanged. No existing active-release metadata is rewritten.

## Exact changed files

| File | Change |
| --- | --- |
| `deploy/lib/simple_workflow.py` | Exact active-cache predicate; use it in inventory and explicitly selected file-read traversal only. |
| `deploy/tests/simple_cases.py` | Eight focused disposable regression methods and a synthetic topology setup helper. All prior methods/assertions retained. |
| `docs/encrypted-environment-deployment.md` | Current baseline, compatibility note, expected counts and fresh-workspace commands. |
| `docs/audits/SEC06A.3-production-cache-permission-compatibility.md` | This report. |

No settings/schema, PHP helper, backup cryptography, `safety.py`, confinement,
application, financial, vendor or runtime-service file changed.

## Added regression source

All eight methods have prefix `test_production_cache_` in
`deploy/tests/simple_cases.py`:

| Method suffix | Coverage |
| --- | --- |
| `active_topology_accepted` | Exact metadata accepted; inventory/signature/active-state and descriptor file reads succeed; active cache writes refuse; source identity unchanged. |
| `source_backup` | Actual source tar producer retains directory metadata and private file modes; no dotenv; complete backup orchestration reaches verified journal and preserves active identity. |
| `other_writable_directories_rejected` | Group-writable bootstrap, vendor and nested cache directories refuse. |
| `writable_files_rejected` | Group-writable config/services/packages files refuse. |
| `wrong_metadata_rejected` | Wrong owner/group, other-write and setgid modes refuse in inventory and read traversal. |
| `symlink_substitution_rejected` | Replacing cache with a symlink after opening the tree refuses inventory and no-follow file access. |
| `candidate_restrictions_preserved` | New candidate retains `0750`; changing its cache to runtime-owned `0775` refuses inventory, reads, creation and validation. |
| `preparation_and_validation` | Supported active layout passes preparation and validation orchestration; cleanup completes and active identity stays unchanged. |

These use synthetic files and the existing mocked application/GPG orchestration.
The source tar test performs real descriptor reads and tar production in memory;
it does not claim a real encrypted-backup or Laravel run. Existing real PHP,
GPG, kernel suites and synthetic leakage detection remain unchanged. There are
**40 SEC06 methods** (32 retained + 8 added); expected complete totals are
**178 Mount Namespace / 156 Landlock**. No new skips or weakened assertions.

## Exact operator test commands

Run on the authorized disposable test host only, with a fresh workspace each
time. These commands were not run here. No Production backup/deploy command is
part of this report.

Targeted compatibility tests, retaining the existing sanitized harness and
leakage detector, using Python unittest's built-in method-name pattern:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_production_cache_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a3-20261223-target-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Targeted Landlock:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_production_cache_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a3-20261223-target-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Expected targeted count: **8 per backend**, no skips. Targeted synthetic coverage
does not replace the complete real-backend regression.

Complete Mount Namespace regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a3-20261223-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Complete Landlock regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a3-20261223-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Require the expected count, zero failures/skips and leakage PASS. Do not reuse
a workspace from any earlier attempt.

## Remaining compatibility limits and actions performed

No remaining source blocker is identified for the exact reported directory
topology. Retesting and any separately authorized installed-tool update/real
backup retry remain operator work. Existing database TLS/authentication,
provider behavior, real cache staging/boot and restart prerequisites remain
outside what these synthetic tests establish. Unexpected filesystem topology or
concurrent source/cache changes can still refuse; this change does not suppress
drift checks or promise an atomic source snapshot.

Work performed: local textual source inspection and scoped source/document
edits only. No tests, syntax checks, imports, Git operations, VPS access,
Production/Staging permission changes, database access, deployment/migrations,
service restarts, secret reads or application business-logic changes occurred.
