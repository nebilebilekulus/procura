# Audit log

The `audit_logs` table is the append-only history of material business actions.

## Application interface

Use `Procura\\Audit\\AuditLogger::record()` after a successful business change:

```php
AuditLogger::record(
    $organizationId,
    $actorMembershipId,
    'supplier.updated',
    'supplier',
    $supplierId,
    ['name' => $oldName],
    ['name' => $newName]
);
```

For operations that must never commit without an audit event, call the business
write and `AuditLogger::record()` inside the same database transaction. If the
audit insert fails, roll back the business transaction.

## Event conventions

- Use stable, lowercase, dot-separated action names (for example
  `requisition.created`, `purchase_order.sent`, `delivery.received`).
- Use singular, lowercase entity types (for example `requisition_item`).
- Always provide the organization ID. Provide the acting membership when a
  human user initiated the action; use null only for a documented system action.
- Store only the fields needed to explain the change. Do not store passwords,
  password hashes, session identifiers, CSRF tokens, API keys, payment data or
  other secrets in snapshots.
- Audit records are not a substitute for authorization checks or operational
  error logs.

## Individual membership permission events

The organization Admin service records effective financial grant-set changes with the action `admin.membership_permissions.updated` and entity type `membership`. Before/after snapshots contain permission codes, not secrets. Each current grant row also retains `granted_by_membership_id` and `granted_at`; the audit event is the history of changes, including revocations. Grant and revoke operations must remain in the same database transaction as their audit event.

## Integrity and retention

The application exposes an insert-only audit service; ordinary application
features must not update or delete audit rows. Database-level privileges and
retention/archival policy still need to be configured before production use.
