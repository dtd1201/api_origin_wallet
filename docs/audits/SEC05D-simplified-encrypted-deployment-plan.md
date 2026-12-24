# SEC05D — Simplified encrypted deployment plan

Date: 2026-12-22. Status: **SEC05D_SIMPLIFIED_PLAN_READY_FOR_REVIEW**.

Recommend retaining manual release deployment and cutover, with a small helper
for encrypted backups and candidate cache preparation. Root runs only installed
deployment tooling and fixed native utilities. All application/vendor PHP runs
unprivileged. Keep the existing encrypted environment unchanged, decrypt only
temporarily in verified RAM, publish the new release's cache, remove temporary
plaintext, validate, and stop for the operator's existing cutover procedure.

This is a proposed change of implementation boundary, not permission to bypass
SEC05B checks. SEC05B source, schemas, wrappers and all regression tests remain
unchanged. The only file created or modified during SEC05D is this document.

## 1. Baseline and what it establishes

The operator now reports Mount Namespace **138/138 PASS**, Landlock **116/116
PASS**, synthetic leakage detection PASS on both, Production environment lock
PASS and active Production services. These supersede the earlier reports'
pending-test counts. No tests or Production checks were repeated here.

Reported ownership is `/var/www` `deploy:www-data 0775`, active release
`deploy:deploy 0755`, with 44 non-root-owned source objects, zero group/other
write bits on source objects, no extended ACL in the inspected scope, no
hardlinks and one expected shared-storage symlink. These observations do not
establish immutable source or eliminate ancestor-directory replacement: the
`/var/www` group still has directory write permission. They do establish that
requiring wholesale root ownership is a separate hardening project, rather
than an intrinsic requirement of encrypted environment deployment.

The proposed workflow trusts the existing operator/deployment accounts to
coordinate deployments. It protects against accidental active-release writes
by its own child processes and unsafe privileged path operations. It does not
claim isolation from a compromised host, hostile root/deploy account, another
process with the same runtime UID, or uncontrolled concurrent host writers.

## 2. Smallest practical preparation workflow

1. Operator selects one reviewed full package with packaged Production
   dependencies, a digest, the current active release and a unique final new
   release directory under `/var/www/origin_wallet_releases`. Use the existing
   deployment lock and confirm that no other deployment/cutover is running.
   Record the active and candidate identities; candidate must be unused by
   the existing Nginx, FPM, worker and Scheduler references and live processes.
2. Create encrypted source and PostgreSQL backups, independently verify them,
   then install the package into that inactive final directory. Preserve the
   existing shared-storage link. No Composer execution, migration, re-encryption,
   APP_KEY generation or active cache operation is part of this helper.
3. Copy the active `.env.encrypted` byte-for-byte into the candidate as
   root:root `0600`. Create one private operation workspace under verified `/run`.
   Read the existing environment encryption key through hidden terminal input
   or a protected descriptor. Never store that key in the candidate or profile.
4. Run the existing Laravel decryption logic as the unprivileged runtime user,
   with no filesystem write roots. Capture plaintext only in the launcher's
   private anonymous output buffer; the trusted parent writes it to the exact
   private tmpfs file and creates one journal-bound candidate `.env` symlink to
   it for the build. Close key descriptors before building config.
5. Run package discovery/config-cache building unprivileged and confined, using
   the candidate at its real final path. Pin all five cache outputs into an
   operation-owned cache directory in the private RAM workspace. Candidate code,
   active source/cache and shared storage remain read-only in this child.
6. After child completion, validate the bounded output inventory and publish
   only the generated regular cache files into the exact inactive candidate's
   `bootstrap/cache`. Root copies bytes and sets permissions; it never executes
   or `require`s generated PHP. Final config and generated manifests are regular
   single-link files, runtime UID:GID `0600`, with runtime directory traversal.
   Remove the exact temporary dotenv link, plaintext,
   specs, copied input and RAM cache files. Cleanup failure prohibits activation.
7. Validate the candidate without dotenv, encryption key or temporary cache pins,
   using its installed persistent cache and its real final path. Compare APP_KEY
   and protected configuration with active; retain route/Scheduler compatibility
   and existing bounded authorized DB checks. Record a short private result and
   stop. Operator performs cutover separately.

