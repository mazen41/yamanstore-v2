-- Safe starter records for a fresh/empty installation. Existing account mappings
-- are preserved; accounts are detected by code to keep this migration repeatable.
INSERT INTO accounts (code, name, type, currency, initial_balance, current_balance, is_active)
SELECT seed.code, seed.name, seed.type, 'YER', 0, 0, 1
FROM (
    SELECT '1000' code, 'الصندوق النقدي' name, 'asset' type UNION ALL
    SELECT '1100', 'العملاء - الذمم المدينة', 'asset' UNION ALL
    SELECT '1202', 'البنوك', 'asset' UNION ALL
    SELECT '1300', 'المخزون والمشتريات', 'asset' UNION ALL
    SELECT '1400', 'أصل بطاقات الشراء', 'asset' UNION ALL
    SELECT '2100', 'الموردون - الذمم الدائنة', 'liability' UNION ALL
    SELECT '2200', 'أرصدة العملاء المستحقة', 'liability' UNION ALL
    SELECT '3000', 'رأس المال', 'equity' UNION ALL
    SELECT '3100', 'الأرباح المرحلة', 'equity' UNION ALL
    SELECT '4000', 'إيرادات المبيعات', 'revenue' UNION ALL
    SELECT '4100', 'إيرادات الشحن', 'revenue' UNION ALL
    SELECT '4200', 'خصومات المبيعات', 'contra_revenue' UNION ALL
    SELECT '5000', 'تكلفة البضاعة المباعة', 'expense' UNION ALL
    SELECT '5100', 'مصروفات شحن المشتريات', 'expense' UNION ALL
    SELECT '5200', 'مصروفات تشغيلية عامة', 'expense'
    UNION ALL SELECT '4900', 'خصومات ومكافآت الموردين', 'revenue'
    UNION ALL SELECT '5300', 'رسوم بطاقات الشراء', 'expense'
    UNION ALL SELECT '2300', 'ضريبة مبيعات مستحقة', 'liability'
) seed
WHERE NOT EXISTS (SELECT 1 FROM accounts existing WHERE existing.code = seed.code);

-- Populate only empty mappings so customized account links remain untouched.
INSERT IGNORE INTO accounting_settings (setting_key, setting_value)
SELECT mapping.setting_key, CAST(a.id AS CHAR)
FROM (
    SELECT 'default_cash_account_id' setting_key, '1000' code UNION ALL
    SELECT 'default_accounts_receivable_id', '1100' UNION ALL
    SELECT 'default_sales_revenue_id', '4000' UNION ALL
    SELECT 'default_shipping_revenue_id', '4100' UNION ALL
    SELECT 'default_sales_discount_id', '4200' UNION ALL
    SELECT 'default_purchases_account_id', '1300' UNION ALL
    SELECT 'default_accounts_payable_id', '2100' UNION ALL
    SELECT 'default_shipping_expense_id', '5100' UNION ALL
    SELECT 'default_purchase_card_asset_id', '1400' UNION ALL
    SELECT 'default_customer_deposit_liability_id', '2200' UNION ALL
    SELECT 'default_owner_equity_id', '3000' UNION ALL
    SELECT 'default_retained_earnings_id', '3100' UNION ALL
    SELECT 'default_vat_payable_id', '2300' UNION ALL
    SELECT 'default_shipping_expense_account_id', '5100' UNION ALL
    SELECT 'default_shipping_payment_account_id', '1000'
) mapping
JOIN accounts a ON a.code = mapping.code;

-- Repair only an absent, invalid, or placeholder customer-deposit mapping.
-- Keep any valid custom liability account selected by an installation admin.
UPDATE accounting_settings s
JOIN accounts a ON a.code = '2200' AND a.type = 'liability' AND a.is_active = 1
SET s.setting_value = CAST(a.id AS CHAR)
WHERE s.setting_key = 'default_customer_deposit_liability_id'
  AND (
      TRIM(COALESCE(s.setting_value, '')) = ''
      OR UPPER(TRIM(s.setting_value)) LIKE 'YOUR_%'
      OR NOT EXISTS (
          SELECT 1 FROM accounts current_account
          WHERE current_account.id = CAST(s.setting_value AS UNSIGNED)
            AND current_account.type = 'liability'
            AND current_account.is_active = 1
      )
  );

INSERT IGNORE INTO customer_types (name, discount_percentage, is_active)
VALUES ('عميل تجزئة', 0, 1), ('عميل جملة', 0, 1);

INSERT INTO expense_categories (category_name, account_id, category_code, description, is_active)
SELECT 'مصروفات تشغيلية عامة', id, 'GEN-OPS', 'فئة افتراضية للمصروفات التشغيلية', 1
FROM accounts a WHERE code = '5200'
AND NOT EXISTS (SELECT 1 FROM expense_categories ec WHERE ec.category_code='GEN-OPS' OR ec.category_name='مصروفات تشغيلية عامة');

INSERT INTO cities (name, is_active, shipping_cost, currency)
SELECT seed.name, 1, 0, 'YER'
FROM (SELECT 'صنعاء' name UNION ALL SELECT 'عدن' UNION ALL SELECT 'تعز') seed
WHERE NOT EXISTS (SELECT 1 FROM cities c WHERE c.name = seed.name);

INSERT IGNORE INTO customer_order_statuses (status_key, status_name_en, status_name_ar, is_default)
VALUES
('new', 'New', 'جديد', 1),
('processing', 'Processing', 'قيد المعالجة', 0),
('ready_to_deliver', 'Ready to deliver', 'جاهز للتوصيل', 0),
('delivered', 'Delivered', 'تم الاستلام', 0),
('cancelled', 'Cancelled', 'ملغي', 0);

INSERT IGNORE INTO system_settings (setting_key, setting_value)
VALUES ('base_currency', 'YER');

-- The audited deployment is operated in Yemeni riyals; align its display
-- currency setting with that base unit instead of the previously saved SAR.
UPDATE system_settings SET setting_value = 'YER' WHERE setting_key = 'base_currency';
UPDATE system_settings SET setting_value = 'ريال يمني' WHERE setting_key = 'currency' AND setting_value = 'ريال سعودي';
INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('timezone', 'Asia/Aden');
