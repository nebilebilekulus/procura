# Database migrations

- Migration files are ordered and immutable after being applied.
- Run migrations only against the dedicated PROCURA database.
- Take and verify a database backup before the first schema installation.
- Record each applied migration in a schema_migrations table (created by the migration runner).
- Never execute a migration against the WordPress database.
- Review every migration before applying it to production.
