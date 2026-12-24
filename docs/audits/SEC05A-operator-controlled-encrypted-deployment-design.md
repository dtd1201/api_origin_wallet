# SEC05A — Operator-controlled encrypted deployment design

Date: 2026-12-22. Status: **SEC05A_DESIGN_READY_FOR_REVIEW**.

Option B is the selected architecture: automate encrypted candidate preparation,
validation and independently verified backups; stop before runtime transition.
Cutover remains a separate operator decision and procedure. SEC04D.3B remains
**BLOCKED** for operational transitions. This report does not resolve its
automation blockers, implement the proposed separation, authorize operations or
declare Production ready. Only this report was created during SEC05A.

The operator reports Production has no plaintext `.env`, has root-only
`.env.encrypted`, uses cached Laravel configuration and retains its existing
APP_KEY and environment-encryption key. Its services are operating. Active is
`/var/www/origin_wallet_releases/va02-discovery-20261221`; shared storage is
`/var/www/origin_wallet/storage`. These are supplied facts, not live observations
made in this audit. Staging remains outside scope.

The verified local baseline predates SEC04D.3B: Mount Namespace 56/56, Landlock
34/34 and leakage detection PASS for both. The later 28 methods remain unexecuted;
current expected totals are 84/62, not new PASS results. Actual VPS-kernel and
application compatibility, restore rehearsal and reboot behavior are unverified.

## 1. Current architecture and dependency map

All six phase wrappers in `deploy/scripts/` execute the same isolated Python
controller with a fixed phase (`prepare_release.sh:7`, `backup_release.sh:7`,
`recover_preparation.sh:7`, `cutover_release.sh:7`, `rollback_release.sh:7`,
`retire_release.sh:7`). Shell tracing is disabled, umask restricted and core
dumps disabled. The wrappers do not provide independent operation authority.

```mermaid
flowchart TD
    W[Six existing phase wrappers] --> C[controller.main]
    C --> M[One full runtime Manifest]
    M --> G[Observed topology refusal]
    C --> P[prepare / recover]
    C --> B[backup]
    C --> T[cutover / rollback / retire]
    P --> R[Runtime reference and Scheduler checks]
    B --> P
    B --> R
    P --> H[PHP helpers and filesystem confinement]
    B --> E[GPG stream / pg_dump / verification]
```

The refusal occurs before dispatch; the branches below it describe source
dependencies, not paths currently available to the observed Production topology.

`safety.py` supplies process hardening, canonical/root-controlled paths, package
validation, environment sanitization, descriptors, tmpfs, journals and Runner.
Runner selects Landlock or Mount Namespace explicitly. `mount_namespace.py`
implements child-only confinement and privilege removal. PHP helpers implement
Laravel environment interoperability, cache construction, fresh validation and
private database-connection projection. `backups.py` supplies streaming producers,
GPG encryption/decryption, archive verification and publication. `runtime.py`
owns operational transitions; `production_adapters.py` contains the observed
topology's read-only plans and mutation refusals.

Inspected documentation includes the current runbook and the SEC04B, SEC04C.1,
SEC04D.2B, SEC04D.3B and trusted-path reports. Historical reports describe their
own source revisions; the current source locations below control this design.

## 2. Exact source-level coupling and reuse constraints

Python/PHP source references in the following tables are under `deploy/lib/`
unless an explicit different directory is given.

| Current source location | Coupling or constraint | Consequence for Option B |
| --- | --- | --- |
| `controller.py:349`, `:354`, `:357` | Every phase constructs the same Manifest, checks phase-specific freshness and takes its deployment lock before dispatch. | A new shell name pointing at the same main would remain blocked and would retain transition dispatch. |
| `manifest.py:43`, `:46`, `:48` | One schema, Production scope and backend precede `transition_guard`. Observed topology is refused immediately. | New preparation/backup authority needs distinct schemas/loaders; do not relax this constructor. |
| `manifest.py:49`, `:51`, `:52`, `:62` | Fixed release/storage architecture; root-controlled release root, active directory, state and all ancestors. | Removing service assumptions cannot remove these independent trust prerequisites. |
| `manifest.py:71`, `:84`, `:99`, `:118`, `:122` | Dedicated FPM/Supervisor, all reference kinds, Scheduler file/flock, health URL and all-writer transition inventory are mandatory for every phase. | Preparation needs application compatibility input, not permission to manipulate services or proof of financial drain. Backup needs its own sources/target evidence. |
| `controller.py:154`, `:160` | `prepare` imports and invokes `reference_contents`, `verify_scheduler_flock` and `scan_launch_references` before creating its journal. | Calling existing prepare with a new object is insufficient. A separate orchestration path must omit transition preconditions without changing the legacy path. |
| `controller.py:166`, `:272` | Preparation journal binds manifest, active release, candidate, package, backend and stage. `load_state` expects that format and location. | Preserve equivalent bindings in a new versioned namespace; do not edit old records to make them load. |
| `controller.py:203`, `:237`, `:248` | Private tmpfs plaintext, candidate `.env` link and finally cleanup. | Reuse the lifecycle contract; make the new journal own these exact temporary resources. |
| `controller.py:209`, `encrypted_environment.php:74` | Decryption loads active vendor autoload as the controller's root child, with no `write_roots` argument. | This is trusted-code execution, not a confined arbitrary-code primitive. Active vendor/autoload trust and side-effect review are prerequisites. Do not claim every preparation subprocess is already sandboxed. |
| `controller.py:218` | Configuration revision launches an editor directly through subprocess, outside Runner confinement. | HOME/cwd in tmpfs do not prevent editor backups elsewhere, plugins or network output. Do not reuse that interface unchanged for SEC05. |
| `controller.py:243`, `build_config.php:24` | Candidate cache build pins all five cache variables, rejects dotenv path overrides and permits writes only to candidate cache. | Preserve these gates and exact allowed write scope. |
| `controller.py:66`, `:74`, `validate_release.php:99`, `:107`, `:186` | Fresh validation boots application/providers, reflects routes/Scheduler and performs bounded read-only PostgreSQL schema validation. Current snapshot passes runtime proxy environment, but does not explicitly pass all five per-release cache pins. | Reuse with explicit per-release pins and reviewed boot/DB authority; do not describe it as inert file inspection or financial quiescence. |
| `controller.py:80`, `validate_release.php:120` | Exact approved config differences and protected encryption/financial/DB/queue/cache/storage equality. | Keep comparisons, including APP_KEY equality; a revision approval cannot override protected mismatches. |
| `controller.py:297`, `:310` | Recovery uses the old bound manifest/journal and imports a read-only process scanner from runtime. | New cleanup must use new resource-bound state; it must neither call legacy recovery with forged state nor acquire transition authority. |
| `backups.py:232`, `:235`, `:237` | Backup requires prepared/backup_verified candidate state, revalidates both applications/DB and repeats runtime reference/flock checks. | Current orchestration cannot create the requested pre-preparation backups independently. |
| `backups.py:155`, `:173` | Source archive includes active release plus `m.references`; it preserves storage links without following data. | Use an explicit backup source inventory, not service-transition reference plans. Root cron is not an ordinary spool-file reference. |
| `backups.py:178`, `database_connection.php:9` | DB producer loads active PHP/cache to project credentials into a named memfd; PHP checks `/proc/self/fd/1`. | Active-code execution couples backup to active-source trust and PHP/backend compatibility. Masked procfs prevents reuse unchanged under Mount Namespace. |
| `mount_namespace.py:284`, `:297`, `:319` | Procfs/sysfs and dangerous aliases are masked with empty private mounts. | The `/proc/self/fd/1` projection check cannot work in that view. This is a source-level conflict, not a reproduced operator failure; do not unmask procfs or retry unconfined. |
| `backups.py:192`, `:200`, `:229`, `:270` | DB credential memfds are returned only after construction; outer cleanup closes them after a successful return. | Exceptions during construction after the first allocation can miss outer cleanup. The new producer needs immediate exception-safe ownership of each descriptor. |
| `backups.py:250`, `:285`, `:295` | Backup records bind candidate and runtime Manifest and advance preparation state. Transition checks require both kinds tied to that candidate. | New backup records must be independent; preparation state must not become a backup-to-cutover authority bridge. |
| `runtime.py:125`, `:166`, `:225`, `:266`, `:329`; `production_adapters.py:47`, `:75`, `:194` | Guarded transitions, disabled crontab installer and disabled shared-Supervisor mutation. | Keep unchanged. None is needed by the new preparation/backup execution path. |

