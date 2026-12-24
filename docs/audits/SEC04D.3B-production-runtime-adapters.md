# SEC04D.3B — Production runtime adapters

Date: 2026-12-22. Final status: **SEC04D_3B_BLOCKED**.

The observed root-crontab/shared-Supervisor topology is explicitly identified and
blocked before operational transitions. Hash-bound inspection/content planners,
refusal guards and 28 disposable regression methods were added. Operational
Scheduler installation, lock acquisition, persistent shared-Supervisor fencing,
financial drain, reference application and observed-topology rollback are **not
implemented**. A safe persistent Production-only launch/drain protocol is not
established by the supplied evidence. This meets the request's BLOCKED branch;
it is not a claim that such a protocol is impossible in principle.

The operator reports the earlier Mount Namespace suite 56/56 PASS, Landlock
34/34 PASS, synthetic leakage detection PASS for both, and the Production
encrypted-environment lock PASS. These results precede this change. Actual
Production-kernel/application compatibility is still unverified. No tests or
syntax checks were executed in this phase.

## 1. Existing incompatibilities and source findings

Inspection covered the existing controller, runtime, manifest, safety, backup
and transition tests before these changes. The supplied configurations are
selected operator evidence, not independently inspected live files.

| Source | Confirmed source behavior and observed incompatibility |
| --- | --- |
| `deploy/lib/runtime.py:74` | `verify_scheduler_flock` expects a single `/etc/cron.d`-style www-data entry invoking PHP/artisan directly. Production instead uses root's tab, flock and a runuser wrapper. |
| `deploy/lib/manifest.py:90` | Legacy reference scope includes `/etc/cron.d/` for Scheduler; a root spool file is not an approved reference. |
| `deploy/lib/runtime.py:49`, `:179` | Legacy reference planning/application uses hash/count-checked direct file replacement. It must not be redirected to a crontab spool file. |
| `deploy/lib/safety.py:231` | Existing lock acquisition requires no other-user permission bits. Observed `0644 root:root` fails this policy. It remains unchanged. |
| `deploy/lib/safety.py:64` | Canonical path policy rejects symlink traversal. The observed `/var/run` spelling requires private alias evidence; it is not silently converted into an approved lock path. |
| `deploy/lib/manifest.py:69`, `deploy/lib/runtime.py:124`, `:165`, `:224` | Legacy orchestration requires dedicated Supervisor/FPM units and masks/stops/starts those units. The actual Supervisor is shared with Staging, so that path is unsafe for this host. |
| `deploy/lib/runtime.py:169` | Supervisor stop may reach stopwaitsecs and forced termination. STOPPED or PID disappearance cannot prove financial completion. |
| `deploy/lib/runtime.py:173`, `:319`, `:382` | Legacy systemd masks use `--runtime`; they do not establish reboot-persistent fencing for the observed shared daemon. |
| `deploy/lib/safety.py:72`, `deploy/lib/manifest.py:52` | Strict root control rejects the supplied `/var/www` ownership/mode and the active directory owner. Active-directory trust is now explicitly checked. |
| `deploy/lib/controller.py:48`, `:116`, `:272`, `:282` | Active identity/cache checks, builder-isolation checks, immutable state binding and compatibility revalidation already exist. They are preserved, not replaced by topology claims. |
| `deploy/lib/backups.py:232`, `:295` | Backup creation/evidence remains bound to prepared state and independent verification. No backup behavior changed. |
| `deploy/tests/run.py:538` | Existing partial-cutover/failure/rollback tests exercise legacy synthetic transitions, not live shared-daemon safety. They remain intact. |

Observed Production uses active release
`/var/www/origin_wallet_releases/va02-discovery-20261221` and shared storage
`/var/www/origin_wallet/storage`. No release/storage architecture changed.

## 2. Scheduler inspection and blocked installation

`deploy/lib/production_adapters.py:80` requires the complete input hash, exactly
one enabled byte-exact observed Production entry, and no additional entry with
the known Production launcher/path markers. It preserves every unrelated byte,
including root/Staging jobs, comments and environment lines. Unknown indirect
launchers still require complete external inventory; string matching cannot
prove their absence.

