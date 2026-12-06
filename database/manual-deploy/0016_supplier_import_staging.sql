-- Shared-hosting manual bundle for database/migrations/0016_supplier_import_staging.sql
-- Before running, confirm this migration is absent from schema_migrations.
-- Run only against the dedicated PROCURA database, one migration file at a time.
-- If any statement fails, STOP and inspect the schema; do not rerun blindly.
-- Versioned, tenant-scoped staging for Octopus supplier registry imports.
-- Staging and preview never mutate the live suppliers table.
CREATE TABLE supplier_import_batches (
 id CHAR(36) NOT NULL,
 organization_id CHAR(36) NOT NULL,
 uploaded_by_membership_id CHAR(36) NOT NULL,
 source_filename VARCHAR(255) NOT NULL,
 source_sha256 CHAR(64) NOT NULL,
 source_sheet VARCHAR(120) NOT NULL,
 status VARCHAR(30) NOT NULL DEFAULT 'validated',
 version INT UNSIGNED NOT NULL DEFAULT 1,
 total_rows INT UNSIGNED NOT NULL DEFAULT 0,
 matched_rows INT UNSIGNED NOT NULL DEFAULT 0,
 new_rows INT UNSIGNED NOT NULL DEFAULT 0,
 manual_review_rows INT UNSIGNED NOT NULL DEFAULT 0,
 excluded_rows INT UNSIGNED NOT NULL DEFAULT 0,
 approved_version INT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 approved_at DATETIME NULL,
 applied_at DATETIME NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_supplier_import_batch_org (id, organization_id),
 KEY ix_supplier_import_batches_org_date (organization_id, created_at),
 CONSTRAINT fk_sib_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CONSTRAINT fk_sib_member FOREIGN KEY (uploaded_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supplier_import_rows (
 id CHAR(36) NOT NULL,
 organization_id CHAR(36) NOT NULL,
 batch_id CHAR(36) NOT NULL,
 source_sheet VARCHAR(120) NOT NULL,
 source_row_number INT UNSIGNED NOT NULL,
 original_data JSON NOT NULL,
 normalized_data JSON NOT NULL,
 match_status VARCHAR(30) NOT NULL,
 match_method VARCHAR(40) NULL,
 match_reason TEXT NULL,
 matched_supplier_id CHAR(36) NULL,
 resolution VARCHAR(30) NOT NULL DEFAULT 'pending',
 applied_supplier_id CHAR(36) NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_supplier_import_row_source (batch_id, source_sheet, source_row_number),
 KEY ix_supplier_import_rows_batch_status (batch_id, match_status, resolution),
 CONSTRAINT fk_sir_batch FOREIGN KEY (batch_id, organization_id) REFERENCES supplier_import_batches(id, organization_id),
 CONSTRAINT fk_sir_matched_supplier FOREIGN KEY (matched_supplier_id, organization_id) REFERENCES suppliers(id, organization_id),
 CONSTRAINT fk_sir_applied_supplier FOREIGN KEY (applied_supplier_id, organization_id) REFERENCES suppliers(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RECORD MIGRATION ONLY AFTER ALL DDL ABOVE SUCCEEDED.
INSERT INTO schema_migrations (migration, checksum, applied_at)
VALUES ('0016_supplier_import_staging.sql', '3380095b3c18e85c2dc2d3d8d2a3a77ad13604f72ed6fbb7dd403ae5b0744b6b', UTC_TIMESTAMP());
