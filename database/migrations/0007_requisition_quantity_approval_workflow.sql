-- Turn quantity adjustment records into an explicit request/approval workflow.
ALTER TABLE requisition_quantity_adjustments
  MODIFY approved_by_membership_id CHAR(36) NULL,
  ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'pending' AFTER resulting_quantity,
  ADD COLUMN approved_at DATETIME NULL AFTER created_at,
  ADD KEY ix_rqa_org_status (organization_id, status);
