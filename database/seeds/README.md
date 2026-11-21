# Seed data

Seed scripts contain non-sensitive reference and role data only. They are separate from schema migrations and should be reviewed before execution.

## Be Well pilot installation order

1. Apply all reviewed files in `database/migrations/` to the dedicated empty PROCURA database, in filename order.
2. Apply `0001_be_well_pilot.sql` from this directory.
3. Apply `0002_be_well_roles.sql` from this directory.
4. Verify the organization, three locations, units, four roles and permission mappings.

The initial seed is intentionally limited to the organization, three known locations and generic units of measure. It does not create users, passwords, suppliers or products. Role-to-permission assignments are a proposed pilot baseline and require business-owner review before real access is granted.

## Create the first organization administrator

The CLI provisioning script creates a user, membership, role assignment and location scope in one database transaction. It never accepts a password as a command-line argument.

Example from the project root after migrations and both seeds have been applied:

```bash
read -s -p "New administrator password: " PROCURA_PASSWORD
echo
printf '%s' "$PROCURA_PASSWORD" | php database/cli/create_user.php --email=admin@example.com --name="PROCURA Admin" --organization=be-well --role=org_admin --password-stdin
unset PROCURA_PASSWORD
```

Use a unique password of at least 14 characters. For employee and location-manager accounts, add `--location=ZVEZDARA`, `--location=VOZDOVAC` or `--location=ZEMUN`. Procurement and organization-admin roles receive access to all active locations in their organization.

Do not run the CLI script through a web request. It is CLI-only.
