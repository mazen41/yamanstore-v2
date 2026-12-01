-- Columns used by purchase basket YER/SAR totals. Kept in a migration so
-- normal page views and saves never issue implicit-commit ALTER TABLE calls.
ALTER TABLE purchase_baskets
    ADD COLUMN IF NOT EXISTS sar_amount DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS yer_exchange_rate DECIMAL(10,4) NULL,
    ADD COLUMN IF NOT EXISTS subtotal_amount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS shipping_cost_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS tax_amount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS manual_discount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS points_discount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS club_discount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS total_discount_yer DECIMAL(15,2) NULL,
    ADD COLUMN IF NOT EXISTS grand_total_yer DECIMAL(15,2) NULL;
