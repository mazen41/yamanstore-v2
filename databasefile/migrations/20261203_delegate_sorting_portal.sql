ALTER TABLE customers
    ADD COLUMN is_sorting_delegate TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE delegate_customers (
    id INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id INT(11) NOT NULL,
    name VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_delegate_customers_owner (delegate_customer_id),
    CONSTRAINT fk_delegate_customers_owner FOREIGN KEY (delegate_customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delegate_customer_links (
    id INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id INT(11) NOT NULL,
    basket_url TEXT NOT NULL,
    last_fetched_at DATETIME NULL,
    fetch_status VARCHAR(20) NULL,
    fetch_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_delegate_links_customer (delegate_customer_id),
    CONSTRAINT fk_delegate_links_customer FOREIGN KEY (delegate_customer_id) REFERENCES delegate_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delegate_sort_sessions (
    id INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id INT(11) NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    sorted_count INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_delegate_sessions_customer (delegate_customer_id, closed_at),
    CONSTRAINT fk_delegate_sessions_customer FOREIGN KEY (delegate_customer_id) REFERENCES delegate_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delegate_sort_items (
    id INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id INT(11) NOT NULL,
    link_id INT(11) NULL,
    sku VARCHAR(190) NULL,
    name TEXT NOT NULL,
    image_url TEXT NULL,
    unit_price DECIMAL(12,2) NULL,
    qty INT NOT NULL DEFAULT 1,
    is_sorted TINYINT(1) NOT NULL DEFAULT 0,
    sorted_at DATETIME NULL,
    sort_session_id INT(11) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_delegate_items_sorted (delegate_customer_id, is_sorted),
    KEY idx_delegate_items_sku (delegate_customer_id, sku),
    KEY idx_delegate_items_link (link_id),
    KEY idx_delegate_items_session (sort_session_id),
    CONSTRAINT fk_delegate_items_customer FOREIGN KEY (delegate_customer_id) REFERENCES delegate_customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_delegate_items_link FOREIGN KEY (link_id) REFERENCES delegate_customer_links(id) ON DELETE SET NULL,
    CONSTRAINT fk_delegate_items_session FOREIGN KEY (sort_session_id) REFERENCES delegate_sort_sessions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
