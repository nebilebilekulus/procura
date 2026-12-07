# phpMyAdmin migration bundles for shared hosting

These files are a controlled alternative for the current hosting account, which has no SSH/CLI migration path. They are **not** used by the CLI migration runner.

## Rules

1. Use only against the dedicated PROCURA database, never the WordPress database.
2. Use an isolated disposable database for rehearsal where available. The current cPanel account has no separate staging host; do not claim that a local/test database is production staging. Production use requires a separately reviewed release decision and verified backup.
3. Take and verify a fresh database backup before applying any migration.
4. Inspect \`schema_migrations\` first. If the migration name is already present, do not run its bundle.
5. Apply only migrations the live target ledger proves are pending, in ascending order, one at a time. The list 0015–0019 is an inventory, not an instruction to import every file. Production migration 0019 is already applied; never import it again.
6. Each file contains the canonical migration SQL followed by an \`INSERT\` that records the SHA-256 checksum of the matching file in \`database/migrations/\`. The ledger insert is reached only after the DDL statements in that file have succeeded.
7. After each import, verify the corresponding \`schema_migrations\` row and the expected tables/columns before moving to the next file.
8. If phpMyAdmin reports any error, stop. DDL may have partially applied even though no ledger row was written. Inspect the actual schema and reconcile it before any retry; never blindly rerun the file.
9. After applying the specifically approved pending migration(s), run the protected browser deployment preflight. It must report that the database migration ledger exactly matches the release.
10. Do not import supplier workbooks or perform live catalog operations as part of migration execution.

## What the migrations change

- **0015** — adds supplier legal identifiers and customer/supplier flags; existing supplier rows are preserved.
- **0016** — creates supplier import staging tables; it does not write to the live supplier register.
- **0017** — grants \`catalog.manage\` to existing location-manager roles; it does not grant \`supplier.manage\`.
- **0018** — adds idempotency fields/index to delivery receiving.
- **0019** — adds user language preference and organization default language.

The checksum in each bundle is for the canonical source migration file, not the bundle file. If a source migration changes, regenerate and retest its manual bundle before use.


## Current production note

Migration `0019_language_preferences.sql` has already been applied to the production PROCURA database and multilingual functionality has been confirmed. Do not execute this bundle against production again. Production state for migrations 0015–0018 must be determined from the live `schema_migrations` ledger and schema inspection; do not infer it from branch or merge status. If a bundle fails, stop and reconcile possible partial DDL before any retry.
