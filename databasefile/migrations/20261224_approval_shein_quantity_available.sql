-- Persist whether the fetched basket link carried a quantity, so the
-- approval card can show the amber manual-quantity hint after reload.
ALTER TABLE order_approval_items
    ADD COLUMN shein_quantity_available TINYINT(1) NOT NULL DEFAULT 1 AFTER shein_short_note;
