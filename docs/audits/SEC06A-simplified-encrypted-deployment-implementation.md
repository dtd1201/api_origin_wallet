# SEC06A — Simplified encrypted deployment implementation

Date: 2026-12-22. Status: **SEC06A_IMPLEMENTED_PENDING_TEST**.

Implemented the approved SEC05D boundary: one fixed operator entrypoint for
independent encrypted backup, inactive candidate preparation, validation and
bound preparation recovery. Manual cutover stays outside the helper. Existing
SEC05B authorities, schemas, orchestration and regression methods remain.
No tests, syntax checks or operational actions were performed in SEC06A.

## Files and implementation

| File | Change |
| --- | --- |
| `deploy/lib/simple_workflow.py` | NEW: small settings interface, four fixed phases, descriptor-relative application-data access, nonroot PHP, RAM cache staging, publication, private journal and recovery. |
| `deploy/scripts/simple_deploy.sh` | NEW: tracing disabled, private umask, core dumps disabled, isolated Python entrypoint. No executable permission change performed; invoke with `bash`. |
| `deploy/tests/simple_cases.py` | NEW: 32 focused disposable methods. |
| `deploy/templates/simple-settings.json.example` | NEW: disabled nonsecret settings example; unresolved review/TLS values deliberately refuse. |
| `deploy/lib/encrypted_environment.php` | ADD fixed nonroot `decrypt-capture` mode using the existing Laravel decrypt/format handling. Old file-output/encryption modes and their tmpfs checks remain. |
| `deploy/lib/build_config.php` | ADD `sec06.build.v1` staged-output mode with nonroot/review checks, exact five cache pins, bounded expected inventory and recursive rejection of temporary config dependencies. Old final-cache mode remains. |
| `deploy/lib/backups.py` | ADD `verified_stream` leaf wrapping existing encryption, full independent verification and private GPG-agent cleanup. Existing SEC05B/legacy orchestration and TLS policy are unchanged. |
| `deploy/tests/run.py` | ADD import/suite registration only; keep every prior method/assertion, kernel suite and leakage detector. |
| `docs/encrypted-environment-deployment.md` | Lead with the simple interface, settings, command forms, prerequisites and current complete-suite commands; preserve labeled SEC05B/history. |
| `docs/audits/SEC06A-simplified-encrypted-deployment-implementation.md` | NEW: this report. |

Five new and five modified files. No application, financial, vendor, confinement,
runtime-adapter or service-configuration file was changed. No existing release
ownership or permission change occurred.

## Essential safeguards and reused components

The new `Tree` opens every application directory component with directory/
no-follow flags, pins identities, rechecks the chain, and performs reads,
extraction, copies and link operations relative to those descriptors. Read opens
check regular type/single-link identity and use nonblocking opens to avoid FIFO
substitution. Only the known `/var/www` ancestor accepts the reported
`deploy:www-data 0775`; this is a local application-data policy. Global
`trusted()` and both confinement implementations are unchanged. Existing
deploy-owned source is data, never privileged PHP code. Supported owners and
safe types/modes/links remain checked without a comprehensive ACL/root-ownership
remediation project.

Package extraction reuses `safety.archive_members` validation, a held hash-checked
package stream and descriptor-relative output. Production dependency metadata
must match the lock and exclude dev packages. Only new candidate objects receive
group/read metadata; existing source/storage/parents are not rewritten. The
root-private settings, installed tooling, package input, lock/state and output
paths keep trusted ancestry. Settings bytes and source/package/backend/resource
identities bind each operation's one private atomic journal.

Bootstrap/provider review is required before both build and validation, bound
in the settings to the exact active tree identity and allowed package digests.
Existing read-only DB validation authorization is also required before either.
These are release-review prerequisites, not automatic proofs of non-mutation.
The active hash format matches existing `safety.tree_identity`, using safe reads;
the package digest is ordinary archive SHA-256. Review settings between distinct
operations, not during a bound preparation/validation/recovery lifecycle.

