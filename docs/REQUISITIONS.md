# Trebovanja — domain rules and first release

## Purpose and boundary

A requisition records a location's demand. It is not a supplier purchase order. Procurement may consolidate requisition lines from multiple locations into one purchase order for one supplier. Requisition and purchase-order lifecycles remain separate.

A requisition header belongs to exactly one organization and one location. It records its requester, request number, timestamp and optional header note. Individual product lines carry their own quantities, supplier preference and lifecycle status.

## Requisition line statuses

Persist stable codes; display Serbian labels:

| Code | Label | Meaning |
|---|---|---|
| `requested` | Trebovano | Demand is active and not yet ordered |
| `ordered_pending_delivery` | Poručeno – čeka isporuku | Quantity has been committed to a purchase order and is awaiting receipt |
| `on_hold` | Na čekanju | Demand is intentionally paused; a reason is mandatory |
| `delivered` | Isporučeno | Full requested quantity has been received and allocated |

Status is per line, not per requisition header. A single requisition may contain lines in different states. Partial receipt does not set a line to delivered; it remains ordered_pending_delivery until the outstanding quantity is fully received.

## Allowed transitions

- New line -> `requested`.
- `requested` -> `ordered_pending_delivery` only when a purchase-order allocation is created.
- `requested` -> `on_hold` only with a non-empty reason code and explanatory note.
- `on_hold` -> `requested` when released; retain the previous hold event in history.
- `ordered_pending_delivery` -> `delivered` only through receiving/allocation logic when the full requested quantity has been received.
- No direct user action may mark a line delivered.
- A line cannot be edited/deleted to erase its procurement or receiving history.

Cancellation and reopening after delivery are deliberately out of the first release pending an explicit business decision.

## Purchase-order allocation boundary

A supplier purchase order belongs to exactly one supplier. Its lines may consolidate the same product from multiple locations, but every quantity must be fully allocated to one or more existing requisition lines in the same organization and base unit.

Creating a draft purchase order records allocations but does not change requisition line status. The procurement user must explicitly confirm that the order was sent to the supplier. Only then does the system change allocated `requested` lines to `ordered_pending_delivery`, with status history and audit events.

Allocation constraints:
- A requisition line may be split across multiple purchase orders.
- A purchase-order line may consolidate allocations from multiple locations.
- Total active allocations across purchase orders cannot exceed the requested quantity.
- A purchase-order line quantity must equal the sum of its allocations; unallocated over-ordering is not supported in this first implementation.
- On-hold lines cannot be allocated.
- Draft creation and confirmation are tenant- and location-scoped and transactional.
- Supplier selection on the requisition remains a preference; procurement may select another supplier without rewriting the original request.

## Delivery and partial receiving

A delivery note belongs to one purchase order and records the receiving location, receiving user, supplier delivery-note number, timestamp and optional note. Each delivery line references one purchase-order line and records the quantity actually received in the purchase-order unit.

Every received quantity must be allocated back to the original requisition lines already allocated to that purchase-order line. The sum of those allocations must equal the received quantity on the delivery line. The system rejects quantities above the outstanding purchase-order line quantity or above the outstanding allocation for a requisition line.

Multiple delivery notes are allowed for one purchase order. A partial receipt leaves the purchase order in `partially_received` and requisition lines in `ordered_pending_delivery`. A requisition line becomes `delivered` only when cumulative received allocations across all its purchase orders equal its full requested quantity. The purchase order becomes `received` only when all its lines have been fully received.

Each delivery and requisition status change is committed with its history and audit records in one transaction. Discrepancy notes are retained on delivery lines. Over-receipt is rejected in this first release; a separate approved exception workflow is required before supporting it.

## Duplicate-demand protection

The duplicate key is organization + location + product + active demand. Supplier selection is deliberately excluded: choosing another supplier does not make the same demand a new requirement.

The active duplicate states are `requested`, `ordered_pending_delivery` and `on_hold`. Delivered demand is historical and does not block a new requirement.

When a duplicate is found, the system must show the existing line's outstanding/requested quantity, selected supplier (if any), status, request number and date. It must not silently create another line.

The check and insert/update must be concurrency-safe. Serialize competing writes for the same organization/location/product, then re-check active demand inside the transaction. A browser-only pre-check is insufficient.

### Additional quantity exception

A user may not bypass a duplicate by submitting a second line. If more quantity is genuinely needed, an authorized approver must explicitly approve the increase against the existing active line.

The exception must:
- capture the requested increment and resulting quantity;
- require a non-empty business reason;
- record requesting actor, approving actor and timestamps;
- preserve before/after quantities in an immutable adjustment record and audit event;
- be committed atomically with the quantity change.

The permission must be separate from ordinary request creation and location management. The first implementation should expose this as a dedicated permission, not a hidden form flag or a generic admin bypass.

## Quantities and units

Requisition quantity is stored as DECIMAL, never floating point. A line uses the product's canonical base unit. The service validates that the submitted unit matches the product's current base unit; order-pack conversion belongs to the supplier mapping/purchase-order boundary and must not distort location demand.

Quantity must be greater than zero. Quantity precision is limited to four decimal places, matching the existing schema.

## Supplier selection

