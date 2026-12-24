# Simplified operator-controlled encrypted deployment — SEC06

SEC06B local status: **SEC06B_VALIDATION_BLOCKED**. SOURCE_ONLY remains the
default. SOURCE_AND_CONFIG adds a private release/package-bound update and exact
reviewed configuration leaves; it does not add migration or cutover phases.
See [SEC06B usage, input contract, tests and migration runbook](audits/SEC06B-encrypted-configuration-update.md).
The unprivileged checks are executable locally; complete privileged preparation
and confinement regression must pass on a disposable compatible host before
installation. No Production installed-tool equivalence has been established.

The following SEC06A history and SOURCE_ONLY operating safeguards remain relevant.

SEC06A.6 status: **IMPLEMENTED_PENDING_TEST**. Use one operator helper for encrypted
backup, inactive candidate preparation, separate validation and bound preparation
recovery. Manual Production cutover remains outside the helper. SEC05B remains
available under its original authority and trust checks. The SEC06A.6 source
changes have not been executed; this section is not deployment authorization.

The operator's latest baseline is Mount Namespace 185/185 and Landlock 163/163.
SEC06A.5 added nine Mount Namespace methods; SEC06A.6 adds five shared methods.
Expected totals are **199 Mount Namespace / 168 Landlock**, unexecuted. The known
deploy-owned `/var/www` layout is accepted only by the new application-data path policy.
Trusted ancestry and the confinement boundary remain required; existing source
ownership is preserved.
See the [SEC06A report](audits/SEC06A-simplified-encrypted-deployment-implementation.md).
The [SEC06A.3 report](audits/SEC06A.3-production-cache-permission-compatibility.md)
documents the exact active-only `bootstrap/cache` runtime:runtime `0775` read
exception. Candidate directories and files inside that directory retain their
existing restrictions; no Production permission remediation is required.
The [SEC06A.4 report](audits/SEC06A.4-interactive-secret-input-fix.md) covers
interactive secret input through `getpass`, with visible-input fallback refused
and real disposable terminal regressions. Protected descriptor input is unchanged.
The [SEC06A.5 report](audits/SEC06A.5-mount-namespace-subtree-compatibility.md)
describes acceptance of disjoint tmpfs subtree views, including `/run/snapd/ns`.
Filesystem-relative overlap, protected-path aliases and ambiguous topology still
refuse. Other filesystem types retain their original alias restriction.
The [SEC06A.6 report](audits/SEC06A.6-filesystem-link-normalization.md) covers
release-relative key normalization only in `filesystems.links`. Link targets and
protected configuration remain compared; key collisions refuse. A rejected
candidate cannot be revalidated under the existing helper state contract.

## SEC06A settings and prerequisites

Use a reviewed root-controlled installation of `deploy/scripts/simple_deploy.sh`
and its sibling library/helpers, outside releases. Python 3.10 and existing PHP
8.3 are supported; PHP's POSIX extension is required for the nonroot guard.
Keep the existing explicitly selected filesystem backend. The helper never
retries unconfined or with a different backend. Existing source/deployment
accounts must cooperate through the existing deployment lock. It does not
isolate a compromised host or unrelated processes sharing the runtime UID.

Copy the disabled [settings example](../deploy/templates/simple-settings.json.example)
into one canonical root-owned, single-link `0600` JSON file under trusted
ancestors. It rejects unknown/duplicate fields. Review it once and update it
only between distinct operations; each journal binds the exact settings bytes.
SOURCE_ONLY needs no per-run configuration approval input. SOURCE_AND_CONFIG
requires the private bound update described in the SEC06B report. There are no
automatic approval expiry windows.
Do not enable the example until its unresolved fields are actually established.

Use the already approved private state directory and coordination lock; state
and backup directories must exist as root-owned `0700`, and the lock as existing
root-owned single-link `0600` under `/var/lib`. The helper does not provision or
repair these paths. `/run` must be canonical, trusted tmpfs with sufficient free
space. Operation directories are root:www-data `0710`, RAM inputs root:www-data
`0710`, and the only writable child cache www-data:www-data `0700`. Plaintext,
specs, copied ciphertext and generated caches are private `0600` files. Only
new operation resources/new candidate files receive metadata changes.

`bootstrap_review` records the reviewed active tree hash and package digests for
which cache-building and validation bootstrap/provider behavior is approved.
Its `reviewed` flag and `database_validation_authorized` must both be true before
either phase boots PHP. Active tree identity uses the existing `tree_identity`
format, recomputed through no-follow descriptors; package identity is SHA-256 of
the complete reviewed archive. These are normal release-review bindings, not a
comprehensive source-ownership audit or proof supplied by setting a boolean.
No filesystem write boundary provides DB/network/provider isolation. Keep actual
read-only DB authorization and release-specific side-effect review in place.

The DB backup target is fixed to `127.0.0.1:5432`, database `origin_wallet`, user
`origin_wallet_user`. The supplied baseline establishes TLS in use but does not
establish the actual authentication/SSL policy. Set `database_policy_reviewed=true`
only after confirming a compatible existing profile. Explicit accepted SSL modes
are `require`, `verify-ca` and `verify-full`; the latter two require the existing
CA path. Optional existing client certificate/key paths are supported and trusted
TLS file hashes are rebound before publication. `disable`, `allow`, `prefer`,
unknown modes, arbitrary endpoints and extra libpq fields refuse. No mode is
chosen automatically, no CA is provisioned, and an existing verification policy
must not be downgraded to `require`. Native pg_dump uses the protected existing
password; no PHP credential discovery, DB role/grant or server change occurs.
An unresolved DB backup policy does not prevent a source-only backup.

## SEC06A short operator workflow

These are command forms for separately authorized operator execution from the
reviewed installed tooling tree. Omit FD options for hidden terminal prompts;
never place key/password values in argv, exported environment, JSON or logs.

```bash
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh backup --settings /root/simple-settings.json --operation-id UNIQUE-source --kind release --output /var/backups/origin_wallet/UNIQUE-source.tar.gpg
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh backup --settings /root/simple-settings.json --operation-id UNIQUE-database --kind database --output /var/backups/origin_wallet/UNIQUE-database.tar.gpg
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh prepare --settings /root/simple-settings.json --operation-id UNIQUE-preparation --release-id UNIQUE-final-release --package /root/reviewed-full-source.tar --sha256 REVIEWED_PACKAGE_SHA256
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh validate --settings /root/simple-settings.json --operation-id UNIQUE-preparation
```

Replace `UNIQUE-*` with lowercase identifiers matching the documented examples'
purpose (uppercase placeholders deliberately refuse). Packages must contain
locked Production dependencies with Composer `dev=false` and required autoload/
platform/bootstrap files. Safe tar validation excludes dotenv/ciphertext,
prebuilt caches, storage data, links, traversal and special files. There is no
Composer, APP_KEY generation, migration or service phase. SOURCE_ONLY does not
revise or re-encrypt the environment; SOURCE_AND_CONFIG uses the existing key
and verified encryption helper. Backups are independent of preparation state.

Preparation copies ciphertext byte-for-byte as root:root `0600`. It invokes
decryption as `www-data` with no filesystem write roots and captures plaintext
in a private anonymous descriptor, then writes only the verified RAM dotenv.
The candidate gets one exact journal-bound dotenv link. Cache building runs
unprivileged against the actual final release path, with all five Laravel cache
paths pinned into RAM; only that cache directory is writable. The parent installs
expected regular single-link cache outputs as runtime:runtime `0600` beneath
the pinned inactive candidate. It never executes generated PHP as root. Cache
outputs are bounded to 4 MiB per file and may not retain workspace references.
Cleanup must remove plaintext/link/specs/RAM caches before `built_unvalidated`.

