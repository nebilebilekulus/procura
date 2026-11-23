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

## Current status

The initial procurement worklist (PR #1) was merged to `main` and deployed to the Be Well pilot hosting on 2026-11-23 by replacing `public/index.php` only; the prior file was retained as `index.php.pre-PR1`. The production procurement page loaded successfully and the hold action changed the line state as expected. PR #2 (visible hold reasons and derived procurement lifecycle stages) is merged to `main` and passed CI on PHP 8.4 and 8.5, but is not yet deployed or functionally verified in production. No database migration is planned for this display-focused increment. Backup/restore rehearsal, broader authenticated user acceptance at all three locations and independent security review remain release gates.

## Health checks

- /health returns an application status only.
- /health does not connect to the database and reveals no infrastructure details.
- Login requires migration 0002, a unique APP_KEY and the reviewed Be Well role seed.
