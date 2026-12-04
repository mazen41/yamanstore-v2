ALTER TABLE customer_orders
    ADD COLUMN flat_item_count INT UNSIGNED NULL DEFAULT NULL AFTER subtotal_amount;
