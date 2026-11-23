ALTER TABLE products
  ADD COLUMN image_path VARCHAR(255) NULL AFTER barcode,
  ADD COLUMN external_url VARCHAR(2048) NULL AFTER image_path;
