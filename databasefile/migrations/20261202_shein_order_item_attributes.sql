ALTER TABLE order_items
    ADD COLUMN shein_image_url VARCHAR(500) DEFAULT NULL AFTER shein_sku,
    ADD COLUMN shein_color VARCHAR(255) DEFAULT NULL AFTER shein_image_url,
    ADD COLUMN shein_size VARCHAR(255) DEFAULT NULL AFTER shein_color,
    ADD COLUMN shein_details VARCHAR(500) DEFAULT NULL AFTER shein_size,
    ADD COLUMN unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_details,
    ADD COLUMN shein_original_unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER unit_price_sar;

ALTER TABLE order_approval_items
    ADD COLUMN shein_sku VARCHAR(100) DEFAULT NULL AFTER additional_link,
    ADD COLUMN shein_product_name VARCHAR(255) DEFAULT NULL AFTER shein_sku,
    ADD COLUMN shein_image_url VARCHAR(500) DEFAULT NULL AFTER shein_product_name,
    ADD COLUMN shein_color VARCHAR(255) DEFAULT NULL AFTER shein_image_url,
    ADD COLUMN shein_size VARCHAR(255) DEFAULT NULL AFTER shein_color,
    ADD COLUMN shein_details VARCHAR(500) DEFAULT NULL AFTER shein_size,
    ADD COLUMN unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_details,
    ADD COLUMN shein_original_unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER unit_price_sar,
    ADD COLUMN unit_price_yer DECIMAL(15,2) DEFAULT NULL AFTER shein_original_unit_price_sar;

ALTER TABLE order_approvals
    ADD COLUMN shein_exchange_rate_sar_yer DECIMAL(15,6) DEFAULT NULL AFTER expected_delivery_date;

ALTER TABLE customer_orders
    ADD COLUMN shein_exchange_rate_sar_yer DECIMAL(15,6) DEFAULT NULL AFTER invoice_number;
