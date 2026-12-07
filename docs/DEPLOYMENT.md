# Deployment guide — initial shared-hosting pilot

## Before deployment

1. Confirm the subdomain document root is dedicated to PROCURA.
2. Keep application source, .env and storage outside the public document root where hosting permits.
3. Set the document root to the project's public directory.
4. Create a private .env file from .env.example outside the public directory.
5. Generate a unique APP_KEY with at least 32 random characters (for example, `openssl rand -hex 32`). Never reuse the example value.
6. Keep APP_KEY stable; changing it invalidates stored login-throttle fingerprints.
7. Enter database credentials only in that private .env file.
8. Set file permissions so the web process can read .env but it is not web-accessible.
9. Confirm HTTPS is active.

## Database safety

- The target database is the dedicated PROCURA database only.
- Never use the WordPress database.
- Export a backup before installing migrations.
- Verify that the backup can be downloaded and is non-empty.
- Apply reviewed migrations only to the empty dedicated PROCURA database.
- Apply reviewed seeds in the documented order; do not import supplier passwords or portal credentials.

## XLSX catalog import

- Install Composer dependencies from the project root with `composer install --no-dev --optimize-autoloader`.
- Confirm PHP extensions required by PhpSpreadsheet are enabled: zip, xml, xmlreader, dom, fileinfo and mbstring.
- Ensure `storage/imports` is writable by the PHP process and remains outside the public document root. A deny-all `.htaccess` is also included as defense in depth.
- Configure PHP upload limits (`upload_max_filesize` and `post_max_size`) to at least 10 MB plus multipart overhead.
- Apply migration 0004 before opening the catalog import screen.

## Product images

- Product images are stored in `storage/product-images` by default, outside the public document root. The PHP process needs write access to this directory; files are served only through the authenticated `/catalog/image` route.
- To use a separate private directory, set `PRODUCT_IMAGE_STORAGE_PATH` in the private `.env` file to an absolute path outside the public document root. Keep the directory non-public and writable by PHP.
- Allowed uploads: JPEG, PNG and WebP, maximum 5 MB and maximum 6000 × 6000 pixels. The application verifies MIME and image content server-side. Do not make `storage/product-images` publicly accessible.

## First administrator

After migrations and seeds have been applied, create the first administrator using the CLI-only script documented in [Seed data](../database/seeds/README.md). Do not create an administrator by inserting a raw password hash manually.

## Mandatory deployment preflight (Issue #14)

A CI-built ZIP is not, by itself, proof that the release can run. Every release must pass both package and database preflight checks before the new code is activated.

### CI release checks

- CI runs PHP syntax checks for application, database, test and deployment scripts on PHP 8.4 and 8.5.
- After applying migrations to the isolated CI database, CI runs `php scripts/deployment-preflight.php --database`. This verifies that every migration shipped with the code has an exact matching entry and checksum in the schema ledger.
- The PHP 8.5 deployment artifact includes the application, database migrations, public assets, private storage structure, Composer dependencies, deployment preflight script and language catalogues when present.
- CI writes `.procura-release-manifest.sha256` into the artifact and validates the manifest against every release-code/configuration file. It then extracts the ZIP and runs the package preflight against the extracted package, not just the source checkout.
- Mutable private data under `storage/imports/` and `storage/product-images/` is deliberately excluded from the release manifest. Those directories must be preserved/copied separately; the release's `storage/.htaccess` remains integrity-checked.
- The package preflight verifies required files/directories, absence of a packaged private `.env`, Composer autoloading, every Procura class imported by `public/index.php`, the PhpSpreadsheet dependency and both language catalogues when the language directory is present.

### Shared-hosting procedure (cPanel, without SSH/CLI)

The current hosting workflow has no SSH, terminal or cron access and there is no separate staging host. Use disposable isolated databases for testing where available; do not treat them as a deployed staging environment. Use the exact CI artifact, the protected read-only browser preflight and a separately reviewed migration procedure. A phpMyAdmin bundle is not permission to replay a migration.

