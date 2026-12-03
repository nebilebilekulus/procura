-- Idempotent receiving requests. Tokens are scoped to one organization member and purchase order.
ALTER TABLE deliveries
  ADD COLUMN idempotency_key CHAR(64) NULL AFTER delivery_number,
  ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key,
  ADD UNIQUE KEY uq_deliveries_idempotency (organization_id, purchase_order_id, received_by_membership_id, idempotency_key);
