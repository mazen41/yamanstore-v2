-- ============================================================================
-- 20261205_delegate_sorting.sql
-- Independent "Delegate Sorting" subsystem.
--
-- Idempotent: every statement uses IF NOT EXISTS, so it can be re-run.
-- Non-destructive: creates only new tables. It does NOT alter customer_orders,
-- order_approvals, customers, or the old delegate_customers table.
--
-- Apply once per database, after a fresh backup:
--   mysql -u USER -p DATABASE < databasefile/migrations/20261205_delegate_sorting.sql
--
-- Rollback (only when the new feature has no data you need):
--   DROP TABLE IF EXISTS delegate_sorting_log;
--   DROP TABLE IF EXISTS delegate_order_items;
--   DROP TABLE IF EXISTS delegate_orders;
--   DROP TABLE IF EXISTS delegate_clients;
-- ============================================================================

CREATE TABLE IF NOT EXISTS delegate_clients (
    id                    INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id  INT(11) NOT NULL,
    name                  VARCHAR(150) NOT NULL,
    phone                 VARCHAR(30) NULL,
    notes                 TEXT NULL,
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_delegate_clients_owner_phone (delegate_customer_id, phone),
    KEY idx_delegate_clients_owner (delegate_customer_id),
    CONSTRAINT fk_delegate_clients_owner FOREIGN KEY (delegate_customer_id) REFERENCES customers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delegate_orders (
    id                    INT(11) NOT NULL AUTO_INCREMENT,
    delegate_customer_id  INT(11) NOT NULL,
    delegate_client_id    INT(11) NOT NULL,
    order_number          VARCHAR(20) NOT NULL,
    shein_link            VARCHAR(1000) NOT NULL,
    extra_link            VARCHAR(1000) NULL,
    pieces                INT(11) NOT NULL DEFAULT 0,
    total_yer             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    exchange_rate         DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_delegate_orders_number (order_number),
    KEY idx_delegate_orders_owner (delegate_customer_id),
    KEY idx_delegate_orders_client (delegate_client_id),
    CONSTRAINT fk_delegate_orders_owner FOREIGN KEY (delegate_customer_id) REFERENCES customers (id),
    CONSTRAINT fk_delegate_orders_client FOREIGN KEY (delegate_client_id) REFERENCES delegate_clients (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delegate_order_items (
    id                    INT(11) NOT NULL AUTO_INCREMENT,
    delegate_order_id     INT(11) NOT NULL,
    product_name          VARCHAR(255) NOT NULL,
    sku                   VARCHAR(100) NOT NULL DEFAULT '',
    image_url             VARCHAR(500) NULL,
    variant               VARCHAR(255) NULL,
    qty                   INT(11) NOT NULL DEFAULT 1,
    price_sar             DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    price_yer             DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    is_sorted             TINYINT(1) NOT NULL DEFAULT 0,
    sorted_at             DATETIME NULL,
    sorted_by             INT(11) NULL,
    unsorted_at           DATETIME NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_delegate_order_items_order (delegate_order_id),
    KEY idx_delegate_order_items_sku (sku),
    CONSTRAINT fk_delegate_order_items_order FOREIGN KEY (delegate_order_id) REFERENCES delegate_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delegate_sorting_log (
    id                       INT(11) NOT NULL AUTO_INCREMENT,
    delegate_order_item_id   INT(11) NOT NULL,
    action                   ENUM('sort','unsort') NOT NULL,
    admin_user_id            INT(11) NOT NULL,
    delegate_customer_id     INT(11) NOT NULL,
    client_id                INT(11) NOT NULL,
    sku                      VARCHAR(100) NOT NULL DEFAULT '',
    created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_delegate_sorting_log_item (delegate_order_item_id),
    KEY idx_delegate_sorting_log_owner (delegate_customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
