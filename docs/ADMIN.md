# Basic organization Admin panel

## Scope

The first Admin screen is for organization-level membership administration, not platform identity administration.

Authorized members with `users.manage` can:
- list members of the active organization;
- create a new global user account and organization membership;
- attach an already existing global user account to this organization;
- assign one existing organization role from the pilot role catalog;
- assign one or more active locations, or explicitly grant organization-wide location scope;
- default new Procurement memberships to organization-wide location scope, which an administrator can change independently of the role;
- activate or deactivate the membership within this organization.

### Individual financial privileges

Only an active `org_admin` may grant or revoke the four approved individual financial capabilities for a membership in this organization: `financial.view`, `financial.invoice.manage`, `financial.posting.manage` and `financial.payment.manage`.

## Identity and tenant boundaries

- Email is globally unique in `users`; one user can have memberships in multiple organizations.
- Adding an existing email creates a new membership only. It does not overwrite the global name, password or account status.
- Deactivation changes `memberships.status` for the selected organization only. It never changes `users.is_active`.
- Every role and location is validated against the active organization on the server. Organization-wide scope is stored on the membership, can be changed by an authorized administrator, and does not grant additional action permissions.
- Mutations are transactional and written to the organization audit log.
- Financial grants belong to the target `membership_id` and this organization; they do not follow the global user into another organization.
- Only an active `org_admin` may administer these grants. Each current grant records the granting membership and timestamp; each effective grant-set change records before/after permission codes in the audit log.
- Financial visibility is distinct from invoice, posting and payment write capabilities. A grant only authorizes the named capability; it does not imply the others.
- CSRF protection applies to all form submissions.

## Role safeguards

- The UI offers existing roles only; this is not a role/permission builder.
- The `org_admin` role can be granted or modified only by an existing active `org_admin`.
- A non-admin user-manager cannot modify an existing `org_admin` membership.
- The last active `org_admin` cannot be deactivated or demoted.
- A member cannot deactivate their own membership from this screen.

## Account creation

For a new email, an initial password of at least 14 characters is required. The current first version does not send invitations or password setup links. For an email that already exists, leave the initial password blank; the existing credentials remain unchanged.

## Explicitly excluded

- Platform-level Master Admin interface and configurable role/permission builder.
- Password reset and invitation email delivery.
- Granting arbitrary permissions or the proposed `requisition.view_organization` privilege through the financial-grant controls.
- Invoice, posting and payment workflows themselves; their services must enforce the corresponding write permission when implemented.
- Functional organizational units and their scope administration.

These remain separate follow-up work and are not implied by the basic Admin screen.