These findings are confirmed from source. They do not establish actual host
permissions, application boot side effects, database grants or successful helper
execution. Existing mocks cannot supply that missing evidence.

## 3. Minimal separation of operation authority

Add one operation-specific manifest module and one small operator-workflow CLI,
with no cutover, rollback, retirement or service-management dispatch. Reuse
reviewed leaf functions and the existing encryption/verification implementation;
do not build a second automated transition controller.

```mermaid
flowchart LR
    PM[Preparation manifest] --> P[prepare / validate / recover]
    P --> PE[Preparation evidence only]
    BM[Backup manifest] --> B[Create and independently verify backups]
    B --> BE[Backup evidence only]
    PE --> O[Separate operator review and authorization]
    BE --> O
    O --> M[Operator performs reviewed transition]
    X[Existing SEC04 runtime controller] --> G[Observed topology remains BLOCKED]
```

The arrows into operator review transfer evidence, not permission or an automatic
execution trigger. Manual transitions are not implemented by the new CLI.

| Authority | Permitted effects | Excluded effects |
| --- | --- | --- |
| Preparation | Read approved sources; create one unique candidate; candidate-only dependency/cache writes; tmpfs secret handling; private state/evidence; guarded cleanup. | Active writes, service/crontab/reference changes, financial task execution, queue changes, transition approval. |
| Candidate validation | Fresh non-writing filesystem validation; explicitly authorized bounded DB connectivity/catalog/migration-ledger reads; private evidence. | HTTP dispatch, scheduled command/filter execution, financial row processing, migration/repair, financial drain claims. |
| Backup | Read approved source files or explicitly approved Production DB; stream through GPG; publish verified ciphertext/evidence outside application paths. | Candidate prerequisite, application boot for DB credential discovery, service changes, DB restore, transition approval. |
| Operator transition | Separately reviewed current evidence and an exact, separately authorized manual plan. | Automatic invocation from preparation/backup; bypassing financial, trust or recovery prerequisites. |

These are application-level authority boundaries, not a sandbox against root.
The operator/controller remains privileged for narrowly defined file operations.
Reviewed code, immutable inputs and child confinement remain essential. No
protection against a compromised VPS root account is claimed.

The new loader records the actual `root_crontab_shared_supervisor` topology as
context and never substitutes `dedicated_services`. It does not construct a
legacy Manifest or call its transition functions. Conversely, existing loaders
must reject the new schema identifiers; passing new evidence to the old CLI must
fail. Legacy Manifest/transition refusal guards remain intact. This is a new
operation authority with fewer effects, not an exemption flag on a runtime
manifest. Unknown fields granting services, transitions or arbitrary commands
are rejected, not ignored.

## 4. KEEP / ADAPT / DEFER / BLOCKED inventory

Classification is at function/boundary level where one file has mixed duties.
KEEP means reusable subject to its documented inputs and host prerequisites,
not already approved for execution on Production.

