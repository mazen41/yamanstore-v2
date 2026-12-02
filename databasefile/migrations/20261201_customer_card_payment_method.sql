-- Add the method already written by the customer-card payment flow.
-- Apply once to each application database before deploying the PHP changes.
SET @ddl := 'ALTER TABLE customer_payments MODIFY payment_method ENUM(''cash'',''transfer'',''credit_card'',''customer_card'',''check'',''other'') NOT NULL DEFAULT ''cash''';
SET @sql := IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_payments' AND COLUMN_NAME='payment_method' AND COLUMN_TYPE LIKE '%customer_card%') IS NULL,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