PHP always uses the existing nonroot runtime UID through the existing `Runner`.
Decryption has no filesystem write roots and writes only to the launcher's
private captured memfd; the helper checks nonroot execution and private anonymous
root-owned output. It neither reads masked procfs nor exposes plaintext on a
terminal. The parent verifies `/run` tmpfs and writes the private dotenv. The
existing ciphertext is copied byte-for-byte as root:root `0600`, and the existing
key uses protected input/descriptor cleanup. No encryption or new key is invoked.

The actual final candidate is used as the application base. Its temporary dotenv
link points only to the exact recorded RAM file. All five cache paths point to
one private RAM cache during build, the sole write root. Expected regular caches
are copied as bytes to the inactive candidate as runtime:runtime `0600`; generated
PHP is never evaluated by root. Required caches are config/services/packages;
routes/events are not explicitly generated. Parent output checks bound each
file to 4 MiB and reject temporary path bytes; nonroot PHP also recursively
checks config/manifest values. Cleanup validates all resource identities and
known inventory before unlinking the bound dotenv link or deleting RAM files.
Ambiguity/live users prevent success. No prefix deletion or uncertain-process
kill is added. If the exact recorded RAM directory is already absent after
reboot or completed cleanup, recovery removes no directory, requires any
remaining dotenv link to match its recorded identity/target, and retains the
rejected candidate. The recovery regression covers both stale cleanup state and
RAM loss leaving a broken persistent link.

Validation starts fresh active/candidate PHP processes with five final cache
pins, no key/dotenv and no filesystem write roots. It reuses existing protected
APP_KEY/financial/database/queue/cache/storage comparisons, route/Scheduler checks
and bounded authorized PostgreSQL validation. Legacy comparison stdout is
privately captured. Successful cleanup/validation records `prepared_only` with
`runtime_transition_authorized=false` and `financial_drain_verified=false`.
Rejected/cleanup-failed candidates are never accepted automatically.

Backups are independent of candidate state. Source tar production reads pinned
source/ciphertext/runtime cache plus selected Production references, does not
follow shared storage, and performs pre/post identity checks. Scope is explicitly
incomplete for host references and is not an atomic source/DB snapshot. DB backup
uses the existing fixed native profile producer, clean environment, protected
existing password and immediately owned anonymous credential descriptors.
Both kinds reuse GPG streaming, complete independent decrypt-to-EOF/structure/
original-digest/byte-count verification, exclusive partial creation, exact-owned
partial cleanup and no-replace ciphertext publication. No persistent plaintext
archive/dump or PHP credential projection is introduced. Publication without a
successful journal result is `orphan_published`, not an accepted backup.

Existing cooperative lock and private supported root `crontab -l`/reference/
process checks reconfirm candidate inactivity. The helper never installs cron,
acquires the Scheduler execution flock, changes runtime references or manages
services. Fixed error allowlists suppress arbitrary exceptions/raw buffers;
private state contains fingerprints, not dotenv/key/password/config values.

## Operator workflow

1. Install reviewed tooling separately and complete the one root-owned `0600`
   settings file, including normal package/bootstrap review and the actual
   compatible existing DB TLS/authentication profile. Existing private state/
   output directories and cooperative lock must already exist. Enable only the
   completed settings. No per-run approval document framework is needed.
2. Run `simple_deploy.sh backup` separately for source and database; review each
   private `verified` journal and encrypted artifact before deployment.
3. Run `prepare` for one reviewed packaged archive/digest and unique final release;
   supply only the existing environment key through protected input. Require
   `built_unvalidated` and completed plaintext/link cleanup.
4. Run `validate` with the same settings/operation ID, no encryption key. Require
   `prepared_only`; failures reject the candidate. Use `recover` only for an exact
   bound incomplete preparation, original settings, inactivity and terminal
   `RECOVER <operation-id>` confirmation. Recovery retains a rejected candidate.
5. Stop the helper. Perform separately authorized existing manual financial-safe
   Production cutover and scoped runtime verification. Leave topology/Staging
   untouched. SEC04D.3B automatic transition adapters remain BLOCKED.

Exact command forms are in the updated runbook. Journal location is
`/var/lib/origin-wallet-operator/preparation/simple-<operation-id>.json` for either
operation kind. Keep identifiers unique. Settings changes invalidate old state;
preserve the original settings for its reviewed recovery rather than relabeling
journals. Unknown/unbound crash resources and failed backup/orphan recovery
require separate operator investigation.

