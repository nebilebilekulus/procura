# Organization, roles and access scope

## Status

This document records approved product rules for the PROCURA authorization model. It is a design decision, not a claim that the complete model or Admin UI is implemented.

## Core principle

A job title is not an authorization. Names such as manager, director or coordinator may describe a person's work, but they must not automatically grant access. Effective access is determined by explicit role permissions, assigned organizational scope and any separately granted additional privileges.

Keep three dimensions independent:

1. **Role / permissions** — which actions the user may perform.
2. **Organizational scope** — which tenant, physical locations and functional organizational units the user's actions/read access cover.
3. **Additional privileges** — narrowly scoped capabilities explicitly granted to an individual, with an auditable grant/revocation history.

## User categories and default behavior

### Ordinary user

- Can create requisitions.
- Can view only requisitions they submitted.
- Cannot administer central procurement, purchase orders, catalog or suppliers unless separately granted the relevant permission.

### Café / location manager

- Has operational authority within assigned physical location scope.
- Can administer requisitions and orders within that authorized scope, subject to explicit action permissions.
- Does not gain organization-wide access merely because the role is called manager.

### Functional / system manager

Examples include finance, fitness and swimming. The function is determined by assigned organizational unit, not by the person's title.

- Default visibility: requisitions belonging to their assigned functional organizational unit(s), regardless of the physical location where the goods are needed.
- Optional extension: an authorized administrator may explicitly grant organization-wide requisition visibility.
- Organization-wide visibility is read scope only. It does not grant central procurement management, purchase-order management, delivery receiving, catalog/supplier administration, or access to restricted purchasing/financial data.
- A functional manager's direct action permissions remain separate from visibility.

### Procurement and organization administration

Central procurement permissions and organization-administration permissions remain separate from functional-manager visibility. Procurement memberships default to explicit organization-wide physical-location scope; an organization administrator can change that scope to assigned locations. Scope does not itself grant action permissions.

## Requisition ownership and classification

Every requisition line/work item must preserve, as applicable:

- submitting user;
- physical destination location;
- functional organizational unit responsible for the demand.

The location and functional unit are distinct dimensions. Do not infer one from the other, and do not merge allocations across locations in a way that hides their destination. Functional managers can therefore follow their unit's demand across locations while location-based operations retain traceability.

## Individual financial privileges

The current PR #7 implementation introduces a separate, organization-scoped grant model for four financial capabilities:

- `financial.view` — view goods/financial review data.
- `financial.invoice.manage` — create and manage supplier invoices.
- `financial.posting.manage` — manage accounting posting actions.
- `financial.payment.manage` — record and manage payments.

Grants attach to a specific membership in a specific organization, not to the global user or job title. They do not transfer to another organization membership. Only an active organization administrator may grant or revoke these whitelisted capabilities. Current grant rows retain grantor membership and timestamp; changes to the grant set are audited with before/after permission codes.

These grants are independent of role permissions and are evaluated server-side alongside role permissions. `financial.view` does not imply any write permission, and invoice, posting and payment permissions remain distinct. The Admin controls and grant-management service were merged in PR #7 on 2026-11-29. Production availability remains a separate deployment/acceptance check. The corresponding financial business services must enforce each write permission before those operations are considered complete. The corresponding financial business services must enforce each write permission before those operations are considered complete.

## Additional organization-wide visibility

Proposed narrow permission identifier: `requisition.view_organization`.

This permission is a design proposal until implemented. It must:

- be granted explicitly to a specific membership/user by an authorized administrator;
- be revocable independently of the user's base role;
- be auditable (grantor, recipient, timestamp, and revocation);
- expand requisition read visibility only;
- never imply any write/manage permission;
- remain tenant-bound and never bypass tenant isolation.

The Admin panel does not yet expose this proposed requisition visibility privilege. The financial grant controls are a separate allowlist and must not be used to grant `requisition.view_organization`.

## Purchase-order cancellation

- Permission `purchase_order.cancel_any` is granted to Procurement, Finance and organization Admin roles.
- A draft may additionally be cancelled by its creator, provided the creator has an active membership and access to every allocated location. This does not require `purchase_order.manage`.
- A sent order can only be cancelled by a member with `purchase_order.cancel_any`. This central cancellation permission bypasses per-location assignment checks for the order's allocated locations; active membership, organization and tenant boundaries still apply.
- Orders with partial or full receipt remain non-cancellable.

## Authorization implementation requirements

- Enforce permissions and scope in server-side services and database queries; UI visibility is not a security boundary.
- Apply tenant isolation before any location/unit/org-wide scope expansion.
- Check both action permission and applicable scope for every mutation. Explicit central permissions such as `purchase_order.cancel_any` may bypass physical-location assignment only where the service defines that exception; they never bypass active membership or tenant isolation.
- Keep read access and management permissions independent.
- Test: own-only user access; functional-unit default scope across multiple locations; explicitly granted organization-wide read scope; no organization-wide access without the grant; no management actions from read-only visibility; cross-tenant isolation; audit of privilege grant/revocation.
- Do not introduce a broad generic bypass or trust client-supplied organization, location or unit identifiers.

## Delivery sequencing

1. Preserve this model in the architecture and database design.
2. Complete and approve the pilot role/permission/scope matrix.
3. Implement functional organizational units and requisition classification where required.
4. Enforce and test default functional scope and the separate organization-wide read privilege.
5. Deliver the Admin panel and privilege-assignment UI after the first operational release, as previously planned.

The image/URL work in PR #5 remains separate; this document does not expand that PR's scope.


## Dashboard and requisition product selection

- The dashboard shows only module links allowed by the active membership's effective permissions. Hiding a link is a usability measure; each destination and mutation still enforces authorization server-side.
- Requisition product selection uses a search field rather than rendering the full product catalog as a dropdown. Suggestions start after two typed characters, are capped at 15, and are scoped to active products in the current organization. The endpoint also requires an active membership and `requisition.create`.
- A suggested product must be explicitly selected before the line is submitted; typing arbitrary text alone does not identify a catalog product.



## Location manager catalog authority (PR #12)

The `location_manager` role is granted `catalog.manage` for product and category maintenance. The permission covers product creation, product edits (including category reassignment), category creation/editing and product deactivation. The grant is applied by the role seed and by migration 0017 for existing location-manager roles across organizations.

This catalog permission is deliberately separate from supplier administration. It does not grant `supplier.manage`, supplier import, supplier registry editing or product-supplier mapping management. Each supplier operation must continue to enforce its supplier-specific permission server-side.

The PR #12 implementation includes an integration assertion for the manager catalog permission. Production permission state remains dependent on applying the migration to the production database.


## Release status clarification

PR #7, including the organization Admin and individual financial permission controls, was merged on 2026-11-29. PR #12, including the location-manager `catalog.manage` migration, was merged on 2026-12-06. These merge dates do not prove that the corresponding migrations or permissions are active in production. Verify the live migration ledger and effective permissions before relying on them operationally.
