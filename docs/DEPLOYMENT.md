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

## First administrator

After migrations and seeds have been applied, create the first administrator using the CLI-only script documented in [Seed data](../database/seeds/README.md). Do not create an administrator by inserting a raw password hash manually.

## Current status

The application now includes the initial procurement workflow through receiving, with CI integration tests passing against MariaDB 10.11 on PHP 8.4 and 8.5. Exact DECIMAL(18,4) arithmetic is covered by boundary tests. Hosting compatibility, deployment rehearsal, authenticated user acceptance and backup/restore remain release gates. No production deployment has been performed.

## Health checks

- /health returns an application status only.
- /health does not connect to the database and reveals no infrastructure details.
- Login requires migration 0002, a unique APP_KEY and the reviewed Be Well role seed.