Validation uses fresh active/candidate processes, five final release pins, no
dotenv/key and no write roots. Existing APP_KEY/protected financial/database/
queue/cache/storage, route/Scheduler and bounded authorized PostgreSQL checks
remain. Success updates the same private `simple-<operation-id>.json` journal
to `prepared_only`, with negative runtime-transition/financial-drain authority.
Do not activate failed, incomplete or cleanup-failed candidates.

Source backup includes the active source/ciphertext/runtime cache and only the
listed Production references, without traversing shared storage. Reference scope
is explicitly incomplete and pre/post checks are not an atomic snapshot. Source
and DB data stream into GPG, then independent complete decryption verifies EOF,
structure and original digest/byte count. Exclusive partials and no-replace
publication prevent overwrites. One private journal records verification;
`orphan_published` or ciphertext without a `verified` bound record requires
investigation. Verification does not claim restore rehearsal.

For an interrupted preparation, use the original unchanged settings and exact
operation ID, then type `RECOVER <operation-id>` at the terminal:

```bash
bash /REVIEWED/TOOLING/deploy/scripts/simple_deploy.sh recover --settings /root/simple-settings.json --operation-id ORIGINAL-preparation
```

Recovery rechecks inactivity/live processes and exact inode/owner/mode/link
bindings, cleans only known owned RAM resources and retains the rejected
candidate. If the recorded RAM directory vanished after reboot or completed
cleanup, it deletes no directory and removes a remaining dotenv link only when
its exact recorded identity and target still match. Unknown/unbound crash resources, replaced ancestors, unknown files,
live users and backup/orphan recovery require separate investigation. It never
deletes by prefix or kills uncertain application processes.

After successful validation, perform the existing separately authorized manual
Production cutover with its financial safeguards and scoped FPM/worker/Scheduler
checks. Do not restart shared Supervisor globally or touch Staging. SEC04D.3B
automated transitions remain BLOCKED. Persistent final config/services/packages
caches permit ordinary reboot without the environment encryption key; cached
config contains APP_KEY and other runtime secrets. No boot-time decryption/key
storage is added. Actual startup references, proxy input and cold boot still
need operator verification; missing config cache requires operator recovery.

## SEC06A complete local regression commands

Run only on an authorized disposable host, with new workspaces and trusted tmpfs
fixture parent `/run`. All earlier methods and leakage checks remain registered;
no skips or backend fallback count as success.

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

The 40 SEC06 methods include 37 synthetic workflow cases, two real PHP transport/
root-refusal cases using synthetic input and one real selected-boundary write
test. They do not boot the real application or connect to PostgreSQL.
The seven additional shared-input methods cover real PTY success/echo, EOF,
signals, exceptions, echo-control failure, missing terminal and protected pipes.
The nine additional Mount Namespace methods cover eight synthetic subtree-policy
cases and one real disposable disjoint-tmpfs integration case. The latter must
pass on a supported host; unsupported conditions fail without skips or fallback.
Five filesystem-link methods execute the actual PHP fingerprint functions/loops
with synthetic configuration and the unchanged snapshot comparator. They do not
bootstrap Laravel or access a database.
Actual Laravel staged-cache compatibility, provider safety, existing
TLS/authentication and normal reboot remain operator checks. No command above
was run here.

## Retained SEC05B and historical workflows

The following retains the original SEC05B and SEC04 scope, authority and historical
results. Its pending-test statements and 138/116 commands describe that earlier
implementation; use the SEC06A commands/counts above for the current full suite.

### Operator-controlled encrypted deployment — SEC05B

Status: **SEC05B_IMPLEMENTED_PENDING_TEST**. The selected architecture is SEC05A
Option B: prepare and validate one inactive candidate, create independently
verified encrypted backups, then stop for separate operator-controlled runtime
work. No SEC05B tests or syntax checks have been executed. This is not Production
readiness or authorization to execute commands. **SEC04D.3B remains BLOCKED**;
the observed root-crontab/shared-Supervisor transition guards remain in force.

The first implementation supports unchanged encrypted Production environment
and reviewed full source packages containing Production dependencies. It rejects
configuration revision, editors, revised dotenv input, re-encryption and Composer
execution. Existing encryption identities and APP_KEY must stay unchanged.
See the [implementation report](audits/SEC05B-operator-controlled-encrypted-deployment-implementation.md)
for the exact source/test inventory and outstanding evidence.

## SEC05 operation boundaries

| Fixed phase | Wrapper | Authority and result |
| --- | --- | --- |
| `prepare` | `prepare_candidate.sh` | PreparationManifest; final-path inactive candidate and `built_unvalidated` journal. |
| `validate` | `validate_candidate.sh` | Same immutable PreparationManifest and built state; private `prepared_only` evidence. No key input. |
| `backup` | `backup_snapshot.sh` | Independent BackupManifest, one source or DB artifact; private verified evidence. No candidate dependency. |
| `recover` | `recover_candidate_preparation.sh` | Original PreparationManifest, exact journal, fresh cleanup approval and terminal confirmation; retains rejected candidate. |

There is no cutover, rollback, retirement, arbitrary execution or service-management
phase. Preparation/backup evidence explicitly records
`runtime_transition_authorized=false` and `financial_drain_verified=false`.
Preparation never installs cron, edits runtime references, acquires the Scheduler
execution flock or operates on services. It privately reads the complete root
crontab with the supported `crontab -u root -l` interface to reconfirm the reviewed
inventory; no crontab spool access or mutation is permitted. The existing
deployment coordination lock is separate from the Scheduler flock.

## SEC05 prerequisites and approvals

Use a separately reviewed installation of the wrappers and sibling helpers in a
canonical root-controlled tree outside application releases. The launcher and
Python imports already require trust before the loader can check hashes. Fixed
installed OS tool symlinks under `/usr` are inspected hop by hop and their
canonical targets hashed; this does not permit aliases for application, package,
candidate or state paths. Review installed utilities and their dependencies.
No files or permissions are provisioned or repaired by the operation loader.

Every ancestor of tooling, manifest, review, report, package, state, lock,
release root and active source must satisfy the existing canonical root-owned,
non-group/other-writable trust policy. Known Production `/var/www` mode `0775`
owned by `deploy:www-data`, and active release ownership `deploy:deploy`, fail
that policy. Preparation and source backup remain refused until separately
authorized remediation and fresh evidence exist. Do not relax the guards or
route through aliases. DB-only backup has independent source prerequisites, but
still requires trusted tooling/state/TLS inputs and independent target evidence.

Preparation requires the existing `/var/lib/origin-wallet-operator/preparation`
directory; backup requires `/var/lib/origin-wallet-operator/backups`. Both must
already be root-owned `0700` with trusted ancestors. Supply an existing root-owned
`0600`, single-link coordination lock under `/var/lib` that all reviewed writers
honor. The proposed spelling is
`/var/lib/origin-wallet-deploy/deployment.lock`. Use the existing trusted tmpfs
parent `/run`; `/dev/shm` fails the stricter parent-trust requirement despite
being tmpfs. No persistent plaintext fallback exists. Backup output parents must
already be private `0700` trusted directories under `/var/backups`.