The entry is preserved verbatim for restoration, including all five schedule
fields, flock/wrapper paths and log redirection. A `CrontabPlan` (`:63`) can
produce a comment-fenced snapshot and restore only from its exact expected
snapshot. Changed snapshots are refused. These are in-memory content operations,
not an installed persistent fence or concurrent-writer exclusion protocol.

`read_root_crontab` (`:101`) uses supported `crontab -u root -l` only, captures
privately and does not print contents. The installer (`:75`) always refuses with
`root_crontab_atomic_install_unproven`. A read/check then supported crontab
installation has a race; even a post-install check cannot undo an unrelated edit
already overwritten. The installed implementation and a serialization protocol
covering competing writers are unverified. No spool file is edited and no cron
daemon command is introduced.

`plan_wrapper` (`:133`) checks a complete hash and a narrow ordered shell contract:
active cwd, the existing admission directory, release-local APP_CONFIG_CACHE,
www-data, `/usr/bin/php8.3`, and `artisan schedule:run` through runuser. It plans
exactly two release substitutions and rejects extra executable lines. The full
real wrapper is not supplied, so matching this strict grammar is unverified.

`inspect_lock_identity` (`:108`) opens an existing canonical ordinary file with
NOFOLLOW, checks root:root/0644, one link, expected device/inode and a second
pathname identity. It never creates, unlinks, replaces, truncates or acquires
flock. This separate read-only inspection does not relax `safety.lock_file` or
prove `/var/run` aliases `/run` on Production. Execution-lock acquisition,
already-launched cron-child handling and complete background-work drain remain
unimplemented. Flock alone would not establish financial quiescence.

## 3. Shared Supervisor inspection and mutation refusal

The exact allowed process is
`origin_wallet_worker:origin_wallet_worker_00`. The shared daemon also manages
`origin_wallet_staging_worker:origin_wallet_staging_worker_00`; it must never be
treated as a dedicated Production service.

`plan_supervisor` (`production_adapters.py:169`) validates a hash-bound, single
Production program section and expected queue/command/user/process settings.
It plans only the directory and artisan release paths and preserves other bytes,
including queue names `default,nium-va-details`, `--max-time=3600`,
`stopwaitsecs=3600`, logging and observed autostart/autorestart values. It requires
`process_name=%(program_name)s_%(process_num)02d`; that value is present in the
synthetic fixture, not confirmed by the partial operator excerpt. A mismatch
must refuse, not guess.

`supervisor_read_command` (`:189`) permits only exact-process status/pid command
planning. Wildcards, Staging, reload and global/unscoped operations are rejected.
`supervisor_mutation` (`:194`) always refuses with
`shared_supervisor_persistent_fence_unproven`. No stop, start, update, daemon
restart/mask/reload or automatic SIGKILL is available through this adapter.

`verify_worker_projection` (`:198`) validates a supplied sanitized PID/cwd/exe/
argv/cache-path/UID/GID/process projection and requires a different PID. It does
not collect `/proc` or environment data and is not wired to live verification.
Effective executable resolution for Supervisor's `php` command, supplementary
groups, actual main config/includes and loaded program identity remain evidence
requirements. A matching synthetic projection is not proof of a running release.

## 4. FPM and Nginx reference plans

`plan_fpm_pools` (`production_adapters.py:207`) requires both exact pool-file keys,
their complete hashes, www-data, their respective observed sockets and one active
APP_CONFIG_CACHE reference per file. It plans one release replacement in each:

| Pool file | Preserved socket |
| --- | --- |
| `/etc/php/8.3/fpm-sgd-quote-fix/pool.d/origin-wallet-sgd.conf` | `/run/php/origin-wallet-sgd-quote-fix.sock` |
| `/etc/php/8.3/fpm-sgd-quote-fix/pool.d/origin-wallet-admin-email-mfa.conf` | `/run/php/origin-wallet-admin-email-mfa.sock` |

`plan_nginx` (`:222`) validates exactly one explicit active/public root, two
explicit active/public/index.php SCRIPT_FILENAME directives, one dynamic
`$realpath_root$fastcgi_script_name` directive, and exactly three old-release
occurrences in total. Only those three release prefixes change. Both socket
strings and every other byte are preserved in the synthetic fixture. The planner
does not independently validate the complete real socket routing/includes.

