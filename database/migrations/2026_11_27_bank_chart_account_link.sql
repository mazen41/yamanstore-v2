-- P3: link each bank account to a chart account (nullable, additive).
-- NOT RUN. Run it yourself later. Code falls back to بنك 1202 while this column is missing or NULL.
-- MySQL 8 compatible: adds the column only if it does not already exist.
SET @chart_col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_accounts' AND COLUMN_NAME = 'chart_account_id'
);
SET @chart_sql := IF(@chart_col_exists = 0,
  'ALTER TABLE bank_accounts ADD COLUMN chart_account_id INT NULL DEFAULT NULL',
  'SELECT 1');
PREPARE chart_stmt FROM @chart_sql;
EXECUTE chart_stmt;
DEALLOCATE PREPARE chart_stmt;
