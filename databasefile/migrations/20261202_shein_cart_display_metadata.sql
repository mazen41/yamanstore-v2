ALTER TABLE order_items
    ADD COLUMN shein_store_name VARCHAR(255) DEFAULT NULL AFTER shein_details,
    ADD COLUMN shein_short_note VARCHAR(255) DEFAULT NULL AFTER shein_store_name;

ALTER TABLE order_approval_items
    ADD COLUMN shein_store_name VARCHAR(255) DEFAULT NULL AFTER shein_details,
    ADD COLUMN shein_short_note VARCHAR(255) DEFAULT NULL AFTER shein_store_name;