A selected supplier is an optional preference on a requisition line, not a commitment or a purchase order. The selected supplier must be active and belong to the same organization. Procurement may choose a different supplier when creating the purchase order; that choice must not rewrite the original request history.

## Authorization and visibility

- Request creation requires `requisition.create` and access to the target location.
- A requester can view their own requisitions with `requisition.view_own`, subject to active membership and organization context.
- Location managers can view/manage requisitions only for locations assigned to them, using `requisition.view_location` and `requisition.manage_location`.
- Procurement can view/manage the organization's requisitions within its assigned location scope; any organization-wide procurement scope must be granted explicitly rather than inferred from a role name.
- Quantity override approval uses a dedicated `requisition.quantity_override` permission and is always audited.
- Every read and write is tenant-scoped server-side. Organization and location identifiers supplied by the browser are never trusted without membership/location authorization checks.


## Procurement worklist

The procurement worklist is a first-class operational screen, separate from the location requisition-entry screen.

- It consolidates active demand across the locations explicitly assigned to the procurement membership.
- The initial view groups demand by product and base unit, showing a requested total and the number of locations/source lines.
- Every grouped product retains its original requisition lines: location, quantity, request number/date, status, selected supplier, allocated ordered quantity and received quantity.
- Search covers product, SKU, location, requisition number and selected supplier. Status filters distinguish requested, ordered-pending-delivery and on-hold demand.
- Consolidation is a presentation aid only. It does not merge or rewrite requisition lines; purchase-order allocations remain linked to each source demand line.
- Organization-wide visibility is never inferred from the procurement role. The worklist is restricted to locations explicitly assigned to the current membership.

The original requisition screen is not itself a bulk supplier-comparison or delivery-scheduling interface. The later purchase-order workflow is documented separately below; supplier price comparison, bulk supplier replacement and delivery scheduling remain outside the currently documented workflow.


## Procurement lifecycle display

The procurement screen presents a derived operational stage without changing the persisted requisition-line state machine. Requisition status and supplier purchase-order status are separate lifecycles and must not be conflated.

| Display stage | Source condition | Meaning |
|---|---|---|
| Za poručivanje | `requested` with no active draft allocation | Demand is open and not yet reserved in a draft |
| U nacrtu porudžbenice | `requested` with an allocation to a draft purchase order | Quantity is reserved in a draft; the supplier has not yet been sent the order |
| Poručeno – čeka isporuku | `ordered_pending_delivery` with no received quantity | Supplier order was confirmed as sent; receipt is pending |
| Delimično primljeno | `ordered_pending_delivery` with a positive received quantity | Some, but not all, of the requested quantity has been received |
| Primljeno | `delivered` | Full requested quantity has been received |
| Na čekanju | `on_hold` | Demand is paused; the current hold note must be visible in the procurement row |

Draft allocations, sent-order allocations and received allocations must be shown separately. A draft must never be presented as an order sent to the supplier. Partial receipt is a display stage derived from received quantity; it does not create a new persisted requisition status. Fully received lines remain available through the completed-status filter, while the default active view excludes them.

The current hold explanation is stored on the requisition line and shown alongside the `Na čekanju` stage. Every hold/release event remains in append-only `requisition_status_history` and audit records. A future history/detail view may expose the complete event timeline; the procurement list must not imply that the current note is the full history.

## Purchase-order draft workflow

- Procurement selects one active supplier and one or more open demand lines.
- Only requested or ordered-pending lines with a positive unallocated balance can be selected.
- The UI defaults each line to its remaining unallocated quantity; a smaller positive quantity supports partial ordering.
- Demand lines for the same product and base unit are consolidated into one purchase-order line for that supplier.
- Each consolidated line retains separate allocations to the original requisition items and their locations.
- Draft creation does not change requisition statuses. The separate `markOrdered()` action changes eligible demand only after the order has actually been sent.
- Supplier choice is explicit for the whole draft. Automatic supplier recommendation, supplier price comparison, product pack conversion, editing/cancelling drafts and the sent-order confirmation screen remain future work.

## History and audit

Every status transition writes `requisition_status_history` and an audit event in the same transaction as the state change. Quantity increases, hold/release, supplier preference changes and purchase-order allocation are also material events. History is append-only; corrections are new events, not destructive edits.

## First-release acceptance tests

1. Create a requisition for an accessible location and active product.
2. Reject inactive products, inactive locations, cross-tenant products/suppliers and unauthorized locations.
3. Reject zero, negative, malformed and over-precision quantities.
4. Detect same product at same location even when supplier differs.
5. Do not treat the same product at another location as a duplicate.
6. Treat requested, ordered-pending and on-hold lines as active duplicates; delivered lines do not block a new request.
7. Concurrent duplicate submissions cannot create two active lines.
8. Duplicate response returns the existing quantity, supplier, status, request number and date.
9. Additional quantity requires dedicated approval, reason, before/after record and audit.
10. Hold cannot be set without a reason; release restores requested state and preserves history.
11. Ordinary users cannot mark lines ordered or delivered; order creation and receiving own those transitions.
12. Partial receipt leaves the line ordered-pending; only full receipt marks it delivered.
13. All list/detail queries enforce tenant and location scope.
