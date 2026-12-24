# SEC04B — encrypted environment deployment implementation

Date: 2026-12-22, Asia/Bangkok.

**Status: SEC04B_IMPLEMENTED_PENDING_TEST.** Local deployment tooling, disposable
fixtures and documentation are implemented. No test, syntax-check command,
application CLI, deployment script, Git operation, migration, network/VPS
connection or service operation was executed. No real secret values were read.
SEC04C has not begun. This status does not approve Production deployment.

## 1. Scope and baseline

Repository: `/home/dtd1201/projects/api_origin_wallet`.

The supplied current Production release remains
`/var/www/origin_wallet_releases/va02-discovery-20261221`. Its actual runtime
references, topology, keys, seven-task inventory and SEC01–SEC03 backup evidence
were not independently verified in this implementation phase.

The existing explicit release directories, shared storage
`/var/www/origin_wallet/storage`, PostgreSQL, Laravel environment encryption key,
GPG password and Production policies are retained. No Docker deployment,
external secret manager, database or service infrastructure was introduced.

## 2. Complete changed-file inventory

Paths below are relative to the repository root. There are 20 new files and nine
modified files. Existing Nginx, FPM, Supervisor and environment templates were not
modified; the new runtime manifest is an unusable DRAFT example.

| File | Change and responsibility |
| --- | --- |
| `deploy/scripts/prepare_release.sh` | New: isolated operator entrypoint for candidate preparation. |
| `deploy/scripts/backup_release.sh` | New: separate release/database backup entrypoint. |
| `deploy/scripts/cutover_release.sh` | New: separately approved cutover entrypoint. |
| `deploy/scripts/rollback_release.sh` | New: separately approved compatibility-gated rollback. |
| `deploy/scripts/retire_release.sh` | New: separately approved release retirement. |
| `deploy/scripts/recover_preparation.sh` | New: abandoned preparation cleanup without accepting/deleting candidate. |
| `deploy/lib/controller.py` | New: phase gates, candidate construction, identity checks, configuration preparation/revision, state and dispatch. |
| `deploy/lib/safety.py` | New: locking, permissions, canonical paths, strict archives, process isolation from inherited environment, protected descriptors/tmpfs, atomic state and fingerprints. |
| `deploy/lib/manifest.py` | New: locked architecture and operator evidence/approval validation; rejects DRAFT and shared writer services. |
| `deploy/lib/encrypted_environment.php` | New: Laravel-compatible decrypt/encrypt-and-verify, existing descriptor key and independent plaintext tmpfs checks; no key output. |
| `deploy/lib/build_config.php` | New: candidate-only proxy/path gate, package discovery and configuration-cache build. |
| `deploy/lib/validate_release.php` | New: fresh cached boot, secret-free configuration comparison material, routing/scheduler projections and bounded read-only database/schema verification. |
| `deploy/lib/database_connection.php` | New: cached PostgreSQL connection projection exclusively into a private memory descriptor, without application boot. |
| `deploy/lib/backups.py` | New: streaming GPG AES-256, producer checks, independent complete-stream verification and no-overwrite evidence/finalization. |
| `deploy/lib/runtime.py` | New: manifest-bound service transitions, production cron fence, process/cgroup inventory, partial recovery and protected retirement. |
| `deploy/templates/production-runtime-manifest.json.example` | New: explicit DRAFT schema; no invented live references, approvals or isolation evidence. |
| `deploy/tests/fixtures.py` | New: synthetic archive, state, preparation and process-adapter fixtures. |
| `deploy/tests/run.py` | New: 29 disposable test methods plus aggregate synthetic-secret leakage detection. Not executed. |
| `docs/encrypted-environment-deployment.md` | New: authoritative phase workflow, manifest/approval formats, operational command forms, recovery, SEC04C commands and limitations. |
| `docs/audits/SEC04B-encrypted-environment-deployment-implementation.md` | New: this report. |
| `deploy/scripts/bootstrap_vps.sh` | Modified: early encrypted-install/shared-storage guards; no deletion of nonempty clone targets. Initial fresh-install flow otherwise retained. |
| `README.md` | Modified: replaces obsolete in-place deployment checklist and identifies historical cron example. |
| `DEPLOYMENT.md` | Modified: routes encrypted installations to SEC04 and limits old commands to initial installation. |
| `docs/vps-deployment-api.originwallet.asia.md` | Modified: obsolete plaintext, cache, permission and bootstrap command warning; updated authoritative link. |
| `docs/nium-va-production-release.md` | Modified: marks incompatible historical operational blocks superseded; retains financial safety contracts. |
| `docs/pre-deploy-checklist.md` | Modified: distinguishes initial-install checklist from encrypted Production release preparation. |
| `docs/airwallex-frontend-handoff.md` | Modified: replaces active optimizer instruction with encrypted configuration revision. |
| `docs/frontend-api.md` | Modified: replaces active optimizer instruction with approved configuration revision/recovery guidance. |
| `docs/nium-go-live.md` | Modified: replaces active clear/rebuild instruction with candidate configuration preparation. |