Start with the DRAFT
[preparation example](../deploy/templates/preparation-manifest.json.example) or
[backup example](../deploy/templates/backup-manifest.json.example). They are
deliberately unusable placeholders. The loader accepts only exact
`sec05.preparation.v1`/`preparation_only` or `sec05.backup.v1`/`backup_only`,
`OPERATOR_APPROVED`, `origin-wallet-production-only`, and the actual
`root_crontab_shared_supervisor` topology. It rejects unknown and duplicate
fields, schema interchange and runtime authority. Original manifests are
immutable; do not edit one between phases. Approval and review validity is at
most one hour and must be current at loading/rechecks; expiry requires a new
operation or the separately authorized cleanup path, never relabeling state.

Manifest, review and report files must be canonical root-owned, single-link,
exact `0600` JSON files, each at most 1 MiB. A review is a separate artifact,
hash-bound through manifest `review: {file, sha256}`. Its exact fields are:

```text
schema scope operation_id issued_at expires_at subject_sha256 target_identity
source_reviewed root_autoload_reviewed bootstrap_reviewed
database_readonly_authorized inventory_complete no_uncontrolled_writers
coordination_reviewed report
```

Use `schema=sec05.review.v1`; scope, operation ID and dates bind the operation.
All seven review flags are JSON booleans. `report` is another `{file, sha256}`
pointing to private **JSON** describing the actual independent review. Keep all
secrets and raw config values out of these documents. Preparation subject is
SHA-256 of compact sorted JSON containing `active_identity` and `package_sha256`;
source-backup subject is `active_identity`; DB subject is SHA-256 of compact
sorted JSON containing `connection` and `tls_sha256`. Independently review the
Production DB target and bind its digest as `target_identity` in both DB manifest
and review. These attestations bind actual review evidence; setting booleans does
not establish safe code, non-mutation, complete launch inventory or financial
completion.

## SEC05 preparation and validation

Independently authenticate the reviewed package digest and exact active tree
identity. The full source package must pass the existing safe extractor, contain
locked Production dependencies with Composer's `dev=false` metadata, and omit
plaintext dotenv, ciphertext, prebuilt caches and storage payloads as required by
the extractor. Approved `config/*.php` private copies need exact active and
package-placeholder hashes. No Composer process is started.

Before privileged active vendor autoload, the workflow checks all ancestors,
exact reviewed source identity, descendant types/ownership/modes, hardlinks,
mounts and permitted storage links. It root-enumerates executable source paths
and checks ACL-aware write access as runtime and review identities using fixed
stdlib code. Runtime-owned active cache is a separate explicit exception; active
code outside it must be root-owned and non-writable by those identities. The
privileged decrypt helper is trusted code, not a sandbox for arbitrary vendor
autoload. Exact source/root-autoload review is mandatory.

Preparation creates a unique final-path candidate, freezes its code, preserves
approved shared-storage links and copies ciphertext byte-for-byte as root:root
`0600`. The existing key arrives only through terminal input or an approved
private read-only pipe/socket descriptor. It decrypts into a verified private
tmpfs directory, journals its device/inode/owner/mode and the exact temporary
candidate `.env` symlink, and builds candidate cache as `www-data`. All five
Laravel cache paths point into that candidate; only its `bootstrap/cache` is
writable under the explicitly selected existing backend. Inherited application
environment is discarded and dotenv path overrides are rejected. Successful
preparation removes dotenv, exact link, build spec and owned key descriptor;
only runtime config cache remains secret-bearing on disk, with required runtime
ownership and `0600` mode. It stops at `built_unvalidated`.

Validation separately rechecks bound state, backend, inactive references/live
processes, active source, package, candidate tree, ciphertext and cache. It needs
no environment key. Fresh active and candidate PHP snapshots each receive their
own five cache pins and reviewed proxy input, with no filesystem write roots.
Existing APP_KEY/protected financial/database/queue/cache/storage comparisons,
route/Scheduler metadata and bounded PostgreSQL catalog/migration checks remain.
Only exact unchanged configuration passes; there is no configuration-change
approval path in SEC05B.

Review candidate and active bootstrap/providers before any application boot,
including cache building. Validation additionally enforces the bound
`bootstrap_reviewed` and `database_readonly_authorized` flags before snapshots.
Read-only filesystem confinement does not isolate network/DB/provider effects.
The loader cannot prove that a review is correct; if real boot behavior or
read-only DB permissions are unproven, do not authorize execution or prepared
evidence. No scheduled commands, HTTP handlers or financial jobs are requested.

## SEC05 independent backups and recovery

The backup example is the DB branch. A source branch keeps all common fields,
uses `kind=release`, removes `connection`, `tls_sha256`, `target_identity` and the
`pg_dump` tool hash, and adds exactly `active_release`, `shared_storage`,
`active_identity`, `references` and `reference_inventory_complete`. Each reference
is `{path, sha256}` under an approved Production configuration prefix or the
exact Scheduler wrapper. Existing symlink aliases are not source entries: use
their canonical trusted target. Staging paths/content are refused. Source
backup includes the active tree, encrypted environment, runtime cache and only
those references, without traversing shared storage. Missing external inventory
must be labeled `reference_inventory_complete=false`; complete inventory requires
independent evidence. Pre/post identity checks detect drift but are not atomic
snapshot consistency or financial quiescence.

DB backup uses no PHP bootstrap or config projection. Its explicit libpq
profile requires host, pinned hostaddr, port, dbname, existing user,
`sslmode=verify-full`, trusted CA path and content digest, and optional trusted
client certificate/key paths and digests. No password belongs in that profile.
The existing DB credential and existing GPG password use separate protected
inputs. Credential service/pass files are anonymous private memfds, immediately
registered for cleanup, and passed only to the fixed native `pg_dump`. This
native path is independently authorized, not an unconfined PHP retry. TLS/profile
binding and independently reviewed target evidence do not query or prove live
server identity automatically. No users/grants/credentials are changed.

Both backup kinds stream directly into encryption, independently decrypt through
EOF, verify archive structure and compare original stream digest/byte count.
They use private tmpfs GPG home, exclusive owned partials, atomic no-replace
publication and immutable `.verified.json` evidence bound to the private backup
journal. There is no verify-existing mode or restore implementation. Publication
without complete valid evidence is an orphan requiring separate investigation;
it cannot be accepted or overwritten automatically. Verified bytes do not prove
successful restoration, an atomic source snapshot or reboot recovery.

Recovery only removes exact recorded preparation resources after checking
candidate inactivity, complete available live-process evidence and resource
identity. It never deletes by prefix, kills uncertain application processes,
deletes the candidate or cleans a promoted release. Unknown files, links,
identity mismatches, incomplete evidence or an allocation/link crash before
identity journaling require separate operator investigation. A fresh private
`0600` cleanup JSON must contain exactly:

```json
{
  "schema": "sec05.cleanup_approval.v1",
  "operation": "recover",
  "manifest_sha256": "ORIGINAL_MANIFEST_DIGEST",
  "journal_sha256": "EXACT_CURRENT_JOURNAL_DIGEST",
  "issued_at": "FRESH_UTC_TIME",
  "expires_at": "WITHIN_ONE_HOUR",
  "cleanup_authorized": true
}
```

The original operation may be expired for recovery; its immutable evidence must
still match. Recovery requires typing `RECOVER <operation_id>` on the terminal
and marks `recovered_rejected`. It never promotes or accepts a candidate.

