-- shipment_orders.order_id is polymorphic: it identifies a customer_orders
-- row when order_source='customer' and a shop_orders row when order_source='shop'.
-- Drop the legacy customer_orders-only foreign key while retaining the source
-- discriminator so both order types can be linked safely.
SET @fk_name := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'shipment_orders'
      AND COLUMN_NAME = 'order_id'
      AND REFERENCED_TABLE_NAME = 'customer_orders'
    LIMIT 1
);
SET @ddl := IF(@fk_name IS NULL, 'SELECT 1',
    CONCAT('ALTER TABLE shipment_orders DROP FOREIGN KEY `', REPLACE(@fk_name, '`', '``'), '`'));
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_index := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'shipment_orders'
      AND INDEX_NAME = 'idx_shipment_orders_source_order'
);
SET @ddl := IF(@has_index = 0,
    'ALTER TABLE shipment_orders ADD INDEX idx_shipment_orders_source_order (order_source, order_id)',
    'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
