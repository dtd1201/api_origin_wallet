# SEC04D.2B — Mount Namespace confinement

Status: **SEC04D_2B_IMPLEMENTED_PENDING_TEST**.

The local implementation adds an explicitly selected Mount Namespace backend
and retains Landlock. No tests, syntax checks or kernel probes were executed
in this phase. The guarantees described below are enforced by source checks;
their execution on the supplied Ubuntu environment remains unverified until
the operator runs the disposable boundary suite.

The operator reports that the prior SEC04C suite passed 31/31 and synthetic
secret leakage detection passed. The supplied VPS evidence identifies Ubuntu
22.04.5, x86_64 Linux 5.15.0-1116-kvm, Python 3.10.12 and Landlock errno 95.
Namespace creation passed its earlier probes; AppArmor is enabled. This is
operator evidence, not an independent VPS inspection. Namespace creation and
the kernel version do not establish recursive mount, privilege or syscall-filter
safety. No kernel upgrade, reboot, package, container, Bubblewrap or AppArmor
policy change is introduced.

## 1. Existing Landlock inventory

The original `restrict_filesystem_writes()` implementation at
`deploy/lib/safety.py:134` is retained. The following are all production calls
that supplied an explicit `write_roots` policy before this change:

| Operation | Source | Preserved write roots |
| --- | --- | --- |
| Packaged application's fresh validation, active and candidate, including revalidation | `deploy/lib/controller.py:66` (`snapshot`, call at `:74`) | Empty list: no filesystem writes |
| Candidate dependency installation | `deploy/lib/controller.py:154` (`prepare`, call policy at `:192`) | Candidate and private temporary Composer home |
| Candidate configuration-cache construction | `deploy/lib/controller.py:246` | Candidate `bootstrap/cache` only |
| Database connection projection before backup | `deploy/lib/backups.py:178`–`:181` | Empty list: no filesystem writes |

The existing real boundary regression at `deploy/tests/run.py:422` also uses
an explicit write-root policy. It now exercises the selected backend as a
nonroot identity against writable-by-that-identity synthetic sentinels. Its
approved-write and denied-active-write assertions are retained.

Other existing trusted infrastructure operations deliberately have no
`write_roots` argument: the literal Python ACL-access check at
`controller.py:116`, the reviewed encrypted-environment helper, approved editor,
GPG/backup producers and service-management utilities. Their behavior is not
silently changed into a new confinement policy. None is retried as a fallback
for a failed confined operation. No Scheduler adapter or service topology was
changed. Application/dependency code at the four listed boundaries always uses
the selected policy.

## 2. Exact changed-file inventory

| File | Change in this phase |
| --- | --- |
| `deploy/lib/mount_namespace.py` | New: root-child setup, policy/alias checks, recursive mount attributes, virtual-filesystem masking, privilege removal, seccomp and verification. |
| `deploy/lib/safety.py` | Required backend selection; dispatch at the existing confinement boundary; explicit descriptor closing; fixed setup-failure refusal, without retry. Landlock rules remain unchanged. |
| `deploy/lib/manifest.py` | Require/validate `confinement_backend` from operator evidence. |
| `deploy/lib/controller.py` | Construct the selected Runner with protected active/shared/Staging markers, reject selection mismatch, record backend in preparation state and check state binding. |
| `deploy/templates/production-runtime-manifest.json.example` | Add explicit `mount_namespace` selection; retain DRAFT status and all unverified evidence fields. |
| `deploy/tests/fixtures.py` | Synthetic manifest/runner carry the selected backend; fixtures remain mocked orchestration. |
| `deploy/tests/run.py` | Retain 31 methods, select/record backend, load new suites, run the original kernel assertion under the selected backend, retain sanitized diagnostics/leakage scanning and fail on skips. |
| `deploy/tests/namespace_cases.py` | New: disposable real kernel cases, separate parent-policy cases and separately labelled mocked orchestration. |
| `deploy/tests/namespace_probe.py` | New: synthetic nonroot target and descendant probe; no application/bootstrap, database or financial execution. |
| `docs/encrypted-environment-deployment.md` | Selection, operation policies, safeguards, limits and exact operator commands. |
| `docs/audits/SEC04D.2B-mount-namespace-confinement.md` | This report. |

