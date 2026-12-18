BF34 Production source baseline

This source baseline comes from the Operator-verified BF34 Production snapshot captured on 2026-12-18. It contains 762 captured source files, including 95 active migration source files. Git retains development infrastructure in addition to the deployed source set.

The Standard HK/BH USD SWIFT configuration committed to Git uses a disabled default and null authorization. Approved live configuration and its supporting evidence are maintained privately by the Operator. Source synchronization must never overwrite live authorization or copy credentials, identifiers, environment files, config caches or customer evidence into Git. This synchronization does not deploy or activate anything.

The existing Production migration ledger has 97 entries, including two historical batch-23 migrations absent from current active source: 2026_10_30_230000_create_nium_payout_pilot_authorizations_table and 2026_10_30_231000_allow_explicit_uncapped_nium_pilot_authorization. Original source is preserved separately from commit dfa99c5663d5d32cdfb4873f5b84701d5f9583a5. Neither file is automatically restored to active migrations, and Pilot runtime is not restored.

The current 95 migration files have no direct dependency on the historical Pilot table. Fresh migration-only installation has not been verified and cannot be claimed schema-identical to Production: it omits the historical table and its financial audit history. Before fresh-install/schema-parity support, approve a separate historical migration archive or sanitized schema-baseline policy. Do not backfill rows, run historical migrations or roll back Production as part of source synchronization.

Unfinished Dynamic/payment work and verification evidence are preserved separately. Their presence in backup does not authorize merging them into this Production source baseline.