| Component | Class | Decision |
| --- | --- | --- |
| `safety.py` canonical/trusted paths, package extraction, regular-file I/O, atomic JSON, hardening, protected key/password input and secret pipes | KEEP | Preserve full-ancestor checks, no-follow/exclusive creation and sanitized errors. New callers must validate complete resource inventories. |
| `safety.py` Runner and Landlock; `mount_namespace.py` | KEEP | Preserve both backends, exact writable roots, privilege drop and no fallback. Do not modify the boundary to accommodate PHP/libpq/procfs assumptions. |
| `controller.py` cache paths, permissions, active baseline, dependency checks, candidate freezing, approved private copies, comparisons | KEEP | Reuse leaf functions after new plan validation. They do not independently validate a complete authority document. |
| `controller.py` snapshot invocation | ADAPT | Pin all cache paths to the exact release being validated as well as sanitized runtime proxy input. Preserve fresh read-only filesystem execution. |
| Existing `controller.prepare`, `recover`, `load_state`, `main` | ADAPT for new workflow; preserve legacy | New orchestration/state contracts replace their role for SEC05. Leave old APIs, journals, checks and transition dispatch available only as historical guarded SEC04 paths. Do not call these functions with a fake Manifest. |
| `manifest.py` full-runtime schema and approval validator | DEFER | Leave unchanged; it is not the preparation/backup schema. Operational observed-topology refusal remains. |
| `encrypted_environment.php` | KEEP with trust prerequisite | Preserve Laravel formats, existing key/cipher, private tmpfs checks and non-key-emitting encryption. Its active vendor autoload must be independently trusted/reviewed before root execution. |
| `build_config.php` | KEEP | Candidate-only config/discovery, suppressed output and path/proxy checks; parent validates exact link/target and confinement. |
| `validate_release.php` | KEEP with compatibility prerequisite | Retain config/protected-policy, route/Scheduler reflection and bounded DB checks. Booted code must be reviewed for side effects; catalog checks are not a general network/DB sandbox. |
| Legacy unconfined environment editor interface | ADAPT | Do not invoke it in SEC05. Accept an explicitly approved revised dotenv stream through a protected bounded input descriptor; no implicit editor or shell evaluation. |
| `backups.py` GPG stream encryption, complete independent decrypt/structure/hash verification | KEEP | Preserve producer failure handling, integrity checking, password protection and no plaintext archive. |
| `backups.py` source/DB producers, publication orchestration and evidence | ADAPT | Independent BackupPlan, exact source/DB inventory and standalone record; immediate FD cleanup, collision-safe publication and crash handling. Preserve old wrapper/record semantics. |
| `database_connection.php` and legacy config-projection branch | DEFER for SEC05 | Keep source/tests; new DB backup uses an approved independent connection profile and protected credential input. No active PHP boot, procfs exception or unrestricted retry. |
| `runtime.py` service lifecycle, rollback, retirement; operational `production_adapters.py` refusals | DEFER | No new automation, removal or enablement. Existing partial-failure tests retained. |
| `production_adapters.py` content/hash inspections | KEEP as optional read-only review support | No installation, lock replacement/acquisition or configuration writes. Preparation does not depend on these service-format checks. |
| Six SEC04 shell wrappers, old templates/reports | KEEP as historical guarded interfaces | Do not repoint them to new schemas or relabel records. Mark applicable scope clearly in later documentation. |
| `bootstrap_vps.sh`, repository Nginx/Supervisor examples | DEFER | Initial installation/examples are not encrypted release deployment or evidence of actual topology. Do not execute or use to repair prerequisites. |
| All existing test modules | KEEP | Preserve every existing method/assertion and leakage detection; add separate SEC05 tests later. |
| Active/source trust, builder isolation, host confinement/application compatibility, restore/reboot evidence, financial drain and safe manual transitions | BLOCKED | Supplied evidence is insufficient; requirements detailed below remain mandatory. |

## 5. Proposed entrypoints and exact responsibilities

These names are proposals for SEC05B, not files created or commands to execute
in this phase. All four wrappers use the existing tracing/umask/core/isolated
Python pattern and a fixed phase in the new CLI. No arbitrary executable hook,
post-prepare command, automatic activation or "continue to deploy" flag exists.

| Proposed entrypoint | Responsibility and stopping point |
| --- | --- |
| `deploy/scripts/prepare_candidate.sh` | Load preparation authority; validate package/path/source trust; create a unique candidate at its final absolute release path; reuse ciphertext or process an exact approved revision; build candidate cache; remove temporary plaintext/links/descriptors; write `built_unvalidated`. Stops without making a compatibility or activation claim. |
| `deploy/scripts/validate_candidate.sh` | Load the same immutable preparation manifest and bound built state; check unchanged sources/candidate/backend, fresh cached boot and exact compatibility; perform only separately authorized bounded DB validation; write immutable `prepared_only` evidence if every gate passes. No key input or dotenv needed. |
| `deploy/scripts/backup_snapshot.sh` | Load independent backup authority; select exactly `release` or `database`; create and independently decrypt/verify a new encrypted backup; atomically publish it and a standalone evidence record. May verify an existing artifact against its bound original-content record through an explicit read-only verification mode. Never loads preparation state. |
| `deploy/scripts/recover_candidate_preparation.sh` | Load original SEC05 preparation manifest/resource journal; confirm operator intent; reject live users/ambiguous resource identity; remove only the exact bound tmpfs directory and candidate dotenv link; mark candidate rejected. No service operation, broad deletion or acceptance. |

Separate build/validation entrypoints make the potentially live read-only DB
step explicit and allow plaintext cleanup to precede all fresh validation. A
built candidate is never "prepared" just because cache creation succeeded.
Validation failure rejects it; it is not automatically repaired or retried with
relaxed policies. New attempts use a new candidate/approval binding.

The fixed CLI phases are `prepare`, `validate`, `backup` and `recover`. Unknown
phases/flags fail with fixed diagnostics without echoing their values. All
parent/controller writes are limited to approved candidate, private state,
verified tmpfs and backup destinations. Shell wrappers alone do not enforce
this; typed plan validation and operation-specific code paths must enforce it.

## 6. Proposed manifests, records and integrity boundaries

Use two new, mutually exclusive schema identifiers rather than a legacy
runtime-manifest boolean. Both documents are private root-owned `0600`, beneath
fully root-controlled ancestors, have a bounded approval validity window, reject
duplicate/unknown keys and bind review evidence by digest. Templates stay DRAFT.
No key, password, raw config, dotenv data or connection URL belongs in them.

