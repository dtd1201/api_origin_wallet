# SEC04C.1 — PreparationGuards failure diagnosis

Date: 2026-12-22. Status: **SEC04C_1_FIXED_PENDING_RETEST**.

The source establishes a shared fixture/trusted-path incompatibility. The
preparation package and recovery journal were placed beneath `/tmp`, while the
production guard requires root ownership and no group/other write permission on
every ancestor. A normal sticky `01777 /tmp` fails that requirement even when
the workspace, case directory and files are private. The fixes change disposable
fixtures and diagnostics; production deployment implementation is unchanged.

The operator reported 26/29 passing tests and the three named failures. No test
or syntax check was executed for this diagnosis. The original output has no
exception classes or source locations: the exact historical exceptions below
are source-derived predictions, not reproduced tracebacks. A complete operator
retest remains required before claiming these failures are resolved in execution.

## 1. Evidence and source references

References without an explicit historical label refer to the edited source.
Historical references identify the source inspected before this change; no Git
commands were used to obtain them.

| Source | Relevant behavior |
| --- | --- |
| `deploy/tests/run.py:122` and `:637` | Ordinary cases remain beneath a new direct `/tmp/sec04c-*` workspace. Historically these were `:48` and `:451`. |
| `deploy/tests/fixtures.py:42`–`:69` | Shared preparation fixture places package, releases and state beneath its supplied root. Previously this root was the `/tmp` case. New `:46` explicitly verifies the supplied root. |
| `deploy/lib/safety.py:64`–`:86` | Canonical paths reject symlink traversal; `trusted()` checks the leaf and every ancestor; root-controlled JSON additionally rejects group/other permissions. Sticky directories have no exception in this guard. |
| `deploy/lib/controller.py:154`–`:168` | Package trust is checked at `:157`, before journal creation at `:168` and before the preparation exception handler's protected body. |
| `deploy/lib/controller.py:201`–`:248` | Tmpfs creation, environment stage, decrypt invocation, temporary dotenv link, candidate cache build and normal/failure plaintext/link cleanup. |
| `deploy/lib/controller.py:263`–`:275` | Preparation failure journal and root-controlled journal loading/binding. |
| `deploy/lib/controller.py:294`–`:319` | Recovery loads that journal before checking active identity, approval, live processes, tmpfs, link target and rejected recovery state. |
| `deploy/tests/fixtures.py:72`–`:88` | PreparationRunner records calls and writes synthetic files; the intended refusal is `synthetic_injected_build_failure` at `:84`. It never starts a child process. |

## 2. Diagnosis of each failed test

### test_unchanged_ciphertext_active_isolation_and_cache_contamination

Historical path: `deploy/tests/run.py:136` → shared helper at `:113` →
`fixtures.preparation(self.root, RAM_ROOT)`. The fixture creates its synthetic
active release, shared storage, package and journal directory under the case's
`/tmp` ancestry. Snapshots, active-baseline validation, secret input and runtime
reference checks are mocked; production package trust is not mocked.

`controller.prepare()` checks the absent candidate and then calls
`trusted(args.package)` at `deploy/lib/controller.py:157`. Writable `/tmp`
causes `Refusal(root_control_required)` before journal creation, extraction,
tmpfs allocation, decrypt, link creation, cache build or snapshot comparison.
The final ciphertext-reuse and ownership assertions therefore cannot run.
The case's ordinary teardown removes its disk fixture; this failure path has
not yet allocated temporary dotenv.

Current trace and preserved/extended assertions:
`deploy/tests/run.py:212`–`:271`. The corrected fixture must genuinely pass the
production trusted-path check. Success additionally requires the private
root-controlled journal to record `prepared`.

### test_failure_removes_plaintext_and_links

Historical path: `deploy/tests/run.py:143` → shared helper at `:113`, with
`fail=True`. It has the same package-trust failure. The historical
`assertRaises(safety.Refusal)` at `:124` accepts that early refusal as though
the synthetic build failure had occurred. No decrypt or build call has run;
the historical conditional `if build:` at `:132` silently bypasses the cache
assertion. The helper returns, and the journal read at historical `:145` then
encounters a missing file. `FileNotFoundError` is the predicted reported error
after the earlier refusal was swallowed.

This is an incorrect failure-injection test assumption in addition to the shared
fixture defect. A missing journal at that point does not establish a production
journaling defect: package trust was refused before a journal should exist.
The ordinary teardown removes the disk fixture; no decrypt was reached on this
source-derived path.

Current checks at `deploy/tests/run.py:227`–`:258` require the exact injected
refusal, one decrypt call, one build call, removal of the plaintext path and its
RAM directory, no dotenv link, unchanged active identity, all five pinned cache
paths and the candidate-only write-root argument. `:273`–`:283` then require
`preparation_failed`, the exact injected `failed_guard`, no remaining temporary
directory and no canary in the journal. An unrelated early refusal now fails
the test directly rather than masquerading as the intended injection.

### test_abandoned_preparation_recovery

