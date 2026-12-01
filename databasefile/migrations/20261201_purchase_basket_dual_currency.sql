-- Columns used by purchase basket YER/SAR totals. Kept in a migration so
-- normal page views and saves never issue implicit-commit ALTER TABLE calls.
-- MySQL 8 compatible: each column is added only if it does not already exist.

SET @col := 'sar_amount';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN sar_amount DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'yer_exchange_rate';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN yer_exchange_rate DECIMAL(10,4) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'subtotal_amount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN subtotal_amount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'shipping_cost_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN shipping_cost_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'tax_amount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN tax_amount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'manual_discount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN manual_discount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'points_discount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN points_discount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'club_discount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN club_discount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'total_discount_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN total_discount_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := 'grand_total_yer';
SET @ddl := 'ALTER TABLE purchase_baskets ADD COLUMN grand_total_yer DECIMAL(15,2) NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_baskets' AND COLUMN_NAME = @col) = 0, @ddl, 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