`backups.py` was inspected and is unchanged: its existing empty write-root
policy automatically dispatches through the selected Runner. No PHP helper,
application runtime source, financial source or production configuration was
modified. Historical SEC04B/SEC04C.1 reports were not rewritten.

## 3. Implemented architecture

`mount_namespace.py:253` performs parent preflight and returns a trusted setup
function for `Runner`'s root fork child. It requires x86_64, effective root,
a single-threaded controller, an explicitly nonzero runtime UID and primary
GID, valid protected descriptors and safe canonical roots. It records the
parent mount-namespace identity and approved-root device/inode identities.
No application or dependency code runs during setup.

The child executes this sequence before its target exec:

1. Call `unshare(CLONE_NEWNS)` and verify a different namespace inode before
   any mount change. Make `/` recursively private with `MS_PRIVATE|MS_REC`.
   Inspect every mount's optional propagation fields; reject shared/master
   propagation. Recheck writable-root policy in this private namespace.
2. Keep one private close-on-exec read-only mountinfo descriptor for verification.
   Mask dangerous virtual filesystems and create the minimal private device
   tree described below. Masking paths themselves must be canonical, have
   trusted parents and root-owned non-group/other-writable mount roots.
3. Bind each approved directory onto itself, nonrecursively. Reject mounted
   roots/subtrees before this step rather than accidentally importing writable
   child mounts.
4. Apply `mount_setattr(AT_RECURSIVE)` from `/`, setting read-only, nosuid and
   nodev on the whole tree. Clear only read-only on each approved bind; retain
   nosuid/nodev. Enable only the four safe character devices on the private
   read-only `/dev` mount. This uses per-mount VFS attributes, not a superblock
   remount that might affect the host.
5. Verify all mount entries. Every entry must be nosuid, and nodev except for
   the exact private `/dev` device filesystem. The set of writable mount entries
   must equal the approved-root list exactly. Check root inode identities and
   rescan writable trees. Verify that masked virtual directories are empty.
6. Re-resolve the working directory after bind creation. Popen sets cwd before
   preexec; leaving that old cwd in place would make relative Composer writes
   use the covered read-only mount. The dependency test exercises relative
   writes with `cwd=candidate`, as well as the second Composer-home root.
7. Drop privileges and install the syscall filter. Verify the identity, groups,
   capability sets, securebits, no-new-privileges and filter. Recheck effective
   mount state after privilege removal. Close the verification descriptor.
8. Only then return to Popen's exec path. An exception prevents target exec.

`mount_namespace.py:47`, `:84`, `:104`, `:206` and `:234` contain the mount
attribute, propagation, policy, privilege and mount-state gates respectively.
These primitives are available in the intended kernel family but have not been
invoked in this phase. Missing/denied functionality fails closed.

## 4. Nested mounts, bind aliases and symlinks

`validate_roots()` rejects duplicate/overlapping write roots, broad roots such
as `/`, `/tmp`, `/run`, `/dev/shm` or the release parent, dangerous system paths,
and any overlap with the active release, shared storage or protected Staging
markers supplied by the manifest. Each approved root is canonical; every
ancestor of its parent passes the original strict root-control guard. Only the
approved root/tree may belong to root or the intended target UID, with no
group/other write permissions.

An allowed root cannot itself be a mountpoint or contain a mountpoint. Its
covering filesystem must be an explicitly supported ordinary writable type,
mounted at its filesystem root, with no other mount entry for that device.
This rejects ambiguous bind aliases, including aliases outside the approved
tree. Some legitimate separate-subvolume/bind layouts are intentionally refused;
there is no attempt to infer that they are safe from path spelling alone.

