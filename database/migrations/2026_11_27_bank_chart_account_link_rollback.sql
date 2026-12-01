-- Rollback for 2026_11_27_bank_chart_account_link.sql
-- WARNING: drops the saved bank-to-chart links. Journal entries already posted are NOT changed.
-- MySQL 8 compatible: drops the column only if it exists.
SET @chart_col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_accounts' AND COLUMN_NAME = 'chart_account_id'
);
SET @chart_sql := IF(@chart_col_exists = 1,
  'ALTER TABLE bank_accounts DROP COLUMN chart_account_id',
  'SELECT 1');
PREPARE chart_stmt FROM @chart_sql;
EXECUTE chart_stmt;
DEALLOCATE PREPARE chart_stmt;
