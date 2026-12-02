ALTER TABLE order_items
    ADD COLUMN shein_imported_unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER unit_price_sar;

ALTER TABLE order_approval_items
    ADD COLUMN shein_imported_unit_price_sar DECIMAL(15,2) DEFAULT NULL AFTER unit_price_sar;

ALTER TABLE order_approvals
    ADD COLUMN shein_app_checkout_total_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_exchange_rate_sar_yer,
    ADD COLUMN shein_account_discount_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_app_checkout_total_sar,
    ADD COLUMN shein_account_discount_yer DECIMAL(15,2) DEFAULT NULL AFTER shein_account_discount_sar;

ALTER TABLE customer_orders
    ADD COLUMN shein_app_checkout_total_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_exchange_rate_sar_yer,
    ADD COLUMN shein_account_discount_sar DECIMAL(15,2) DEFAULT NULL AFTER shein_app_checkout_total_sar,
    ADD COLUMN shein_account_discount_yer DECIMAL(15,2) DEFAULT NULL AFTER shein_account_discount_sar;

UPDATE order_items
SET shein_imported_unit_price_sar = unit_price_sar
WHERE shein_sku IS NOT NULL AND unit_price_sar IS NOT NULL;

UPDATE order_approval_items
SET shein_imported_unit_price_sar = unit_price_sar
WHERE shein_sku IS NOT NULL AND unit_price_sar IS NOT NULL;
