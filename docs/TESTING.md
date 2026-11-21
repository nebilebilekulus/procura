# Testing and release gates

## Local checks

Run from the repository root after creating a private .env file:

```bash
find app public database -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/security.php
php tests/smoke.php
```

- `tests/security.php` checks dotenv parsing, CSRF token issuance/verification/rotation and session ID regeneration.
- `tests/smoke.php` checks bootstrap configuration, PDO MySQL availability and a basic database query.

## Database installation checks

- Review migration SQL before execution.
- Run migrations only against the dedicated empty PROCURA database.
- Confirm all expected tables, foreign keys and indexes exist.
- Run the Be Well seed and confirm exactly one organization, three pilot locations and the reference units.
- Confirm migration 0002 created the login_attempts table.

## Required before pilot use

- Login integration test against MariaDB, including failed-attempt throttling.
- Role and location authorization tests.
- Cross-tenant isolation tests using two test organizations.
- Password setup/reset and administrator provisioning tests.
- Duplicate requisition concurrency tests.
- Allocation and partial-receipt invariants.
- Backup restore rehearsal.
- Mobile browser acceptance test at each pilot location.

A successful PHP syntax check is not proof that the application works. A successful database connection is not proof that schema installation or business workflows are correct.