1. Confirm the approved PR head SHA and download the PHP 8.5 artifact from the successful CI run for that exact SHA. Verify the artifact SHA-256 digest recorded by GitHub.
2. Before changing production, take and verify fresh backups of the dedicated PROCURA database and the complete private application/storage files. Preserve the current `.env`, `APP_KEY`, uploads, imports and product images.
3. Extract the artifact to a new release directory outside the public document root. Copy the production `.env` and private storage data into that release; do not overwrite either with artifact/example files. Confirm the release configuration points to the dedicated PROCURA database, never the WordPress database.
4. Inspect the live production `schema_migrations` ledger and verify the expected schema objects. Migration `0019_language_preferences.sql` has already been applied and multilingual functionality confirmed; **do not run migration 0019 again**. If the ledger or schema does not match this known state, stop and reconcile before deployment.
5. For migrations 0015–0018, do not assume production state from the repository or PR history. Check each migration in the live ledger and apply only a migration demonstrably pending, using the separately reviewed and approved procedure. Never replay an already-recorded migration. If no schema change is pending, do not import a SQL bundle.
6. Run the protected browser preflight against the extracted release and production database before switching the live document root. The endpoint must execute the preflight script from the new release directory, use its copied production `.env`, require HTTPS and a fresh random `APP_DEPLOYMENT_PREFLIGHT_TOKEN` of at least 32 characters, and return success for the package manifest, Composer/application autoload and exact migration ledger. Do not expose the token in a URL or leave a public endpoint behind.
7. In cPanel MultiPHP Manager, select PHP 8.5 for the PROCURA domain and click Apply. Recheck the selected version after database work.
8. Switch the document root/release to the approved release (or use the hosting-supported controlled file replacement). Preserve the existing configuration and mutable storage. Keep the previous application release available for rollback.
9. Run post-deployment HTTP smoke checks: login, language preference, catalogue view/search, supplier directory, purchase orders, goods receipt and procurement overview. Confirm existing users, products, suppliers, stock and transaction history remain intact.
10. Immediately remove the temporary public preflight endpoint and `APP_DEPLOYMENT_PREFLIGHT_TOKEN` from the production `.env`. Record the release SHA, CI run, artifact digest, preflight result and migration ledger.

The browser preflight is read-only: it never applies migrations or changes business data. A pending migration, checksum mismatch, missing file, failed autoload, unmanifested file or failed HTTP smoke check is a hard stop. Do not bypass preflight, remove its manifest or copy isolated PHP files over the live application. Keep the previous release and verified backups until post-deployment acceptance is complete.

## PR #7 production release gate

PR #7 adds delivery confirmation, product aliases/search, procurement and organization administration, financial permission grants, location-scope changes and purchase-order cancellation. It includes database migrations through 0013 and must be deployed as a complete application increment, not by replacing `public/index.php` alone.

PR #7 was merged on 2026-11-29. Use only a CI-built PHP 8.5 artifact for the exact approved release commit; do not infer production deployment or acceptance from the merge.

### Pre-deployment

- Confirm the approved PR head SHA and successful PHP 8.4 / PHP 8.5 CI checks.
- Confirm the hosting runtime is PHP 8.5 and MariaDB is 10.11; verify the required PHP extensions from the Composer/PhpSpreadsheet deployment requirements.
- Confirm the dedicated PROCURA document root and private application/configuration/storage paths. Never point PROCURA at the WordPress database or expose `.env`, `vendor`, source, import files or product-image storage publicly.
- Preserve the existing production `.env` and `APP_KEY`; update only values that have been explicitly reviewed. Set `APP_DEBUG=false`, the correct `APP_URL`, production database credentials, `APP_TIMEZONE=Europe/Belgrade` and secure session cookies under HTTPS.
- Take a database backup and separate copies of private uploaded/imported files. Verify the backup is non-empty and perform a restore rehearsal against an isolated database before the production change.
- Record the currently deployed release/files and current database migration version. Keep the previous application package available for code rollback.

### Deployment

1. Extract the approved PHP 8.5 artifact into a new release directory outside the public document root.
2. Preserve the production `.env` and private storage; do not overwrite them with artifact/example files.
3. Confirm required private storage directories exist and are writable by the PHP process, but are not web-accessible.
4. Put the application into a short maintenance window or otherwise prevent writes while the schema and code are changed.
5. Apply the reviewed pending migrations using the repository migration runner from the release root. Confirm the migration runner reports success through migration 0013; never rerun seed scripts against an existing production tenant unless a separately reviewed seed operation requires it.
6. Switch the document root/release to the new version using the hosting provider's supported atomic method where available. Retain the previous release until acceptance is complete.
7. Verify HTTPS, `/health`, login, organization selection, and authenticated access before reopening normal use.

### Post-deployment acceptance

- Confirm existing users, memberships, roles, locations, suppliers, products, requisitions, purchase orders and delivery history remain present.
- Confirm Procurement membership has the intended all-location scope; confirm assigned-location users cannot view or act outside their assigned locations.
- Test requisition creation and visibility for both all-location and assigned-location memberships.
- Test product search in Latin and Cyrillic and add/remove a product alias.
- Test purchase-order draft creation, sending, partial receipt and full receipt.
- Test cancellation permissions: creator can cancel own in-scope draft; ordinary users cannot cancel another user's draft or a sent order; Procurement/Finance/Admin with `purchase_order.cancel_any` can cancel an eligible draft/sent order within the same organization; any recorded receipt blocks cancellation.
- Test delivery confirmation with notification attestation, delegated stock entry, and separate completion by another authorized member.
- Test Admin membership creation/update, location-scope changes and individual financial permission grant/revoke.
- Inspect audit records for the tested actions. Confirm there is no cross-organization access.
- Obtain operational acceptance from designated users at Zvezdara, Voždovac and Zemun and record any defects before declaring the release accepted.

