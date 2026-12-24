# SEC06A.2 — Real regression failure fixes

Date: 2026-12-23. Status: **SEC06A_2_FIXED_PENDING_RETEST**.

Operator baseline: Mount Namespace 170 methods, 167 passed, three failed;
synthetic secret leakage detection PASS. All 138 previous methods passed.
This change corrects test fixtures and backend expectations only. No deployment
implementation or confinement change was needed. Retesting is pending.

## Diagnosis and corrections

1. **`test_real_php_capture_refuses_root_before_vendor`: fixture executable.**
   The synthetic settings hardcode `/usr/bin/php8.3` and mock its trust check
   (`deploy/tests/simple_cases.py:139`, `:147`). `Settings.php`
   (`deploy/lib/simple_workflow.py:154`) returns that path unchanged. The real
   test passed it to `Runner.run`; `subprocess.Popen` at
   `deploy/lib/safety.py:208` failed before PHP executed. Local read-only metadata
   inspection confirms `/usr/bin/php8.3` is absent, as is `/usr/bin/php8.2`.
   The deliberately nonexistent vendor/input arguments cannot cause this Popen
   error: they are interpreted only after PHP starts. No cwd is supplied here.
   The existing real PHP regressions use `/usr/bin/php`
   (`deploy/tests/run.py:449`), whose system alias exists.

   Correction: both real PHP methods now resolve that same fixed system alias
   strictly and require a regular executable. No PATH search, version guessing,
   conditional fallback or executable mock is used. The root case still launches
   real PHP as root, with private capture and a protected key pipe, against
   nonexistent vendor/input paths, and requires `Refusal('child_failed')`.
   The helper's root refusal still precedes vendor loading
   (`deploy/lib/encrypted_environment.php:64`).

2. **`test_real_php_nonroot_private_decrypt_capture`: same executable defect,
   plus a confirmed fixture traversal defect.**
   This method calls the actual `php()` launcher in `simple_workflow.py`
   (`deploy/lib/simple_workflow.py:496`), which likewise obtained the nonexistent
   8.3 path from synthetic settings. Its cwd is an explicitly created,
   traversable `capture-app` directory; the missing executable explains the
   reported Popen `FileNotFoundError`.

   Separately, `harden_process` sets umask `077`
   (`deploy/lib/safety.py:436`). The original copied-helper directory used only
   `mkdir(mode=0755)`, yielding root-owned `0700`; the nonroot child could not
   traverse it. This latent defect would become visible after executable
   resolution was fixed. The test now explicitly sets **only its disposable
   copied-helper directory** to `0755`; the copied nonsecret helper stays `0644`.
   The fixture root remains `0711`, vendor directories `0755`, and no secret
   file permissions or existing host paths are changed.

   A small transport-only fixture object supplies the resolved interpreter to
   the actual launcher. Synthetic settings and production settings validation
   remain unchanged, including the production PHP path/version allowlist. The
   child still runs as `www-data` under the selected real backend, with no write
   roots, the real helper, private anonymous output and the protected key pipe.
   Exact expected synthetic dotenv bytes remain asserted. Synthetic vendor
   classes remain limited to transport testing, as before.

3. **`test_real_selected_boundary_blocks_active_and_shared_writes`: incorrect
   test assumption about the denial exception.**
   The Python executable is the same `/usr/bin/python3` used by the existing
   passing kernel tests. The fixture cwd is traversable, the shared directory
   is explicitly `0755`, and sentinels are runtime-owned `0600`. RAM ancestors
   permit the runtime group to traverse to its private writable cache.
   `Runner` invokes the actual selected backend and drops to the runtime UID/GID
   with no supplementary groups. Pre-exec setup failure would instead produce
   `confinement_setup_failed`; the reported `child_failed` means a nonzero child
   exit after launch.

   Mount Namespace makes the filesystem read-only, then permits only the cache
   write root (`deploy/lib/mount_namespace.py:311`). Writing either protected
   sentinel therefore raises **`OSError(errno.EROFS)`**, not `PermissionError`.
   The old probe caught only `PermissionError`, so the first expected denial
   terminated it before the allowed-cache write. The existing namespace probe
   already checks `EROFS` (`deploy/tests/namespace_probe.py:27`).

   Correction: require the exact selected-backend denial: `EROFS` for Mount
   Namespace, `EACCES` for Landlock. Other errors and successful protected writes
   fail. Keep both unchanged-sentinel assertions and the successful cache write.
   Both control and confined children now also assert their runtime UID/GID and
   empty supplementary groups. A mandatory **preceding DAC control** opens the
   same synthetic sentinels for writing without truncation, under the same
   nonroot identity and ordinary host permissions. It must succeed before the
   confined probe runs. It changes no contents and cannot turn a confinement
   failure into success: there is no retry or fallback. This prevents inaccessible
   fixture paths or DAC restrictions from satisfying the denial assertions.

The first two failures share an executable-selection prerequisite. All three
are test-fixture/expectation defects. No implementation defect is indicated by
these paths. Original raw child exit codes/output were suppressed; the diagnoses
above use source semantics and executable metadata, not a newly observed run.

## Exact changed files and sanitized diagnostics

| File | Change |
| --- | --- |
| `deploy/tests/simple_cases.py:200` | Shared real PHP fixture and copied-helper traversal correction; real methods at lines 551, 583 and 595; mandatory DAC control and fixed stage/assertion labels. |
| `deploy/tests/run.py:55` | Add only the new fixed stage/assertion names to existing diagnostic allowlists. |
| `docs/audits/SEC06A.2-real-regression-failure-fix.md` | New report. |

Diagnostics distinguish trusted fixture setup, executable resolution, real
fixture setup, PHP capture/root refusal, DAC precondition, selected-boundary
child execution and postconditions. Existing fixed exception/error/source
coordinates remain. Confinement setup errors retain their existing fixed ID.
`subprocess_exit_code` remains null when Runner intentionally converts a child
failure into `Refusal`; no raw exception messages, subprocess output, capture
buffers, arbitrary paths or environment values are added. The leakage detector
and its suppression behavior are unchanged.

All 32 SEC06A methods and every previous method remain registered. There are no
new test methods, skips, mocked substitutes for real execution or relaxed
assertions. Expected totals remain **170 Mount Namespace / 148 Landlock**.
Private tmpfs/secret handling, root refusal, nonroot PHP execution, real kernel
enforcement and active/shared write isolation remain intact. `safety.py`, both
backends, deployment settings, application/financial logic and vendor source
are unchanged.

## Exact operator rerun commands

Operator only, on the authorized disposable test host. Use fresh workspaces;
do not reuse a prior path. These are the complete suites, including leakage
detection, with no backend fallback:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a2-20261223-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a2-20261223-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Remaining work is operator retesting; no passing result is claimed. These
transport tests do not establish real Laravel/provider, database or VPS restart
compatibility. Existing SEC06A operational prerequisites remain.

Only local textual source/metadata inspection and these source/document edits
were performed. No tests, syntax checks, imports, Git, VPS, Production/Staging,
database, permission commands or secret-reading operations were executed.
