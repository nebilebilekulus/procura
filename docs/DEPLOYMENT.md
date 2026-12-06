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

The current hosting workflow has no SSH, terminal or cron access. The CLI migration runner therefore cannot be used on that account. Use the protected browser preflight for package/runtime/schema checks, and use only a separately reviewed phpMyAdmin SQL bundle for schema changes.

1. Extract the approved artifact into a staging release directory outside the public document root.
2. Copy the production `.env` as a baseline and the private `storage` contents to staging. **Change the staging `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` to the staging database before running any check.** Never let staging point to the production database. Keep the production `APP_KEY` stable unless a separately reviewed reason requires changing it.
3. Add a temporary, random `APP_DEPLOYMENT_PREFLIGHT_TOKEN` value to the staging `.env`. Use at least 32 random characters; do not commit or reuse the token.
4. Copy `scripts/deployment-preflight-web.php` to `public/deployment-preflight.php` using cPanel File Manager. Open that URL over HTTPS and submit the token. The protected, read-only check verifies the release manifest, packaged files, Composer autoload, every Procura class imported by the front controller, language catalogues and the database migration ledger.
5. Before applying migrations, the preflight is expected to list any pending migrations and fail the final schema check. This is a stop signal, not a reason to bypass the check.
6. Apply migrations on staging only through the reviewed phpMyAdmin SQL bundles in `database/manual-deploy/` (see `database/manual-deploy/README.md`). Import one numbered file at a time. Each bundle mirrors its canonical migration SQL and records that file's SHA-256 checksum in `schema_migrations`. Do not paste raw migration files without the ledger entries, do not rerun recorded migrations, and do not run seeds against an existing tenant.
7. Run the browser preflight again. It must report that the migration ledger exactly matches all migrations in the release. Complete staging functional checks before preparing a production window.
8. After staging acceptance, take and verify fresh production database and private-file backups. Repeat the same controlled process against production, using production database credentials only in the production `.env`.
9. Delete `public/deployment-preflight.php` and remove `APP_DEPLOYMENT_PREFLIGHT_TOKEN` from `.env` immediately after the check. Keep the preflight source under `scripts/`; do not leave the temporary public endpoint deployed.
10. Switch the release only after all preflight checks and the approved migration bundle succeed. Keep the previous release available until post-deployment acceptance passes.

The browser preflight does not apply migrations or modify application data. A pending migration, checksum mismatch, missing file, failed autoload or unmanifested file is a hard stop. If the reviewed phpMyAdmin bundle has not been prepared and tested on staging, deployment remains blocked.

The database preflight does not apply migrations and does not modify application data. A pending migration is a hard stop for activating the new code. A missing CLI/SSH or other approved execution path is also a hard stop: do not substitute unreviewed manual SQL in phpMyAdmin.

A failed preflight blocks deployment. Do not bypass it, remove its manifest, copy individual PHP files over the live application, or label the release successful based only on ZIP extraction. Record the release SHA, preflight result and migration ledger with the deployment record.

## PR #7 production release gate

PR #7 adds delivery confirmation, product aliases/search, procurement and organization administration, financial permission grants, location-scope changes and purchase-order cancellation. It includes database migrations through 0013 and must be deployed as a complete application increment, not by replacing `public/index.php` alone.

The PR #7 branch has a CI-built PHP 8.5 deployment artifact. Use the artifact from the latest successful CI run for the exact reviewed commit; do not use an older artifact or build from an unverified local checkout.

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

The initial procurement worklist (PR #1) was merged to `main` and deployed to the Be Well pilot hosting on 2026-11-23 by replacing `public/index.php` only; the prior file was retained as `index.php.pre-PR1`. The production procurement page loaded successfully and the hold action changed the line state as expected. PR #2 (visible hold reasons and derived procurement lifecycle stages) is merged to `main` and passed CI on PHP 8.4 and 8.5, but is not yet deployed or functionally verified in production. PR #7 is CI-verified on PHP 8.4 and 8.5 but remains open and undeployed. Backup/restore rehearsal, production configuration review, independent security review and authenticated user acceptance at all three locations remain release gates.

## Health checks

- /health returns an application status only.
- /health does not connect to the database and reveals no infrastructure details.
- Login requires migration 0002, a unique APP_KEY and the reviewed Be Well role seed.


## PR #12 — supplier registry and location-manager catalog permissions

PR #12 (`feat/supplier-registry-octopus`) adds migrations 0015–0017 and the staged Octopus supplier import. It is a draft feature increment and is not merged or deployed. Do not apply these migrations or run the supplier import in production until the PR is reviewed, approved and a deployment path is confirmed.

### Additional pre-deployment checks

- Confirm the exact approved PR #12 head SHA and successful CI on that SHA (PHP 8.4 and PHP 8.5).
- Export and verify a fresh backup of the dedicated PROCURA database and private import/storage files.
- Inspect the production `schema_migrations` ledger; determine whether migrations 0015, 0016 or 0017 are already recorded. Never assume they are absent.
- Review the existing supplier records and product-supplier mappings. Record baseline counts and preserve all existing supplier IDs and valid references.
- Verify the source Octopus workbook and all ambiguous legal-identity matches. PIB `000000000`, name-only candidates and the two agricultural holding records with unusual PIB lengths require manual review.
- Confirm the migration runner can be executed safely on the actual hosting account. The repository runner is CLI-only. If the cPanel account has no SSH or approved CLI execution facility, stop: do not substitute ad-hoc SQL pasted into phpMyAdmin. A separate reviewed and tested execution mechanism is required.
- Confirm that the approved import workbook is no larger than 500 data rows per batch, or split it into separately reviewed batches.

### Post-deployment verification

- Confirm migrations 0015–0017 are recorded exactly once and the expected columns, staging tables and permission grant exist.
- Confirm supplier count, supplier IDs and product-supplier mapping count/references match the pre-deployment baseline except for explicitly approved changes.
- Confirm `catalog.manage` is present for the intended location-manager roles and `supplier.manage` has not been added to those roles by migration 0017.
- Test product/category create, edit, category reassignment and deactivation using a location-manager account; test denial for supplier registry/import/mapping operations.
- Run the Octopus import first against a disposable database. Verify match decisions, exclusions, approval/version checks, rollback behavior and preservation of existing mappings before considering a production batch.
- Record the exact release SHA, applied migration versions, import batch identifier, operator, timestamp and acceptance outcome.

No production deployment, production migration or live Octopus import is recorded for PR #12.
