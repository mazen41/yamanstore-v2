ALTER TABLE order_damaged_items
    ADD COLUMN source_item_id INT(11) DEFAULT NULL AFTER notes,
    ADD COLUMN source_line_total DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER source_item_id;
