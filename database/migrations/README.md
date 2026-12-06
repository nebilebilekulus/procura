# Database migrations

- Migration files are ordered and immutable after being applied.
- Run migrations only against the dedicated PROCURA database.
- Take and verify a database backup before the first schema installation.
- Record each applied migration in a schema_migrations table (created by the migration runner).
- Never execute a migration against the WordPress database.
- Review every migration before applying it to production.


## Organization password policy

- `0014_organization_password_policy.sql` creates per-organization password policy settings. The default is a minimum of 4 characters and no added complexity requirements.
- Review and apply this migration through the documented cPanel/database administration process for the dedicated PROCURA database. Back up first and verify the migration record; do not run it against production until the deployment step is deliberately scheduled.



## Supplier registry and catalog permissions (PR #12)

The following migrations are merged into `main` through PR #12. Merge status does not establish production application; inspect the live ledger and schema before deployment:

- `0015_supplier_legal_registry.sql` — adds supplier legal identity and classification fields (PIB, registration number, JBKJS, VAT registration, customer/supplier flags) and indexes.
- `0016_supplier_import_staging.sql` — adds organization-scoped staging structures for reviewed supplier imports, including match-reason metadata.
- `0017_location_manager_catalog_management.sql` — grants `catalog.manage` to existing `location_manager` roles across organizations. It does not grant `supplier.manage`.

### Safe application requirements

1. Confirm the target is the dedicated PROCURA database, never the WordPress database.
2. Take a fresh database export and verify it is non-empty and downloadable. Prefer a restore rehearsal to an isolated database.
3. Inspect the current `schema_migrations` ledger and confirm which migrations have already been applied. Do not infer schema state from the source files.
4. Apply only pending migrations, in numeric order, using the repository migration runner and its checksum/ledger handling. Do not manually replay SQL from an already-recorded migration.
5. Verify the migration ledger, expected columns/tables/indexes, and preservation of existing supplier IDs and `product_suppliers` rows.
6. Record the exact release commit, migration versions, operator, date and result.

Migration files are immutable after application. If an applied migration needs correction, add a new forward migration; never edit its historical file.

### Hosting limitation

The repository migration runner is CLI-only. A cPanel/phpMyAdmin-only deployment without SSH or another approved CLI execution path cannot safely be assumed to run it. Do not paste migration SQL manually into phpMyAdmin as a substitute for the runner unless a separately reviewed, checksum-safe web/hosting procedure is added and explicitly approved. Resolve the execution path before scheduling production deployment.


## Receiving idempotency (PR #12 follow-up)

- `0018_delivery_idempotency.sql` adds a nullable 64-character request key and payload fingerprint to deliveries, unique per organization, purchase order and receiving membership.
- Existing delivery rows remain valid with NULL keys. New application receipts require a key.
- The key is generated per receiving form and retained across a browser/network retry. It is not derived from the supplier's delivery-note number.


## Language preferences (i18n)

- `0019_language_preferences.sql` adds nullable `users.language_preference` and `organizations.default_language` fields.
- NULL means inherit the next level in the locale priority chain: user preference, organization default, then system default.
- Supported locale values are validated by the application against the available translation catalogues; do not store arbitrary locale strings.
- Existing users and organizations remain on the system default until a preference is explicitly selected.


## Shared-hosting phpMyAdmin bundles

For the current cPanel account without SSH/CLI access, reviewed manual bundles are stored in \`database/manual-deploy/\`. They mirror selected canonical migration files and record the canonical SHA-256 checksum in \`schema_migrations\` after the SQL statements succeed.

Use only approved pending migrations, one file at a time and in numeric order. The current cPanel account has no separate staging host; rehearse on an isolated disposable database where available. Read \`database/manual-deploy/README.md\` before use. These bundles do not replace the CLI migration runner for environments where CLI access is available, and they must be regenerated and retested if a canonical migration changes.


## Production ledger status note (2026-12-06)

- Migration `0019_language_preferences.sql` is already applied in production; multilingual functionality has been confirmed. **Never run 0019 again.**
- Production application status of migrations 0015, 0016, 0017 and 0018 must be checked directly in the live `schema_migrations` ledger and against the actual schema. This repository does not assert that they are applied or pending.
- PR #12 merged on 2026-12-06. This is a repository state, not evidence of production database migration or deployment.
- The current hosting account has no SSH/CLI, terminal, cron or separate staging host. Do not write deployment instructions that assume those facilities exist.
