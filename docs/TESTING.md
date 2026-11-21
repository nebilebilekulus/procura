# Testing and release gates

## Current baseline checks

- PHP syntax validation: run php -l against every PHP file.
- Runtime smoke test: php tests/smoke.php after private .env is configured.
- Migration review: inspect SQL and run only against the dedicated empty PROCURA database.
- Schema verification: confirm all expected tables, foreign keys and indexes exist after migration.
- Seed verification: confirm exactly one Be Well organization and the three pilot locations.

## Required before pilot use

- Authentication and password reset tests.
- Role and location authorization tests.
- Cross-tenant isolation tests using two test organizations.
- CSRF and session security tests.
- Duplicate requisition concurrency tests.
- Allocation and partial-receipt invariants.
- Backup restore rehearsal.
- Mobile browser acceptance test at each pilot location.

A successful PHP syntax check is not proof that the application works. A successful database connection is not proof that schema installation or business workflows are correct.
