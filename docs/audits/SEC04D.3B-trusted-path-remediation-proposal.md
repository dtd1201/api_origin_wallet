# SEC04D.3B trusted-path remediation proposal

Date: 2026-12-22. **Proposal only; not approved or executed.**

Deployment remains blocked. This proposal addresses the two known ownership
failures; it does not establish safe Scheduler installation, shared Supervisor
fencing, financial drain or Production confinement compatibility. See the
[runtime-adapter report](SEC04D.3B-production-runtime-adapters.md).

The policy in `deploy/lib/safety.py:72` requires the trusted object and every
ancestor to be root-owned and free of group/other write bits. It also requires
canonical paths without symlink traversal (`safety.py:64`). The active release
now explicitly passes this policy in `deploy/lib/manifest.py:52`. No exception,
automatic repair or alternate policy was introduced.

| Exact path | Supplied current metadata | Failure | Proposed metadata | Exact rollback metadata from supplied evidence |
| --- | --- | --- | --- | --- |
| `/var/www` | `0775 deploy:www-data` | Nonroot owner and group write on an ancestor of the release root and active release. | `0755 root:www-data` | `0775 deploy:www-data` |
| `/var/www/origin_wallet_releases/va02-discovery-20261221` | `0755 deploy:deploy` | Active directory has a nonroot owner. | `0755 root:deploy` | `0755 deploy:deploy` |

These are individual directory changes only. The proposed group selections
preserve each observed group; the strict policy requires UID 0 and no `0022`
bits, rather than requiring group root. No recursive chmod/chown is proposed.
The supplied metadata is not a substitute for a fresh private metadata snapshot.
Resolve and record numeric UIDs/GIDs before preparing exact operator commands;
account names must not silently resolve to different IDs at execution/rollback.

`/var/www/origin_wallet_releases` is already reported `0755 root:root`. No change
to that directory is proposed. No ownership change to a file within the active
release, shared storage, a Staging directory or another release is authorized by
this proposal. Active descendants still need separate read-only review: changing
the active directory owner alone does not make deploy-owned child code immutable
or satisfy the existing builder-isolation check in `controller.py:116`.

The application writes to `/var/www/origin_wallet/storage`, reported
`0775 deploy:www-data`, beneath `/var/www/origin_wallet`, also reported
`0775 deploy:www-data`. Leave both unchanged. They are intentionally writable
runtime paths, not appropriate trusted package/tool/state roots. Runtime caches
and logs retain their separately verified write requirements; this proposal does
not move them or change their permissions.

Changing these two directories to `0755` preserves ordinary traversal/read access
for www-data and deploy. It removes deploy's ability to create, remove or rename
immediate entries in `/var/www` and in the active directory. Already writable
descendants remain writable according to their own metadata. Production repair,
release packaging and deploy-user workflows may rely on the removed directory
write access. Staging deployment workflows may also rely on creating or renaming
entries in `/var/www`, even though no Staging entry is a proposed target. Review
these effects before separately approving remediation; runtime traversal alone
does not prove operational compatibility.

Before any approval, a separately authorized private read-only inspection must:

1. Capture exact device/inode, owner/group IDs, modes, ACLs/default ACLs, relevant
   xattrs, symlink targets and mount layout for these directories and ancestors.
   Confirm identities still match the supplied paths and record rollback metadata.
2. Inventory deploy/www-data/root access and every deployment/repair workflow
   using `/var/www` or the active directory, including effects on Staging.
3. Check child code, cache, ciphertext, storage-link and tool/package/state/backup
   paths against their existing guards. Do not read dotenv or configuration values.
   Identify additional failures separately rather than enlarging this proposal.
4. Review ACL implications and outstanding writers. Mode/owner changes do not
   revoke open descriptors, stop processes, remove unsafe ACLs or prove isolation.
5. Define a separately approved maintenance/rollback plan, verify numeric IDs,
   and reconfirm both directory identities immediately before a change. No
   financial execution or service operation follows automatically.

If separately approved remediation must be rolled back, restore the exact two
ownership/mode pairs in the table after identity revalidation, plus any ACL/xattr
metadata explicitly changed under that later approval. No recursive rollback is
proposed. Restoring the supplied old metadata restores the trust failures:
deployment must remain blocked, with no automatic resume or guard bypass.

A different root-controlled candidate directory under `/opt` could avoid the
`/var/www` ancestor for new files in isolation. It cannot fix trust in the existing
active release, and the manifest locks releases to
`/var/www/origin_wallet_releases` (`manifest.py:49`). It would require architecture
review outside this task. No alternative candidate root, symlink alias or bind
mount workaround is implemented or proposed as a way around the guards.

No ownership commands, tests, syntax checks, Git operations, VPS connections or
Production/Staging operations were performed. Actual remediation requires
separate operator approval.