Writable-tree inspection refuses symlinks, special files and regular files with
link count other than one. Traversal errors refuse rather than silently skipping
an unreadable subtree. The identity/tree checks run again before target exec.
Target-created symlinks still resolve through the read-only outside view.
Separate approved bind mounts prevent the target from hardlinking/renaming
outside inodes across that mount boundary. Existing shared-storage links remain
outside the cache write root and resolve read-only during application execution.

Nested mounts outside approved roots are subject to recursive attributes and
the complete mountinfo verification; remounting only `/` is never treated as
sufficient. A nested writable tmpfs adversarial fixture tests this path. A
nested mount inside a write root and an active-to-cache bind alias are instead
required to fail before any target marker is created.

## 5. Privilege and namespace escape protections

The intended identities remain the manifest's dependency-builder UID or
`www-data` UID, and that account's primary GID, matching the original Runner.
Supplementary groups are empty. All real/effective/saved UIDs and GIDs are set;
UID or primary GID zero is refused by this backend.

The child clears ambient capabilities and keepcaps, locks NOROOT, KEEP_CAPS=off
and NO_CAP_AMBIENT_RAISE securebits, drops every supported capability from the
bounding set, sets IDs/groups and explicitly zeros effective/permitted/inheritable
sets. It applies and verifies no-new-privileges. Nosuid mounts, empty bounding
sets and locked securebits prevent setuid/file-capability reacquisition.

The x86_64 seccomp filter at `mount_namespace.py:164` rejects other syscall ABIs
and x32. It denies unshare/setns, mount/unmount/pivot/chroot, new mount APIs,
handle access, ptrace/process-memory interfaces, pidfd descriptor extraction,
io_uring, ioctl, kernel administration/loading and System V IPC. Clone namespace flags
are checked; ordinary fork/clone remains supported. Clone3 returns ENOSYS so
libc can fall back to the checked clone interface. Socket creation is limited
to AF_INET/AF_INET6; local Unix-socket brokers and inherited sockets are not an
escape route. A verified `unshare(0)` denial also checks filter operation.

Descendants inherit the same mount namespace, syscall filters, no-new-privileges
and capability restrictions. The target cannot undo the filter or create/join
a privileged namespace. This backend does not need the available user-namespace
facility and explicitly blocks its use by targets.

## 6. Procfs, sysfs, devices and inherited descriptors

Dangerous mounted filesystem types, including proc, sysfs, cgroups, devtmpfs,
devpts, debug/trace/security/config filesystems and their bind aliases, are
covered with empty private tmpfs mounts before the global read-only step.
The conventional `/proc` and `/sys` are masked even if their mount topology is
unusual. Dangerous mounted files or unsafe masking ancestors cause refusal.
Masking the whole proc view avoids writable-descriptor magic links and access
to another same-UID process's proc namespace/root/FD interfaces from the target.

The original `/dev` view is masked. The replacement contains only Linux
null `(1,3)`, zero `(1,5)`, random `(1,8)` and urandom `(1,9)` character devices.
Their identities are checked and their containing mount is read-only, nosuid,
noexec. Those devices are the only nodev exception. Their writes cannot persist
application files; no writable regular scratch directory is introduced.

`Runner` explicitly uses `close_fds=True`. Caller-provided inherited descriptors
must be private, root-owned read-only FIFO descriptors (`mount_namespace.py:136`).
Regular-file, writable, directory, socket, namespace or duplicate descriptors
are rejected. The protected key pipe remains usable. Standard descriptors are
controlled by Runner: one no-follow opened, fstat-verified root-owned null
character device `(1,3)` supplies stdin/stderr and the noncaptured stdout sink;
captured stdout uses a private anonymous memfd. These are intentional nonpersistent sinks, not
permission to inherit arbitrary writable files. Setup's read-only mountinfo
descriptor is explicitly closed before exec; Popen's internal error channel
is close-on-exec. Unlisted inheritable writable descriptors are closed.

## 7. Selection, records and fail-closed behavior