## 3. Unified operator workflow and phase boundaries

1. Later phase: establish actual read-only Production runtime evidence and approve
   the root-controlled manifest. Repository templates never establish live paths.
2. Authenticate a reviewed package digest through an independent trusted channel.
3. Prepare one unique candidate at its permanent absolute path. Do not update the
   active release, execute active Composer, migrate, seed or rotate keys.
4. Reuse unchanged ciphertext, or explicitly approve a protected temporary
   configuration revision using the same key.
5. Build candidate-local config, remove plaintext and validate fresh cached boot,
   configuration/policies, read-only DB connectivity/schema, routes and scheduler.
6. Run separate release and database backup operations. Both verified records
   must exist before cutover.
7. Create a fresh, digest-bound cutover approval; separately confirm the operation
   and drained-writer/provider evidence at the terminal.
8. Cut over only inventoried Production references under the existing scheduler
   flock and persistent cron fence; validate new runtime/reference identity,
   worker status and public HTTP 200 before restoring scheduling.
9. If required, use a new explicit compatibility-gated rollback approval.
10. Retire a specifically selected unreferenced backed-up release only through
    its separate fresh approval and terminal confirmation.

There is no unattended combined operation. Neither cutover nor rollback invokes
retirement. No database restoration implementation is provided.

## 4. Secret handling

- Hidden `/dev/tty` entry or pre-opened private pipes; secrets are never argument
  values, source constants, persistent environment files or exported child
  environment variables. Unknown CLI argument values are not echoed on errors.
- Restrictive umask, core dumps disabled, shell tracing disabled, sanitized child
  environments, process output suppressed or captured into private memory.
- Verified tmpfs, private directories/files, candidate-only temporary `.env`
  symlink, no shell sourcing of dotenv and no disk fallback. The PHP decryption
  helper independently checks the plaintext path's tmpfs/private-directory gate.
- Laravel's existing encryption implementation, key/cipher and authenticated
  round-trip verification. Native `env:encrypt` is avoided because it emits keys.
- Changed configuration requires explicit approval, a reviewed editor, preserved
  previous ciphertext, verified persisted encryption and exact configuration
  difference approval. Protected financial/encryption/storage/lock configuration
  equality cannot be bypassed by a generic configuration approval.
- Final `.env.encrypted` is `0600 root:root`; final configuration cache is
  `0600 www-data:www-data`. Neither is made broadly readable for convenience.
- Password-bearing libpq data uses memory descriptors and escaped pgpass data;
  GPG uses private descriptor input, isolated tmpfs state and disabled symmetric
  passphrase caching. Raw exceptions, SQL errors, secrets and subprocess output
  are not printed to operators.

The temporary editor is intentionally an operator interface. Its local backup,
swap/history/plugins and any terminal recording require review; no default editor
is silently selected. Memory deletion/zeroization guarantees are not claimed.

## 5. Candidate isolation

Exclusive deployment locking, strict archive validation before extraction,
no-overwrite candidate/state creation and held-inode package verification protect
construction. Archive members cannot supply links, plaintext environment files,
storage trees or prebuilt bootstrap caches. The code freezes only the candidate
and copies only approved private configuration over reviewed package placeholders.

Dependencies must match production lock metadata exactly. Optional Composer
installation is candidate-only, script/plugin disabled and rejected if the build
identity can write the active release. Approved packaged dependencies avoid that
branch. All cache target overrides are pinned to the candidate; dotenv path
overrides are rejected before building. No shared cache flush is performed.

Active and candidate identities, permissions, shared-storage links and effective
configuration are rechecked before acceptance/cutover. This protects tooling
actions and detects unexpected writes. Landlock confines dependency preparation
writes to candidate/temporary Composer paths, config building to candidate cache,
and fresh validation/connection projection to no filesystem writes. There is no
fallback without this boundary. Network and database access are not sandboxed;
malicious trusted application/bootstrap/dependency code remains outside its
guarantees. Code/package review remains required.

## 6. Validation and scheduler preservation

The validator checks PHP/platform/Laravel compatibility, Production environment,
debug disabled, application encryption identity, required provider-field presence,
queue/cache/locks/storage, private authorization, admission/pause configuration,
cache permissions/absence of plaintext, fresh boot and expected route matching.
Only names and PASS/FAIL outcomes are displayed; comparisons use internal
fingerprints of active and candidate effective configuration.

Database verification is a bounded PostgreSQL read-only transaction. It queries
connectivity, the migration ledger and schema metadata, then rolls back. It reads
no financial table contents and performs no repair, migration or provider request.

