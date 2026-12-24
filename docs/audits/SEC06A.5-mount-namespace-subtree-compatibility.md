# SEC06A.5 — Mount Namespace subtree compatibility

Date: 2026-12-23. Status: **IMPLEMENTED_PENDING_TEST**.

Operator baseline: 185 Mount Namespace / 163 Landlock, zero failures. Source and
database encrypted backups were verified; preparation reached successful
environment decryption and cleanup. Production services remain running according
to the operator. This patch and its regression additions have not been executed.

## Exact root cause

`validate_roots()` required the approved writable root's covering device to occur
exactly once in mountinfo. Production `/run` is a writable tmpfs whose filesystem
root is `/`, with a second view at `/run/snapd/ns` whose filesystem root is
`/snapd/ns`. Both are device `0:23`. The device-count guard rejected this before
`build_config.php` could run, even though that subtree is disjoint from the
SEC06 writable cache. It is an implementation compatibility limitation, not an
environment-key or cache-builder failure.

## Minimal policy change and safety decision

Only `deploy/lib/mount_namespace.py` changes deployment behavior. The covering
mount must still expose filesystem root `/`, use an existing allowed filesystem
type and be writable. A unique-device view retains its original policy. For
multiple same-device views, only **tmpfs** can qualify for the new check;
ext4/xfs/btrfs/overlay aliases remain rejected.

The check uses mountinfo's filesystem coordinates. For a path `P` on covering
mount `M`, its filesystem path is:

`M.root / P.relative_to(M.path)`

Production therefore maps the cache to
`/origin-sec06-<operation-id>-<random>/cache`. The extra mount maps its entire
subtree to `/snapd/ns`. These paths share no ancestor/descendant relationship.
`PurePosixPath` component comparisons handle equality and containment; no string
prefix or `/run/snapd/ns` name allowlist is used. A sibling such as `cache-neighbor`
is distinct from `cache`. Malformed/nonabsolute roots, `..`, noncanonical spelling
and ambiguous stacked mount selections refuse.

For every other same-device view, require tmpfs and all of:

- Its filesystem root is disjoint from the writable filesystem subtree.
- Its filesystem root is disjoint from protected paths mapped onto this same
  device, including ancestor/descendant relationships.
- Its mountpoint does not cover or lie inside a protected namespace path.
- Its mountpoint is unambiguous in the complete table.

The protected-path mountpoint check also catches an alias nested beneath a
protected directory whose own covering filesystem differs. Protected paths
reached through an alias are mapped through their most specific unambiguous
mount. Full-filesystem aliases (`root=/`), writable-subtree aliases and aliases
exposing protected subtrees still refuse, even if already read-only. Both
approved write roots, if supplied, undergo the policy independently.

This decision relies on the existing enforcement sequence, which is unchanged:

1. Parent preflight validates the complete table, paths, private writable tree
   and input descriptors.
2. The setup child unshares a mount namespace, makes propagation recursively
   private and repeats validation against its fresh table.
3. It masks dangerous virtual filesystems and makes a **nonrecursive self-bind**
   of each approved writable directory. Mounted roots or nested mounts inside
   those directories remain rejected before this step.
4. Recursive mount attributes make the entire visible namespace read-only,
   nosuid and nodev. Only each exact cache self-bind has read-only cleared.
   The original `/run` view and disjoint alias remain read-only. No superblock
   remount, host unmount or generic write-root expansion is introduced.
5. Existing complete-table verification requires that only the exact approved
   mounts are writable, with the existing device/virtual-filesystem restrictions.
   Verification repeats after UID/GID/capability drop and seccomp setup.

Disjoint directory trees cannot provide a second writable view of the approved
cache. Existing `validate_tree()` rejects pre-existing hardlinked regular files,
symlinks, unsafe owners/modes and special files, including files that could share
protected inodes across directory names. Existing descriptor, capability,
seccomp, identity and final mount-table checks remain intact.

No changes were made to `verify_mounts()`, child enforcement, Landlock,
SEC06A.3/SEC06A.4 behavior, application/vendor/financial/DB code or deployment
topology. There is no unconfined retry or backend fallback.

## Changed files and regression coverage

