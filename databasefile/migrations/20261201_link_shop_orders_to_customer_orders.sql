-- Track store order conversion so approval is idempotent and auditable.
SET @ddl := 'ALTER TABLE customer_orders ADD COLUMN shop_order_id INT NULL';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_orders' AND COLUMN_NAME='shop_order_id')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @ddl := 'ALTER TABLE customer_orders ADD UNIQUE KEY uq_customer_orders_shop_order_id (shop_order_id)';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_orders' AND INDEX_NAME='uq_customer_orders_shop_order_id')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @ddl := 'ALTER TABLE shop_orders ADD COLUMN tax_amount DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER discount_amount';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_orders' AND COLUMN_NAME='tax_amount')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
