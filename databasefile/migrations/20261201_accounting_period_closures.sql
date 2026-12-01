CREATE TABLE IF NOT EXISTS accounting_period_closures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    fiscal_year INT NOT NULL UNIQUE,
    close_date DATE NOT NULL,
    closed_by INT NOT NULL,
    closed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    journal_entry_id INT NULL,
    INDEX idx_accounting_period_close_date (close_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fiscal_years (
    id INT AUTO_INCREMENT PRIMARY KEY,
    year INT NOT NULL UNIQUE,
    is_closed TINYINT(1) NOT NULL DEFAULT 0,
    closed_by INT NULL,
    closed_at TIMESTAMP NULL DEFAULT NULL,
    total_orders INT NOT NULL DEFAULT 0,
    total_revenue DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_collected DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_expenses DECIMAL(15,2) NOT NULL DEFAULT 0,
    net_profit DECIMAL(15,2) NOT NULL DEFAULT 0,
    carry_customers INT NOT NULL DEFAULT 0,
    carry_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
    notes TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
