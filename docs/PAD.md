# PROCURA — Product Architecture Document (PAD)

**Version:** 0.2  
**Status:** Working baseline; business rules require pilot validation.

## Product vision

A modular, multi-tenant procurement platform managing demand from locations and functional units through central purchasing, supplier orders and receiving. Be Well is the first pilot; the product must not be hard-coded to one company or industry.

## Delivery priority

The immediate goal is a reliable first operational release, deployed early enough to validate real workflows and expose operational friction. Prefer completing the core flow and fixing observed defects over adding advanced administration or speculative modules.

Architecture should preserve clear extension points for platform-level user/role administration, organizational scopes and catalog media. The pilot Admin UI may expose narrowly approved organization-level controls where operationally required; this does not imply a general role builder.

## Pilot organization

Initial locations:
- Be Well Zvezdara
- Be Well Voždovac
- Be Well Zemun

The organization hierarchy and permissions must support additional business units, locations and departments without code changes.

## MVP modules

1. Organization and locations
2. Users, memberships, roles and location access
3. Product catalog and units of measure
4. Supplier directory and product-supplier mapping
5. Requisitions and duplicate-demand control
6. Central procurement dashboard
7. Purchase orders and allocations
8. Delivery and receiving, including partial receipts
9. Audit history
10. Basic operational reports

## Product catalog fields

A product record includes its existing identity, category, unit and note fields, plus:
- Optional main product image.
- Optional external product/reference URL (for example, manufacturer or supplier product page).

Image and URL are product-level attributes, not supplier-mapping attributes. A product can have multiple suppliers while retaining one canonical catalog image and reference URL. The image is uploaded and managed by the application; store the file reference/path in the database, not image binary data. Validate actual image content and size, use private storage and authorized delivery where practical, and never treat a remote URL as a trusted image upload. No remote image hotlinking or automatic remote fetch is required for the first release.

## Requisition line statuses

The pilot's four operational statuses:
- Trebovano
- Poručeno – Čeka isporuku
- Na čekanju
- Isporučeno

These statuses apply to requisition lines, not merely the requisition header.

A hold requires a reason. Initial reason codes:
- Supplier has no stock
- Logistics issue
- Supplier delay
- Awaiting supplier confirmation
- Payment/documentation
- Other (comment required)

Cancellation/withdrawal is a separate lifecycle decision and must not be silently forced into one of the four operational statuses. The exact cancellation workflow remains to be confirmed.

## Requisition and ordering rules

- Duplicate detection is scoped by organization + location + product + active demand.
- Duplicate detection is independent of supplier.
- Show existing requested quantity, supplier and status before allowing an additional request.
- Any approved additional quantity must be explicit and auditable.
- One purchase order belongs to one supplier.
- A purchase order can consolidate multiple requisition lines and locations.
- A requisition line may be fulfilled through multiple purchase order allocations when necessary.
- Allocated quantities must be validated transactionally to prevent over-allocation.
- A purchase order may have multiple deliveries.
- Each receipt records ordered and received quantities, destination and receiver.
- Partial receipt remains open until the requested quantity is fulfilled or the outstanding quantity is explicitly placed on hold.

## Organization, roles and authorization

The authorization model separates:
- **User/account:** the person using the application.
- **Role:** a reusable set of permissions.
- **Permission:** a specific application capability enforced server-side.
- **Scope:** the organizations, locations and (when approved) functional organizational units where the permission applies.

The pilot role concepts are employee, café/location manager, functional/system manager, procurement and organization administrator. A platform-level Master Admin is separate from tenant-level roles.

The exact functional/system-manager visibility scope remains an open business decision: it must be explicitly decided whether that role sees only its own functional unit or all organizational requisitions. Do not grant broader visibility by assumption. Separately, PR #7 introduces individual financial grants on a membership within one organization: `financial.view`, `financial.invoice.manage`, `financial.posting.manage` and `financial.payment.manage`. These are independent capabilities, administered by an organization administrator and audited; financial visibility does not imply write access. The grants do not resolve or replace the separate functional-unit/requisition visibility decision.

The platform Master Admin user overview, global role assignment and configurable role-builder screens are later-release features. The current organization Admin panel includes basic membership administration and the limited financial grant controls described above. The underlying model should remain extensible, but the first operational release needs only the minimum user/role/scope administration required to operate securely. A role builder may combine existing application permissions; adding a permission that represents new application behavior still requires code and tests.

## Supplier and delivery complexity

Source operational records show supplier-specific ordering cutoffs, delivery schedules, minimum orders, surcharges, availability changes, logistics delays, urgent off-cycle requests, split deliveries and inter-location allocation.

MVP should record supplier notes and expected delivery dates. Configurable ordering calendars, minimum-order validation, hub receiving and inter-location transfers are candidates for a later release unless pilot testing proves they are essential.

## MVP exclusions

- Master Admin administration UI and configurable role builder
- Automated supplier order sending
- Accounting/ERP integration
- Full automated stock control
- Forecasting and advanced AI
- Native mobile application
- SaaS billing and subscription management

## Acceptance criteria

- Employees can submit requests from a phone browser.
- Duplicate active demand is detected reliably.
- Procurement can consolidate demand into supplier orders.
- Users see only authorized organizations/locations/functional units.
- Hold reasons are recorded.
- Receipts can be entered per delivery document.
- Partial receipts do not falsely close outstanding demand.
- Product image and external reference URL are optional, safely validated and do not block product creation when absent.
- Material changes are auditable.
- Cross-tenant access tests prove isolation.

## Open decisions

- Exact functional/system-manager visibility scope.
- Exact cancellation/withdrawal workflow.
- Approval thresholds and who approves which requests.
- Whether procurement may change requested quantities and how changes are approved.
- Whether initial receiving is directly at each location or sometimes at a central hub.
- Canonical units and supplier pack/conversion rules.
- Whether supplier calendars/minimum order rules are mandatory for MVP.
- Data cleanup and validation rules for the imported Excel catalog.
