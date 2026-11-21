# Deployment guide — initial shared-hosting pilot

## Before deployment

1. Confirm the subdomain document root is dedicated to PROCURA.
2. Keep application source, .env and storage outside the public document root where hosting permits.
3. Set the document root to the project's public directory.
4. Create a private .env file from .env.example outside the public directory.
5. Enter database credentials only in that private .env file.
6. Set file permissions so the web process can read .env but it is not web-accessible.
7. Confirm HTTPS is active.

## Database safety

- The target database is the dedicated PROCURA database only.
- Never use the WordPress database.
- Export a backup before installing migrations.
- Verify that the backup can be downloaded and is non-empty.
- Apply migrations only after reviewing the SQL and confirming the selected database name.

## Current status

The initial schema file is authored but has not yet been run on the hosting account. The PHP bootstrap is an initial code foundation, not yet production-hardened or fully tested.

## Health checks

- /health returns an application status only.
- /health/database checks database connectivity and does not reveal hostnames, usernames, SQL errors or credentials. Restrict or remove this route before public production use if the hosting environment does not provide an access-control layer.
