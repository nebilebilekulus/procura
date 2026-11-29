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
