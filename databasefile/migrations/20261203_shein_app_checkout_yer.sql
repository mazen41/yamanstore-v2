ALTER TABLE order_approvals
    ADD COLUMN shein_app_checkout_total_yer DECIMAL(15,2) DEFAULT NULL AFTER shein_app_checkout_total_sar;

ALTER TABLE customer_orders
    ADD COLUMN shein_app_checkout_total_yer DECIMAL(15,2) DEFAULT NULL AFTER shein_app_checkout_total_sar;