| Document | Required content | Explicitly not authority for |
| --- | --- | --- |
| `sec05.preparation.v1`, authority `preparation_only` | Production scope; actual topology; unique release ID and final candidate path under the existing release root; active/storage paths and trusted source identity; package digest and review record; tools/helper identity; runtime/build IDs; explicit backend/tmpfs/state paths and coordination lock; ciphertext/cipher identity; proxy input; required config, safe route and seven-command compatibility inventory; exact private-config copy approval; revision policy; authorized bounded DB-validation scope/evidence. | Crontab/flock installation, service unit/group operations, configuration-reference replacement, drain attestation or cutover. |
| `sec05.backup.v1`, authority `backup_only` | Production scope and actual topology as context; unique backup operation ID; kind; fixed native-streaming execution profile; tools and approved source inventory or DB target/profile; password input method by descriptor/TTY, never its value; tmpfs/private journal/output paths; source/target evidence and validity; expected verification policy; coordination lock. No candidate field is required. | Preparation, validation of a candidate, source changes, DB restore or runtime transition. |
| `sec05.configuration_revision.v1` approval | Exact preparation-manifest/package binding, old ciphertext digest, privately bound revised-input digest, exact allowed effective configuration differences and reviewer/time window. | APP_KEY/previous-key/cipher or protected financial/DB/queue/cache/storage policy changes, generic environment replacement or transition. |
| `sec05.preparation_state.v1` journal | Operation/manifest/package/backend/source binding, candidate device/inode/path, phase, exact owned tmpfs/link resources and creator process identity, timestamps and fixed failure IDs. | A different operation, another candidate, legacy recovery or automatic activation. |
| `sec05.preparation_evidence.v1` | `prepared_only`; all bindings, candidate/ciphertext/cache identities and modes, compatibility result/fingerprint set, cleanup result and validation scope/time. Explicit `runtime_transition_authorized=false` and `financial_drain_verified=false`. | Financial drain, current operational safety, service identity after cutover, restore rehearsal or financial readiness. |
| `sec05.backup_evidence.v1` | Kind, operation and backup-manifest digest; exact source/DB-profile identity and approved target binding; start/end time; original stream digest/bytes; verified structure/EOF result; published ciphertext digest/path; fixed tool/format identity; verification time and stage. | A candidate merely sharing a name, cross-snapshot consistency, successful restore or cutover. |

Private configuration fingerprints, schema fingerprints and revised-input
digests remain root-only evidence, not public logs. Digests bind bytes; they do
not authenticate their provenance without the reviewed operator channel, and
they do not make low-entropy secret-derived data suitable for publication.

Use a new private SEC05 state namespace, for example under separately provisioned
`/var/lib/origin-wallet-operator/`, with distinct preparation/backup subdirectories.
An existing root-controlled coordination lock shared with cooperative deployment
operations must serialize preparation/backup/manual changes. Its exact path and
metadata require operator evidence; do not assume it exists or create infrastructure
as a side effect. It is an operation lock, not the Scheduler execution flock or a
financial fence. Manual procedures must participate in the same coordination.
The lock is advisory: unknown competing writers or manual promotion during a
candidate operation remain blockers. Before any candidate mutation or cleanup,
reconfirm that the exact target remains inactive under the reviewed current
reference inventory and coordination protocol. A stale manifest's active path
alone cannot prove that a formerly inactive candidate has not since been promoted.

Journal transitions are atomically written/synchronized; completed evidence is
published exclusively and never silently overwritten. Revalidation creates a new
bound record or a new approved operation, not a rewritten previous approval.
Changing package, backend, manifest, source identity or revision input invalidates
acceptance. Preserve existing SEC04 manifests/journals and tooling for their
reviewed recovery; no migration/relabeling or cross-version loader fallback.

New backup records are intentionally not accepted by `backups.backup_evidence`
for old automatic cutover. Operator review joins records only after matching
source identity, Production DB target, freshness and compatibility. Backup can
therefore precede candidate creation without implicitly approving an unknown
future candidate. Reusing old evidence requires full binding verification, never
just a filename or `verified` label.

## 7. Encrypted environment lifecycle

1. Verify root-controlled tooling/package/state and all required active/candidate
   paths before reading active cache/ciphertext or executing autoload code. Verify
   source/package identity and reject existing candidate/journal collisions.
2. Prefer reviewed packaged production dependencies matching `composer.lock`.
   Optional candidate-only Composer, if retained, keeps scripts/plugins disabled,
   a distinct nonroot build identity, verified builder isolation and candidate/
   private Composer-home write roots. Never run Composer in active.
3. Freeze only the newly owned candidate; copy only exactly approved private
   configuration over reviewed placeholders. Preserve only the existing approved
   storage links. Do not recursively chmod/chown active, shared storage or parents.
4. Copy `.env.encrypted` unchanged with exclusive/no-follow I/O and enforce
   `0600 root:root`; compare bytes/digest with the trusted source. Ordinary source
   releases never call environment encryption. Do not generate any key.
5. Accept the existing Laravel environment key through hidden TTY entry or an
   already-open validated protected pipe. Only descriptor numbers and paths are
   arguments. No key value in argv, exported environment, history, logs or evidence.
6. Create/journal a unique private directory only under explicitly selected,
   verified tmpfs; Production default proposed is `/run`. The PHP helper checks
   tmpfs/private output independently. Decrypt as dotenv data, never source it as
   shell code. The trusted active vendor/autoload prerequisite still applies.
7. A revision is a separate exact approval. Do not launch the old unconfined
   editor. A revised dotenv input arrives through a validated protected bounded
   stream, is materialized only in the operation's verified tmpfs and is bound
   privately to approval. The external editing/input procedure must itself be
   separately reviewed for tmpfs-only backups/history and no recording; the tool
   cannot certify an arbitrary editor. Reject missing approval, malformed data or
   any APP_KEY/protected-policy change. Re-encrypt only this approved revision
   using the existing environment key/cipher and verified round-trip persistence;
   retain previous ciphertext. No ordinary-release re-encryption requirement.
8. Create only the journal-bound candidate dotenv link to that exact private
   plaintext. Parent checks link/target identity; helper checks candidate/cache
   paths. Run package discovery/config-cache construction as www-data under the
   selected verified boundary, writable only at candidate `bootstrap/cache`.
   Pin config/services/packages/routes/events cache paths; reject dotenv cache,
   base-path or storage-path overrides and inherited cache contamination.
9. Enforce runtime cache `0600 www-data:www-data` with one regular link and
   expected identity. Remove temporary dotenv link/plaintext, close secret-bearing
   descriptors and remove the private tmpfs directory on success or handled
   failure/interruption, before writing built state or validating cached boot.
   Cleanup errors prevent success; no persistent plaintext fallback exists.
10. Freshly validate active/candidate with no dotenv/key, all per-release cache
    pins and read-only filesystem roots. Retain exact APP_KEY/protected policy,
    proxy, Scheduler/lock, routes, dependency/runtime, schema and configuration
    comparisons. Do not execute scheduled commands, filters, financial jobs or
    HTTP handlers. Produce `prepared_only` evidence only after all checks pass.
11. Stop. The candidate's path, evidence record or existence never changes active
    service references. Do not rename/copy a built candidate to a different runtime
    path: cached values may contain absolute paths; that requires a new build and
    validation binding at the final path.