### Why stage only cache output

SEC05B's decryption invocation is privileged at
[`operator_workflow.py:294`](../../deploy/lib/operator_workflow.py#L294), while
[`encrypted_environment.php:74`](../../deploy/lib/encrypted_environment.php#L74)
loads vendor autoload. Simply dropping the root-source checks would therefore
be unsafe. Moving all PHP execution after privilege drop removes this reason
for root ownership of every application/vendor object.

Dropping privileges alone is also insufficient: `www-data` can normally write
active cache/shared storage and has group access to `/var/www`. Keep the tested
filesystem confinement. Its
[`validate_roots:104`](../../deploy/lib/mount_namespace.py#L104) requires trusted
ancestors for writable roots, so direct candidate-cache writes beneath the
reported `/var/www` still fail. Instead, allow writes only in the trusted RAM
workspace. There is no change to that guard, source-path alias, bind alias or
alternate application base path. The existing backend's own cache-directory
self-bind remains its internal enforcement mechanism.

Laravel already directs all five cache locations through environment pins
([`Application.php:1283`](../../vendor/laravel/framework/src/Illuminate/Foundation/Application.php#L1283),
[`normalizeCachePath:1379`](../../vendor/laravel/framework/src/Illuminate/Foundation/Application.php#L1379)).
[`ConfigCacheCommand:56`](../../vendor/laravel/framework/src/Illuminate/Foundation/Console/ConfigCacheCommand.php#L56)
writes the selected config path and boots configuration from the real app's
bootstrap path. This supports staging outputs while preserving final application
paths. Only caches move; the release itself is not built elsewhere and renamed.

Before publication, an unprivileged check must reject temporary workspace paths
in persistent configuration, unexpected cache outputs, links and hardlinks.
Require at least config/services/packages manifests; do not introduce route or
event caching as an extra deployment step. Final validation uses all five final
release pins and verifies no dependency on the staging paths. Actual application
compatibility with this output relocation remains to be tested after approval.

### Decryption output transport

The existing decrypt helper reads `/proc/self/mountinfo` to verify its output
directory, which is incompatible with the Mount Namespace backend's masked
procfs. Do not expose procfs, skip confinement or add a generic skip-check flag.
Propose a fixed nonroot decrypt-to-private-output mode: reuse the existing
Laravel Encrypter/format handling, but send the result only to the parent's
captured anonymous output descriptor. The parent verifies tmpfs before writing
the plaintext file. Reuse `Runner`'s existing private memfd capture, output bound,
suppressed stderr and read-only key pipe. No cryptographic algorithm changes.

Because the final ciphertext is root-only, the trusted parent supplies a
byte-verified runtime-readable ciphertext copy inside the private RAM workspace.
Use the reviewed candidate's packaged vendor code, without root autoload or a
second privileged dependency installation. The child has no filesystem write
roots. The new output mode must refuse root execution and terminal/unprotected
output; only the fixed launcher owns the captured-output contract. Preserve the
historical file-output mode and its checks unchanged.

## 3. Minimal trusted workspace and paths

Only installed tooling/native executables, the small local settings file,
operation journal/lock, private backup destination and RAM workspace require
root-controlled trust chains. Do not apply `trusted()` to deploy-owned source
as if it were privileged executable tooling. Keep `trusted()` itself unchanged.

Use `/run`, verified tmpfs, with one random root-controlled operation directory.
Its narrowly granted traversal permission may allow the runtime UID to reach
separate runtime-owned `0700` RAM-input and cache children; it must not grant
directory write permission. For example, root:www-data `0710` for that operation
parent and www-data:www-data `0700` children satisfy this separation. Files
containing dotenv or config are `0600`; the control journal remains root-only in
the existing private persistent state directory. Never make all of `/run`, a
release parent or shared storage writable to the preparation child.

The root parent must use no-follow, descriptor-relative opens beneath pinned
release/candidate directory identities for privileged reads/copies/publication.
Check canonical spelling, exact expected ownership/path, no unexpected links,
hardlinks/special files/mounts, candidate inactivity and identity before and
after mutation. Reuse safe extraction and collision checks. A writable ancestor
must not redirect root's copy into another tree. Accepting known deployment
ownership requires a specific application-data path policy, not globally
removing root-control requirements or treating hashes as protection from races.
If safe bounded path handling cannot be implemented, stop that operation.

Retain resource-bound cleanup and one private journal: exact candidate and RAM
device/inode identities, dotenv-link target, stage, package/cipher/cache hashes,
backup results and cleanup outcome. On failure remove only exact owned temporary
resources, retain/reject candidate, and never kill uncertain application processes.
Ambiguous leftovers require operator investigation; no prefix deletion or
automatic candidate acceptance. tmpfs does not promise zeroization or protection
from swap, dumps or root; maintain the existing no-core-dump/secret-handling policy.

## 4. Existing PostgreSQL backup, without new TLS infrastructure

Retain native `pg_dump` streaming directly into GPG and complete independent
decryption/structure/original-digest verification. Reuse
[`profile_database_producer:193`](../../deploy/lib/backups.py#L193), which already
accepts an explicit libpq profile and protects passwords with anonymous memfds.
Reuse its fixed flags, escaping, clean environment, timeouts and immediate FD
cleanup. No PHP credential discovery is necessary.

SEC05B's mandatory pinned IP/CA/`verify-full` policy is imposed by
[`operation_manifest.connection_profile:118`](../../deploy/lib/operation_manifest.py#L118),
not by encryption or the native dump mechanism. For this single-VPS workflow,
accept the already used local PostgreSQL connection: an explicitly selected
local socket with the existing authentication, or exact IPv4/IPv6 loopback
TCP with the existing credential and transport policy. Do not infer local from
an arbitrary hostname. Confirm actual database/user/endpoint once and recheck
the selected target per backup. No new DB role, grant, credential, certificate
authority, server TLS setup or change to PostgreSQL authentication is proposed.

The supplied baseline does not identify which backup transport/authentication
is actually used; confirm that small fact before implementation/execution.
If it is remote, retain its existing authenticated secure transport and review
that exception; the simple default must reject arbitrary remote/plaintext targets.
Do not downgrade an already required TLS policy. Peer authentication, if used,
must retain its existing authorized OS identity, not silently run as root or
provision another role. Native pg_dump remains outside the PHP namespace, as in
SEC05B, so local sockets and private libpq `/proc/self/fd` files need no PHP
confinement exception. Do not reuse the incompatible legacy PHP projection.

Source backup reads the active tree, encrypted dotenv and secret-bearing runtime
cache as data, without executing PHP or following shared-storage links. Allow
the known deployment owner under the bounded path policy rather than requiring
root source ownership. Include only selected Production references; omit a full
host configuration inventory unless the operator actually needs it. Label scope
accurately. Retain source pre/post stability checks, and do not claim atomic
filesystem/DB consistency or a completed restore drill.

Both backup kinds retain exclusive partial creation, owned-partial cleanup,
atomic no-replace publication and a small private verification record. An orphan
ciphertext or interrupted verification is not a successful backup. No persistent
plaintext archive/dump, secret argv, exported password or logged config is allowed.

## 5. Complexity to defer and safeguards to retain

| Defer from the simplified interface | Retain |
| --- | --- |
| Comprehensive root ownership remediation, complete executable-source ACL audit and privileged-autoload attestations | All PHP nonroot; reviewed normal release package; confined writes; targeted safe paths and no concurrent deployment. |
| Separate per-run manifest/review/report/cleanup-approval documents, one-hour approval renewal and repeated tool-hash lists | One root-private local settings file, explicit fixed operation arguments, package digest, one automatically written bound journal/result, explicit operator cutover. |
| Complete service topology represented as deployment authority and repeated full-host evidence collection | Actual existing topology, candidate inactivity checks against its known launchers, no service operations from the helper. |
| Mandatory new CA/IP-pinning infrastructure for an already local DB backup | Explicit local Production target and existing authentication/transport, native streaming encryption and independent verification. |
| Environment revision/re-encryption, Composer on VPS, automatic transitions/rollback/retirement | Byte-identical ciphertext, existing keys/APP_KEY, candidate-only caches, cleanup before cutover, packaged dependencies. |

Keep bootstrap/provider behavior within normal reviewed release testing. Building
and validating can boot providers; filesystem confinement does not stop network
or DB side effects. Unknown side-effectful boot is a genuine preparation blocker,
but this does not require a new comprehensive source-hardening audit or new DB
roles. Preserve existing protected comparisons, bounded authorized validation,
fixed sanitized errors and synthetic leakage detection. Never print private
capture buffers, dotenv, cached config, passwords or keys.

The settings file holds only fixed paths, PHP/runtime identity, backend, cipher,
proxy input, backup destination and nonsecret local DB target. Operation arguments
select prepare/validate/backup/recover plus exact package/release/output identifiers;
they provide no executable hook or service authority. Backup remains independent
of candidate state. Cleanup uses the bound journal and explicit operator request,
not a second newly authored approval document. Existing SEC05B schemas/guards
remain available under their original stricter contract, without relabeling old
state or fabricating a validated SEC05B plan for the simpler path.

## 6. Exact minimum VPS prerequisites

| Requirement | Minimum for this plan |
| --- | --- |
| Existing deployment topology | Existing release root/shared storage, root Scheduler wrapper/flock, shared Supervisor, current FPM pools/sockets and Nginx. No replacements or topology changes. |
| Tool execution | Reviewed root-controlled installed launcher/helpers and fixed Python, PHP with existing required extensions, GPG/gpgconf and compatible pg_dump. Root performs only filesystem/namespace/native-tool work. |
| Workspace/state | Verified trusted `/run` tmpfs with enough space for dotenv and generated caches; existing root-private SEC05 state/lock and encrypted-backup destination. No persistent plaintext fallback. |
| PHP child | Existing nonroot runtime UID; read/traverse access to candidate/vendor and private RAM inputs; write access only to staged cache under the tested selected backend. No new account. |
| Source/package paths | Unique inactive final candidate, reviewed packaged dependencies, exact expected storage link, safe component/identity checks and serialized deployment. Existing `/var/www` and active ownership can remain as reported. |
| Secrets | Existing environment key and backup password available only when preparing/backing up; existing DB credential/authentication. Preserve APP_KEY and ciphertext. |
| Database | Actual existing local backup endpoint/database/user confirmed; existing dump permissions and bounded read-only validation authorization. No new TLS/roles/grants. |
| Ordinary reboot | Persistent readable final config/services/packages caches, existing startup references pointing to that release, required proxy input persistently provided, and existing service startup enabled as intended. No `/run` cache dependency or key prompt. |

No root ownership conversion of the 44 objects or `/var/www` permission change
is a prerequisite of this proposal. Current regressions establish the existing
backend baseline; actual nonroot PHP/cache staging compatibility still requires
later disposable tests. Select one supported backend explicitly, with no fallback.

## 7. Proposed source changes after design approval

These are future changes, not files edited in SEC05D. Keep the SEC05B path and
all its assertions working under the same contracts.

| File | Exact proposed responsibility |
| --- | --- |
| NEW `deploy/lib/simple_workflow.py` | Small fixed prepare/validate/backup/recover interface; minimal settings; safe application-data path handling; existing lock/journal; unprivileged PHP; RAM output staging; exact cache installation/cleanup; no runtime transitions. No separate manifest framework. |
| NEW `deploy/scripts/simple_deploy.sh` | One hardened isolated-Python entrypoint selecting only those fixed phases. No key values or arbitrary commands in arguments. |
| `deploy/lib/encrypted_environment.php` | Add fixed nonroot decrypt-to-private-output transport reusing current decryption logic; preserve old file-output/encryption branches and checks. No procfs-unmasking or generic unsafe flag. |
| `deploy/lib/build_config.php` | Add explicit launcher-bound staged-cache mode. Retain dotenv/proxy/override checks; verify all five exact output pins and apply chmod to staged config. Existing final-cache mode remains unchanged. |
| `deploy/lib/backups.py` | Extract narrowly shared streaming/verification/publication leaves from SEC05B orchestration for validated simple inputs; reuse profile producer. If existing peer authentication requires it, add execution as that fixed existing backup OS identity, with cleared supplementary groups; no arbitrary identity hook. Preserve `backup_from_plan` authority/TLS checks and legacy behavior. No forged BackupPlan. |
| NEW `deploy/tests/simple_cases.py`; `deploy/tests/run.py` | Later additive coverage for privilege drop, staging/final paths, ancestor substitution, active/storage write denial, APP_KEY equality, local DB selection, cleanup/orphans and cold boot without key. Retain every current regression and leakage check. |
| `docs/encrypted-environment-deployment.md` | After approval/implementation, make the short operator workflow primary and label SEC05B's stricter alternative. No historical report rewrite. |

No change is proposed to application/financial logic, vendor source, the tested
confinement implementations, legacy runtime adapters or service configuration.
Reuse `safety.py` secret/tmpfs/extraction/locking primitives;
`controller.py` dependency/cache-pin/snapshot/comparison leaves;
`operator_workflow.py` resource identity/cleanup rules; and `backups.py`
encryption/verification/native producer. Adapt contracts explicitly where noted;
do not call the old orchestration with invented authority objects.

## 8. Reboot behavior and genuine remaining blockers

The persistent `bootstrap/cache/config.php` contains decrypted configuration,
including APP_KEY. This is necessary secret-bearing runtime state with restricted
permissions; the requirement is absence of retained plaintext `.env`, not removal
of all runtime secrets from disk. Ordinary Laravel cached boot reads that file
without decrypting `.env.encrypted`. The environment encryption key is a
deployment/recovery input, not a normal FPM/worker/Scheduler startup dependency.

Publish complete readable caches at the real final release path before deleting
RAM resources. Validate in a fresh process with dotenv absent, key descriptors
closed and staging pins removed. Later controlled restart/cold-boot verification
must confirm actual service references, proxy input and any startup hooks use
those persistent caches. No automatic decrypt-at-boot, key escrow on the VPS or
new service manager is needed. Missing cache is an operational fault requiring
operator recovery, not permission to create `.env`, regenerate APP_KEY or clear
active config. Current active services alone do not prove restart behavior.

Remaining blockers are bounded: approval and implementation of this adapter;
actual staging/nonroot/cold-boot tests; confirmation of the existing local DB
backup/authentication; safe path handling under the writable ancestor; and any
release-specific bootstrap or compatibility problem found by normal testing.
Neither comprehensive source root ownership nor a new TLS deployment is a
standing blocker for the proposed boundary.

Keep the existing manual Production cutover and financial safety obligations:
coordinate scheduling/workers and in-flight requests/jobs, prevent old/new
financial writers overlapping, preserve both pools/sockets and shared storage,
and verify the selected release before resuming execution. Use scoped existing
procedures; never globally restart shared Supervisor or touch Staging. A stopped
PID, acquired flock or empty queue is not evidence that a financial job completed.
If the existing manual procedure cannot safely handle the particular release,
that cutover remains blocked; preparation can still finish independently. This
plan does not commission a new automatic fencing/transition project or waive
financial requirements. SEC04D.3B's automated adapters remain BLOCKED.

## 9. Short operator deployment workflow

After separate approval, implementation and testing of the proposed helper:

1. Select reviewed package/new release and coordinate the deployment window.
2. Create and independently verify encrypted source and database backups.
3. Prepare the inactive release using the existing environment key; receive
   candidate caches and confirmation that temporary plaintext/link are gone.
4. Validate without key or dotenv; confirm APP_KEY/protected configuration and
   persistent final cache paths. Stop on failure.
5. Perform the existing separately authorized manual Production cutover with its
   financial safeguards, then verify FPM/worker/Scheduler release references and
   application operation. Leave topology and Staging unchanged.
6. Retain encrypted backups and restricted runtime cache. Normal VPS restart
   uses that cache without requesting the environment encryption key.

No implementation, tests, syntax checks, imports, Git operations, VPS/Production/
Staging actions, permission changes, secret reads or DB operations occurred in
SEC05D. Work was local textual source inspection and this design document only.
Status: **SEC05D_SIMPLIFIED_PLAN_READY_FOR_REVIEW**. Stop after reporting.