All seven approved scheduler command identities are fixed. Active/candidate
projections compare frequencies, timezone, effective known configuration
conditions, callback source fingerprints, environment/maintenance restrictions,
overlap expiry, one-server behavior and exact mutex identity. Arbitrary callbacks
are not evaluated; scheduled commands never run. Persistent cache/lock
configuration, the existing scheduler flock and VA-discovery lock are preserved.
Unexpected scheduler changes block acceptance and require separate operator review.

## 7. TRUSTED_PROXIES gate and proposed source change

No edit was made to `bootstrap/app.php` or any runtime configuration file. The
tool compares temporary dotenv proxy input with the verified service source and
active/candidate effective middleware fingerprints after a cached fresh boot.
Current FPM/worker/scheduler environment evidence is mandatory. Historical absence
of `TRUSTED_PROXIES` is not promoted into current fact.

If the gate cannot pass without a runtime source change, the separately proposed
change is: add a cached trusted-proxy configuration entry and read it through
`config()` in the bootstrap middleware callback instead of direct `env()`.
That proposal was not implemented. Separate approval is required before any such
edit; the current implementation fails closed without changing behavior.

## 8. Backup verification

GPG AES-256 receives a streaming release archive or PostgreSQL tar dump. No
persistent plaintext archive/dump is created. The producer's full original SHA-256
and byte count are computed during encryption. Every producer/encryption status
must succeed. A separate GPG process decrypts through EOF, verifies ciphertext
integrity, validates archive members/required structure and compares the original
digest/count. A wrong password, truncated stream, structural error or failed
producer blocks acceptance.

Ciphertext starts as a protected unique partial. Atomic hard-link finalization
cannot overwrite an existing target. Verified evidence and recovery journals are
restricted and tied to active/candidate/manifest identities. Original backups and
source files are never removed. The 31 historical encrypted backups are untouched.

The release archive includes secrets such as private config and runtime cache,
therefore it is encrypted even if much of its source is public. Shared-storage
data is not followed into that source archive; retain its separately approved
backup policy. Decryption/structure verification is not a database restore drill.

## 9. Cutover, rollback and retirement safeguards

Actual VPS evidence must establish the manifest before any operational use.
Dedicated Production FPM/Supervisor/additional writer units are required; Staging
references and shared writer services are rejected. Local launch configuration and
process/cgroup checks supplement, but do not replace, complete operator inventory.

Cutover holds the existing scheduler flock and additionally persists a comment-only
fence in the single inventoried Production cron file. That fence survives lock
release after failure. It drains the configured worker group, stops/masks old
writers, rejects unclean or remaining execution and requires a separate drained
evidence confirmation. It never stops PostgreSQL or host cron.

Only expected release-prefix occurrences are replaced atomically, preserving
unrelated service settings. Nginx/FPM configuration and Supervisor parsing are
validated before activation. New process identity, reference identity, public
health and RUNNING worker status are checked before enabling scheduling last.
No application version endpoint was invented; HTTP 200 alone is not code identity.

Rollback first fences candidate writers, repeats compatibility/schema/current
financial-authorization checks and restores exact saved previous references and
the matching existing cache. It never restores a database, rolls back migrations,
clears financial locks/evidence, replays requests or restores stale authorization.
Unknown compatibility requires forward recovery.

Retirement checks explicit target selection, active/storage exclusion, services,
processes, mountinfo including bind mounts, safe symlinks, matching verified backup
and fresh operator approval. It journals a tombstone rename and uses fd-safe
deletion without following shared-storage links. It is never automatic.

## 10. Failure and interruption recovery

| Failure | Implemented outcome |
| --- | --- |
| Digest/archive/candidate collision | Reject; no active mutation or overwrite. |
| Invalid key, invalid dotenv, unavailable tmpfs | Reject preparation; no replacement key or disk fallback. |
| Cache build/validation/proxy/config policy failure | Remove temporary link/plaintext; retain rejected candidate and named failure stage. |
| Handled interruption | Cleanup protected temporary state and persist failed phase. |
| SIGKILL/reboot during preparation | Journal-bound recovery rejects live preparation processes, cleans only known RAM state/link and marks rejected. |
| Backup producer/GPG/decryption/hash failure | Delete partial on handled failure; preserve originals and record failure. |
| Crash after backup finalization | Artifact without verified evidence is not accepted or overwritten. |
| Partial cutover or activation failure | Keep scheduler fenced, attempt to stop/mask all Production writers, preserve reference snapshots and last stage. |
| Failed scheduler/service fence | Explicit recovery flag; immediate operator intervention required. |
| Changed schema/current authorization or damaged rollback evidence | Refuse rollback before activating historical code. |
| Interrupted retirement | Persist selected target/tombstone/stage; require operator recovery, never automatic continuation. |