Command forms below are for a separately authorized root operator using a
reviewed installed tooling tree. No command here was executed. Omit descriptor
options for protected terminal prompts; never put secret values in arguments,
shell history, exported environment or approval JSON. The source checkout is
not an approved root installation merely because it contains these scripts.

```bash
bash /REVIEWED/TOOLING/deploy/scripts/backup_snapshot.sh --manifest /root/APPROVED-BACKUP.json
bash /REVIEWED/TOOLING/deploy/scripts/prepare_candidate.sh --manifest /root/APPROVED-PREPARATION.json
bash /REVIEWED/TOOLING/deploy/scripts/validate_candidate.sh --manifest /root/APPROVED-PREPARATION.json
bash /REVIEWED/TOOLING/deploy/scripts/recover_candidate_preparation.sh --manifest /root/ORIGINAL-PREPARATION.json --cleanup-approval /root/FRESH-CLEANUP.json
```

Run backup separately for each approved source/DB artifact. Manual financial
drain, persistent Production-only fencing, restore/reboot rehearsal, exact
cutover authorization and post-transition verification remain unresolved
external prerequisites. Manual control does not waive them. The tooling stops
after its four phases; SEC04D.3B supplies no operational transition adapter.

## Historical SEC04 workflow and limitations

The remainder preserves the earlier workflow for historical review. Legacy
revision/Composer/transition/retirement commands are not SEC05B entrypoints or
authority; observed-topology runtime operations remain blocked. The disposable
test commands/counts below are updated for the additive SEC05B suite.

Status: the operator reports Mount Namespace 56/56, Landlock 34/34, leakage
detection PASS for both, and the Production encrypted-environment lock PASS.
SEC04D.3B is **SEC04D_3B_BLOCKED**. Actual Production-kernel/application
compatibility remains unverified. The observed root-crontab/shared-Supervisor
topology has read-only planners and mutation guards; it has no operational
transition adapter. This document does not authorize a VPS connection, test
execution, deployment, admission change or release deletion. Repository examples
remain DRAFT or DRAFT_BLOCKED and unusable as runtime authority.

## Scope and architecture

Keep explicit releases under `/var/www/origin_wallet_releases`, existing
PostgreSQL, Nginx, PHP-FPM, Supervisor, Scheduler and the existing shared storage
at `/var/www/origin_wallet/storage`. Never replace that parent with a release
symlink. No container deployment, secret manager, new service or database is
introduced. No financial runtime source is changed by this tooling.

Run reviewed tooling from a separately installed, root-controlled directory
outside active/candidate releases. Keep the controller and its sibling helpers
together. Shell entrypoints disable tracing and use isolated Python; the
controller disables bytecode output. Install prerequisites only through a
separately approved operator operation: Linux/Python 3.10+, PHP 8.2/8.3 with the
application's required extensions, existing production dependencies, GPG with
`--no-symkey-cache`, PostgreSQL client utilities, systemd/cgroup v2 and Supervisor's
Python configuration parser. Explicitly select either Linux Landlock ABI 3+
on x86_64/aarch64 or the Mount Namespace backend on x86_64 Linux 5.12+ with
`mount_setattr`, seccomp BPF and the necessary root setup capabilities. Linux
5.15 satisfies the version prerequisite, but namespace creation alone does not
prove that the complete boundary works. Unsupported boundaries fail closed.
Do not run initial bootstrap to obtain prerequisites.

All operational phases require root. The cache-builder remains `www-data`;
dependency installation uses the separately inventoried deployment user. This
does not isolate applications sharing `www-data` from one another.

## Observed Production topology: blocked

The real Scheduler uses root's crontab, the existing
`/var/run/origin_wallet_sgd_schedule.lock` and
`/usr/local/bin/origin-wallet-sgd-schedule`. The shared Supervisor manages both
Production and Staging. The legacy dedicated-service instructions below cannot
be applied to this topology. Never point a cron-file reference at a spool file
or designate the shared Supervisor as dedicated to get past a guard.

Every new runtime manifest must explicitly select `runtime_topology` as
`dedicated_services` or `root_crontab_shared_supervisor`. Missing/unknown values
are rejected. The latter is rejected before infrastructure or service operations,
including preparation, activation and rollback. The former describes only the
previous dedicated-service implementation; it is not valid evidence for this
host. Adding/changing this field changes manifest binding. Do not rewrite bound
manifests or journals to migrate existing state; preserve their reviewed tooling
and evidence and arrange separately reviewed recovery if needed.

`deploy/lib/production_adapters.py` provides full-hash-bound content plans for the
root Scheduler entry, wrapper, Production worker program, both observed FPM pools
and the three explicit Nginx release references. Plans preserve unrelated bytes
and the dynamic Nginx expression. They do not write live configuration or prove
effective syntax/runtime state. The
[observed evidence fragment](../deploy/templates/observed-production-topology.json.example)
records known paths and outstanding evidence; it is not a runnable manifest.

Reading/checking a root tab followed by supported `crontab` installation is not
atomic compare-and-swap: an unrelated concurrent edit could still be overwritten.
Installation is disabled until a safe protocol is established. The existing
0644 lock is inspected by device/inode only; it is not replaced, repaired or
acquired by this helper. Existing lock acquisition policy rejects its other-read
bit, and `/var/run` alias traversal still fails canonical-path policy. Neither
guard is relaxed.

Supervisor's observed autostart/autorestart can resume Production after daemon
restart. Applying a changed program with update/stop can start a stop timer and
force-kill an unfinished job at `stopwaitsecs=3600`. Worker `--max-time=3600` is
not a hard job-duration bound. No persistent Production-only launch/drain fence
has been proven. All observed-topology mutations remain disabled; never stop,
restart, mask or reload the shared daemon, use global/unscoped operations, or
operate on Staging. STOPPED, acquired flock, PID absence and approval booleans
do not prove financial completion.

The dedicated FPM service has an observed 90-second systemd stop timeout with
KillMode control-group. Graceful in-flight financial drain and full unit/pool
behavior remain unverified. Both sockets and pool references must be preserved;
configuration syntax checks and exact runtime verification would be mandatory
before any future operational adapter could restore execution.

The known `/var/www` and active-directory ownership failures also block
deployment. See the [separate minimal remediation proposal](audits/SEC04D.3B-trusted-path-remediation-proposal.md)
and [adapter report](audits/SEC04D.3B-production-runtime-adapters.md). No ownership
repair is automatic. Existing persistent fences are left untouched by refused
operations. The legacy `--runtime` systemd masks described below do not provide
a reboot-persistent shared-daemon fence. No observed-topology interrupted recovery
or rollback is operational; no automatic old/new worker resume is permitted.

## Explicit filesystem confinement

The reviewed immutable manifest must contain `"confinement_backend": "landlock"`
or `"confinement_backend": "mount_namespace"`. There is no automatic selection,
retry with another backend or unrestricted fallback. Preparation journals record
the selection and subsequent phases verify it against the manifest. Changing
backend changes the manifest digest: prepare a distinct candidate with new
reviewed evidence, rather than editing an existing bound journal. Old manifests
without this field and old journals without a recorded backend are rejected;
retain their original reviewed recovery tooling/evidence if such state exists.
Do not reinterpret old state automatically. The repository example stays DRAFT.

The existing four operation-specific boundaries apply with either backend:

| Operation | Persistent write permission |
| --- | --- |
| Dependency installation | Candidate and private temporary Composer home only |
| Candidate configuration build | Candidate `bootstrap/cache` only |
| Fresh active/candidate validation | None |
| Database connection projection | None |

Mount Namespace setup occurs in the root fork child, before application code.
It creates a separate mount namespace, verifies the namespace identity, makes
propagation recursively private and verifies no shared/master propagation.
Approved write roots are checked twice for canonical spelling, trusted parents,
safe ownership/modes and ordinary files/directories without symlinks or hardlinks.
Mounted roots, nested mounts inside them, overlapping protected paths and
ambiguous backing-device/bind aliases are rejected. This deliberately rejects
some legitimate complex filesystem layouts.

Each approved root gets a separate nonrecursive bind mount. Recursive
`mount_setattr` marks the complete mount tree read-only, nosuid and nodev; only
those binds are changed back to writable. Every reported mount is verified.
Nested mounts outside allowed roots remain read-only. Symlinks created later
still resolve into the read-only view, and cross-mount hardlinks/renames cannot
import outside inodes. Existing hardlinks in a write root are rejected.

Procfs, sysfs, cgroups and other dangerous virtual filesystems, including mount
aliases, are hidden behind private empty read-only tmpfs mounts. `/dev` is
replaced by a private read-only device tree containing only null, zero, random
and urandom; these synthetic interfaces cannot persist application data. No
host device, procfs directory descriptor or namespace descriptor is inherited.
The temporary mount-verification descriptor is closed before execution.

Before target execution, the child clears supplementary groups, sets all real,
effective and saved UIDs/GIDs to the intended nonroot identity/primary group,
clears every capability set, empties the bounding/ambient sets, locks securebits
and applies no-new-privileges. An inherited seccomp filter blocks mount and
namespace operations (including namespace clone flags), handle-based access,
process descriptor extraction, tracing, io_uring, ioctl and dangerous kernel interfaces.
Only TCP/IP socket creation remains available; Unix-domain sockets and System V
IPC are blocked. Mount state and privilege restrictions are verified again.

Runner closes unlisted descriptors before exec. Explicit descriptors may only
be private read-only pipes, preserving protected secret input while rejecting
inherited writable files/sockets. Standard output remains `/dev/null` or a
private anonymous memfd, stderr is suppressed and stdin is `/dev/null`.
All child and descendant execution inherits the mount and syscall restrictions.
There is no broad writable `/tmp`, `/run`, `/dev/shm`, release-parent or shared
storage exception. Trusted infrastructure commands without a `write_roots`
policy retain their existing behavior; they are not a fallback for a failed
confined operation.

Compatibility must be established by the operator: AppArmor/capability policy,
recursive mount attributes, minimal-device creation and seccomp must all work.
Application code requiring procfs, sysfs, Unix-domain sockets (including a local
PostgreSQL socket) or files under the masked original `/dev` view will fail.
Use the existing approved `/run` plaintext/spec parent from the manifest; the
backend never moves plaintext to persistent storage or opens extra write paths.
The controller must be single-threaded. This boundary is for local filesystem
writes by the confined process tree; reads and TCP/IP authorization remain
separate concerns. It cannot stop privileged host operators, unrelated host
processes or hostile external writers racing the approved trees. The existing
exclusive deployment lock, reviewed package and writer inventory remain required.

## Phase boundaries

| Phase | Entrypoint | Stops or starts services? | Deletes a release? |
| --- | --- | --- | --- |
| Prepare unchanged configuration | `prepare_release.sh` | No | No |
| Prepare explicitly revised configuration | `prepare_release.sh --revise-environment` | No | No |
| Back up release and database | `backup_release.sh`, separately for each kind | No | No |
| Cut over | `cutover_release.sh`, separate approval and terminal confirmation | Production-only inventoried units | No |
| Roll back | `rollback_release.sh`, new approval and confirmation | Production-only inventoried units | No |
| Recover preparation | `recover_preparation.sh` | No | No; retains rejected candidate |
| Retire selected release | `retire_release.sh`, separate approval and confirmation | No | Selected backed-up unreferenced release only |

There is no combined unattended deploy/migrate/delete command. No component runs
migrations, seeders, scheduled commands, financial operations, database restores,
cache flushes, provider recovery commands or provider POSTs.

## Gate 1: establish actual runtime evidence

In a later authorized phase, the operator must supply read-only VPS evidence.
Do not infer runtime paths from repository Nginx/Supervisor examples. For an
actually dedicated topology only, complete
`deploy/templates/production-runtime-manifest.json.example` using that evidence;
preserve the original example as DRAFT. Place the real manifest and evidence in
root-controlled paths with mode `0600`. The state directory is separately
provisioned, root-owned `0700`; all its ancestors and the release parent must be
root-controlled and not group/other writable. The tooling refuses to create or
repair Production infrastructure on its own.

Required evidence includes:

- Actual active release, its ciphertext/config-cache permissions and existing
  `packages.php`/`services.php` bootstrap manifests. Active code must use the
  verified shared-storage link.
- Every host, process, detached CLI, deployment launcher, timer, cron, remote
  writer and service with access to the application's execution credentials.
  Uncontrolled writers are a blocker. Local process scans cannot prove their
  absence remotely.
- For the legacy dedicated-services profile: actual Production-only FPM and Supervisor units, configuration files and hashes,
  additional writer units, worker group and production site/reference files.
  Dedicated-unit evidence is mandatory. Unit cgroups are checked for Staging
  references before fencing. Shared FPM/Supervisor units block this implementation;
  do not split or replace infrastructure automatically to satisfy the guard.
- All included FPM pools/Supervisor programs, restart sources and launch paths.
  A root-owned manifest boolean alone is not independent process evidence.
- Actual Staging path markers and proof that the inventoried stop/reload plan
  preserves it. Nginx reload is graceful; validate shared-daemon effects in the
  operator plan. Staging files, pools, databases and launchers are never targets.
- The existing scheduler flock pathname and mechanism, persistent cache/lock
  store, prefix, connections/tables, VA-discovery lock and all seven tasks below.
- The effective `TRUSTED_PROXIES` environment in FPM, worker and scheduler
  contexts. Historical evidence of its absence is not current verification.
- Complete approved private Production configuration, including live
  authorization held outside Git. List private PHP configuration paths with both
  their active digest and the approved package-placeholder digest. The tool copies
  only those approved active files over the exact reviewed placeholders.
- Required provider configuration paths, safe HTTP route expectations, public
  `/api/test` health URL and actual PHP/Composer binaries.

The legacy dedicated-services scheduler adapter is intentionally strict: one inventoried
`/etc/cron.d` file, one non-comment line with this existing structure:

```text
* * * * * www-data /usr/bin/flock -n <existing-lock> <inventoried-php> <active-release>/artisan schedule:run >> /dev/null 2>&1
```

No redirect, or `> /dev/null 2>&1`, is also accepted. The lock must already exist,
be a regular root-owned file with no other-user access, and have a root-controlled
parent (a root-owned sticky directory is accepted). It is never truncated or
silently replaced. An existing different flock wrapper or crontab format requires
explicit adapter review; this phase does not rewrite the mechanism or move it.

Every service-reference file has an exact expected digest and number of active
release occurrences. Only release-prefix substitutions are made. Unrelated TLS,
access controls, pool settings, flags, queue arguments and storage/log paths are
preserved. References through shared configuration files containing Staging paths
are rejected. Additional systemd writer references must be explicitly listed with
kind `writer`; no new unit is created.