| File | Change |
| --- | --- |
| `deploy/lib/mount_namespace.py` | Component-aware filesystem-root mapping, unambiguous covering-mount selection and tmpfs-only disjoint-view policy. |
| `deploy/tests/namespace_cases.py` | Eight synthetic policy methods; one real integration method extending the existing private adversarial-mount fixture; Mount-only suite registration. |
| `deploy/tests/namespace_probe.py` | Add real probe mode requiring privilege checks, an allowed cache write and `EROFS` for alias/protected paths. Existing modes/assertions retained. |
| `docs/encrypted-environment-deployment.md` | Current baseline, bounded compatibility behavior, fresh commands and expected counts. |
| `docs/audits/SEC06A.5-mount-namespace-subtree-compatibility.md` | This report. |

New methods all use prefix `test_subtree_`:

| Method suffix | Coverage |
| --- | --- |
| `production_disjoint_tmpfs` | Root `/` tmpfs view plus `/snapd/ns` filesystem subtree accepted. |
| `full_root_alias_rejected` | Same-device full-root alias refused. |
| `writable_alias_rejected` | Exact writable filesystem subtree alias refused. |
| `ancestor_descendant_overlap_rejected` | Aliases above/below writable subtree refused. |
| `protected_alias_rejected` | Protected filesystem subtree/ancestors/descendants, nested protected mountpoints and protected paths through an alias refused. |
| `nested_mount_rejected` | Mount at writable root or inside it refused by the existing exact guard. |
| `component_prefix_is_disjoint` | `cache-neighbor` qualifies as disjoint from `cache`. |
| `unsupported_or_ambiguous_rejected` | Non-tmpfs aliases, mixed types, malformed roots, subdirectory covering mounts and stacked views refused. |
| `disjoint_tmpfs_real_boundary` | Actual fresh tmpfs plus `/snapd/ns` self-bind in a disposable private namespace; real Runner and privilege/write-denial probe. |

The first eight use synthetic mount tables with actual fixture path preflight;
they are policy evidence only. The real integration creates all fixture mounts
**after unsharing** in a dedicated root subprocess, then invokes the actual
Runner to establish its second private namespace. It checks the actual tmpfs
device's two roots `/` and `/snapd/ns`. A mandatory preceding runtime-user DAC
control opens sentinel files for writing without truncation. The confined probe
must write the cache and receive `EROFS` on the alias, same-tmpfs protected path
and original active sentinel. Sentinel bytes and the harness's host namespace
identity/mount-table digest must remain unchanged. No fixture mount syscall runs
in the host/harness namespace; fixture mounts disappear when their namespace
processes exit. Unsupported integration fails, without skipping or emulation.

Existing alias, nested-mount, hardlink, ownership, privilege, masked-procfs,
no-fallback and synthetic leakage assertions remain. Nine additions are
**Mount Namespace only**: expected complete totals are
**194 Mount Namespace (185 + 9)** and **163 Landlock (unchanged)**.

## Exact operator commands

Authorized disposable compatible Linux host only. Use a fresh workspace for each
attempt. These commands have not been executed here.

Targeted subtree policy/integration coverage, expected **9 methods**, using the
existing sanitized harness and leakage detector:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B -c 'import runpy, unittest; unittest.defaultTestLoader.testNamePatterns = ["*test_subtree_*"]; runpy.run_path("deploy/tests/run.py", run_name="__main__")' \
  --workspace /tmp/sec04c-sec06a5-20261223-target-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Complete Mount Namespace regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a5-20261223-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Complete Landlock regression:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a5-20261223-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

Require expected counts, zero failures/skips and leakage PASS. Targeted tests do
not replace the complete regression.

## Remaining blockers and actions performed

No source blocker is identified for the reported disjoint tmpfs topology.
Actual new policy/integration execution and subsequent separately authorized
installed-tool verification/preparation retry remain pending operator work.
Any additional protected overlap, unsupported mount or runtime compatibility
failure still refuses; do not remove Snap or alter host mounts to force success.
Real provider/cache boot, database policy and manual financial-safe cutover
remain subject to their existing prerequisites. The separate nonsecret
`confirm()` limitation recorded in SEC06A.4 is unchanged.

Only local textual source inspection and scoped source/document edits occurred.
No tests, syntax checks, imports, Git operations, VPS access, host mounts/unmounts,
Snap/configuration changes, deployment, migration, service restart, database
operation, real secret read or Production/Staging operation was performed.