Historical path: `deploy/tests/run.py:157`–`:174`. The same shared fixture is
created beneath `/tmp`; the test then creates a candidate, a private RAM
directory with synthetic dotenv, the candidate's dotenv symlink, and an
`environment_preparation` journal bound to the active identity.

`controller.recover()` immediately calls `load_state()`, which calls
`read_json(..., root_control=True)` at `deploy/lib/controller.py:272`. That
invokes `trusted()` for the journal and rejects its writable `/tmp` ancestor.
The predicted refusal occurs before active-baseline validation, confirmation,
process-reference validation, link removal, tmpfs cleanup or the
`recovered_rejected` assertion.

The historical raw `mkdtemp()` allocation at `run.py:161` had no fallback
cleanup. Ordinary disk-fixture teardown does not remove the separate RAM
directory. Consequently an early recovery error could leave synthetic plaintext
behind. This is a test-fixture cleanup defect; it does not justify bypassing
production recovery's trusted-journal requirement. Existing abandoned entries
from prior operator runs were neither inspected nor removed in this task.

Current source at `deploy/tests/run.py:292`–`:326` registers RAM cleanup before
writing any fixture plaintext. Recovery must remove the link and RAM directory
before those fallback cleanups run. The test also checks unchanged active
identity, a trusted `recovered_rejected` journal, and refusal to load that
rejected candidate as `prepared`. The registered trusted-root cleanup removes
only that test's fixture, including its dangling link if recovery fails.

## 3. Confirmed findings and limits

**Confirmed from source:** all three tests shared a fixture rooted beneath
`/tmp`; both affected production entry points enforce strict full-ancestor
trust. Root execution and `0700` leaf permissions do not make a writable ancestor
pass. The failure test accepted the wrong class-compatible refusal and could
skip its build assertion. The abandoned fixture lacked fallback RAM cleanup.
These findings support the fixture and assertion fixes independently of a
reproduced traceback.

**Unverified historical details:** operator `/tmp` ownership/mode, exact original
exception classes and lines, whether synthetic RAM residue remains, and whether
other failures become visible after correcting this prerequisite. Metadata from
the local inspection environment is not evidence of the operator host's state.

| Investigation candidate | Finding |
| --- | --- |
| Shared fixture / temporary ownership and permissions | Confirmed structural mismatch at the ancestor trust boundary. No evidence that weakening file modes or ownership is necessary. |
| Root-to-runtime-user transition | These fixtures use the harness effective UID/GID (`fixtures.py:61`), and the fake runner does not switch users. Real runtime-user accessibility is outside these three orchestration tests. |
| Landlock confinement | The fake runner never invokes Landlock. The real boundary remains in `safety.py:133`–`:197` and its separate filesystem-boundary test remains present. No evidence links it to these early failures. |
| Candidate cache isolation | Original build was unreachable on the identified path. Cache contamination was not established. Assertions now require all five explicit candidate paths and the candidate cache write root. |
| Temporary dotenv link | Preparation did not reach link creation on this path. Recovery refused before link cleanup. Production link-target protections remain unchanged. |
| Journal / abandoned recovery implementation | Trust rejection is intentional. Absence of a journal before package acceptance is expected. No implementation defect in these paths is established by the supplied output. |
| PHP helpers | `encrypted_environment.php:32`–`:59` validates private tmpfs; `build_config.php:12`–`:40` validates candidate/link/cache paths; `validate_release.php:90`–`:109` performs cached boot checks. These helpers are replaced by synthetic runner/snapshot behavior in the three tests and cannot be their invoked failing code. They were inspected and remain unchanged. |

## 4. Changed-file inventory and fixes

| File | SEC04C.1 change |
| --- | --- |
| `deploy/tests/run.py` | Correct trusted fixture allocation; stronger preparation and recovery assertions; fallback RAM cleanup; two regression methods; safe failure metadata; diagnostic leakage scanning; optional trusted fixture parent argument. |
| `deploy/tests/fixtures.py` | Require the supplied preparation root to pass the real trusted-directory guard before creating fixture contents (`:42`–`:46`). |
| `docs/encrypted-environment-deployment.md` | Update operator command, fixture locations and cleanup, diagnostics and pending-retest status (`:440`–`:477`). |
| `docs/audits/SEC04C.1-preparation-guards-failure-diagnosis.md` | This report. |

`deploy/tests/run.py:190`–`:197` creates a random root-owned `0700`
`sec04c-preparation-*` directory beneath an existing verified parent, default
`/run`. Parent verification occurs before allocation; the new leaf is also
verified. Cleanup is registered immediately after allocation. Packages, state,
candidate and synthetic active/shared fixtures use that root. Ordinary test
cases still use the fresh `/tmp` workspace. No existing parent permissions or
ownership are changed; no production path or unrelated directory is removed.

`--trusted-fixture-parent` is test-only. A different existing parent must satisfy
the same canonical/full-ancestor guard. There is no automatic alternative,
sticky-directory exception or persistent plaintext fallback. Temporary synthetic
dotenv continues to use the separately verified tmpfs `--ram-root`.