These narrow content grammars are not full FPM/Nginx parsers or effective-config
verification. The observed Nginx sites-enabled path may be a symlink; its canonical
target, full contents/includes and hashes are missing. No symlink is traversed or
automatically rewritten by this work. No plan is applied. Syntax checks and exact
post-transition reference/runtime verification remain mandatory prerequisites
for any future operational implementation; none was executed here.

## 5. Drain and persistent fencing blockers

The supplied Supervisor settings have autostart/autorestart enabled. An on-disk
disable does not change the running daemon's policy until configuration is
applied. Scoped update/stop can stop a busy worker and begin the 3600-second
forced-kill deadline. `--max-time=3600` is checked between jobs and does not bound
an individual financial job's completion. Signalling without a verified launch
fence can instead allow autorestart. Daemon restart must also preserve a fence.
No proven protocol covers all these cases while leaving Staging untouched.

The dedicated `origin-wallet-sgd-quote-fix-fpm.service` has observed KillMode
control-group and a 90-second systemd stop timeout. The full KillSignal,
SendSIGKILL, ExecStop and restart policy are unknown. Neither shutdown nor empty
cgroups prove in-flight financial requests completed. No bounded job/request
duration, launch/admission quiescence protocol or independent financial drain
evidence is supplied. No queue/provider data is changed or job replay attempted.

STOPPED, HTTP 200, an acquired flock, absent PIDs and root-owned approval booleans
cannot substitute for those missing proofs. Existing admission/reconciliation
behavior is unchanged. This phase does not implement a new application drain
mechanism or claim the old dedicated-service sequence solves the observed case.

## 6. Failure, interruption and rollback behavior

`manifest.py:46` requires explicit `runtime_topology` selection. The observed
profile is refused at Manifest construction, before infrastructure/service
operations, even when status is OPERATOR_VERIFIED. Consequently the observed
fragment cannot authorize preparation, backup, recovery or retirement either.
`dedicated_services` is only the legacy profile, not a supported substitute for
the observed shared daemon. Do not falsely select it to bypass the blocker.

`runtime.py:125`, `:166`, `:225`, `:266` and `:329` also guard writer enumeration,
fencing, activation, cutover and rollback. The guard precedes service calls and
state/reference mutation. Missing topology is rejected by real Manifest objects;
the internal guard's legacy default only accommodates existing mocked orchestration
objects. It is not a manifest migration mechanism.

An observed-profile failure leaves any existing persistent fences and journal/
reference bytes untouched; it does not establish a new fence around an already
running system. A synthetic persisted fence survives refused cutover/rollback.
No new worker autostart, automatic old-release acceptance, cron restoration,
financial replay or SIGKILL escalation occurs. No operational interrupted
transition recovery or explicit rollback is implemented for this profile.
Existing interrupted state needs separately reviewed operator-directed recovery
using its original bound evidence/tooling; do not relabel journals/manifests.

Legacy partial-cutover/compatibility/rollback tests remain, but do not prove
observed-topology persistent recovery. Legacy runtime masks are not reboot
persistent. These gaps are deployment blockers rather than passing coverage.

## 7. Exact changed-file inventory

This inventory describes local source changes for SEC04D.3B; no Git commands
were used to derive it.

| File | Change |
| --- | --- |
| `deploy/lib/production_adapters.py` | New hash-bound read-only planners, lock identity inspection, exact-process read commands/projection checks, explicit operational refusals. |
| `deploy/lib/manifest.py` | Require explicit topology, block observed topology and require strict trust on the active directory. |
| `deploy/lib/runtime.py` | Guard observed topology before writer enumeration/fence/activation/cutover/rollback. |
| `deploy/templates/production-runtime-manifest.json.example` | Explicit legacy `dedicated_services` selection; retains DRAFT status and unverified placeholders. |
| `deploy/templates/observed-production-topology.json.example` | New DRAFT_BLOCKED evidence fragment, exact observed paths and explicit missing evidence/protocols; not a runtime manifest. |
| `deploy/tests/adapter_cases.py` | New 28 disposable content/identity/refusal methods using synthetic data and mocked command execution. |
| `deploy/tests/run.py` | Load new adapter suite; clarify synthetic Manifest use in docstring. Existing methods, sanitized diagnostics and leakage detector retained. |
| `docs/encrypted-environment-deployment.md` | Current operator baseline, observed-topology blocker, legacy scope, evidence/ownership limitations and new test commands/counts. |
| `docs/audits/SEC04D.3B-trusted-path-remediation-proposal.md` | Separate minimal ownership proposal; no remediation execution. |
| `docs/audits/SEC04D.3B-production-runtime-adapters.md` | This report. |

