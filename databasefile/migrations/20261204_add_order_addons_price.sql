-- Adds addons_price (سعر الإضافات) to customer_orders, included in final_amount and sales revenue journal.
ALTER TABLE customer_orders
    ADD COLUMN addons_price DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER shipping_cost;