The two new methods at `run.py:328` and `:343` provide regression coverage for:

1. Refusal of a root-owned `0600` file inside a private `0700` leaf below a
   deliberately sticky/writable ancestor. This does not rely on the host's
   actual `/tmp` mode.
2. Suppression of synthetic secret material in exception messages, a lowercase
   message shaped like a guard identifier, an arbitrary exception class name,
   and subprocess command/output/stderr. Only an integer exit code is retained.

The original 29 methods remain; the complete suite now contains 31 methods plus
the aggregate leakage detector. None has been executed during SEC04C.1.

## 5. Preserved security assertions

No original meaningful assertion was removed, skipped or weakened. The
conditional build check was strengthened to a mandatory build-reached check.
The unchanged guarantees and relevant evidence are:

- Active-release identity is compared after both preparation paths and recovery
  (`run.py:235`–`:236`, `:319`–`:320`); ciphertext byte equality and exact
  file-permission checks remain (`:264`–`:269`).
- Dotenv links, plaintext and temporary RAM directories must be absent before
  fixture fallback cleanup (`:238`–`:248`, `:315`–`:318`).
- All inherited cache-path overrides are replaced by candidate paths and the
  allowed write-root argument is candidate cache only (`:222`–`:258`).
- The production full-ancestor, no-symlink, ownership, private-journal, tmpfs
  and Landlock requirements remain unchanged. The new sticky-ancestor test
  explicitly protects the requirement that caused the fixture rejection.
- Production recovery still requires the manifest/active/candidate binding,
  valid stage, active identity, approval, process quiescence, scoped temporary
  path, exact link target, tmpfs and no mountpoint. Recovered candidates stay
  rejected; the test additionally exercises the prepared-state gate.
- The synthetic-secret leakage detector and nonzero failure exit remain;
  metadata output is included in leakage scanning.

## 6. Sanitized diagnostic improvements

`deploy/tests/run.py:49`–`:119` introduces explicit allowlists and a result
adapter. Failures emit a `DIAG` JSON record with the base test name, named
preparation stage, exception class, fixed error ID, assertion ID, a
repository-relative source path/line and subprocess exit code if available.
Unknown exception classes become `Exception`; unknown refusal text becomes
`operation_failed`. Assertions use `assertion_failed`. No exception message is
formatted into metadata, including text that merely matches identifier syntax.

The observer at `run.py:199`–`:210` calls the original journal writer with all
original arguments. It records the stage being entered and retains the last
such stage on `preparation_failed`; it is not a replacement journal or proof
that a stage completed. Fixture setup, preparation/recovery entry and
postconditions have explicit names. Tests outside this focused instrumentation
use `not_instrumented`; unavailable assertion/source/exit fields use fixed
labels or `null`.

The three preparation tests use a synthetic runner, so no subprocess exit code
exists there. A `CalledProcessError` supplies its numeric return code; other
exceptions use `null`. Production Runner's existing `Refusal(child_failed)`
does not retain a return code and is not changed in this task.

`run.py:648`–`:667` continues to capture unittest tracebacks and controller
output privately. It never echoes either raw buffer. The existing canary scan
still checks both buffers and now also checks serialized metadata; detection
suppresses diagnostic metadata and makes the run fail. Dotenv, passwords,
keys, configuration cache values, subprocess output and environment contents
are not diagnostic fields. The new regression method tests this formatter
without launching a subprocess.

## 7. Exact complete-suite operator rerun

Only the operator should execute:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-preparation-guards-20261222-b \
  --ram-root /dev/shm \
  --trusted-fixture-parent /run
```

The workspace must not already exist. If that suffix has been used, select a
new direct `/tmp/sec04c-*` name rather than reusing or deleting an old workspace.
The harness creates and removes its own disposable directories. The chosen
trusted parent must already pass the real guard; a failure at
`trusted_fixture_setup` is a failed prerequisite, not a reason to weaken it or
change system-directory permissions. This command also provides sanitized
diagnostics if another failure remains; no command requesting raw buffers is
needed. Do not share raw buffers, journals or configuration artifacts.

## 8. Remaining blockers and scope confirmation

Operator retest is pending. The source fixes address the established fixture
defects; a passing result is not claimed. The original per-failure tracebacks
are unavailable and any later prerequisite/implementation failures must be
assessed using the new sanitized metadata. Real runtime-user transitions, PHP
application compatibility and deployment readiness remain separate unverified
concerns; this task does not implement SEC04D compatibility changes.

Only local deployment-test and documentation source files were changed. The
controller, safety primitives and all three requested PHP helpers were inspected
and left unchanged. Application runtime and financial logic, admission policy,
Scheduler topology and deployment architecture remain unchanged.

No tests, syntax checks, deployment scripts, application CLI, Git operations,
VPS connections, migrations, service operations, Production operations or
Staging operations were performed during SEC04C.1. Actual environment secrets
were not read. No existing abandoned RAM entries were accessed or cleaned.
SEC04D was not started.