`safety.py:169` accepts only `landlock` and `mount_namespace`; Runner construction
requires an argument. `manifest.py:45` validates the required manifest field.
`controller.py:155` rejects a mismatch between the selected Runner and manifest,
`:167` records it in preparation state, and `:276` checks subsequent state binding.
The template remains DRAFT. Existing package digest, manifest digest, phase,
active identity and approval binding remain in force.

An immutable manifest/backend change requires a separately reviewed new
manifest/candidate; do not edit an old bound journal to make it load. Old
manifests without selection and journals without the field are refused. If
preexisting operational state exists, retain its original reviewed tooling and
evidence for operator-directed recovery; no automatic migration/rebinding is
implemented. New abandoned state retains the existing guarded recovery flow.

There is no automatic probe-and-fallback selector. A parent preflight refusal
does not spawn anything. A fork-child setup failure is reported as the fixed
`confinement_setup_failed` identifier; target code has not executed, and no
second spawn is attempted. Other errors are handled by the existing secret-free
phase diagnostics. No raw child buffer or exception message is printed.
The harness also uses a fixed argument-error identifier rather than reflecting
an invalid backend or other accidental argument value.

The controller's four `write_roots` lists and exact cache-path environment remain
unchanged. No plaintext fallback, additional writable shared path or automatic
candidate acceptance was added. The harness records the selected backend in
output and synthetic journals, retains leakage scanning and returns failure
for any failed, errored or skipped test.

## 8. Host isolation and practical limits

All production mount syscalls occur after a successful child-only unshare and
identity check, followed by verified private propagation. Attributes are per
namespace mounts. Private tmpfs/device mounts disappear when the child tree's
namespace loses its last reference; failure does not need host unmount cleanup.
Targets' intended writes to approved candidate/Composer directories remain
visible to the parent, as required. The boundary does not pretend those file
writes are private copies or a transaction.

The kernel tests compare the harness's namespace inode and mountinfo digest
before/after successful setup, injected setup failure and adversarial fixture
cases. They have not yet run. Concurrent unrelated host mount activity could
invalidate this comparison and must be investigated, not ignored.

The boundary does not isolate reads, TCP/IP, database authorization, external
writers, host root or a compromised host kernel. The original deployment lock,
reviewed artifacts and writer inventory remain necessary. In particular, no
promise is made against hostile unrelated host processes racing a writable
candidate tree, or applications sharing the runtime identity. This restriction
is local to the confined process tree; it does not alter host service policy.
Financial/database read-only validation still relies on the existing bounded
PHP validation checks. No financial execution is permitted by the tests.

Compatibility limits needing operator evidence:

- The new backend currently supports x86_64 only. Landlock's existing
  x86_64/aarch64 support remains intact.
- Actual root capability availability, AppArmor permission for mounts/device
  creation, recursive mount attributes and seccomp installation must all pass.
  Earlier successful unshare probes do not cover these requirements.
- The controller must remain single-threaded; Python preexec setup is refused
  from a multithreaded parent.
- Bind/subvolume aliases, nested mounts in approved trees, unsafe ancestors,
  preexisting hardlinks/symlinks or unsupported writable filesystem types cause
  refusal. Do not relax these gates to achieve compatibility.
- Procfs/sysfs reads, Unix-domain sockets (including a Unix PostgreSQL socket),
  extra devices and the original `/dev/shm` view are unavailable to targets.
  Existing approved plaintext/spec/Composer directories under `/run` remain
  available with their exact operation-specific permissions; no location is
  changed automatically. The disposable harness can still use `/dev/shm` for
  its trusted synthetic encryption helper outside these four boundaries.
- Actual PHP/provider/Composer behavior under this stricter view is untested.
  Synthetic kernel tests do not establish application or deployment readiness.
  A compatibility failure is a blocker requiring review, not a broader writable
  directory, policy change or unrestricted retry.

## 9. Complete test inventory

All 31 original methods remain in `deploy/tests/run.py`. The retained real
filesystem test now uses a trusted root and nonroot writable sentinels so DAC
cannot masquerade as confinement. Preparation/transition fixtures remain mocked;
no mocked preparation result is reported as a real mount-boundary result.

