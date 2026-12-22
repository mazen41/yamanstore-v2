-- Add source_order_id and order_transfer payment method for transferring customer credit between orders
ALTER TABLE customer_payments
    ADD COLUMN IF NOT EXISTS source_order_id INT NULL AFTER invoice_id;

ALTER TABLE customer_payments
    MODIFY COLUMN payment_method ENUM('cash','transfer','credit_card','customer_card','check','other','order_transfer') NOT NULL DEFAULT 'cash';