Manifest evidence has an explicit UTC issue/expiry window, at most 24 hours.
Recovery does not require fresh inventory merely to remove abandoned plaintext.
Rollback may use its original immutable manifest after inventory expiry only
with a new, fresh approval explicitly attesting current inventory revalidation;
configuration/schema/process gates are still repeated.

## Gate 2: trusted package and isolated candidate

Obtain the package SHA-256 from an independently trusted review channel, not only
from a checksum inside the same downloaded archive. The operator is responsible
for authenticating that channel and reviewing the code/dependencies. A digest is
not a signature or proof that code is harmless.

Package a tar archive with relative top-level application paths and no wrapping
directory or `./` entries. Packages reject duplicate names, traversal, absolute
paths, links, devices/FIFOs, set-ID modes, `.env*` files, `.git`, `storage`,
`public/storage`, `node_modules` and prebuilt bootstrap caches. Exclude the root
`.env.example` too. Template files with other names are not deployed secrets.
Default limits are 100,000 members and 4 GiB expanded data. No `extractall()` or
archive shell command is used.

Candidate names are unique and created directly at their permanent absolute
paths. Existing destinations and existing preparation journals are refused. Do
not rename a prepared release: cache values may embed the absolute path.

Prefer a reviewed package containing the exact production `vendor` dependencies
from `composer.lock`, without development dependencies or prebuilt cache files.
Installed package names/versions must match the production lock set exactly.
The optional `--dependencies composer` branch runs only inside the candidate,
with `--no-dev --no-scripts --no-plugins`, a temporary Composer home and sanitized
environment. Custom Composer repositories are rejected. Its build identity must
have no ACL-effective write access to active code/files/directories. A typical
legacy deploy-owned active tree can therefore block this optional branch; use
approved packaged dependencies or obtain a separate ownership review. The tool
never changes active ownership to make the check pass.

Only the candidate code tree is secured and linked to shared storage. Source
files become root-controlled, runtime-readable files; private PHP configuration
is root-owned and group-readable only by the runtime group. `bootstrap/cache`
is candidate-local and runtime-owned `0700`. Ciphertext is `0600 root:root`;
final `config.php` is `0600 www-data:www-data`.

## Gate 3: environment preparation and configuration revision

For unchanged contents, preparation copies and verifies the exact existing
`.env.encrypted`. It does not re-encrypt and does not create any key.

The key is requested with hidden terminal input. Alternatively, `--key-fd N`
accepts an already-open private pipe owned by the invoking identity; the secret
itself must never be an argument. Do not enter credentials as shell assignments,
use process substitution containing literal secrets, export long-lived secret
variables, or record the terminal/session during secret entry or editing.

The helper uses Laravel's installed Encrypter and supports Laravel's opaque and
readable environment formats. It does not boot Artisan to decrypt. It accepts
the operator-approved cipher and existing key, without generating replacements.
Native `env:encrypt` is not invoked because it prints the key.

Before decryption, mount information must prove the selected temporary root is
tmpfs. Private directories are `0700`; plaintext is `0600`, accessible to the
cache-builder identity. A candidate-only `.env` symlink points there while
configuration is built. Dotenv is parsed as data, never sourced as shell code.
The deployment key is removed from the controller's references before the build;
it is not supplied to the cache-build subprocess.

All inherited application/cache/provider/database environment is discarded.
Candidate configuration, package, service, route and event cache paths are
explicitly pinned. Dotenv path overrides are rejected. Only candidate
`package:discover` and `config:cache` are invoked; no active Composer operation,
`config:clear`, cache flush or optimizer command is called by the controller.
Laravel's internal cache replacement is confined to the candidate.

For explicitly changed contents, prepare a new candidate using
`--revise-environment <approval-reference> --editor <absolute-reviewed-editor>`.
The operator must type `REVISE <release-id>`. The editor runs as the runtime user
inside protected tmpfs with a temporary home; choose an editor whose swap,
backup, history and plugin behavior has been reviewed. There is no default
editor. Encrypt with the same existing key and verify the persisted ciphertext
decrypts byte-for-byte to the approved input. Preserve the copied original as
candidate `.env.previous.encrypted`; the active artifact is untouched.

Configuration differences require exact `approved_config_changes` records:

```json
{"key":"mail","from_sha256":"<active-fingerprint>","to_sha256":"<candidate-fingerprint>","approval":"<review-reference>"}
```

Fingerprints come from the protected preparation journal. Output reports only
named PASS/FAIL checks. A failed review does not make a candidate deployable. Use
the original manifest for recovery, retain the rejected candidate as evidence,
and prepare a distinct release with a separately approved manifest/revision.
Approval cannot override application-key, database, queue/cache/storage, Nium,
wallet or other protected financial-policy equality checks.

The `.env` link and temporary plaintext are removed before validation. A fresh
process boots with cached configuration and without decrypted dotenv, deployment
keys or inherited provider credentials. Cleanup covers exceptions and handled
signals; journals support abandoned-state cleanup after uncatchable interruption.

## TRUSTED_PROXIES gate: no runtime source change

`bootstrap/app.php` still calls `env('TRUSTED_PROXIES')`. No application runtime
source was changed. The tool requires current evidence of the effective
service environment, compares the temporary dotenv proxy input with that source,
and compares active/candidate effective middleware fingerprints after a fresh
cached boot. Any difference blocks acceptance.

If that source cannot preserve required behavior, stop. A possible future,
separately approved change is to add a cached configuration entry for the proxy
list and replace the direct `env()` read with `config()` in the bootstrap
middleware callback. This is a proposal only, not implemented or authorized here.

## Gate 4: candidate validation

Validation checks PHP/platform requirements and Laravel 12, Production mode,
debug disabled, encryption identity, configured provider-field presence, queue
requirements, persistent cache/locks, private authorization, admission/pause
policies, shared storage and expected route matching. It compares internally
normalized configuration fingerprints with the active cache; repository defaults
are never treated as the approved baseline.

A bounded PostgreSQL read-only transaction performs `SELECT 1`, reads the
migration ledger and schema metadata (columns, constraints, triggers, indexes
and public function definitions), then rolls back. Five-second connection and
statement limits and a one-second lock timeout apply; the worker process also
has an outer timeout. No financial table rows are read or modified.

The approved scheduler commands are:

- `bank-rates:sync`
- `nium:reconcile-transfers`
- `nium:reconcile-customers`
- `nium:process-dynamic-payouts`
- `kyc:dispatch-notifications`
- `nium:discover-virtual-accounts --scheduled --apply`
- `nium:sync-wallet-data`

Compare command identities, expressions, timezone, overlap expiry, one-server
settings, environment restrictions, maintenance behavior, actual mutex names,
condition source fingerprints and the known configuration-derived effective
conditions. Do not invoke callbacks with `filtersPass()`; Laravel's overlap
callbacks can access locks. Unexpected tasks or any differences block acceptance.
No `schedule:run`, `schedule:clear-cache`, `cache:clear` or `optimize:clear` is run.
The VA-discovery persistent lock and financial execution implementations are
unchanged. Operator review is required before adapting an unexpected schedule.

## Gate 5: independent encrypted backups

Run the backup phase separately for kind `release` and kind `database`. Both
verified evidence records are mandatory before cutover. This phase never
reprocesses the 31 historical encrypted backups.

