-- Audit trail for deleted customer payments. The payment row is removed and
-- its journal entry is reversed (payments_reversal), never hard-deleted;
-- this log records what was deleted and which entries cancelled it.
-- modules/payments/delete.php also creates this table if missing.
CREATE TABLE IF NOT EXISTS deleted_payments_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    payment_number VARCHAR(50) NOT NULL DEFAULT '',
    customer_id INT NULL,
    invoice_id INT NULL,
    source_order_id INT NULL,
    amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    payment_method VARCHAR(50) NOT NULL DEFAULT '',
    journal_entry_ids TEXT NOT NULL,
    reversal_entry_ids TEXT NOT NULL,
    deleted_by INT NOT NULL,
    deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_deleted_payments_payment (payment_id),
    KEY idx_deleted_payments_date (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
