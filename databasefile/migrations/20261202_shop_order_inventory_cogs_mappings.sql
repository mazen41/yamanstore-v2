-- Explicit mappings used to post inventory cost when a shop order is approved.
INSERT IGNORE INTO accounting_settings (setting_key, setting_value)
SELECT mapping.setting_key, CAST(a.id AS CHAR)
FROM (
    SELECT 'default_inventory_asset_id' AS setting_key, '1300' AS code
    UNION ALL
    SELECT 'default_cost_of_goods_sold_id', '5000'
) mapping
JOIN accounts a ON a.code = mapping.code AND a.is_active = 1
WHERE (mapping.setting_key = 'default_inventory_asset_id' AND a.type = 'asset')
   OR (mapping.setting_key = 'default_cost_of_goods_sold_id' AND a.type = 'expense');
