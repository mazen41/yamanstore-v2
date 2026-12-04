-- Marks portal-entered manual rows inside a mixed SHEIN approval separately
-- from imported SHEIN products, so approval preserves their image and SKU.
ALTER TABLE order_approval_items
    ADD COLUMN is_manual_line TINYINT(1) NOT NULL DEFAULT 0 AFTER shein_short_note;
