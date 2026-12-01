-- Permit expenses in USD, which the expense form already supports.
ALTER TABLE expenses
    MODIFY currency ENUM('YER','SAR','USD') NOT NULL DEFAULT 'YER';
