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

Central procurement permissions and organization-administration permissions remain separate from functional-manager visibility. The detailed permission matrix must be completed and tested before pilot role assignment is considered final.

## Requisition ownership and classification

Every requisition line/work item must preserve, as applicable:

- submitting user;
- physical destination location;
- functional organizational unit responsible for the demand.

The location and functional unit are distinct dimensions. Do not infer one from the other, and do not merge allocations across locations in a way that hides their destination. Functional managers can therefore follow their unit's demand across locations while location-based operations retain traceability.

## Additional organization-wide visibility

Proposed narrow permission identifier: `requisition.view_organization`.

This permission is a design proposal until implemented. It must:

- be granted explicitly to a specific membership/user by an authorized administrator;
- be revocable independently of the user's base role;
- be auditable (grantor, recipient, timestamp, and revocation);
- expand requisition read visibility only;
- never imply any write/manage permission;
- remain tenant-bound and never bypass tenant isolation.

The future Admin panel should expose this as an explicit additional privilege, not as a job-title field or an automatic role side effect.

## Authorization implementation requirements

- Enforce permissions and scope in server-side services and database queries; UI visibility is not a security boundary.
- Apply tenant isolation before any location/unit/org-wide scope expansion.
- Check both action permission and applicable scope for every mutation.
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
