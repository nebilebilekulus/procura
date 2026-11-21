-- Requisition concurrency locks and auditable quantity adjustments.
-- Existing requisition tables are retained; this migration adds supporting structures.

CREATE TABLE requisition_demand_locks (
  organization_id CHAR(36) NOT NULL,
  location_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (organization_id, location_id, product_id),
  CONSTRAINT fk_rdl_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_rdl_location FOREIGN KEY (location_id, organization_id) REFERENCES locations(id, organization_id),
  CONSTRAINT fk_rdl_product FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE requisition_quantity_adjustments (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  requisition_item_id CHAR(36) NOT NULL,
  requested_by_membership_id CHAR(36) NOT NULL,
  approved_by_membership_id CHAR(36) NOT NULL,
  previous_quantity DECIMAL(18,4) NOT NULL,
  increment_quantity DECIMAL(18,4) NOT NULL,
  resulting_quantity DECIMAL(18,4) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_rqa_item_date (requisition_item_id, created_at),
  CONSTRAINT fk_rqa_item FOREIGN KEY (requisition_item_id, organization_id) REFERENCES requisition_items(id, organization_id),
  CONSTRAINT fk_rqa_requester FOREIGN KEY (requested_by_membership_id, organization_id) REFERENCES memberships(id, organization_id),
  CONSTRAINT fk_rqa_approver FOREIGN KEY (approved_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
