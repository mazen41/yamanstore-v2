-- Migration: Deferred purchase-card reward liability account (2400) and purchase_cards tracking columns
INSERT INTO accounts (code, name, type, parent_id, is_active, created_at)
SELECT '2400', 'إيرادات مؤجلة - مكافآت بطاقات الشراء', 'liability', NULL, 1, NOW()
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM accounts WHERE code = '2400' AND type = 'liability'
);

ALTER TABLE purchase_cards
    ADD COLUMN IF NOT EXISTS purchase_fee DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER card_purchase_amount,
    ADD COLUMN IF NOT EXISTS paying_account_id INT NULL AFTER purchase_fee,
    ADD COLUMN IF NOT EXISTS deferred_discount_initial DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER balance,
    ADD COLUMN IF NOT EXISTS deferred_discount_remaining DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER deferred_discount_initial;
