-- Store dynamic shop-order labels instead of limiting them to three ENUM values.
-- Existing labels are preserved while allowing configured progress/delivery states.
ALTER TABLE shop_orders
    MODIFY order_status VARCHAR(100) NOT NULL DEFAULT 'طلب جديد';