## 8. Trusted-path prerequisites

See the [separate proposal](SEC04D.3B-trusted-path-remediation-proposal.md) for
exact paths, required/rollback metadata, effects and prechecks. Known minimum
proposals are `/var/www`: `0775 deploy:www-data` to `0755 root:www-data`, and the
active directory: `0755 deploy:deploy` to `0755 root:deploy`. Neither was changed.
Numeric IDs, ACLs, child-code trust and deployment workflows need private review.
There is no recursive change, shared-storage or Staging change, automatic repair
or guard relaxation. A different candidate root does not fix existing active
trust and conflicts with the current locked release root. Actual remediation
requires separate operator approval and would not resolve the other blockers.

## 9. Complete regression inventory and limits

All 31 existing methods in `deploy/tests/run.py` and all 25 backend methods in
`deploy/tests/namespace_cases.py` remain. The full names and assertions of these
56 retained methods are enumerated in
[SEC04D.2B section 9](SEC04D.2B-mount-namespace-confinement.md#9-complete-test-inventory).
That inventory is incorporated here: SourceSyntax 3, ArchiveGuards 4,
PreparationGuards 8, ConfigurationGates 4, FilesystemBoundary 1,
LaravelEncryption 1, GpgBackups 2, TransitionGuards 8; MountNamespaceKernel 20,
MountNamespacePolicy 2 and BackendOrchestration 3. No existing assertion was
removed, weakened, skipped or replaced.

All 28 new names in `deploy/tests/adapter_cases.py` follow; names omit the common
`test_` prefix. There are 19 AdapterPlans, 4 BlockedTransitions and 5
AdapterFilesystem methods. None has been executed.

| Class | Method suffix | Assertion |
| --- | --- | --- |
| AdapterPlans | `exact_root_crontab_entry` | Exact entry, original snapshot and single planned fence. |
| AdapterPlans | `duplicate_root_entry_rejected` | Duplicate enabled expected entry refuses. |
| AdapterPlans | `unexpected_scheduler_launcher_rejected` | Additional known Production launcher refuses. |
| AdapterPlans | `unrelated_root_and_staging_cron_bytes_preserved` | Unrelated bytes retained and exact snapshot restored in memory. |
| AdapterPlans | `concurrent_crontab_changes_rejected` | Changed pre-fence or pre-restore snapshot refuses. |
| AdapterPlans | `nonatomic_crontab_install_is_blocked` | Installer refuses without runner call; no CAS claim. |
| AdapterPlans | `crontab_read_uses_supported_readonly_operation` | Exact supported read argv through Mock. |
| AdapterPlans | `wrapper_contract_and_approved_reference_changes` | Exactly two release substitutions; admission/user/PHP preserved. |
| AdapterPlans | `wrapper_identity_overrides_rejected` | Wrong user/PHP/admission/cache refuses. |
| AdapterPlans | `supervisor_exact_production_read_operations` | Only exact Production status/pid argv. |
| AdapterPlans | `global_and_staging_supervisor_operations_rejected` | Global/unscoped/wildcard/Staging operations refuse. |
| AdapterPlans | `supervisor_configuration_preserves_queues_and_timeouts` | Only two paths change; queues/timeouts/logging retained. |
| AdapterPlans | `unexpected_worker_queues_rejected` | Unapproved queue command refuses. |
| AdapterPlans | `new_worker_projection_requires_pid_cwd_command_and_cache` | Supplied projection requires fresh PID and exact identity; injected PID/cwd/exe/argv/cache/UID/GID/process differences refuse. |
| AdapterPlans | `both_fpm_pool_references_and_sockets_preserved` | Both planned pool paths change once, sockets retained. |
| AdapterPlans | `missing_second_fpm_pool_rejected` | Incomplete pool inventory refuses. |
| AdapterPlans | `three_nginx_references_and_dynamic_expression_preserved` | Three paths change; dynamic expression, sockets and unrelated bytes retained. |
| AdapterPlans | `unexpected_nginx_reference_count_rejected` | Extra occurrence refuses. |
| AdapterPlans | `hash_drift_and_diagnostics_do_not_reflect_secret` | Fixed drift error; exception and plan repr do not reflect canary. |
| BlockedTransitions | `drain_claims_cannot_authorize_observed_cutover` | STOPPED/drain/flock booleans cannot bypass refusal; no runner call. |
| BlockedTransitions | `no_supervisor_kill_or_autostart_on_fence_failure` | Fence and Supervisor mutations refuse before any runner call. |
| BlockedTransitions | `staging_state_preserved_and_activation_blocked` | Synthetic Staging unchanged; activation makes no service call. |
| BlockedTransitions | `explicit_rollback_cannot_bypass_unimplemented_fence` | Rollback refuses before service operations. |
| AdapterFilesystem | `observed_lock_mode_inspected_without_inode_replacement` | Existing synthetic 0644 file's device/inode/mode retained; no flock. |
| AdapterFilesystem | `strict_writable_ancestor_rejection_retained` | Group-writable ancestor gets exact trust refusal. |
| AdapterFilesystem | `nonroot_active_release_owner_rejected` | Nonroot active owner gets exact trust refusal. |
| AdapterFilesystem | `verified_observed_manifest_remains_blocked` | Missing/unknown topology refuses; explicit legacy selection is recognized; synthetic private OPERATOR_VERIFIED observed manifest still refuses. |
| AdapterFilesystem | `interrupted_observed_transition_preserves_existing_fence` | Persisted synthetic fence survives refused cutover and rollback; runner unused. |

Coverage of the requested 18 categories is deliberately bounded. Items 1–5 and
8–10 have content/identity/operation-selection assertions. Item 4 checks snapshot
drift and disabled installation, not a successful atomic concurrent install.
Items 6–7 and 16 retain the legacy partial-failure tests and add observed-profile
refusal/persisted-byte assertions; installed persistent fencing and operational
recovery remain uncovered because unimplemented. Items 11–12 prove no transition
or autostart command is issued on an unproven drain/fence; they do not prove
graceful financial completion or protection from a real daemon restart. Items
13–15 check both pools, all three explicit Nginx references and the dynamic
expression. Items 17–18 check strict trust and fixed secret-free errors/repr,
with the existing harness diagnostic allowlists/leakage detector retained.

Expected operator counts: Mount Namespace **84** = 31 + 25 + 28; Landlock **62**
= 31 + 3 + 28. Mount-only methods are not requested in Landlock mode, not counted
as PASS. The aggregate synthetic leakage detector remains enabled. Raw buffers,
exceptions/configuration and unrestricted environment data are never printed.
New refusal identifiers outside the existing diagnostic allowlist map to the
fixed `operation_failed` label; safe source/line metadata still identifies the
failure site. No raw messages were added to improve diagnostics.

## 10. Exact operator commands

The operator alone may run these on a separately authorized disposable matching
host, not on existing Production or Staging. These commands were not executed.
Use new workspaces; choose a new suffix if either already exists.

Mount Namespace (intended Production backend):

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-runtime-adapters-20261222-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Landlock (host must support required ABI 3+):

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-runtime-adapters-20261222-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

`/run` and its ancestors must already meet strict root control. Synthetic adapter
filesystem cases create/remove only their private `sec04c-adapter-*` directories
there. Plaintext synthetic dotenv remains under verified tmpfs. Real kernel
tests fail when unsupported; skips fail the harness and no backend fallback is
permitted. Mocked services/content plans do not verify the real kernel, effective
application configuration or financial drain. Passing 84/62 would not remove the
operational blockers in this report.

## 11. Remaining blockers and unverified assumptions

1. Safe atomic/serialized root-tab installation covering unrelated concurrent
   writers is not established; supported read/check/install alone is insufficient.
2. Persistent Production-only shared-Supervisor launch fencing across update,
   failures and daemon restart, with verified graceful financial drain and no
   forced-kill escalation, is not established.
3. Scheduler already-launched descendants/background work and FPM in-flight
   financial requests lack a verified drain protocol; the 90-second FPM stop
   timeout is not a completion guarantee.
4. Known ownership failures remain; active child paths and builder isolation
   may add prerequisites. No ownership remediation was executed.
5. Lock acquisition's existing 0644 incompatibility and `/var/run` alias evidence
   are unresolved; no policy exception or lock replacement is implemented.
6. Full configuration/effective includes, hashes, process identity and private
   runtime evidence remain incomplete. Content grammars may reject real syntax.
7. New source and test changes remain unexecuted, including syntax checks. Real
   Production-kernel/application compatibility and operational rollback remain
   unverified. The evidence fragment is not a usable runtime manifest.

## 12. Additional private read-only VPS evidence required

No VPS connection is authorized or performed here. In a later separately
authorized evidence phase, collect privately without publishing secret values:

- Complete root tab and wrapper snapshots/hashes/metadata; exact installed crontab
  implementation/version and competing edit/installation workflows; canonical
  alias/mount evidence and existing lock device/inode/owner/mode. Inventory cron
  children and all alternate/detached Scheduler launchers. Establish a safe
  installation/exclusion and drain protocol; snapshots alone cannot supply it.
- Complete shared Supervisor main config, includes and Production program hashes,
  effective loaded process_name/options, process PID/cwd/executable/argv and a
  narrowly projected cache-path/UID/GID identity. Inventory daemon restart sources,
  autostart/autorestart/signals/stop timers and config application semantics.
  Establish a persistent exact-Production launch/admission fence and independent
  financial-job completion evidence while preserving Staging. Do not collect
  unrestricted process environments or use state alone as proof of completion.
- Full dedicated FPM unit/drop-ins and properties including KillSignal,
  SendSIGKILL, ExecStop, Restart, KillMode, TimeoutStop and cgroups; complete pool
  include graph/hashes and both socket mappings. Establish ingress quiescence
  and independently verified in-flight financial request completion before stop.
- Complete Nginx canonical site target, symlink/include graph and hashes, exactly
  three explicit references, the dynamic expression and both socket routes.
  Later approved syntax/runtime verification must bind to these exact files.
- Exact path/numeric ownership/mode/ACL/default-ACL/xattr/mount/symlink evidence
  listed in the ownership proposal; deploy/root/www-data workflow effects and
  child-code/cache/storage trust. Do not remediate or inspect actual dotenv values.

Keep full configuration/evidence private; the public report needs fixed outcomes
and sanitized projections only. Evidence collection does not itself authorize
ownership changes, configuration installation, service operations or deployment.

## 13. Preserved safeguards and financial runtime

Neither confinement backend nor its dispatch/policy was modified. Explicit
backend selection, fail-closed behavior, encrypted-environment reuse, existing
Laravel key/APP_KEY handling, tmpfs-only plaintext, candidate cache construction,
cache-path sanitization, active isolation, encrypted backup verification, exact
manifest/package/approval/state binding and rollback compatibility gates remain.
The new topology field requires newly reviewed binding; no old approval/state
is automatically migrated. The active-root trust check strengthens the existing
policy. No new automatic candidate acceptance or plaintext fallback is present.

No application, database, financial admission/reconciliation, queue data,
Scheduler task list or financial runtime logic changed. No encryption key or
secret was read or modified. Persistent failure fencing for the observed
topology remains a blocker; existing fencing/state is not silently removed.

## 14. Operations confirmation

Only local source inspection and narrowly scoped deployment-tooling/test/document
edits were performed. No tests, syntax-check commands, deployment scripts,
application CLI, Git operations, VPS connections, Production/Staging operations,
service restarts, ownership remediation, package installation, migrations,
AppArmor/kernel changes or real environment-secret reads were performed.

Stop here. No deployment or service-topology restructuring follows this report.
