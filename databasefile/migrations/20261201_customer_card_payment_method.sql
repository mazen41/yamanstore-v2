-- Add the method already written by the customer-card payment flow.
-- Apply once to each application database before deploying the PHP changes.
ALTER TABLE customer_payments
    MODIFY payment_method ENUM('cash','transfer','credit_card','customer_card','check','other')
    NOT NULL DEFAULT 'cash';