Root receives plaintext in memory and approved helpers access runtime secrets.
The cached configuration is itself plaintext secret material with restricted
runtime access; "tmpfs-only plaintext" refers to decrypted environment/temporary
archives, not a claim that runtime cache contains no secrets. Both filesystem
backends constrain writes, not secret reads or TCP/IP. Mount Namespace permits
TCP/IP but rejects Unix sockets and masks procfs; Landlock has its own limits.
Neither proves that boot code cannot contact a provider or mutate a DB.

Application/vendor/provider boot must therefore be reviewed for absence of
financial side effects before any such execution, with explicitly approved
bounded read-only DB validation and appropriate existing DB permissions. The
helper's `BEGIN READ ONLY` covers its catalog transaction, not arbitrary provider
bootstrap beforehand. If that prerequisite is not demonstrated, validation is
blocked and built evidence must remain non-ready; do not drop schema checks or
call a read-only filesystem boundary financial isolation. No new network/kernel
policy, financial code change or DB role provisioning is proposed in SEC05B.

SIGKILL/power loss cannot run finally blocks. Before an operation, check for
incomplete journals. Recovery must verify original bindings, candidate/temporary
directory identities, exact link target, canonical trusted parents, tmpfs and no
mount/symlink traversal, plus complete live-process/resource ownership checks.
The read-only scanner at `runtime.py:25` is useful evidence, not proof that all
possible users have vanished; ambiguous ownership or incomplete scans refuse.
Do not kill uncertain processes, delete by prefix alone or accept a recovered
candidate. Cleanup cannot acquire service authority. Memory deletion/tmpfs does
not promise zeroization or protection from root, swap, dumps or host snapshots.

## 8. Independent encrypted backup and restore boundaries

**Backup can be independent of candidate preparation and transition authority,
but the existing `backup()` orchestration cannot be reused unchanged.** Use the
existing stream encryption/verification/publication contract with a new validated
BackupPlan and standalone journal. Do not call legacy `load_state`, candidate
revalidation, Scheduler-format checks or full-runtime Manifest construction.

For a release backup, inventory the exact trusted active source and separately
approved Production reference files. Include ciphertext, private configuration
and runtime cache inside encryption; follow neither shared-storage symlink into
its data nor arbitrary symlinks/includes. Source digests/metadata are checked
before and after with no file mutation; known concurrent changes prevent a
stable-source claim. Those checks do not make an arbitrary mutable tree an atomic
snapshot. Required source stability must be established independently.

Reference backups are read-only snapshots, not reference-change plans. Never
read root crontab by direct spool access. If an approved snapshot needs Scheduler
evidence, use supported private read-only crontab export, record its full digest
and the exact selected Production entry; discard unrelated job contents from
the new record/archive. Do not treat that selected snapshot as a full root-tab
backup or an installer. Only explicit Production files are added; do not traverse
all shared Supervisor includes or collect Staging configuration. Canonical Nginx
target and complete approved Production include inventory need separate evidence.
An incomplete optional reference inventory must be labeled incomplete; it cannot
silently count as a restorable full runtime configuration backup.

For the new DB backup path, use an explicitly approved connection profile:
fixed Production target/DB identity, allowed libpq scalar fields, TLS/credential
requirements and independent evidence that the profile matches the intended
Production database. Obtain its existing credential through a protected input
mechanism separate from the GPG password. It must never be a password/URL in the
manifest, argv, shell history or environment. Missing target/credential evidence
blocks DB backup; do not auto-discover by running active PHP. Do not create or
change database users/grants as a convenience.

Refactor the existing libpq memfd/pgpass construction into a producer accepting
this validated profile/input. Preserve escaping, rejection of unsupported
newline/control values, bounded producer time, status checking, clean environment
and approved dump format. Register each FD immediately so partial construction
also cleans up. The legacy PHP projection remains historical; no masked-procfs
exception or unconfined PHP retry is needed. Native pg_dump's existing
`/proc/self/fd` use is in its own narrowly defined trusted utility path, outside
the application-code namespace; this is not a fallback from a failed confined
application operation. It does not expand filesystem access granted to PHP.

Fixed trusted GPG/pg_dump utilities are not claimed to run inside the PHP write
sandbox. New backup code must expose no arbitrary program or output-path hook;
the allowed artifacts are ciphertext, private evidence and tmpfs/memory-backed
credentials. Standalone backup can therefore avoid application boot and service
transitions without weakening either application confinement backend.

Preserve all backup guarantees:

- Stream source tar or PostgreSQL tar directly into GPG; compute original stream
  digest/byte count as produced. No disk plaintext tar, dump or expanded cache.
- Use protected password input, private tmpfs GPG home, no symmetric password
  caching and cleanup limited to that operation's agent. Producer and encryption
  failure/timeout independently block acceptance.
- A separate GPG process decrypts through complete EOF, checks integrity and
  archive structure/required members, and compares original digest/byte count.
  Database `toc.dat`/tar checks are structural checks, not an actual restore.
- Create ciphertext only as an exclusive `0600` partial in a private trusted
  destination outside releases/shared storage; publish with same-filesystem
  atomic no-replace hard linking and directory synchronization. Reject final,
  evidence and symlink collisions. Preserve originals and historical backups.
- Publish a separate root-only bound verified record. Artifact publication and
  evidence publication are not a single atomic transaction: a crash between
  them leaves an unaccepted artifact. Never overwrite or infer success from its
  name. Explicit verification may create new evidence only from valid original
  source-stream binding; otherwise retain for investigation/use a new destination.
- On interruption, retain a fixed-stage private journal and clean only owned
  partial/credential resources when safe. Do not automatically delete published
  artifacts or accept abandoned partials.

A DB-only backup can run without an active-source/candidate trust dependency if
its separately approved target/profile and credentials suffice. Release backup
still requires trustworthy active source and its full path chain. Neither is
automatically a coherent cross-snapshot of source, DB, storage and providers;
record windows/identities and separately assess recoverability before cutover.