The release producer streams source, private configuration, ciphertext, plaintext
runtime cache and inventoried service-reference files into GPG AES-256. It does
not follow shared-storage symlinks or capture the shared data itself. Preserve
the separately approved shared-storage backup/restore process and retention
holds; a source backup is not a shared-data backup.

Database backup streams `pg_dump --format=tar` directly into encryption. Parsed
libpq connection data and its password are passed through private memory-backed
descriptors; neither passwords nor connection URLs are process arguments or
environment values. There is no persistent plaintext database dump. Password
characters requiring pgpass escaping are escaped; unsupported newline values
fail closed.

GPG passwords come from hidden input or a protected `--password-fd` pipe. GPG
uses a private tmpfs home, loopback descriptor input and `--no-symkey-cache`.
The per-operation agent is shut down during cleanup. No default password exists.

Producer errors and GPG exit status are checked independently. The original
stream's SHA-256 and byte count are calculated while it is encrypted. A separate
GPG process decrypts the complete ciphertext through EOF, verifies GPG integrity,
parses the archive without extracting secrets to disk, checks its expected
structure and compares the full original-content digest/count. PostgreSQL tar
output must contain `toc.dat`.

Ciphertext begins as an exclusive `0600` partial file. Finalization uses an atomic
no-replace hard link on the same filesystem, followed by partial-name removal and
directory synchronization. Existing destinations/evidence records are refused.
Original source/backups are never deleted. A crash after ciphertext finalization
but before the verified record leaves an unaccepted artifact; never infer success
from its filename or overwrite it. Retain it for operator verification and use a
new destination for a new attempt. Abandoned partials are identified in protected
backup journals and require operator review before removal.

Backup destinations must be outside all release directories and the shared-storage
parent; backups cannot create partials inside the active application tree.

Stream verification is not an actual database restore test. SEC04C must separately
establish isolated restore readiness before Production use. Automatic database
restoration is not implemented.

## Gate 6: separately authorized cutover

This gate describes the legacy dedicated-services implementation. The observed
Production topology is blocked before this sequence; see the blocker above.

Create a root-owned `0600` approval JSON after reviewing the prepared state and
both backup records. Bind it to the exact manifest and state-file digests, original
active release, operation and a UTC validity window no longer than one hour:

```json
{
  "operation":"cutover",
  "manifest_sha256":"<digest>",
  "state_sha256":"<digest>",
  "active_release":"<original-active-release>",
  "issued_at":"<UTC ISO8601>",
  "expires_at":"<UTC ISO8601>",
  "webhook_recovery_arranged":true,
  "database_schema_reviewed":true,
  "financial_authorization_current":true,
  "no_unresolved_inflight_execution":true,
  "runtime_inventory_revalidated":true
}
```

These are operator attestations tied to reviewed evidence, not automatically
discovered facts. Approval templates are not populated by the tooling. The
operator must separately type `CUTOVER <release-id>`.

Cutover revalidates identities, configuration, schema and backups; scans local
launch configurations for uninventoried release references; validates the exact
flock contract; and checks dedicated unit cgroups. It snapshots complete prior
and proposed service files in a protected reference directory and journals stages.

While holding the existing scheduler flock, replace only the inventoried
Production cron entry with a comment-only fence. Drain the configured Supervisor
worker group, then stop and runtime-mask dedicated Production writer units and
FPM. Do not stop PostgreSQL, host cron or unrelated services. Reject remaining
release process references, unclean stops, missing masks and unresolved work.
The operator must review drain/provider evidence and type `DRAIN VERIFIED`.
Do not assert certainty merely because a PID disappeared or a queue is empty.

With writers fenced, repeat candidate checks, replace approved release prefixes,
test Nginx and FPM configuration and parse Supervisor configuration without
starting it. Then start fresh FPM, gracefully reload Nginx, verify inventoried
reference identity and new process identity, and check the public HTTPS API with
a unique no-cache probe. Only then start approved workers/additional units and
require RUNNING status. Restore the Production cron entry to its candidate path
last, while still holding the flock.

Service-reference identity plus new runtimes and the reviewed serving topology
are the release-identity evidence available without changing application source.
HTTP 200 alone is not proof of the code revision or provider readiness.

On failure, the cron entry stays fenced and the tool attempts to mask/stop all
Production writers. It never automatically resumes an old release. A journal flag
identifies a failed service or scheduler fence requiring immediate operator
recovery. Root/process/remote-writer failures cannot be made safe by an assertion.

## Rollback and interruption recovery

The following runtime rollback sequence applies to dedicated services only.
Observed-topology rollback/activation are refused and cannot restore execution.

Rollback is a distinct approval with `operation: rollback`, a fresh state digest
and terminal confirmation `ROLLBACK <release-id>`. The release ID identifies the
candidate whose transition is being undone; use its original immutable manifest.
Partial cutover and rollback stages are explicitly resumable through this gate.

The previous release and its existing matching config cache must still match
their preparation identities. Current schema and protected authorization must
match the recorded compatible baseline. Changed financial configuration, schema,
source or lost evidence blocks rollback. Fence candidate writers first, review
drain results, restore saved references, validate configurations and start fresh
compatible runtimes. Re-enable the original cron entry last.

Never restore database dumps, roll back migrations, delete financial records,
clear financial locks, replay uncertain requests or restore stale authorization.
If compatibility is unknown, remain fenced and perform separately approved
operator-directed forward recovery.

Preparation cleanup uses the original manifest and `recover_preparation.sh`.
It requires `RECOVER <release-id>`, rejects processes still referencing the
candidate/temporary directory, removes only the journal-bound `.env` link and
temporary directory and marks the candidate rejected. It does not delete or
silently accept that candidate. Use a new release ID for another preparation.

SIGKILL, reboot and power failure are not catchable. Always inspect the persistent
phase journal before repeating an operation. A `cutover_planned` journal already
contains restoration snapshots even if no service has yet stopped. Never unmask
services or restore a fenced cron by guessing which references were changed.

## Release retirement

Retirement requires a new manifest identifying the then-current active release,
explicit target selection, verified release backup evidence and a fresh approval:

```json
{
  "operation":"retire",
  "release":"<selected-old-release>",
  "manifest_sha256":"<current-manifest-digest>",
  "backup_evidence_sha256":"<verified-record-digest>",
  "retention_holds_released":true,
  "issued_at":"<UTC ISO8601>",
  "expires_at":"<UTC ISO8601>"
}
```

Type `RETIRE <release-id>`. The target must be a direct child of the release
parent, differ from the active release/shared-storage ancestors, have no service
or process references and have a verified backup matching its current identity.
All mountpoints, including bind mounts from mountinfo, are rejected. Only approved
storage symlinks are allowed. The deletion holds the scheduler flock, journals an
atomic tombstone rename and uses fd-safe `rmtree` without following those links.
An interrupted tombstone remains recorded for operator recovery, never silently
reclassified as an eligible release. Previous releases are never retired as part
of cutover.

## Operator command forms — not authorization to execute

Use these only in a later explicitly authorized operational phase, from the
separately installed reviewed tooling directory. All paths/release names are
examples and must be replaced with reviewed values. Passwords/keys are entered
only at hidden prompts.

