CREATE TABLE IF NOT EXISTS order_accounting_postings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT NOT NULL,
    entry_type VARCHAR(20) NOT NULL,
    journal_entry_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_accounting_posting_order_type (order_id, entry_type),
    KEY idx_order_accounting_postings_journal_entry (journal_entry_id),
    CONSTRAINT fk_order_accounting_postings_order
        FOREIGN KEY (order_id) REFERENCES customer_orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_accounting_postings_journal_entry
        FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO order_accounting_postings (order_id, entry_type, journal_entry_id)
SELECT je.source_id, 'cogs', MAX(je.id)
FROM journal_entries je
JOIN customer_orders co ON co.id = je.source_id
WHERE je.source_module = 'orders_cogs' AND je.source_id IS NOT NULL
GROUP BY je.source_id
ON DUPLICATE KEY UPDATE journal_entry_id = VALUES(journal_entry_id);