Restore is outside SEC05B execution authority. Prerequisites include independent
access to existing keys/passwords, exact archive/DB versions/extensions, roles,
grants, ownership/ACLs, trusted restore destination, matching code/config/schema,
shared-storage backup and consistency evidence, and an isolated rehearsal that
cannot contact Production/Staging/providers or start workers/Scheduler. Prove
restoration and application recovery separately; streaming decrypt/verification
is not that rehearsal. No automatic DB restore, financial replay, queue repair
or restoration of stale authorization is designed here.

## 9. Trusted paths, independent prerequisites and alternatives

`trusted()` (`safety.py:72`) checks root ownership and absence of `0022` on the
leaf and **every ancestor**; `canonical()` rejects symlink traversal. A private
leaf below writable `/tmp` or `/var/www` does not satisfy it. Source/package
digests alone cannot prevent path replacement or turn deploy-controlled PHP
into trusted root code.

| Resource / operation | Minimum prerequisite and supplied status |
| --- | --- |
| Installed tooling, helpers, PHP/GPG/pg_dump and review evidence | Reviewed root-controlled regular files and ancestors, approved tool identity/version; outside active/candidate. Actual installed evidence not supplied. |
| Package and SEC05 private state/workspace | Fully trusted ancestors; private manifests/state `0600`, state parent `0700`, independent package authenticity and exclusive operation locking. A root-controlled location under `/var/lib` can supply this independently of `/var/www`; existing/provisioned status is unverified. |
| Final candidate under `/var/www/origin_wallet_releases` | Root-owned release parent is reported `0755`, but `/var/www` is `0775 deploy:www-data`, so the full chain fails. Cache-parent trust in `mount_namespace.py:115` independently fails there too. |
| Active source for preparation/source backup | Active directory is `0755 deploy:deploy`; `/var/www` also fails. Need strict root control plus reviewed executable descendants/private input identities and ACL-aware isolation. These failures remain even when state/workspace is elsewhere. |
| Candidate/active runtime cache | Expected regular one-link `0600 www-data:www-data`; executable source/parents must not be writable by the dependency builder. Runtime cache is a deliberate writable exception, not permission for the builder to alter active code. |
| Shared storage | Reported `0775 deploy:www-data`; preserve runtime write access and exact allowed links. Never make it a trusted package/state/candidate root or a preparation write root. Shared UID is not an isolation boundary. |
| Plaintext/spec/Composer temporary parent | `/run` is reported `0755 root:root`; verify canonical full-chain trust and tmpfs at execution. Use exact private operation subdirectories. `/dev/shm` is not a Production substitute: its mode fails Manifest trust, and Mount Namespace masks `/dev`/rejects write roots beneath it. Harness synthetic use does not establish deployment compatibility. |
| Backup destination | `/var/backups/origin_wallet` is reported `0700 root:root`; verify all ancestors, ACLs, mount semantics, free space and no-replace support. Private journals/tooling/tmpfs still need verification. |
| DB-only backup with separate profile | Does not need `/var/www` if it does not load active files/code. Needs trustworthy explicit target/profile evidence, credential input, native tools, approved DB access and private destination/state. This is a new backup authority, not relaxed active-source trust. |

An external root-controlled workspace reduces the need to use application paths
for packages, manifests, journals, encrypted partials and temporary Composer
state. It does **not** make the active tree trusted, fix builder write access or
authorize final candidate construction under an unsafe ancestor. Keep the
existing final release root for the minimal SEC05B implementation.

Building a candidate outside `/var/www` could isolate its own writes if every
guard passes, but does not solve active-source trust. Moving it later can invalidate
cached absolute paths and acceptance evidence. Supporting a different final
runtime root or immutable import snapshot requires additional source-acquisition,
relocation and operational review. It is not part of the minimal design. No
symlink/bind alias, alternate path or hash-only import is proposed to bypass a
guard. Do not predeclare an externally built candidate ready for the current
Production release path.

The prior [minimal ownership proposal](SEC04D.3B-trusted-path-remediation-proposal.md)
remains a separate unapproved proposal, including deploy/Staging workflow effects
and exact rollback metadata. SEC05A authorizes no chmod/chown or provisioning.
Even its two directory changes would not establish child-code immutability,
ACL/default-ACL safety or builder isolation. `assert_builder_isolated`
(`controller.py:116`) checks real write access as the builder, including ACLs;
the supplied active ownership suggests failure, but no access check was run.
Do not remove this check to enable optional Composer. Prefer packaged dependencies
to avoid needing that branch, while retaining active-source trust and the
candidate/active no-write contract in all branches.

## 10. Required regression and compatibility tests

