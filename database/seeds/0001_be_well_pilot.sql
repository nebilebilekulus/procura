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
