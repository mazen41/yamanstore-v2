-- Track store order conversion so approval is idempotent and auditable.
ALTER TABLE customer_orders
    ADD COLUMN shop_order_id INT NULL,
    ADD UNIQUE KEY uq_customer_orders_shop_order_id (shop_order_id);

ALTER TABLE shop_orders
    ADD COLUMN tax_amount DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER discount_amount;
