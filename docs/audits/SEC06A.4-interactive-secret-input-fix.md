# SEC06A.4 — Interactive secret input fix

Date: 2026-12-23. Status: **IMPLEMENTED_PENDING_TEST**.

Operator baseline: Mount Namespace **178/178 PASS**, Landlock **156/156 PASS**,
synthetic leakage detection PASS on both. Installed tooling, active inventory/
references, RAM/GPG allocation and cleanup were reported working. The changes
below have not been executed.

## Exact root cause and correction

`secret()` in `deploy/lib/safety.py` opened `/dev/tty` with buffered text mode
`r+`. Python's buffered update stream requires seeking; a Linux terminal such
as the reported `/dev/pts/0` is non-seekable. The open raised
`io.UnsupportedOperation` before `getpass` could issue its prompt. A valid
controlling terminal therefore did not avoid this implementation defect.

The interactive branch now opens `/dev/tty` in write-only text mode for the
prompt and calls standard-library `getpass.getpass(prompt, stream=tty)`.
`getpass` opens/reads the terminal using its supported implementation and owns
disabling echo and restoring the saved terminal attributes in `finally`.
There is no custom password reader or termios implementation in deployment code.

Opening the prompt stream first requires an actual controlling terminal. In a
local warnings context, `GetPassWarning` becomes an exception; `getpass` cannot
continue into its visible-input fallback if echo control fails. Missing terminal/
OS errors and that warning become fixed `Refusal('secret_terminal_unavailable')`
without raw exception text. Existing CLI error allowlists may map it to their
generic `operation_failed`; they were not expanded. EOF and interruption still
propagate after `getpass` restores the terminal. Uncatchable SIGKILL or physical
terminal loss cannot carry a software restoration guarantee.

The protected-descriptor branch is unchanged: FIFO/socket type, caller ownership,
private mode, duplicate-descriptor reading, bounded `readline(4097)` and CR/LF
trimming retain their contracts. The common validation still requires 1–4096
bytes, rejects embedded newline/NUL and returns `bytes`. `secret_pipe()` retains
its separate 4095-byte limit. No secret value is put in argv, environment,
exceptions, journals, persistent files or diagnostic output.

## Caller inspection

| Caller | Input and preserved behavior |
| --- | --- |
| `simple_workflow.py:759` | Existing environment key via `resources.input_secret`; protected FD ownership/closure and secret pipe to nonroot PHP remain. |
| `simple_workflow.py:924` | GPG backup password through that same wrapper; streaming/verification/cleanup untouched. |
| `simple_workflow.py:928` | Existing database credential through the wrapper; native libpq anonymous descriptors unchanged. |
| `operator_workflow.py:198` and `:296` | Shared wrapper closes an explicitly supplied owned descriptor in `finally`; SEC05 environment-key input inherits the interactive correction. |
| `backups.py:312` and `:439` | SEC05 wrapper and legacy direct GPG-password input inherit the correction; no backup authority/transport change. |
| `controller.py:208` | Legacy direct environment-key input inherits the correction; no privileged execution or key-handling contract change. |

None requires a caller change. SEC06A.3 active cache compatibility, candidates,
confinement and financial/application logic remain untouched.

## Changed files and real regression coverage

| File | Change |
| --- | --- |
| `deploy/lib/safety.py` | Import `warnings`; replace only the interactive branch of `secret()` with supported prompt stream/getpass and fail-closed fallback handling. |
| `deploy/tests/secret_cases.py` | New seven-method disposable terminal/descriptor suite. |
| `deploy/tests/run.py` | Register the suite; allowlist the fixed terminal error identifier for sanitized failure diagnostics. |
| `docs/encrypted-environment-deployment.md` | Current baseline, terminal behavior, expected counts and fresh-workspace commands. |
| `docs/audits/SEC06A.4-interactive-secret-input-fix.md` | This report. |

The new `TerminalSecrets` methods have prefix `test_terminal_secret_`:

- `success_hidden_and_restored`: real PTY becomes the child's controlling
  terminal; stdin is `/dev/null`. Wait for the prompt, verify ECHO is disabled,
  send the synthetic canary only over the PTY, verify the returned bytes by
  digest inside the child and ensure the transcript is only prompt/newline.
- `eof_restores_echo`: send canonical VEOF on a live PTY and require EOF handling
  and restoration of the complete original attributes.
- `interruption_restores_echo`: real PTY subcases for SIGINT, SIGTERM and SIGHUP
  using the production `harden_process()` handlers; require interruption refusal
  and restored attributes.
- `exception_restores_echo`: a SIGUSR1 handler raises a fixed exception during
  the real blocked terminal read; require restored attributes.
- `echo_control_failure_refuses`: real PTY with only `tcsetattr` failure injected;
  actual standard-library fallback must refuse before a visible prompt/read.
- `missing_controlling_terminal_refuses`: real separate session without a
  controlling tty, with readable synthetic stdin; require refusal rather than
  password fallback.
- `protected_descriptor_contract`: real private pipe returns bytes without
  closing its caller's descriptor; public pipe permissions, empty and NUL-bearing
  input still refuse. Existing wrapper-owned-FD closure regression remains.

PTY children have bounded waits, fixed result tokens and private stdout/stderr
pipes. Terminal transcripts stay in memory and are checked without rendering
their contents. Only a synthetic expected digest is an argument; secret bytes
are supplied through terminal/pipe. No actual application, GPG, DB or workflow
main is invoked by these new cases. They exercise the shared input mechanism,
outside application confinement, as the operator parent normally does.

All existing methods/assertions and the leakage detector remain. Seven additions
give expected complete totals **185 Mount Namespace / 163 Landlock**. No skips,
backend fallback or mocked replacements for real PTY success/EOF/signal tests.

## Exact operator commands

Authorized disposable local host only; use a fresh workspace for every run.
These commands have not been executed here.

Targeted input regressions through the existing sanitized/leakage-checking
harness, expected **7 methods** (including signal subcases):

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_terminal_secret_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a4-20261223-target-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

The targeted shared-input cases do not depend on a confinement backend. Complete
regression must still cover both backends:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a4-20261223-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a4-20261223-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Require the expected counts, zero failures/skips and leakage PASS.

## Remaining limits and work performed

No remaining source blocker is identified for the confirmed secret-input path.
Operator retesting, separately authorized installation and real backup retry
remain pending. Existing DB policy, provider/cache boot and restart prerequisites
are not established by terminal tests. The separate nonsecret `confirm()` helper
still uses buffered `r+` and is susceptible to the same terminal incompatibility
when recovery/legacy confirmations are invoked; it is outside this narrowly
scoped secret-input correction and was not changed.

Only local textual source inspection and scoped source/document edits were
performed. No test suites, syntax checks, imports, Git, VPS/Production/Staging,
permission changes, database access, deployment, migrations, service restarts or
real secret reads were performed. No application, financial or vendor code changed.