No code claims cleanup on uncatchable signals or forensic erasure. Recovery never
guesses service/reference state or automatically restarts financial execution.

## 11. Authored test inventory — unexecuted

The disposable harness has 29 test methods and an aggregate leakage detector:

- Python/PHP/shell parsing without application/bootstrap execution.
- Traversal/absolute paths, links, special files, environment/cache payloads,
  digest rejection and candidate destination collisions.
- Ciphertext reuse, active sentinel isolation, inherited cache-path contamination,
  configuration permissions, failed build cleanup and abandoned/interrupted RAM
  preparation recovery; persistent-disk fallback rejection.
- Proxy, scheduler, schema, authorization and routing mismatch rejection; exact
  configuration-revision approval, environment sanitization and exclusive locks.
- Actual Laravel Encrypter correct/incorrect synthetic keys and verified revision,
  using only autoloaded libraries rather than a real application boot.
- Actual GPG correct/incorrect synthetic passwords, truncation, producer failure
  and existing/race-created backup destination rejection.
- Disposable atomic reference updates and injected partial cutover controller
  failure, persistent scheduler fencing and recorded recovery stage.
- Rollback rejection before service calls, active/shared-storage retirement
  rejection, symlink target preservation and mountpoint rejection.
- Staging-reference rejection and DRAFT manifest refusal.
- Canary-secret absence from captured diagnostics/helper output and relevant
  state/ciphertext. Raw test failure buffers are not emitted.
- Linux Landlock ABI-3 write confinement: permitted candidate-cache writes succeed
  while a synthetic active/shared target is denied. No unrestricted fallback.

No tests run real services, access a database, make HTTP/provider requests or use
Production/Staging configuration. Full real-system adapter and restore rehearsals
remain additional operator acceptance work, not claimed by mocked tests.

## 12. Exact SEC04C operator command

Only after separate SEC04C authorization, the operator may run:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py --workspace /tmp/sec04c-encrypted-deploy-20261222-a --ram-root /dev/shm
```

Use a new direct `/tmp/sec04c-*` directory; the harness refuses an existing path,
creates it privately and removes it on completion. It requires root solely for
synthetic ownership cases, a verified tmpfs root, PHP/Composer autoload libraries
and local GPG utilities. It does not execute application CLI, deployment scripts,
Git, migrations, service commands, or any real financial operation. The source
syntax checks themselves have not been executed during SEC04B.

## 13. Remaining blockers and unverified assumptions

1. All syntax and behavioral tests are pending. Implementation is not represented
   as production-ready or validated by successful test execution.
2. Actual runtime manifest, reference hashes/counts, dedicated-unit isolation,
   included programs/pools, service parser compatibility and complete writer
   inventory require later read-only operator evidence.
3. The strict existing-flock adapter may reject the actual cron format or lock
   permissions. Do not rewrite the existing mechanism or infer a new pathname;
   review the adapter against actual evidence first.
4. Effective trusted-proxy sources and the exact seven tasks/conditions/mutexes
   require current verification. No runtime compatibility fix is preauthorized.
5. Private Production authorization/configuration handoff is unknown locally;
   source defaults are never assumed sufficient. Changes block compatibility.
6. Active bootstrap manifest presence, source ownership, build-user isolation,
   root-controlled paths, PHP extensions and exact locked dependency packaging
   require confirmation. Landlock ABI 3 or newer on x86_64/aarch64 is required;
   kernel support is unverified and failure blocks preparation/validation.
   Guard failures are not permission-repair authorization.
7. Read-only PostgreSQL metadata permissions and operational connect/timeouts,
   PG client/server compatibility, GPG behavior and actual restore readiness are
   unverified. Shared-storage backup policy remains separately required.
8. Webhook window/recovery handling, unresolved provider execution review,
   financially compatible rollback and release retention decisions remain
   operator responsibilities. Process disappearance/HTTP 200 is insufficient.
9. Root/runtime access to cached secrets, shared runtime UIDs, hostile trusted code,
   swap/snapshots/memory inspection and forensic deletion limitations remain.

## 14. Scope confirmation

No edits were made under application runtime source directories `app`, `config`,
`routes`, `bootstrap` or `database`, or the existing application test suite.
Nium, Dynamic/Standard Payout, VA, beneficiary, onboarding, ledger and
reconciliation behavior was not changed. Existing financial/admission logic and
`TRUSTED_PROXIES` runtime source are unchanged.

No Production or Staging operations were performed. No actual key/password or
environment contents were read. No deployment/application CLI, test, syntax-check,
Git, migration or service operation was executed. The working-tree implementation
and report are the sole result; stop here pending operator review and SEC04C.

**SEC04B_IMPLEMENTED_PENDING_TEST**