| Retained class | Methods (all names start with `test_`) |
| --- | --- |
| SourceSyntax (3) | `python_sources_parse`; `php_helpers_parse_without_application_execution`; `shell_entrypoints_parse_without_execution` |
| ArchiveGuards (4) | `unsafe_paths`; `symlinks_hardlinks_and_special_files`; `environment_and_prebuilt_cache_rejected`; `digest_and_destination_collisions` |
| PreparationGuards (8) | `unchanged_ciphertext_active_isolation_and_cache_contamination`; `failure_removes_plaintext_and_links`; `permissions_reject_group_readable_cache`; `abandoned_preparation_recovery`; `trusted_fixture_rejects_private_leaf_below_sticky_ancestor`; `sanitized_diagnostics_do_not_reflect_exception_text`; `ram_context_cleanup_on_interruption`; `non_tmpfs_rejected` |
| ConfigurationGates (4) | `proxy_scheduler_schema_and_authorization_differences_block`; `configuration_revision_requires_exact_approval`; `environment_sanitization`; `deployment_lock_is_exclusive` |
| FilesystemBoundary (1 real kernel method) | `child_filesystem_boundary_blocks_active_and_shared_writes` |
| LaravelEncryption (1, synthetic crypto interoperability) | `existing_key_roundtrip_and_incorrect_key` |
| GpgBackups (2, synthetic GPG operations) | `correct_incorrect_password_and_truncation`; `producer_failure_and_destination_collision` |
| TransitionGuards (8, mocked service operations/disposable files) | `partial_cutover_preserves_scheduler_fence_and_snapshots`; `controller_failure_keeps_scheduler_fenced_and_records_stage`; `rollback_compatibility_rejection_precedes_services`; `active_release_and_shared_storage_retirement_rejected`; `retirement_does_not_follow_storage_link`; `mountpoint_rejected`; `staging_reference_rejected_before_changes`; `draft_manifest_never_becomes_runtime_authority` |

New `MountNamespaceKernel` methods at `namespace_cases.py:78` (20):

| Method suffix after `test_` | Actual assertion |
| --- | --- |
| `complete_capability_detection` | Complete read-only child setup plus target privilege verification; unsupported setup fails. |
| `approved_cache_write` | Candidate cache file created as the intended UID/GID, mode 0600. |
| `dependency_candidate_and_composer_home_only` | Relative candidate write and separate Composer-home write succeed; protected write returns EROFS. |
| `active_release_write_denied` | DAC-writable active sentinel rejects with EROFS and remains identical. |
| `shared_storage_write_denied` | DAC-writable shared sentinel rejects with EROFS and remains identical. |
| `staging_write_denied` | DAC-writable synthetic Staging sentinel rejects with EROFS and remains identical. |
| `symlink_created_by_target_cannot_escape` | Target-created link into protected active file cannot write. |
| `unlisted_inheritable_writable_descriptor_closed` | Explicitly inheritable parent file descriptor yields EBADF in target. |
| `privilege_and_capability_drop` | Target verifies IDs/groups, all capability sets, securebits, filter, NNP and denied identity/group reacquisition. |
| `remount_and_namespace_escape_rejected` | Mount, namespace, descriptor extraction, io_uring, ioctl and local-socket calls reject; clone3 returns ENOSYS. |
| `descendant_inherits_boundary` | A real further exec can write cache but receives EROFS for active data. |
| `validation_and_connection_projection_are_readonly` | Empty-root policy denies both would-be approved and protected writes. Synthetic Python exercises the policy; no PHP/DB execution. |
| `virtual_filesystems_and_minimal_devices` | Target sees empty proc/sys, exactly four devices and usable null sink. |
| `host_namespace_unchanged_after_success` | Host namespace inode and mountinfo digest unchanged after approved write. |
| `setup_failure_does_not_execute_or_retry_target` | Actual private setup reaches injected attribute failure; parent observes the injection marker, exactly one spawn, no target marker and unchanged host mount state. |
| `secret_pipe_preserved_and_output_suppressed` | Read-only synthetic secret pipe survives; emitted canary stdout/stderr remains suppressed. |
| `nested_writable_mount_outside_allowlist_denied` | Root fixture child creates a writable nested tmpfs outside cache; confined target receives EROFS. |
| `nested_mount_inside_write_root_rejected` | Actual nested mount inside cache causes exact preflight refusal before target marker. |
| `bind_mount_alias_rejected` | Actual active-to-cache bind alias causes exact refusal before target marker. |
| `procfs_bind_alias_is_masked` | Procfs alias outside conventional proc is hidden in the target. |

