-- Idempotent migration for delegate client management and order scoping (staging & live).
-- Extends delegate_customers with phone, whatsapp, notes, is_active, and unique (delegate_customer_id, phone).
-- Adds nullable delegate_customer_id FK (ON DELETE SET NULL, indexed) to customer_orders and order_approvals.

-- 1. delegate_customers.phone
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delegate_customers' AND COLUMN_NAME = 'phone'),
    'DO 0',
    'ALTER TABLE delegate_customers ADD COLUMN phone VARCHAR(50) NULL AFTER name'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. delegate_customers.whatsapp
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delegate_customers' AND COLUMN_NAME = 'whatsapp'),
    'DO 0',
    'ALTER TABLE delegate_customers ADD COLUMN whatsapp VARCHAR(50) NULL AFTER phone'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. delegate_customers.notes
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delegate_customers' AND COLUMN_NAME = 'notes'),
    'DO 0',
    'ALTER TABLE delegate_customers ADD COLUMN notes TEXT NULL AFTER whatsapp'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. delegate_customers.is_active
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delegate_customers' AND COLUMN_NAME = 'is_active'),
    'DO 0',
    'ALTER TABLE delegate_customers ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER notes'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. Unique index on (delegate_customer_id, phone) (allows multiple NULL phones in InnoDB)
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delegate_customers' AND INDEX_NAME = 'uq_delegate_customers_owner_phone'),
    'DO 0',
    'ALTER TABLE delegate_customers ADD UNIQUE KEY uq_delegate_customers_owner_phone (delegate_customer_id, phone)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6. customer_orders.delegate_customer_id
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_orders' AND COLUMN_NAME = 'delegate_customer_id'),
    'DO 0',
    'ALTER TABLE customer_orders ADD COLUMN delegate_customer_id INT(11) NULL AFTER customer_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_orders' AND INDEX_NAME = 'idx_customer_orders_delegate_customer'),
    'DO 0',
    'ALTER TABLE customer_orders ADD KEY idx_customer_orders_delegate_customer (delegate_customer_id)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_orders' AND CONSTRAINT_NAME = 'fk_customer_orders_delegate_customer'),
    'DO 0',
    'ALTER TABLE customer_orders ADD CONSTRAINT fk_customer_orders_delegate_customer FOREIGN KEY (delegate_customer_id) REFERENCES delegate_customers(id) ON DELETE SET NULL'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 7. order_approvals.delegate_customer_id
SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_approvals' AND COLUMN_NAME = 'delegate_customer_id'),
    'DO 0',
    'ALTER TABLE order_approvals ADD COLUMN delegate_customer_id INT(11) NULL AFTER customer_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_approvals' AND INDEX_NAME = 'idx_order_approvals_delegate_customer'),
    'DO 0',
    'ALTER TABLE order_approvals ADD KEY idx_order_approvals_delegate_customer (delegate_customer_id)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_approvals' AND CONSTRAINT_NAME = 'fk_order_approvals_delegate_customer'),
    'DO 0',
    'ALTER TABLE order_approvals ADD CONSTRAINT fk_order_approvals_delegate_customer FOREIGN KEY (delegate_customer_id) REFERENCES delegate_customers(id) ON DELETE SET NULL'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
