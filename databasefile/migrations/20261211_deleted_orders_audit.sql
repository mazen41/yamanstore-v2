CREATE TABLE IF NOT EXISTS deleted_orders_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    order_number VARCHAR(50) NOT NULL,
    customer VARCHAR(255) NOT NULL,
    final_amount DECIMAL(15,2) NOT NULL,
    paid_amount DECIMAL(15,2) NOT NULL,
    status VARCHAR(50) NOT NULL,
    journal_entry_ids TEXT NOT NULL,
    deleted_by INT NOT NULL,
    deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_deleted_orders_order (order_id),
    KEY idx_deleted_orders_date (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