### Rollback

- If application behavior fails before normal writes resume, switch back to the retained previous code release and keep logs for diagnosis.
- Do not assume code rollback reverses database migrations. Do not manually drop or reverse applied migrations.
- If a migration or production write has changed data incompatibly, stop writes and use the verified backup/restore plan only after assessing data loss and obtaining explicit approval.
- Record the failed release SHA, migration version, observed symptoms and recovery actions.

The CI deployment artifact build/upload is not a production deployment. PR merge, production deployment and production acceptance are separate release decisions.

## Current status

The initial procurement worklist (PR #1) was merged to `main` and deployed to the Be Well pilot hosting on 2026-11-23 by replacing `public/index.php` only; the prior file was retained as `index.php.pre-PR1`. The production procurement page loaded successfully and the hold action changed the line state as expected. PR #2 is merged and CI-verified; its production deployment/acceptance must be tracked independently. PR #7 was merged on 2026-11-29; its production deployment and functional acceptance are not established by merge status. PR #12 was merged on 2026-12-06; production supplier migration/deployment state is not confirmed here. PR #22 was merged on 2026-12-06; no cleanup execution is recorded. PR #24 remains a draft; CI #920 passed on its recorded head SHA. Backup/restore rehearsal, production configuration review, independent security review and authenticated user acceptance remain release gates where not already evidenced.

## Health checks

- /health returns an application status only.
- /health does not connect to the database and reveals no infrastructure details.
- Login requires migration 0002, a unique APP_KEY and the reviewed Be Well role seed.


## PR #12 — supplier registry and location-manager catalog permissions

PR #12 (`feat/supplier-registry-octopus`) added migrations 0015–0017 and the staged Octopus supplier import and was merged on 2026-12-06. The merge does not prove those migrations were applied to production or that the supplier import was deployed/used. Inspect the live migration ledger before any schema action; do not infer pending status from this document.

### Additional pre-deployment checks

- Confirm the exact merged PR #12 commit SHA and successful CI evidence for that release commit (PHP 8.4 and PHP 8.5).
- Export and verify a fresh backup of the dedicated PROCURA database and private import/storage files.
- Inspect the production `schema_migrations` ledger; determine whether migrations 0015, 0016 or 0017 are already recorded. Never assume they are absent.
- Review the existing supplier records and product-supplier mappings. Record baseline counts and preserve all existing supplier IDs and valid references.
- Verify the source Octopus workbook and all ambiguous legal-identity matches. PIB `000000000`, name-only candidates and the two agricultural holding records with unusual PIB lengths require manual review.
- For the cPanel account without SSH/CLI, use only the reviewed `database/manual-deploy/` bundle for a migration proven pending in the live ledger. Verify the canonical checksum/ledger row and expected schema objects after each import. Do not paste ad-hoc SQL or replay an applied migration. Migration 0019 is already applied and must not be repeated.
- Confirm that the approved import workbook is no larger than 500 data rows per batch, or split it into separately reviewed batches.

### Post-deployment verification

- Confirm migrations 0015–0017 are recorded exactly once and the expected columns, staging tables and permission grant exist.
- Confirm supplier count, supplier IDs and product-supplier mapping count/references match the pre-deployment baseline except for explicitly approved changes.
- Confirm `catalog.manage` is present for the intended location-manager roles and `supplier.manage` has not been added to those roles by migration 0017.
- Test product/category create, edit, category reassignment and deactivation using a location-manager account; test denial for supplier registry/import/mapping operations.
- Run the Octopus import first against a disposable database. Verify match decisions, exclusions, approval/version checks, rollback behavior and preservation of existing mappings before considering a production batch.
- Record the exact release SHA, applied migration versions, import batch identifier, operator, timestamp and acceptance outcome.

Production deployment, production migration state for 0015–0017, and live Octopus import status are not verified by this repository record.


## Documentation synchronization is a release gate

Every version must have its change list and affected documentation synchronized before deployment. If deployment reveals a difference that could not be known beforehand, update the documentation immediately after deployment and before marking the release complete. Follow [Release and documentation synchronization standard](RELEASE_DOCUMENTATION_STANDARD.md). The release record must distinguish merge, CI, package verification, deployment, production verification and documentation verification.