The four adversarial mount fixtures are created only by a separate trusted root
Python child after unshare/private propagation, never by mounting in the harness
namespace. The injected-failure test still requires actual successful namespace
setup up to the injected stage; an unsupported unshare cannot fake that evidence.

New `MountNamespacePolicy` methods at `namespace_cases.py:246` (2) are actual
parent preflight checks, not proof of kernel confinement:
`test_inherited_writable_descriptor_explicitly_rejected` and
`test_preexisting_hardlink_rejected_before_target`. Both demand the exact fixed
refusal, absent target marker and unchanged protected sentinel.

New `BackendOrchestration` methods at `namespace_cases.py:265` (3) are explicitly
mocked/policy-level: `test_selection_is_explicit_and_allowlisted`,
`test_mount_preflight_failure_never_falls_back`, and
`test_landlock_failure_never_falls_back`. They verify selection and no retry;
they do not demonstrate a kernel boundary.

Mount Namespace selection loads **56 methods**: 31 retained + 20 kernel + 2
parent-policy + 3 orchestration. Landlock selection loads **34 methods**:
31 retained + 3 orchestration. It prints Mount Namespace tests as
`not_requested`, never PASS. There are no unsupported-kernel skips; failure to
establish a requested real boundary fails its test. Any skipped test also forces
a nonzero harness exit. The aggregate synthetic-secret detector remains enabled
and scans captured output, failure buffers and sanitized diagnostic metadata.

## 10. Exact operator commands

These are local disposable test commands for the operator, not authorization
to connect to the VPS or run them in Production/Staging. Use a separately
authorized disposable host with the intended kernel primitives. Each workspace
must be new; choose another unique suffix if already used. No command below
was executed in this phase.

Mount Namespace:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-mount-namespace-20261222-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Landlock, only on a host supporting ABI 3+:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-landlock-20261222-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

The supplied VPS evidence says Landlock is unavailable there. Do not treat its
expected failure there as a successful confinement test. No automatic retry or
backend substitution occurs. Kernel tests require root capabilities, the existing
`nobody` test account, a root-controlled trusted fixture parent and permitted
namespace/mount/seccomp/device operations. Their sentinels contain synthetic data
only. Raw exception/subprocess buffers remain suppressed; share only the fixed
named failures and sanitized diagnostics.

## 11. Remaining blockers and scope confirmation

Operator execution of both applicable suites is pending. No syntax validation
has been performed either. The source implements the requested gates and tests;
successful behavior or Production compatibility is not claimed. AppArmor,
capability restrictions, mount topology and actual application behavior may
still block use. Existing real manifest/service/financial compatibility gates
remain required before any later deployment authorization.

Financial runtime logic, APP_KEY, Laravel encryption key, encrypted environment
reuse, ownership/modes, tmpfs cleanup, dotenv linking, active identity/cache
pinning, abandoned recovery safety, backup integrity and financial admission
safeguards remain unchanged. No Nium, payout, VA, beneficiary, onboarding,
ledger or reconciliation logic was edited. No Scheduler adapter, Supervisor
topology or AppArmor policy was changed.

Only authorized local source implementation and documentation were performed.
No tests, syntax checks, probes, deployment scripts, application CLI, Git
operations, VPS connections, Production/Staging operations, package installs,
migrations, service restarts, kernel changes or reboot were performed. Actual
environment secrets were not read. Stop here pending operator testing/review.
