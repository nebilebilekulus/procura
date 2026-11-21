-- PROCURA complete initial database dump
-- Target: MariaDB 10.11 / MySQL compatible
-- Import into the EMPTY database pantcrs1_nabavka via phpMyAdmin.
-- Includes schema migrations 0001-0007 and Be Well pilot seeds 0001-0002.
-- Does not create users or passwords. First administrator is provisioned separately.

-- ===== SOURCE: database/migrations/0001_initial_schema.sql =====

-- PROCURA initial schema v0.1
-- Target: MariaDB 10.11 (InnoDB, utf8mb4).
-- IDs are application-generated UUID strings (CHAR(36)) to ease later PostgreSQL migration.
-- Do not run on the WordPress database. Target only pantcrs1_nabavka after a verified backup.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE organizations (
  id CHAR(36) NOT NULL,
  name VARCHAR(190) NOT NULL,
  slug VARCHAR(100) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Europe/Belgrade',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_organizations_slug (slug),
  UNIQUE KEY uq_organizations_id_scope (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE locations (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  code VARCHAR(50) NOT NULL,
  name VARCHAR(190) NOT NULL,
  address VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_locations_org_code (organization_id, code),
  UNIQUE KEY uq_locations_id_org (id, organization_id),
  CONSTRAINT fk_locations_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id CHAR(36) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(190) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at DATETIME NULL,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE memberships (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_memberships_org_user (organization_id, user_id),
  UNIQUE KEY uq_memberships_id_org (id, organization_id),
  CONSTRAINT fk_memberships_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_memberships_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(100) NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_org_code (organization_id, code),
  UNIQUE KEY uq_roles_id_org (id, organization_id),
  CONSTRAINT fk_roles_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id CHAR(36) NOT NULL,
  code VARCHAR(100) NOT NULL,
  description VARCHAR(255) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
  organization_id CHAR(36) NOT NULL,
  role_id CHAR(36) NOT NULL,
  permission_id CHAR(36) NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  KEY ix_role_permissions_org (organization_id),
  CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id, organization_id) REFERENCES roles(id, organization_id),
  CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE membership_roles (
  organization_id CHAR(36) NOT NULL,
  membership_id CHAR(36) NOT NULL,
  role_id CHAR(36) NOT NULL,
  PRIMARY KEY (membership_id, role_id),
  CONSTRAINT fk_membership_roles_membership FOREIGN KEY (membership_id, organization_id) REFERENCES memberships(id, organization_id),
  CONSTRAINT fk_membership_roles_role FOREIGN KEY (role_id, organization_id) REFERENCES roles(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE membership_location_access (
  organization_id CHAR(36) NOT NULL,
  membership_id CHAR(36) NOT NULL,
  location_id CHAR(36) NOT NULL,
  PRIMARY KEY (membership_id, location_id),
  CONSTRAINT fk_mla_membership FOREIGN KEY (membership_id, organization_id) REFERENCES memberships(id, organization_id),
  CONSTRAINT fk_mla_location FOREIGN KEY (location_id, organization_id) REFERENCES locations(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_categories (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  parent_id CHAR(36) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_id_org (id, organization_id),
  KEY ix_categories_org_name (organization_id, name),
  CONSTRAINT fk_categories_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id, organization_id) REFERENCES product_categories(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE units_of_measure (
  id CHAR(36) NOT NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(80) NOT NULL,
  symbol VARCHAR(20) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uom_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  category_id CHAR(36) NULL,
  base_unit_id CHAR(36) NOT NULL,
  sku VARCHAR(80) NULL,
  name VARCHAR(190) NOT NULL,
  description TEXT NULL,
  barcode VARCHAR(80) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_id_org (id, organization_id),
  UNIQUE KEY uq_products_org_sku (organization_id, sku),
  KEY ix_products_org_name (organization_id, name),
  CONSTRAINT fk_products_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id, organization_id) REFERENCES product_categories(id, organization_id),
  CONSTRAINT fk_products_uom FOREIGN KEY (base_unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  code VARCHAR(60) NULL,
  name VARCHAR(190) NOT NULL,
  contact_name VARCHAR(190) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(80) NULL,
  address VARCHAR(255) NULL,
  payment_terms VARCHAR(255) NULL,
  currency CHAR(3) NOT NULL DEFAULT 'RSD',
  notes TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppliers_id_org (id, organization_id),
  UNIQUE KEY uq_suppliers_org_code (organization_id, code),
  KEY ix_suppliers_org_name (organization_id, name),
  CONSTRAINT fk_suppliers_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_suppliers (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  supplier_id CHAR(36) NOT NULL,
  supplier_sku VARCHAR(100) NULL,
  order_unit_id CHAR(36) NOT NULL,
  units_per_order_unit DECIMAL(18,6) NOT NULL DEFAULT 1,
  supplier_product_name VARCHAR(190) NULL,
  is_preferred TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_suppliers_id_org (id, organization_id),
  UNIQUE KEY uq_product_supplier_pair (organization_id, product_id, supplier_id),
  CONSTRAINT fk_ps_product FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id),
  CONSTRAINT fk_ps_supplier FOREIGN KEY (supplier_id, organization_id) REFERENCES suppliers(id, organization_id),
  CONSTRAINT fk_ps_uom FOREIGN KEY (order_unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE requisitions (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  location_id CHAR(36) NOT NULL,
  requested_by_membership_id CHAR(36) NOT NULL,
  request_number VARCHAR(50) NOT NULL,
  requested_at DATETIME NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_requisitions_id_org (id, organization_id),
  UNIQUE KEY uq_requisitions_org_number (organization_id, request_number),
  CONSTRAINT fk_requisitions_location FOREIGN KEY (location_id, organization_id) REFERENCES locations(id, organization_id),
  CONSTRAINT fk_requisitions_member FOREIGN KEY (requested_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE requisition_items (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  requisition_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  requested_quantity DECIMAL(18,4) NOT NULL,
  unit_id CHAR(36) NOT NULL,
  selected_supplier_id CHAR(36) NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'requested',
  hold_reason_code VARCHAR(60) NULL,
  hold_note VARCHAR(500) NULL,
  note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_requisition_items_id_org (id, organization_id),
  KEY ix_req_items_org_status (organization_id, status),
  KEY ix_req_items_requisition (requisition_id),
  CONSTRAINT fk_ri_requisition FOREIGN KEY (requisition_id, organization_id) REFERENCES requisitions(id, organization_id),
  CONSTRAINT fk_ri_product FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id),
  CONSTRAINT fk_ri_supplier FOREIGN KEY (selected_supplier_id, organization_id) REFERENCES suppliers(id, organization_id),
  CONSTRAINT fk_ri_unit FOREIGN KEY (unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE requisition_status_history (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  requisition_item_id CHAR(36) NOT NULL,
  from_status VARCHAR(40) NULL,
  to_status VARCHAR(40) NOT NULL,
  reason_code VARCHAR(60) NULL,
  note VARCHAR(500) NULL,
  changed_by_membership_id CHAR(36) NOT NULL,
  changed_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_rsh_item_date (requisition_item_id, changed_at),
  CONSTRAINT fk_rsh_item FOREIGN KEY (requisition_item_id, organization_id) REFERENCES requisition_items(id, organization_id),
  CONSTRAINT fk_rsh_member FOREIGN KEY (changed_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_orders (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  supplier_id CHAR(36) NOT NULL,
  order_number VARCHAR(50) NOT NULL,
  supplier_order_number VARCHAR(100) NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'draft',
  created_by_membership_id CHAR(36) NOT NULL,
  ordered_at DATETIME NULL,
  expected_delivery_at DATETIME NULL,
  currency CHAR(3) NOT NULL DEFAULT 'RSD',
  note TEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_po_id_org (id, organization_id),
  UNIQUE KEY uq_po_org_number (organization_id, order_number),
  CONSTRAINT fk_po_supplier FOREIGN KEY (supplier_id, organization_id) REFERENCES suppliers(id, organization_id),
  CONSTRAINT fk_po_member FOREIGN KEY (created_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_order_items (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  purchase_order_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  product_supplier_id CHAR(36) NULL,
  quantity DECIMAL(18,4) NOT NULL,
  unit_id CHAR(36) NOT NULL,
  unit_price DECIMAL(18,4) NULL,
  note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_poi_id_org (id, organization_id),
  CONSTRAINT fk_poi_po FOREIGN KEY (purchase_order_id, organization_id) REFERENCES purchase_orders(id, organization_id),
  CONSTRAINT fk_poi_product FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id),
  CONSTRAINT fk_poi_product_supplier FOREIGN KEY (product_supplier_id, organization_id) REFERENCES product_suppliers(id, organization_id),
  CONSTRAINT fk_poi_unit FOREIGN KEY (unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_order_allocations (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  purchase_order_item_id CHAR(36) NOT NULL,
  requisition_item_id CHAR(36) NOT NULL,
  allocated_quantity DECIMAL(18,4) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_poa_id_org (id, organization_id),
  KEY ix_poa_requisition_item (requisition_item_id),
  CONSTRAINT fk_poa_poi FOREIGN KEY (purchase_order_item_id, organization_id) REFERENCES purchase_order_items(id, organization_id),
  CONSTRAINT fk_poa_ri FOREIGN KEY (requisition_item_id, organization_id) REFERENCES requisition_items(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE deliveries (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  purchase_order_id CHAR(36) NOT NULL,
  delivery_number VARCHAR(100) NULL,
  received_at DATETIME NOT NULL,
  received_at_location_id CHAR(36) NOT NULL,
  received_by_membership_id CHAR(36) NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_deliveries_id_org (id, organization_id),
  CONSTRAINT fk_deliveries_po FOREIGN KEY (purchase_order_id, organization_id) REFERENCES purchase_orders(id, organization_id),
  CONSTRAINT fk_deliveries_location FOREIGN KEY (received_at_location_id, organization_id) REFERENCES locations(id, organization_id),
  CONSTRAINT fk_deliveries_member FOREIGN KEY (received_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_items (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  delivery_id CHAR(36) NOT NULL,
  purchase_order_item_id CHAR(36) NOT NULL,
  received_quantity DECIMAL(18,4) NOT NULL,
  unit_id CHAR(36) NOT NULL,
  discrepancy_note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_items_id_org (id, organization_id),
  CONSTRAINT fk_di_delivery FOREIGN KEY (delivery_id, organization_id) REFERENCES deliveries(id, organization_id),
  CONSTRAINT fk_di_poi FOREIGN KEY (purchase_order_item_id, organization_id) REFERENCES purchase_order_items(id, organization_id),
  CONSTRAINT fk_di_unit FOREIGN KEY (unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_allocations (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  delivery_item_id CHAR(36) NOT NULL,
  requisition_item_id CHAR(36) NOT NULL,
  allocated_received_quantity DECIMAL(18,4) NOT NULL,
  destination_location_id CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_da_delivery_item FOREIGN KEY (delivery_item_id, organization_id) REFERENCES delivery_items(id, organization_id),
  CONSTRAINT fk_da_requisition_item FOREIGN KEY (requisition_item_id, organization_id) REFERENCES requisition_items(id, organization_id),
  CONSTRAINT fk_da_location FOREIGN KEY (destination_location_id, organization_id) REFERENCES locations(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id CHAR(36) NOT NULL,
  organization_id CHAR(36) NOT NULL,
  actor_membership_id CHAR(36) NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(100) NOT NULL,
  entity_id CHAR(36) NULL,
  before_data LONGTEXT NULL,
  after_data LONGTEXT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_audit_org_date (organization_id, created_at),
  KEY ix_audit_entity (organization_id, entity_type, entity_id),
  CONSTRAINT fk_audit_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;


-- ===== SOURCE: database/migrations/0002_login_attempts.sql =====

-- Login throttling. Hashes only; no raw email or IP is retained in this table.
CREATE TABLE login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email_fingerprint CHAR(64) NOT NULL,
  ip_fingerprint CHAR(64) NOT NULL,
  attempted_at DATETIME NOT NULL,
  was_successful TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_login_attempts_email_time (email_fingerprint, attempted_at),
  KEY ix_login_attempts_ip_time (ip_fingerprint, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ===== SOURCE: database/migrations/0003_product_replacement_and_units.sql =====

-- Preserve product replacement lineage and extend the canonical unit catalog.
-- A retired product remains in history; a replacement receives a new immutable ID.

ALTER TABLE products
  ADD COLUMN replaced_by_product_id CHAR(36) NULL AFTER barcode,
  ADD KEY ix_products_replaced_by (replaced_by_product_id, organization_id),
  ADD CONSTRAINT fk_products_replaced_by
    FOREIGN KEY (replaced_by_product_id, organization_id)
    REFERENCES products(id, organization_id);

INSERT INTO units_of_measure (id, code, name, symbol)
VALUES
('30000000-0000-4000-8000-000000000008', 'BOTTLE', 'Boca', 'boca'),
('30000000-0000-4000-8000-000000000009', 'ROLL', 'Rola', 'rol'),
('30000000-0000-4000-8000-000000000010', 'PAIR', 'Par', 'par'),
('30000000-0000-4000-8000-000000000011', 'SET', 'Set', 'set'),
('30000000-0000-4000-8000-000000000012', 'CRATE', 'Gajba', 'gajba'),
('30000000-0000-4000-8000-000000000013', 'BARREL', 'Bure', 'bure'),
('30000000-0000-4000-8000-000000000014', 'TONNE', 'Tona', 't')
ON DUPLICATE KEY UPDATE name = VALUES(name), symbol = VALUES(symbol);


-- ===== SOURCE: database/migrations/0004_catalog_import_staging.sql =====

-- Versioned, tenant-scoped catalog import staging. No live catalog writes occur here.
CREATE TABLE catalog_import_batches (
 id CHAR(36) NOT NULL, organization_id CHAR(36) NOT NULL, uploaded_by_membership_id CHAR(36) NOT NULL,
 source_filename VARCHAR(255) NOT NULL, source_sha256 CHAR(64) NOT NULL, source_sheet VARCHAR(120) NOT NULL,
 status VARCHAR(30) NOT NULL DEFAULT 'staged', version INT UNSIGNED NOT NULL DEFAULT 1,
 total_rows INT UNSIGNED NOT NULL DEFAULT 0, valid_rows INT UNSIGNED NOT NULL DEFAULT 0,
 warning_rows INT UNSIGNED NOT NULL DEFAULT 0, blocked_rows INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL, validated_at DATETIME NULL, approved_at DATETIME NULL, applied_at DATETIME NULL,
 PRIMARY KEY (id), UNIQUE KEY uq_catalog_import_batch_org (id, organization_id),
 KEY ix_catalog_import_batches_org_date (organization_id, created_at),
 CONSTRAINT fk_cib_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CONSTRAINT fk_cib_member FOREIGN KEY (uploaded_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE catalog_import_rows (
 id CHAR(36) NOT NULL, organization_id CHAR(36) NOT NULL, batch_id CHAR(36) NOT NULL,
 source_sheet VARCHAR(120) NOT NULL, source_row_number INT UNSIGNED NOT NULL, source_id VARCHAR(100) NULL,
 original_data JSON NOT NULL, normalized_data JSON NOT NULL, validation_messages JSON NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'blocked', created_at DATETIME NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY uq_catalog_import_row_source (batch_id, source_sheet, source_row_number),
 KEY ix_catalog_import_rows_batch_status (batch_id, status),
 CONSTRAINT fk_cir_batch FOREIGN KEY (batch_id, organization_id) REFERENCES catalog_import_batches(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ===== SOURCE: database/migrations/0005_catalog_import_mapping_approval.sql =====

-- Explicit per-row reference resolution and version-bound approval.
ALTER TABLE catalog_import_batches
  ADD COLUMN approved_by_membership_id CHAR(36) NULL AFTER approved_at,
  ADD COLUMN approved_version INT UNSIGNED NULL AFTER approved_by_membership_id,
  ADD CONSTRAINT fk_cib_approved_member
    FOREIGN KEY (approved_by_membership_id, organization_id)
    REFERENCES memberships(id, organization_id);

ALTER TABLE catalog_import_rows
  ADD COLUMN mapped_category_id CHAR(36) NULL AFTER normalized_data,
  ADD COLUMN category_resolved TINYINT(1) NOT NULL DEFAULT 0 AFTER mapped_category_id,
  ADD COLUMN mapped_unit_id CHAR(36) NULL AFTER category_resolved,
  ADD COLUMN mapped_supplier_id CHAR(36) NULL AFTER mapped_unit_id,
  ADD COLUMN supplier_resolution VARCHAR(24) NOT NULL DEFAULT 'unresolved' AFTER mapped_supplier_id,
  ADD COLUMN resolved_active TINYINT(1) NULL AFTER supplier_resolution,
  ADD COLUMN mapping_confirmed TINYINT(1) NOT NULL DEFAULT 0 AFTER resolved_active,
  ADD COLUMN applied_product_id CHAR(36) NULL AFTER mapping_confirmed,
  ADD CONSTRAINT fk_cir_mapped_category
    FOREIGN KEY (mapped_category_id, organization_id)
    REFERENCES product_categories(id, organization_id),
  ADD CONSTRAINT fk_cir_mapped_unit
    FOREIGN KEY (mapped_unit_id) REFERENCES units_of_measure(id),
  ADD CONSTRAINT fk_cir_mapped_supplier
    FOREIGN KEY (mapped_supplier_id, organization_id)
    REFERENCES suppliers(id, organization_id),
  ADD CONSTRAINT fk_cir_applied_product
    FOREIGN KEY (applied_product_id, organization_id)
    REFERENCES products(id, organization_id),
  ADD KEY ix_cir_applied_product (applied_product_id);


-- ===== SOURCE: database/migrations/0006_requisition_demand_controls.sql =====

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


-- ===== SOURCE: database/migrations/0007_requisition_quantity_approval_workflow.sql =====

-- Turn quantity adjustment records into an explicit request/approval workflow.
ALTER TABLE requisition_quantity_adjustments
  MODIFY approved_by_membership_id CHAR(36) NULL,
  ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'pending' AFTER resulting_quantity,
  ADD COLUMN approved_at DATETIME NULL AFTER created_at,
  ADD KEY ix_rqa_org_status (organization_id, status);


-- ===== SOURCE: database/seeds/0001_be_well_pilot.sql =====

-- Initial Be Well pilot seed. Safe to run repeatedly.
-- IDs are fixed UUIDs for reproducible installation; change only through a new seed migration.
INSERT INTO organizations (id, name, slug, status, timezone, created_at, updated_at)
VALUES ('10000000-0000-4000-8000-000000000001', 'Be Well', 'be-well', 'active', 'Europe/Belgrade', UTC_TIMESTAMP(), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), timezone = VALUES(timezone);

INSERT INTO locations (id, organization_id, code, name, is_active, created_at, updated_at)
VALUES
('20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001', 'ZVEZDARA', 'Be Well Zvezdara', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
('20000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000001', 'VOZDOVAC', 'Be Well Voždovac', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
('20000000-0000-4000-8000-000000000003', '10000000-0000-4000-8000-000000000001', 'ZEMUN', 'Be Well Zemun', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE name = VALUES(name), is_active = VALUES(is_active);

INSERT INTO units_of_measure (id, code, name, symbol)
VALUES
('30000000-0000-4000-8000-000000000001', 'PCS', 'Komad', 'kom'),
('30000000-0000-4000-8000-000000000002', 'KG', 'Kilogram', 'kg'),
('30000000-0000-4000-8000-000000000003', 'G', 'Gram', 'g'),
('30000000-0000-4000-8000-000000000004', 'L', 'Litar', 'l'),
('30000000-0000-4000-8000-000000000005', 'ML', 'Mililitar', 'ml'),
('30000000-0000-4000-8000-000000000006', 'BOX', 'Kutija', 'kut'),
('30000000-0000-4000-8000-000000000007', 'PACK', 'Pakovanje', 'pak')
ON DUPLICATE KEY UPDATE name = VALUES(name), symbol = VALUES(symbol);


-- ===== SOURCE: database/seeds/0002_be_well_roles.sql =====

-- Initial Be Well role and permission catalog.
-- Role-to-permission mapping is a pilot baseline and must be reviewed with business owners.
INSERT INTO permissions (id, code, description) VALUES
('40000000-0000-4000-8000-000000000001', 'dashboard.view', 'View the organization dashboard'),
('40000000-0000-4000-8000-000000000002', 'requisition.create', 'Create requisitions for an assigned location'),
('40000000-0000-4000-8000-000000000003', 'requisition.view_own', 'View requisitions created by the current user'),
('40000000-0000-4000-8000-000000000004', 'requisition.view_location', 'View requisitions for accessible locations'),
('40000000-0000-4000-8000-000000000005', 'requisition.manage_location', 'Manage requisitions for accessible locations'),
('40000000-0000-4000-8000-000000000006', 'catalog.view', 'View product catalog'),
('40000000-0000-4000-8000-000000000007', 'catalog.manage', 'Manage product catalog'),
('40000000-0000-4000-8000-000000000008', 'supplier.view', 'View suppliers'),
('40000000-0000-4000-8000-000000000009', 'supplier.manage', 'Manage suppliers and product mappings'),
('40000000-0000-4000-8000-000000000010', 'purchase_order.view', 'View purchase orders'),
('40000000-0000-4000-8000-000000000011', 'purchase_order.manage', 'Create and manage purchase orders'),
('40000000-0000-4000-8000-000000000012', 'delivery.receive', 'Record deliveries and received quantities'),
('40000000-0000-4000-8000-000000000013', 'reports.view', 'View operational reports'),
('40000000-0000-4000-8000-000000000014', 'users.manage', 'Manage organization users and memberships'),
('40000000-0000-4000-8000-000000000015', 'roles.manage', 'Manage organization roles and permissions'),
('40000000-0000-4000-8000-000000000016', 'audit.view', 'View organization audit history'),
('40000000-0000-4000-8000-000000000017', 'organization.manage', 'Manage organization settings'),
('40000000-0000-4000-8000-000000000018', 'requisition.quantity_override', 'Approve additional requisition quantities')
ON DUPLICATE KEY UPDATE description = VALUES(description);

INSERT INTO roles (id, organization_id, code, name, is_system, created_at) VALUES
('41000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001', 'employee', 'Zaposleni', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000001', 'location_manager', 'Menadžer lokacije', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000003', '10000000-0000-4000-8000-000000000001', 'procurement', 'Nabavka', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000004', '10000000-0000-4000-8000-000000000001', 'org_admin', 'Administrator organizacije', 1, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE name = VALUES(name), is_system = VALUES(is_system);

-- Employee
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000001', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.create', 'requisition.view_own', 'catalog.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Location manager
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000002', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.create', 'requisition.view_own', 'requisition.view_location',
                 'requisition.manage_location', 'catalog.view', 'supplier.view', 'reports.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Procurement
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000003', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.view_location', 'requisition.manage_location',
                 'catalog.view', 'catalog.manage', 'supplier.view', 'supplier.manage',
                 'purchase_order.view', 'purchase_order.manage', 'delivery.receive', 'reports.view', 'audit.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Organization admin receives all current permissions.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000004', p.id
FROM permissions p
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