```bash
sudo bash deploy/scripts/prepare_release.sh --manifest /root/runtime.json --release-id reviewed-release --package /root/reviewed.tar --sha256 TRUSTED_64_HEX_DIGEST
sudo bash deploy/scripts/backup_release.sh --manifest /root/runtime.json --release-id reviewed-release --kind release --output /root/backups/UNIQUE-release.tar.gpg
sudo bash deploy/scripts/backup_release.sh --manifest /root/runtime.json --release-id reviewed-release --kind database --output /root/backups/UNIQUE-database.tar.gpg
sudo bash deploy/scripts/cutover_release.sh --manifest /root/runtime.json --release-id reviewed-release --approval /root/cutover-approval.json
```

Changed configuration is a separate preparation choice, not an automatic update:

```bash
sudo bash deploy/scripts/prepare_release.sh --manifest /root/revision-runtime.json --release-id separately-reviewed-revision --package /root/reviewed.tar --sha256 TRUSTED_64_HEX_DIGEST --revise-environment REVIEW_REFERENCE --editor /usr/bin/REVIEWED_REAL_EDITOR
```

Recovery/rollback/retirement remain separate operations:

```bash
sudo bash deploy/scripts/recover_preparation.sh --manifest /root/original-runtime.json --release-id rejected-release
sudo bash deploy/scripts/rollback_release.sh --manifest /root/original-runtime.json --release-id reviewed-release --approval /root/rollback-approval.json
sudo bash deploy/scripts/retire_release.sh --manifest /root/current-runtime.json --release-id explicitly-selected-old-release --approval /root/retirement-approval.json --backup-evidence /root/backups/OLD-release.tar.gpg.verified.json
```

## Current disposable confinement test commands

No tests or syntax checks were executed during SEC04D.3B or SEC05B. The operator alone may
run these local disposable suites. Each workspace must be new. On a host with
the required Mount Namespace primitives:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec05b-20261222-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

On a host with Landlock ABI 3+:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec05b-20261222-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

The operator-supplied Linux 5.15 VPS evidence reports Landlock unavailable; do
not treat a Landlock failure there as a successful test or silently switch it.
These commands do not authorize a VPS connection or execution in Production.
Run on a separately authorized disposable host with matching primitives.

Both suites retain all 31 original methods and the three backend
orchestration/policy methods, and add 28 adapter planning/refusal methods.
Mount Namespace selection also retains 20 real kernel methods and two
parent-policy checks. SEC05B adds **54** methods: 49 synthetic workflow methods
and five native credential-descriptor methods. Expected totals are **138** for
Mount Namespace and **116** for Landlock. Landlock selection
reports Mount Namespace tests as `not_requested`, not PASS. These are expected
counts pending operator execution; prior 56/34 PASS results predate these changes. Real
kernel tests fail if unsupported. Any skipped test makes the harness exit
nonzero. Mocked orchestration and parent preflight do not prove kernel safety.

The workspace must be a new direct `/tmp/sec04c-*` directory; the harness creates
and removes it. Use another unique suffix if it already exists. Preparation
packages and journals use separate random `0700` directories named
`sec04c-preparation-*` under `--trusted-fixture-parent` (default `/run`), removed
by registered per-test cleanup even on assertion failures. That existing parent
and every ancestor must be canonical, root-owned and not group/other writable.
The harness verifies this with the production guard; it never changes parent
permissions or falls back to `/tmp`. A private leaf beneath sticky `/tmp` cannot
meet this contract. Only these test-created directories are removed; the parent
and unrelated entries are preserved. Decrypted synthetic dotenv stays under the
separately verified `--ram-root`; it never uses the trusted fixture parent as a
plaintext fallback. Adapter filesystem fixtures use separate `sec04c-adapter-*`
directories under the trusted parent and never run service commands. They check
content plans, identity, strict trust and refusal before mutation, not an installed
persistent fence, completed financial drain or operational shared-daemon recovery.
SEC05 fixtures use separate random `sec05-operator-*` directories beneath the
trusted parent, which must also be tmpfs for these fixtures. Their synthetic
dotenv/spec and native descriptor checks contain only synthetic values. They
mock PHP/identity transitions, ACL-check execution, crontab export, tool hashes,
process inventories, GPG orchestration and native DB production. Their ownership
model does not prove real PHP traversal or kernel/DB compatibility. Real backup
password/truncation checks and kernel tests remain in the earlier suites.
Real boundary fixtures use separate `sec04c-kernel-*`
directories under the same trusted parent. Their ancestors are root-controlled;
sentinels deliberately belong to the unprivileged test identity so ordinary
file permissions cannot substitute for the confinement assertion. Adversarial
nested/bind fixture mounts are made only in separate private root children.

The harness requires root for ownership tests and verified tmpfs. It reads deployment source and Composer
autoload code, never real `.env` or cached application configuration. PHP helpers
and GPG receive synthetic secrets only. Service transitions use mocks; there is
no database connection, HTTP request, application CLI invocation, financial
operation or service-manager execution. PHP/shell syntax checks parse source
without executing application/bootstrap scripts. Named failures and allowlisted
`DIAG` JSON metadata are printed: test name, preparation stage, exception class,
fixed error identifier, assertion identifier, repository-relative source/line,
and subprocess exit code when available (`null` otherwise). Unrecognized classes
or identifiers receive fixed generic labels. Stage observation still calls the
real journal writer. Raw failure buffers, exception text, subprocess output and
canary values remain suppressed. The leakage detector also scans diagnostic
metadata and suppresses diagnostic output when it detects the canary.
See [the SEC04C.1 diagnosis](audits/SEC04C.1-preparation-guards-failure-diagnosis.md)
and [the SEC04D.2B confinement report](audits/SEC04D.2B-mount-namespace-confinement.md).

Passing this disposable suite does not prove the real manifest, flock adapter,
service parser/version, live read-only DB permissions, webhook recovery, isolated
restore, old-writer fencing or Production rollback compatibility. Those require
separate approved evidence/rehearsal; do not use existing Staging for it.

## Obsolete command protection and security limits

Initial bootstrap now refuses encrypted installation roots/ancestors and the
populated shared-storage parent, and no longer deletes a nonempty clone target.
It remains an initial-install tool; it is not a release deployment command.
Legacy runbooks are marked accordingly.

Never run Composer against the active release. Its autoload hook can remove the
config cache. Never run `config:clear`, `optimize:clear`, `cache:clear`, a blanket
optimizer or a recursive permission rewrite against active Production without
an approved valid-configuration recovery procedure. Never generate a new
`APP_KEY` or environment key for a release.

Runtime config cache is plaintext secret material. Root, the runtime identity
and executable trusted application code can access runtime secrets. Shared
runtime UIDs are not secret-isolation boundaries. The package digest and these
guards do not sandbox malicious application code or compromised dependencies;
candidate boot code still requires review. The selected backend permits dependency
preparation writes only inside candidate/temporary Composer directories, config
build writes only inside candidate cache, and no filesystem writes for fresh
validation or connection projection. Read access and network/DB access are not
sandboxed by this write boundary. Active fingerprints add change detection;
they do not undo writes by external processes or privileged operators.

Tmpfs and memory descriptors do not protect against root, memory inspection,
swap, snapshots, hibernation or dumps without independent host controls. Removing
plaintext does not guarantee forensic erasure or immediate language-runtime
memory zeroization. Logs/references and backup evidence remain access-controlled.
Do not publish config fingerprints or private runtime evidence unnecessarily.
Backup digest verification does not replace restore drills, key recovery,
financial compatibility review, retention controls or external provider evidence.