Normal boot reads persistent config/services/packages caches at the final release
path; it does not decrypt `.env.encrypted`. Config cache necessarily contains
APP_KEY and other runtime secrets under restricted permissions. No key storage,
boot-time prompt or service hook is added. Fresh-process validation without RAM
dependency is implemented; actual VPS reboot/service startup remains unverified.

## Regression inventory and exact operator commands

Static source inventory: **32 new methods**; expected complete counts are
**170 Mount Namespace (138 + 32)** and **148 Landlock (116 + 32)**. None has been
executed here. Previous 138/116 PASS and leakage PASS are operator-supplied baseline
results, not results for the modified complete suite.

Coverage comprises settings privacy/duplicates/unknown fields; disabled settings;
bootstrap/package/DB-boot authority; nonroot PHP, RAM cache pins and unchanged
ciphertext/active identity; persistent cached boot without key; APP_KEY mismatch;
decrypt/build/validation cleanup; cache path leakage and substituted links;
candidate collision; no-follow ancestor/inode substitution; live/promotion refusal;
exact recovery and ambiguous inode preservation; explicit SSL/target/refused
unreviewed DB policy; independent source/native DB backups; producer/verification/
collision/orphan failures; sanitized diagnostics and unused input FD closure.

There are **29 synthetic workflow methods**, **two real PHP transport/root-refusal
methods** using synthetic classes/input, and **one real selected-kernel write-denial
method**. The latter gives the runtime UID ordinary file write permission on
sentinels so DAC cannot substitute for confinement. Tool installation, PHP build/
boot, process/crontab inventory and native DB/GPG orchestration are mocked in the
synthetic cases. Existing real Laravel encryption, GPG password/truncation and
both confinement suites remain. These additions do not prove actual application,
PostgreSQL, cold boot or Production-kernel compatibility. No test is skipped.

Operator only, on a separately authorized disposable compatible host, with each
workspace new and `/run` already a trusted tmpfs fixture parent:

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a-20261222-mount-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend mount_namespace
```

```bash
cd /home/dtd1201/projects/api_origin_wallet
sudo /usr/bin/python3 -I -B deploy/tests/run.py \
  --workspace /tmp/sec04c-sec06a-20261222-landlock-a \
  --ram-root /dev/shm --trusted-fixture-parent /run \
  --confinement-backend landlock
```

## Genuine remaining blockers

- The actual DB authentication and SSL mode are unknown despite observed TLS.
  DB backup refuses until a root-private explicitly reviewed compatible profile
  is selected. Only the verified `127.0.0.1:5432/origin_wallet/origin_wallet_user`
  target is supported. `require`, `verify-ca` and `verify-full` are accepted;
  prefer/allow/disable/unknown modes are refused. No existing verification policy
  may be downgraded. Required existing CA/cert/key files must be supplied for
  the selected policy; no CA/role/grant/server change is implemented.
- Source has been reviewed textually only. All new syntax, real nonroot PHP
  staging, output-location compatibility, PHP POSIX availability, installed tool
  trust, actual provider behavior/DB non-mutation and selected kernel compatibility
  require operator validation. The example is deliberately disabled/unapproved.
- Existing account coordination, canonical Nginx target and actual launch
  references must be correct. Descriptor handling does not isolate a compromised
  root/deploy account or unrelated hostile writers sharing the runtime UID.
- SIGKILL/power loss can leave resources before identity journaling; those refuse
  automatic guessing. Private GPG cleanup refuses unexpected/live agent resources.
  An orphan ciphertext is not accepted; stream verification is not restore proof.
- Normal reboot requires persistent readable final caches, correct existing
  FPM/worker/Scheduler references and persistent proxy input. Actual reboot and
  financial-safe manual cutover are still operator work; preparation does not
  attest drain, restore success or rollback compatibility.

No comprehensive source ownership remediation is required by the new boundary.
No tests, syntax checks/imports, Git, VPS, Production/Staging, service, permission,
secret-read, DB, package/kernel or deployment operations occurred. Application
and financial business logic, vendor source and runtime topology remain unchanged.
