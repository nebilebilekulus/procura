-- Shared-hosting manual bundle for database/migrations/0018_delivery_idempotency.sql
-- Before running, confirm this migration is absent from schema_migrations.
-- Run only against the dedicated PROCURA database, one migration file at a time.
-- If any statement fails, STOP and inspect the schema; do not rerun blindly.
-- Idempotent receiving requests. Tokens are scoped to one organization member and purchase order.
ALTER TABLE deliveries
  ADD COLUMN idempotency_key CHAR(64) NULL AFTER delivery_number,
  ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key,
  ADD UNIQUE KEY uq_deliveries_idempotency (organization_id, purchase_order_id, received_by_membership_id, idempotency_key);

-- RECORD MIGRATION ONLY AFTER ALL DDL ABOVE SUCCEEDED.
INSERT INTO schema_migrations (migration, checksum, applied_at)
VALUES ('0018_delivery_idempotency.sql', '2e84255533f240a28c1b5acad8fe3f402a002f5b5d5c1b8d8963ba491a89938c', UTC_TIMESTAMP());
