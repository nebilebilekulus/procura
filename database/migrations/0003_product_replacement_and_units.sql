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
