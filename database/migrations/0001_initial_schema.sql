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
