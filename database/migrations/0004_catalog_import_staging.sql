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
