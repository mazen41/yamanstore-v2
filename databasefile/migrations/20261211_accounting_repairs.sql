-- Correct the chart classification for sales discounts.
UPDATE accounts SET type='contra_revenue' WHERE code='4200';

-- Track rounding closure of purchase cards and the released deferred rebate.
SET @ddl := 'ALTER TABLE purchase_cards ADD COLUMN closed_at DATETIME NULL AFTER deferred_discount_remaining';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchase_cards' AND COLUMN_NAME='closed_at')=0,@ddl,'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := 'ALTER TABLE purchase_cards ADD COLUMN rounding_writeoff_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER closed_at';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchase_cards' AND COLUMN_NAME='rounding_writeoff_amount')=0,@ddl,'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := 'ALTER TABLE purchase_cards ADD COLUMN deferred_release_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER rounding_writeoff_amount';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchase_cards' AND COLUMN_NAME='deferred_release_amount')=0,@ddl,'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := 'ALTER TABLE purchase_card_transactions MODIFY transaction_type ENUM(''add_balance'',''deduct'',''transfer'',''purchase'',''refund'',''transfer_in'',''transfer_out'',''rounding_close'',''deferred_release'') NOT NULL';
SET @sql := IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchase_card_transactions' AND COLUMN_NAME='transaction_type') NOT LIKE '%rounding_close%'
   OR (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchase_card_transactions' AND COLUMN_NAME='transaction_type') NOT LIKE '%deferred_release%',@ddl,'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
