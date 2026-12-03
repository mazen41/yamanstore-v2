-- Allow a customer refund to be funded either by a bank account or cash account.
ALTER TABLE customer_refunds
    MODIFY bank_account_id INT(11) NULL,
    ADD COLUMN cash_account_id INT(11) NULL AFTER bank_account_id,
    ADD KEY idx_cr_cash (cash_account_id);