SEC05A changes no tests and runs none. Retain all existing tests and assertions:
31 original methods, 25 namespace/backend methods and 28 SEC04D.3B methods;
selection loads 84 Mount Namespace or 62 Landlock methods before SEC05 additions.
Inventories are recorded in
[SEC04D.2B section 9](SEC04D.2B-mount-namespace-confinement.md#9-complete-test-inventory)
and [SEC04D.3B section 9](SEC04D.3B-production-runtime-adapters.md#9-complete-regression-inventory-and-limits).
The 28 added methods are not assumed tested. Historical mocked transitions remain
useful regression checks, not proof of live financial drain or service recovery.

SEC05B needs focused new disposable coverage; no final new count is asserted
before those methods are authored:

| Coverage | Required assertion |
| --- | --- |
| Schema/authority separation | Legacy, preparation and backup schemas reject one another, missing/unknown authority and transition fields. Actual observed topology is retained; the legacy constructor/runtime guards still refuse it. |
| No runtime effects | Mock service executables, crontab installer/spool writes and runtime reference mutation to fail if reached by any new phase, including failures/recovery. Assert unrelated/Staging synthetic state remains byte-identical. |
| Independent backup | Both backup kinds start without candidate state; no `prepare`, `revalidate`, runtime-format verification, active PHP projection or transition approval is invoked. DB profile target mismatch refuses before pg_dump. |
| State/integrity | Manifest/package/backend/source/candidate/revision mismatches, stale evidence, collisions and cross-version/relabel attempts refuse. Built state cannot be used as prepared evidence; prepared/backup records cannot authorize old transition paths. |
| Environment/cache | Byte-identical ciphertext reuse without calling encrypt; existing key/APP_KEY invariance; invalid key/dotenv; all five cache pins; hostile inherited paths and dotenv overrides; exact tmpfs link and final modes. |
| Revision | Protected descriptor and bounded input only; no editor invocation; absent/wrong revision approval, extra config changes or protected-policy changes reject. Existing cipher/key and previous ciphertext retained. |
| Cleanup/recovery | Faults before/after decrypt, link, build, validation and evidence publication; handled signals and synthetic abandoned journals. No leaked FD, plaintext/link, arbitrary deletion or recovered acceptance; incomplete live-process evidence refuses. |
| Trusted paths/builders | Sticky/writable/nonroot ancestors, symlink/hardlink/mount aliases and ACL-aware builder access reject. External state location does not exempt active/final candidate trust. No ownership repair. |
| Both real backends | Preserve existing kernel tests and no fallback. Exercise actual PHP cache/validation compatibility separately from mocks; exact approved writes succeed, active/storage writes fail. `/run` and masked procfs/Unix-socket limitations remain visible. |
| Standalone DB producer | Synthetic validated profile/credential handoff, escaping/control rejection, wrong target, process failure/timeout and FD-allocation failure at each construction step. No app boot, password argv/env/log or plaintext dump. |
| Backup verification/publication | Existing wrong-password/truncation/producer/collision assertions retained; add standalone binding, symlink race, full-EOF/original digest checks, orphan publication/record crash handling and no automatic acceptance. |
| Financial/DB validation boundary | Read-only catalog/migration-ledger plan, no job/filter/provider/HTTP execution. Unproven boot side effects or unauthorized DB validation cannot yield prepared evidence. Mocks must not count as live non-mutation proof. |
| Diagnostics/leakage | Keep allowlisted class/stage/error/assertion/source/exit-code diagnostics and synthetic canary scans over all raw buffers/metadata. No secret, config/profile/password value or unknown argument echoed. |

The operator later runs complete suites using new workspaces on separately
authorized disposable hosts, not Staging or Production. Syntax checks are likewise
operator-only. Requested kernel support must fail when unavailable, never skip to
a PASS or retry another backend. A separate authorized rehearsal must exercise
actual reviewed PHP/bootstrap dependencies, approved DB access, encrypted restore
and interrupted/reboot behavior before Production use. No such rehearsal is
authorized by this report.

## 11. Remaining mandatory Production cutover blockers

Manual operation changes who executes the transition, not its security or
financial requirements. A later operator plan must establish all of the following:

1. Current exact Production inventory and trusted paths, compatible candidate/
   schema/protected authorization, verified recoverable backups, shared-storage
   recovery evidence and operator key access. Stale preparation evidence is not
   current transition approval.
2. Financial quiescence independently covering admission/ingress, in-flight
   requests/jobs, Scheduler descendants, asynchronous work, remote writers and
   provider/reconciliation uncertainty. Do not run recovery/replay or alter queue
   data to manufacture a clean state.
3. A durable Production-only Scheduler launch fence using the existing root
   crontab/flock/wrapper. Preserve unrelated root jobs, schedule/redirection and
   the existing lock inode. Supported crontab installation still needs a safe
   concurrent-writer protocol; manual read/check/install is not atomic CAS. The
   `/var/run` alias and existing `0644` lock-policy incompatibility remain unresolved
   for the old controller. No lock replacement, spool edit or cron daemon action.
4. Exact Production-only shared-Supervisor handling, preserving Staging and the
   shared daemon. Address autostart/autorestart across interruption/daemon restart,
   scoped config application, and forced kill after `stopwaitsecs=3600`. Worker
   `--max-time=3600` does not bound individual job duration. No stop/restart/mask/
   reload of the shared daemon, global/unscoped command or SIGKILL escalation to
   compensate for unproven graceful completion.
5. Dedicated `origin-wallet-sgd-quote-fix-fpm.service` with both existing pools and
   sockets preserved. Full unit/drop-in/kill/restart policy and the observed
   90-second control-group stop timeout need review against independently verified
   request completion; shutdown itself is not completion evidence.
6. Exact canonical Nginx configuration/includes, three explicit approved release
   substitutions, unchanged dynamic SCRIPT_FILENAME expression, sockets and
   unrelated directives. Preserve shared storage. Required configuration syntax
   checks and runtime verification are performed only under later authorization.
7. Fresh post-transition PID/cwd/executable/argv/cache/reference identity, actual
   route/proxy/provider readiness and reviewed financial state before execution
   is restored. Scheduling is restored last; failure/interruption/reboot leaves
   approved persistent fencing, with a separately reviewed compatible rollback
   or forward-recovery plan. No automatic old/new resume.

STOPPED, missing PIDs, acquired flock, empty queues and HTTP 200 alone never
prove financial completion. Approval booleans must bind real evidence, not replace
it. Full configuration hashes, restart sources, process identity, financial drain,
restore and reboot evidence remain missing as documented in
[SEC04D.3B](SEC04D.3B-production-runtime-adapters.md#12-additional-private-read-only-vps-evidence-required).
Option B does not mark any of these blockers completed or enable the old controller.

## 12. Minimal SEC05B implementation plan

1. Add the two strict operation schemas and typed validated plans; reject legacy
   documents/transition fields and keep actual topology. Define new journal and
   evidence formats with explicit negative transition/drain authority. Reuse
   existing trusted-path/backend primitives without exceptions.
2. Add the new fixed-phase CLI and four wrappers. Reuse reviewed controller leaf
   functions, not `main`, `prepare`, `recover`, `load_state` or runtime orchestrators.
   Keep legacy behavior/state formats and all source/tests. Importing shared leaf
   functions must not construct a Manifest or trigger operational side effects.
   Avoid broad rewrites or duplicating encryption/backup verification algorithms.
3. Implement candidate build, explicit fresh validation and resource-bound cleanup
   with the lifecycle above. Add per-release snapshot cache pins and the protected
   revised-dotenv input/approval path; do not reuse the unconfined editor interface.
4. Add independent backup orchestration and profile-fed native DB producer around
   existing streaming/verification/publication primitives. Preserve legacy backup
   semantics and fix immediate resource ownership in newly shared FD construction.
   No candidate dependency, active PHP credential discovery or transition calls.
5. Add focused source tests and DRAFT examples/documentation. Keep old topology
   refusal, both confinement backends and all existing assertions. Document exact
   operator test commands/new totals only after source tests are authored.
6. Stop for operator review/testing. Missing host/path/DB/bootstrap/restore evidence
   remains a runtime prerequisite, not an implementation workaround. SEC05B must
   not add automated cutover, provisioning, service restructuring or ownership
   remediation, nor declare the blocked transition adapters operational.

This plan adds two small Python modules, four thin wrappers and evidence examples;
it does not introduce a daemon, service manager, new secret store, container,
database or new financial admission mechanism. Optional future extraction of
shared leaf helpers into another module is unnecessary for the first separation;
preserve their tested APIs and avoid a general controller refactor.

## 13. Operator workflow preview

This is a future sequence, not execution authorization or a live command list.

1. Review/test the package and its dependencies on a disposable system. Record
   independently authenticated package/tool identity. Establish approved trusted
   paths, source stability, DB/backup input evidence and confinement compatibility
   through separate authorized work; if unresolved, stop before execution.
2. Approve a standalone BackupManifest. Create/independently verify encrypted
   source and DB backups before preparation. Source backup may remain blocked by
   active-path trust while an independently approved DB profile permits DB-only
   backup. Neither partial success authorizes cutover.
3. Approve a new PreparationManifest for one unique final-path candidate and
   exact package/backend/configuration. Preserve existing encryption identities.
4. Invoke candidate preparation with protected key input; unchanged configuration
   copies ciphertext byte-for-byte. Build only candidate cache, clean plaintext/
   links/FDs and obtain built state. No service or runtime reference changes.
5. Explicitly validate the bound candidate with the approved read-only DB scope.
   Review protected policy/config/schema, runtime/dependencies, proxy/routes/
   Scheduler, source/candidate identities and cleanup. Obtain `prepared_only`
   evidence, or reject/recover and use a new candidate.
6. Tooling stops. Operator reviews candidate and backup identities/windows,
   separately arranges verified quiescence/recovery and obtains separate exact
   cutover authorization. Refresh backups/evidence if source/schema/time changed.
7. Only after every remaining blocker is resolved, the operator performs a
   separately reviewed Production-only runtime transition and post-deployment
   verification. This design supplies no service command sequence or automatic
   transition. Manual rollback likewise needs fresh compatibility and approval.

## 14. Exact files proposed for SEC05B

This is the proposed implementation inventory, not a record of changes made in
SEC05A. Any need for additional implementation files should be justified during
SEC05B review rather than silently expanding runtime automation.

| File | Proposed action |
| --- | --- |
| `deploy/lib/operation_manifest.py` | NEW: separate preparation/backup validators, typed plans and versioned binding contracts. |
| `deploy/lib/operator_workflow.py` | NEW: fixed prepare/validate/backup/recover orchestration, private state/evidence, bounded protected revision input and no runtime dispatch. |
| `deploy/lib/controller.py` | MODIFY narrowly: explicit per-release cache pins in the shared snapshot helper; retain all legacy orchestration, APIs and state/Manifest semantics. |
| `deploy/lib/backups.py` | MODIFY: standalone BackupPlan execution, explicit source inventory and profile-fed DB producer with exception-safe resources; reuse existing encryption/verification/publication and retain legacy wrapper/records. |
| `deploy/scripts/prepare_candidate.sh` | NEW: fixed prepare wrapper. |
| `deploy/scripts/validate_candidate.sh` | NEW: fixed validate wrapper. |
| `deploy/scripts/backup_snapshot.sh` | NEW: fixed backup/create-or-verify wrapper. |
| `deploy/scripts/recover_candidate_preparation.sh` | NEW: fixed resource cleanup wrapper. |
| `deploy/templates/preparation-manifest.json.example` | NEW: DRAFT preparation-only schema with unresolved path/compatibility evidence, actual topology and no secrets. |
| `deploy/templates/backup-manifest.json.example` | NEW: DRAFT backup-only source/DB-profile schema and explicit verification policy; no secrets/candidate dependency. |
| `deploy/templates/configuration-revision-approval.json.example` | NEW: DRAFT exact revision binding, not transition authority. |
| `deploy/tests/operator_cases.py` | NEW: disposable authority/lifecycle/backup/recovery/no-runtime-effect cases for both selected backends as appropriate. |
| `deploy/tests/fixtures.py` | MODIFY additively: new synthetic operation plans/state and failures; retain existing fixtures/security contracts. |
| `deploy/tests/run.py` | MODIFY additively: new suite and fixed diagnostic metadata as needed; retain every existing test and leakage detector. |
| `docs/encrypted-environment-deployment.md` | MODIFY: lead with Option B, new entrypoint/schema boundaries and operator-only transition prerequisites; preserve/label historical SEC04 procedures and reports. |
| `docs/audits/SEC05B-operator-controlled-encrypted-deployment-implementation.md` | NEW: actual implementation inventory, limits, checks left to operator and remaining blockers. |

No SEC05B modification is proposed to `manifest.py`, `runtime.py`,
`production_adapters.py`, either confinement implementation, the existing PHP
helpers, existing shell entrypoints, runtime templates or historical reports.
The database projection helper's procfs incompatibility is avoided by removing
that dependency from the new DB-backup path, not by changing its guard. Reused
PHP/build functionality must remain blocked if its existing confinement or
trusted-code requirements cannot be met. No application or financial source file
is in the proposed inventory.

## 15. Unchanged financial runtime logic

This phase changes no application code, financial logic, Scheduler topology/task
list, admission/reconciliation behavior, queue data, APP_KEY or environment key.
The design preserves protected equality checks and does not propose migration,
repair, replay or credential rotation. Financial drain remains an independently
verified operator prerequisite; preparation evidence explicitly cannot attest it.

## 16. SEC05A operations and changed-file confirmation

The **only SEC05A file created or modified** is
`docs/audits/SEC05A-operator-controlled-encrypted-deployment-design.md`.
All existing source, tests, templates, runbooks and historical reports were
retained unchanged during this audit. Findings were established by local textual
inspection; no imports, tests, syntax checks or deployment/application execution
were used to validate them.

No Git operations, VPS connections, Production/Staging actions, service actions,
ownership/permission changes, secret reads, database operations/migrations,
financial runtime changes, kernel changes or package operations were performed.
No operational approval or ownership remediation is granted by this report.
The operator alone executes later separately authorized commands.

Status is **SEC05A_DESIGN_READY_FOR_REVIEW**, meaning the bounded design is ready
for review, not that preparation or deployment is currently safe to execute on
the VPS. Stop here; SEC05B implementation has not begun.
