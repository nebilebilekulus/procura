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
- For a new installation, apply the complete reviewed migration set only to the empty dedicated PROCURA database. For an upgrade, apply only reviewed pending forward migrations to the existing dedicated PROCURA database after backup and ledger inspection.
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

## Current production baseline — 2026-12-06

### Release identity

- PR #12, titled **Draft: Octopus supplier registry import**, was merged to main on 2026-12-06.
- Reviewed PR head: e.g. bbd3d187a344def7aca1bc6330c844ee515df872.
- Merge commit deployed: e.g. e13880a281e8043b5b8bbacf9da35cd28f70b17b.
- Exact merge-commit CI run: [#429](https://github.com/nebilebilekulus/procura/actions/runs/47592829179). Both PHP 8.4 and 8.5 quality jobs passed. The run completed PHP syntax checks, migrations, Be Well seed, security checks, MariaDB integration checks and HTTP smoke checks. The PHP 8.5 job built and uploaded the production deployment package.
- The operator confirmed that the application files and database migrations were deployed to the Be Well production hosting on 2026-12-06.
- The operator confirmed that migrations 0001–0018 are recorded in the production migration ledger. In particular, migrations 0015–0018 were applied and recorded. This is an operator-provided production record; this repository cannot independently inspect the live server or database.
- The site experienced a temporary HTTP 503 during the deployment period and subsequently became available again. The available evidence does not establish its root cause; do not attribute it to a specific application or hosting fault without logs.

### Changes included in this release

- Supplier legal-registry fields: PIB, registration number, JBKJS, VAT status, customer/supplier classification.
- Organization-scoped, staged XLSX supplier import with explicit matching/review, approval tied to the exact batch version and transactional apply.
- Existing supplier IDs and product-supplier mappings are preserved by the import design; deactivation disables mappings rather than deleting them.
- Migration 0017 grants catalog.manage to location-manager roles; this does not grant supplier.manage.
- Migration 0018 adds delivery-receipt idempotency keys and request fingerprints.
- Receiving retries with the same key and same payload return the existing delivery; changed payload under the same key is rejected.
- Bounded transaction retries were added for retryable InnoDB deadlocks and lock-wait timeouts in requisition creation, purchase-order creation/confirmation/cancellation and delivery receiving.
- Service-level destination-location authorization is enforced during receiving.

### Production database migration record

| Migration | Purpose |
|---|---|
| 0015 | Supplier legal-registry fields and indexes |
| 0016 | Supplier import staging tables |
| 0017 | Location-manager catalog.manage grant |
| 0018 | Delivery idempotency key and payload fingerprint |

The operator reported all four migrations applied and recorded, with the production ledger at 0018. Existing production data and the migration ledger must be rechecked from a fresh backup before any later release. Migration files are immutable after application; corrections require a new forward migration.

**Hosting execution note:** the repository migration runner remains CLI-only. For the 2026-12-06 deployment, the operator applied the reviewed migration SQL through phpMyAdmin and recorded the corresponding migration checksums in schema_migrations. This records what was done for this release; it does not establish phpMyAdmin as a generally approved substitute for the migration runner. Any future manual execution must have a separately reviewed, exact migration procedure, checksum verification and a verified backup. Never replay an already-recorded migration.

### Deployment and verification record

- Application release: merge commit e13880a281e8043b5b8bbacf9da35cd28f70b17b.
- CI: run #429 successful on PHP 8.4 and 8.5; PHP 8.5 package build/upload successful.
- Production deployment date: 2026-12-06, operator-confirmed.
- Production migration ledger: 0001–0018, operator-confirmed.
- Production web availability: application returned to service after a temporary 503, as reported by the operator.
- The application was used after deployment, including catalog product editing and a successful 249-product catalog import performed separately. The latter is an operator-reported data operation and is not the Octopus supplier import.
- This record does not claim a completed restore rehearsal, independent security review, formal acceptance at all three locations, or live Octopus supplier import.

### Next-release deployment checklist

Before the next production release:

1. Identify the exact reviewed merge commit and require a green CI run on that exact commit.
2. Confirm the artifact contains the complete application and Composer dependencies; retain its checksum/manifest.
3. Back up the dedicated PROCURA database and private storage; verify the backup is downloadable and non-empty.
4. Record current production release identity and migration ledger before changes.
5. Review only pending forward migrations; never edit or replay applied migrations.
6. Preserve production .env, APP_KEY, private uploads and storage.
7. Run deployment preflight for required files, Composer autoload and critical class loading. This is a mandatory tracked requirement in [Issue #14](https://github.com/nebilebilekulus/procura/issues/14); until implemented, perform and record the checks manually.
8. Deploy the complete package, not a partial replacement of public/index.php.
9. Run /health, login, organization selection and authenticated smoke checks.
10. Verify catalog, supplier, requisition, purchase-order and receiving workflows affected by the release.
11. Record release SHA, migration versions, operator, timestamp, test results and any rollback action.

### Rollback

- Retain the previous complete application package and production configuration.
- If application behavior fails before normal writes resume, switch back to the previous code release and retain logs.
- Code rollback does not reverse database migrations. Do not manually drop or reverse applied migrations.
- If schema or data changes are incompatible, stop writes and assess the verified backup/restore plan. Obtain explicit approval before restoring because restoration may discard writes made after the backup.
- Record the failed release SHA, migration version, symptoms and recovery actions.

## Health checks

- /health returns an application status only.
- /health does not connect to the database and reveals no infrastructure details.
- Login requires migration 0002, a unique APP_KEY and the reviewed Be Well role seed.

## Release-state definitions

- **Merged:** source changes are present on main.
- **CI-verified:** the exact commit passed the documented automated checks.
- **Deployed:** the operator confirms the release was installed on production.
- **Production-accepted:** designated users have exercised the relevant workflows and the acceptance result is recorded.

Never infer a later state from an earlier one.
