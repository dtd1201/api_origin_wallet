# SEC05B — Operator-controlled encrypted deployment implementation

Date: 2026-12-22. Status: **SEC05B_IMPLEMENTED_PENDING_TEST**.

The bounded SEC05A Option B implementation is present in local deployment
source. It supports unchanged encrypted Production environment, reviewed full
packages with packaged Production dependencies, independent source/DB backups,
separate validation and exact-resource preparation recovery. It stops before
runtime transitions. No test, syntax check or operational execution was
performed. This report does not claim Production readiness.

## 1. Implemented scope and source references

The four fixed phases are `prepare`, `validate`, `backup` and `recover` in
[`operator_workflow.py:421`](../../deploy/lib/operator_workflow.py#L421).
They use new typed operation authorities, not fabricated legacy Manifests or
legacy controller orchestration. New code reuses reviewed leaf helpers and the
existing encryption/complete-stream verification algorithms. Original runtime
guards and confinement implementations remain unchanged.

| Responsibility | Source anchor |
| --- | --- |
| Strict schemas, approval windows and private evidence | [`operation_manifest.py:56`](../../deploy/lib/operation_manifest.py#L56), [`load:299`](../../deploy/lib/operation_manifest.py#L299) |
| Immutable typed plans and rechecks | [`operation_manifest.py:151`](../../deploy/lib/operation_manifest.py#L151) |
| Fixed tools/helper identity | [`operation_manifest.py:267`](../../deploy/lib/operation_manifest.py#L267) |
| Inactivity/reference/process checks | [`operator_workflow.py:102`](../../deploy/lib/operator_workflow.py#L102) |
| Active executable-source and ACL checks | [`operator_workflow.py:140`](../../deploy/lib/operator_workflow.py#L140), [`trust_source:159`](../../deploy/lib/operator_workflow.py#L159) |
| Preparation and unchanged ciphertext | [`operator_workflow.py:264`](../../deploy/lib/operator_workflow.py#L264) |
| Separate validation/evidence | [`operator_workflow.py:342`](../../deploy/lib/operator_workflow.py#L342) |
| Resource identities, cleanup and tmpfs lifecycle | [`operator_workflow.py:60`](../../deploy/lib/operator_workflow.py#L60), [`cleanup:208`](../../deploy/lib/operator_workflow.py#L208), [`temporary:247`](../../deploy/lib/operator_workflow.py#L247) |
| Explicit recovery | [`operator_workflow.py:401`](../../deploy/lib/operator_workflow.py#L401) |
| Native profile-fed DB producer and FD cleanup | [`backups.py:193`](../../deploy/lib/backups.py#L193) |
| Source inventory and independent backup orchestration | [`backups.py:253`](../../deploy/lib/backups.py#L253), [`backup_from_plan:287`](../../deploy/lib/backups.py#L287) |
| Reused streaming/verification | [`backups.py:61`](../../deploy/lib/backups.py#L61), [`verify:128`](../../deploy/lib/backups.py#L128) |
| Per-release validation cache pins | [`controller.py:66`](../../deploy/lib/controller.py#L66) |

## 2. Exact changed-file inventory

Ten new files and five narrowly modified files constitute this implementation.
No additional source file is part of SEC05B.

| File | Change and reason |
| --- | --- |
| `deploy/lib/operation_manifest.py` | NEW: strict separate schemas, typed immutable plans, source/tool/review binding, freshness and trusted-path gates. |
| `deploy/lib/operator_workflow.py` | NEW: four fixed phases, candidate-only preparation, validation, private journals/evidence and exact-resource cleanup. |
| `deploy/scripts/prepare_candidate.sh` | NEW: hardened isolated-Python `prepare` wrapper. |
| `deploy/scripts/validate_candidate.sh` | NEW: hardened isolated-Python `validate` wrapper. |
| `deploy/scripts/backup_snapshot.sh` | NEW: hardened isolated-Python `backup` wrapper. |
| `deploy/scripts/recover_candidate_preparation.sh` | NEW: hardened isolated-Python `recover` wrapper. |
| `deploy/templates/preparation-manifest.json.example` | NEW: deliberately unusable DRAFT preparation authority. |
| `deploy/templates/backup-manifest.json.example` | NEW: deliberately unusable DRAFT DB-backup authority; runbook specifies exact source-branch fields. |
| `deploy/tests/operator_cases.py` | NEW: 54 disposable regression methods, with mocked and real descriptor coverage distinguished below. |
| `docs/audits/SEC05B-operator-controlled-encrypted-deployment-implementation.md` | NEW: this implementation report. |
| `deploy/lib/controller.py` | MODIFY shared `snapshot` only: all five per-release cache pins and optional exact spec path for resource-bound cleanup; legacy random spec default remains. |
| `deploy/lib/backups.py` | MODIFY: standalone BackupPlan orchestration, strict source inventory, profile-fed producer, exception-safe credential resources and optional exclusive-output callback; retain legacy backup/state contract. |
| `deploy/tests/fixtures.py` | ADD synthetic SEC05 fixture starting at line 93; retain prior fixtures. |
| `deploy/tests/run.py` | ADD import at line 45 and suite registration at line 674; retain every prior test, assertion, sanitizer and leakage detector. |
| `docs/encrypted-environment-deployment.md` | MODIFY: lead with SEC05B Option B, schemas/reviews/commands/limits; retain labeled historical procedures and update disposable test counts/commands. |

Preserved files include `manifest.py`, `runtime.py`, `production_adapters.py`,
`safety.py`, `mount_namespace.py`, all existing PHP helpers, historical shell
wrappers/templates/reports and prior adapter/kernel tests. No configuration
revision template is created. No file permissions or ownership were changed by
this implementation session; future shell invocation examples use `bash`.

## 3. Operation authority separation

`sec05.preparation.v1` requires `authority=preparation_only`;
`sec05.backup.v1` requires `authority=backup_only`. Each exact schema rejects
unknown/duplicate fields and the other operation authority. Legacy runtime
Manifest remains unchanged and rejects SEC05 documents. Both keep explicit
Production-only scope and the actual `root_crontab_shared_supervisor` topology;
there is no `dedicated_services` bypass or schema fallback.

Manifest, review and review-report JSON files are root-owned, canonical,
single-link, exact `0600`, bounded to 1 MiB, and bound by SHA-256. Immutable plan
objects retain original bytes; accessors return copies. Approval/review windows
must be current and at most one hour. Later phases recheck manifest/review/report
bindings. Recovery can use expired original operation authority only with a
separate fresh exact cleanup approval. No automatic approval refresh exists.

State directories are fixed private `0700` preparation/backups subdirectories of
`/var/lib/origin-wallet-operator`. The loader requires an existing private
single-link root lock under `/var/lib`, trusted tmpfs parent, fixed tool/helper
hashes and canonical paths. It neither provisions infrastructure nor repairs
ownership. Independent authenticated package identity and genuine source/boot/
DB review are operator prerequisites; file digests and booleans alone cannot
authenticate provenance or prove safe behavior.

## 4. Candidate preparation lifecycle

Before secret handling, unsupported revisions/Composer requests, existing
candidate/journal collisions, authority/backend drift, untrusted paths, source
drift and inactive-inventory failures refuse. Reviewed inventory includes the
complete root crontab export, wrapper, Production Supervisor worker file, both
FPM pools and canonical Nginx target with its existing enabled-site spelling.
References are rehashed and checked for candidate promotion; the one approved
Nginx alias is checked against its literal canonical target and inode identity,
never used to read an application/package/state alias. Root crontab access is
only private supported `crontab -u root -l`; no spool scan, installer, Scheduler
flock acquisition or service action is dispatched.

The existing extractor verifies the approved package digest on the held inode
and rejects links, special files, traversal, environment files, storage payloads
and prebuilt caches. Packaged dependencies must match `composer.lock`, exclude
dev packages, contain required bootstrap/autoload/platform files and report
`dev=false`; duplicate installed package names refuse. Candidate code is frozen
at its unique approved final path. Approved private `config/*.php` copies bind
both source and package-placeholder hashes. Only approved shared-storage links
are installed. Active source/storage/parents are not rewritten.

Ciphertext is exclusively copied byte-for-byte, verified against the active
copy and enforced root:root `0600`. The existing encryption key uses protected
terminal or validated descriptor input, never argv/environment. Trusted active
autoload is rechecked before invoking the existing decrypt helper; there is no
encrypt/editor/Composer invocation in this workflow.

Plaintext and build spec live only in the exact verified private tmpfs directory.
Its identity and exact candidate dotenv symlink are journaled. Config building
runs as `www-data` under the selected unchanged backend with only candidate
`bootstrap/cache` writable. All five Laravel cache paths are pinned. The shared
clean child environment discards inherited application/secret/cache inputs;
the existing PHP builder rejects dotenv cache/base/storage overrides and checks
reviewed proxy input. Runtime cache requires the expected identity and `0600`.
Success cleans dotenv/link/spec/input descriptors, rechecks source/inactivity,
and records candidate/cipher/cache identity at `built_unvalidated`.

Review application/provider boot before cache building as well as validation.
The preparation source/root-autoload flags and private source review are mandatory;
the additional bootstrap/DB flags are enforced explicitly by the validation
phase. None of these flags automatically analyzes side effects. A package
review must cover build-time bootstrap before the operator authorizes execution.

## 5. Separate validation lifecycle

Validation loads the same immutable preparation authority and bound built state,
without key input. Candidate identity checks occur within the rejection path.
It rechecks backend, inactive references/processes, source/package/cipher/cache,
dependencies, storage links, ownership and absence of plaintext/tmp links.
Unproven bootstrap/provider review or bounded read-only database authority
refuses before snapshots and prevents prepared evidence.

Fresh active and candidate snapshots use distinct per-release config/services/
packages/routes/events cache pins, reviewed runtime proxy input and no filesystem
write roots. The existing PHP helper retains APP_KEY/previous-key/cipher,
financial, database, queue, cache, filesystem and provider policy comparisons;
route/Scheduler metadata checks; and bounded PostgreSQL read-only catalog/
migration-ledger queries. Exact configuration equality is required through
`approved_changes=[]`. No scheduled command, financial job or HTTP handler is
requested. Legacy comparison output is privately captured; public output is a
fixed outcome.

After cleanup and fresh identity checks, validation exclusively publishes
`sec05.preparation_evidence.v1`, `stage=prepared_only`, with journal/manifest/
package/backend/source/candidate/cache/cipher bindings and private compatibility
fingerprints. It includes `runtime_transition_authorized=false` and
`financial_drain_verified=false`. Failure marks rejection or cleanup failure;
there is no weaker retry or automatic acceptance. Evidence publication errors
also refuse; an apparent prepared journal without valid bound evidence is not
accepted.

The existing helper's `BEGIN READ ONLY` protects its bounded transaction; it
does not protect arbitrary provider boot that ran earlier. Filesystem read-only
confinement is not DB/network/provider isolation. Real bootstrap review and
existing DB permissions remain necessary external evidence.

## 6. Independent source and database backup lifecycle

Backup uses its own typed BackupPlan/journal/evidence and does not read candidate
or legacy prepared state. Source and DB backups are separate approved operations.
Both retain fixed existing GPG encryption, independent complete decryption
through EOF, archive-structure verification, original stream digest/byte-count
comparison and bounded producer execution. No plaintext archive/dump is retained
on persistent disk.

Source backup verifies the exact approved active tree and runtime cache plus
explicit root-controlled Production reference hashes/identities. It walks
without following shared-storage links and rejects special files, hardlinks,
nested mounts, untrusted ownership/modes and Staging paths/reference content.
The encrypted stream includes source, encrypted dotenv, runtime cache and only
those approved references. Full pre/post snapshot comparison detects drift;
it does not establish atomic filesystem or cross-DB consistency. Evidence carries
the explicit reference-inventory completeness boolean and
`atomic_source_snapshot=false`. Root crontab spool files are not collected.

DB backup requires an independently reviewed target identity plus explicit
libpq host/pinned hostaddr/port/dbname/user/TLS profile. `verify-full`, trusted
CA path and exact TLS-content digests are mandatory; optional client cert/key
paths are likewise trusted/hash-bound. Profile/TLS digest and reviewed target
identity bind the separate review. This is external target evidence plus TLS
binding, not an automatic live server identity query. No active PHP boot,
legacy connection projection, procfs-unmasking or unconfined PHP retry occurs.
It uses fixed native `pg_dump` with clean environment and protected existing
DB credential. No user/grant/credential provisioning or DB restore is implemented.

GPG password and DB password are separate protected inputs. Each allocated
service/password memfd is registered immediately; allocation, chmod and payload
write failures close already-owned descriptors. Full writes, password escaping,
fixed producer flags/timeouts and suppressed native stderr remain. Legacy
`database_producer` still uses its historical projection, then shares this safer
descriptor constructor; its orchestration/authority is not repurposed.

Exclusive partial creation records the actual owned inode before the producer
runs. Failures remove only that matching owned partial; preexisting collisions
remain untouched. Successful verification rechecks source/profile authority and
publishes ciphertext by atomic no-replace hardlink, then creates separate private
`sec05.backup_evidence.v1` bound to the final journal digest. Evidence contains
the ciphertext/content identities and negative transition/drain authority,
with `restore_rehearsed=false`. The private GPG agent is cleaned only for its
owned temporary home; no application/service lifecycle path is used.

If publication succeeds but evidence/journal completion fails, the journal is
`orphan_published` where writable; ciphertext is retained, not accepted. A crash
may also leave only the earlier journal. Output/journal/evidence collisions
block retry. An artifact without complete valid bound evidence requires separate
operator investigation. Create-and-independently-verify is implemented;
verify-existing mode proposed as an option in SEC05A is not implemented.

## 7. Active-code trust safeguards

The existing encrypted helper loads active vendor autoload while privileged.
That path deliberately remains a trusted-code prerequisite, not an unrestricted
fallback for a failed confined operation. Full canonical ancestor trust, exact
reviewed tree identity, root-autoload review, root ownership/no group/other write
outside the explicit runtime cache, safe types, no hardlinks/nested mounts and
only approved storage links are checked before invoking it.

An error-aware root walk enumerates code paths; fixed stdlib `os.access(W_OK)`
checks execute as runtime and separately approved review identities, with cleared
supplementary groups. This accounts for applicable ACL access and prevents an
unreadable nonroot walk from silently omitting descendants. Runtime cache is
checked separately against the existing cache permissions and exact source
identity. Source/package checks repeat after work. These checks cannot certify
malicious but operator-approved root code or undo external writes.

Fixed installed utility symlinks under `/usr` are inspected hop-by-hop under
trusted parents and hashed at canonical targets. This is limited to existing
OS utility paths; no application/candidate/package/state alias or alternate
release root is introduced. Installed interpreter/utility dependencies still
need independent operator trust. Both Mount Namespace and Landlock source and
guards remain unchanged, with explicit selection and no fallback.

## 8. Tmpfs, descriptors and cleanup safeguards

Preparation records exact temp path/device/inode/UID/GID/mode and symlink
identity/target. Backing tmpfs is checked at authority loading and again before
secret materialization. Cleanup reconfirms inactivity and candidate/temp identity
before unlinking the recorded link; an inode mismatch preserves both resources.
Only ordinary single-link private `.env`/`build-spec.json` children with expected
owners are removed. Unknown files, substituted links, mounts or ownership
ambiguity refuse. No prefix deletion, shared-storage traversal, plaintext disk
fallback or uncertain-process termination is added.

Protected input descriptors are consumed/closed or closed on CLI rejection.
Plaintext key/password bytes are not logged, exported or serialized. Explicit
native descriptor owners and ExitStack cleanup cover construction failures.
Existing confined Runner descriptor restrictions and clean environment remain.
Backup reuses the existing private root tmpfs/GPG-home context; this directory
contains only trusted native-utility resources and is not used to recursively
delete a candidate or an uncertain abandoned preparation tree.

SIGKILL/power loss cannot execute finally blocks. Allocation/chown/journal or
link/journal crash windows can leave unbound resources. The implementation
refuses to infer ownership or delete them; a separate reviewed investigation
is required. It cannot promise plaintext zeroization or protection from root,
swap, dumps or host snapshots. Cleanup failure prevents successful evidence.

## 9. State, recovery and diagnostics

SEC05 preparation/backup state and evidence use new versioned schemas/private
directories; SEC04 journal formats are untouched. Preparation binds operation,
manifest/package/backend/source/candidate plus exact temporary resources. Atomic
private journal writes and exclusive evidence publication reuse existing leaf
primitives. The existing approved coordination lock serializes cooperative
operations; a complete reviewed writer/launcher inventory is still required.
No advisory lock proves financial drain or excludes uncontrolled host writers.

Recovery requires the original immutable preparation plan, allowed rejected/
incomplete/built state, fresh exact `sec05.cleanup_approval.v1` binding current
journal and original manifest digests, and terminal `RECOVER <operation_id>`
confirmation. It reconfirms inactive references, available complete process
inventory and exact resources. Prepared/recovered states refuse. It retains the
candidate, removes only bound temporary resources and marks `recovered_rejected`.
No promoted-release cleanup, process killing, automatic candidate acceptance or
legacy state migration is implemented. Unknown/unbound crashes are blockers to
automatic recovery, not permission to guess.

New CLI/journal failure reporting uses an explicit fixed error allowlist;
unknown Refusal values and arbitrary exceptions become `operation_failed`.
Argparse errors are fixed messages, without echoing supplied arguments. The
existing harness retains named failures, sanitized allowlisted class/stage/
assertion/source/exit metadata and suppressed raw buffers. New unknown SEC05
identifiers safely map to generic harness errors; repository-relative source
locations still identify the failing guard. The synthetic canary detector remains
enabled and checks diagnostic metadata. Raw exceptions, subprocess output,
dotenv, credentials, cached config and unrestricted environment are never printed
by new paths. Private compatibility fingerprints are not public diagnostics.

## 10. Deferred features and explicit refusals

`--revise-environment`, `--revision-fd`, `--editor`, `--revision-approval`, and
revision fields refuse before secret handling/candidate mutation.
`dependencies` other than `packaged` refuses explicitly. Unknown phases/options
produce fixed invalid-argument errors. No revised dotenv input, re-encryption,
new key, APP_KEY change, Composer invocation or revision approval template exists
in SEC05B. Historical implementations/tests remain available for historical
review under their original guards; the new workflow never invokes them.

No runtime transition/service/crontab installer, rollback, retirement, restore,
automatic provisioning/permission repair or arbitrary executable hook is added.
Manual transitions remain separately authorized external work. TLS verify-full
and content-bound CA requirements make the first DB profile narrower than a
generic libpq profile; unsupported target evidence refuses rather than retrying
with weaker transport. The first backup wrapper creates new verified artifacts
only; it does not accept existing orphan output.

## 11. Complete new regression inventory

Textual method inventory: **54 new methods**, 49 in `OperatorCases` and five in
`DatabaseDescriptors`, all registered for either backend. Source begins at
[`operator_cases.py:33`](../../deploy/tests/operator_cases.py#L33), with suite
registration at [`run.py:674`](../../deploy/tests/run.py#L674).

`OperatorCases` complete method names:

```text
test_authorities_are_mutually_exclusive
test_legacy_manifest_rejects_sec05_schema
test_unknown_transition_fields_rejected
test_duplicate_manifest_keys_rejected
test_private_manifest_mode_required
test_expired_approval_rejected
test_dedicated_topology_cannot_bypass_authority
test_revision_request_refused_before_input_or_mutation
test_composer_request_refused_before_mutation
test_manifest_revision_fields_refused
test_manifest_and_backend_drift_rejected
test_no_backend_fallback
test_prepare_reuses_ciphertext_without_encryption
test_build_pins_five_cache_paths_and_only_cache_write_root
test_source_owner_rejection_precedes_key_input
test_writable_ancestor_rejected_without_repair
test_acl_checker_failure_blocks_privileged_autoload
test_candidate_collision_preserves_existing_directory
test_decrypt_failure_cleans_tmpfs_and_link
test_build_failure_cleans_tmpfs_and_exact_link
test_plaintext_not_retained_after_success
test_validation_uses_no_key_and_pins_each_release
test_app_key_difference_rejects_candidate
test_unproven_bootstrap_or_database_validation_refused
test_candidate_drift_rejected_before_boot
test_promotion_in_reference_inventory_refused
test_live_candidate_process_refuses_cleanup
test_reference_alias_retargeting_refused
test_no_service_or_crontab_mutation_and_staging_preserved
test_existing_transition_guard_still_refuses_new_plan
test_secret_input_descriptor_is_closed
test_recovery_requires_exact_approval_and_rejects_candidate
test_cleanup_refuses_unbound_link_without_following_it
test_independent_source_backup_without_candidate_state
test_independent_database_backup_uses_profile_not_php
test_database_profile_target_mismatch_precedes_password
test_backup_verification_failure_cleans_owned_partial
test_backup_collision_preserves_existing_ciphertext
test_orphan_publication_is_not_accepted
test_secret_free_fixed_diagnostics
test_abandoned_bound_tmpfs_recovery_preserves_other_resources
test_temporary_inode_mismatch_refuses_deletion
test_promotion_after_build_prevents_validation
test_validation_subprocess_failure_cleans_spec_and_tmpfs
test_database_ca_drift_rejected
test_source_backup_producer_failure_not_published
test_source_change_during_backup_blocks_publication
test_partial_collision_does_not_remove_unowned_file
test_cli_closes_unused_key_descriptor_on_authority_failure
```

`DatabaseDescriptors` complete method names:

```text
test_payload_write_failure_closes_descriptor
test_partial_allocation_failure_closes_first_descriptor
test_permission_failure_closes_new_descriptor
test_profile_credentials_are_memfd_only_and_escaped
test_invalid_password_refused_without_values
```

Synthetic workflow fixtures use disposable actual files, root/private trust
guards, source identities, tmpfs and journals, but patch production path constants
inside tests only. They mock PHP/helper execution, UID transition, ACL-check
execution, process inventory, private crontab export, installed tool hashes,
GPG orchestration and DB production. A test runner models cache ownership;
private fixture ancestor traversal does not prove real PHP UID compatibility.
The synthetic report/TLS input explicitly is not actual host/DB review evidence.
No production override CLI is added. Descriptor methods exercise real anonymous
FD allocation/permissions/escaping/closure, with injected syscall failures and
synthetic values; they do not connect to a DB.

Existing real kernel tests for both selected boundaries and real synthetic GPG
password/truncation/producer/collision checks remain. New backup verification
failure tests exercise orchestration with mocks; they do not replace those real
stream tests. All original assertions and the leakage detector are retained.
The temp-inode regression additionally requires preserving the exact link when
directory identity is ambiguous. No test has been run in this implementation.

## 12. Exact expected totals and operator commands

| Selected backend | Retained pre-SEC05 methods | New SEC05 methods | Expected total, unexecuted |
| --- | ---: | ---: | ---: |
| Mount Namespace | 84 | 54 | **138** |
| Landlock | 62 | 54 | **116** |

Retained counts comprise 31 original harness methods, three backend-orchestration
methods and 28 adapter methods, with 20 kernel plus two parent-policy methods
additionally selected for Mount Namespace. Previous operator 56/56 and 34/34
results and leakage PASS predate the 28 adapter methods and SEC05B. They are not
results for these expected totals.

Only the operator executes these complete suites on a separately authorized
disposable compatible host. Each workspace below must not exist; use another
unique suffix for later runs. The trusted `/run` fixture parent must already be
canonical, root-controlled and tmpfs. No parent remediation or fallback occurs.

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec05b-20261222-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

Separately, on a host supporting Landlock ABI 3+:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec05b-20261222-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

The reported Production Linux 5.15 host lacks Landlock; that does not authorize
fallback or skipped-test acceptance. Mount Namespace requires the existing
platform/capability/AppArmor/mount_setattr/seccomp prerequisites. Unsupported
kernel tests fail closed and any skip makes the harness unsuccessful. These
commands authorize no VPS connection or Production/Staging operation. Harness
syntax checks are for the operator's later run; none were executed here.

## 13. Remaining blockers and prerequisites

1. Known `/var/www` ownership/mode and active `deploy:deploy` ownership fail the
   unchanged full-ancestor/source policy. No remediation occurred. Preparation
   and source backup remain refused. Independently approved DB-only backup can
   avoid active-source requirements, but not trusted tools/state/TLS/target proof.
2. Root-controlled tooling installation, tool/dependency hashes, state/output
   directories, existing coordination protocol/lock, complete launcher/writer
   inventory, exact Nginx target and full private root-crontab digest require
   fresh reviewed evidence. DRAFT examples establish none of them.
3. All 54 new methods and 28 earlier adapter methods remain unexecuted. New PHP,
   actual UID traversal/cache permissions, TLS/libpq/GPG/client versions, real
   kernel/AppArmor/capability compatibility and actual application/package boot
   under confinement remain unverified. No claim of syntax validity is made
   from execution; review here was textual only.
4. Read-only filesystem policy is not network/DB isolation. Independently review
   active/candidate autoload/provider/build behavior and existing read-only DB
   authorization before execution; unproven non-mutation must prevent prepared
   evidence. The native DB path requires independently verified Production
   target identity, valid TLS/profile bindings and existing approved credentials.
5. Source pre/post checks do not establish atomic source/DB snapshots. Backup
   stream verification does not prove restore. Isolated restore, credential/key
   availability, crash/orphan investigation and reboot recovery remain unresolved.
6. Financial admission/drain, persistent Production-only launch fencing through
   restart/reboot, in-flight job/request completion, shared-Supervisor isolation,
   actual FPM/Nginx identities, fresh post-transition verification and compatible
   rollback/forward recovery require separately authorized evidence/procedures.
   STOPPED, empty queues, absent PIDs, flock acquisition, HTTP 200 and review
   booleans do not establish financial completion. Manual cutover is not an
   exemption. No runtime transition sequence is supplied or enabled.

**SEC04D.3B remains BLOCKED.** Its planners/guards and operational blockers are
unchanged. No SEC04D follow-on compatibility or infrastructure work was performed.

## 14. Unchanged financial logic and execution confirmation

No application or financial runtime source, Scheduler task list/topology,
admission/reconciliation behavior, environment/APP_KEY identity or shared runtime
configuration was modified. Only the deployment/test/template/document inventory
above was edited.

Work consisted of local textual source/document inspection and file patches.
No tests, syntax-check commands, imports/AST parsing, deployment/application
scripts, Git operations, VPS connections, Production/Staging actions, service
operations, ownership/permission changes, actual secret reads, DB operations/
migrations, kernel/package changes or actual deployment were performed. The
operator alone executes later commands. Stop after implementation/reporting at
**SEC05B_IMPLEMENTED_PENDING_TEST**.
