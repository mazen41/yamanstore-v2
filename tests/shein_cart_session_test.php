<?php
require_once __DIR__ . '/../includes/shein_cart_session.php';
require_once __DIR__ . '/../includes/order_totals.php';

function assert_shein_same($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
}

$_SESSION = [];
$token = str_repeat('a', 48);
$cart = ['items' => [['unit_price_sar' => 9.95, 'quantity' => 1]], 'exchange_rate_sar_yer' => 140];
yaman_shein_store_import($token, $cart, 'portal', 325);
assert_shein_same($cart, yaman_shein_get_import($token, 'portal', 325)['cart'], 'portal snapshot loads');
assert_shein_same(null, yaman_shein_get_import($token, 'portal', 326), 'other customer cannot use snapshot');
assert_shein_same(null, yaman_shein_get_import($token, 'admin', 5), 'admin cannot use portal snapshot');
$adminToken = str_repeat('b', 48);
yaman_shein_store_import($adminToken, $cart, 'admin', 7);
assert_shein_same($cart, yaman_shein_get_import($adminToken, 'admin', 7)['cart'], 'admin snapshot loads');
assert_shein_same(null, yaman_shein_get_import($adminToken, 'portal', 325), 'portal cannot use admin snapshot');

$totals = yaman_shein_recalculate_items([
    ['unit_price_sar' => 9.95, 'quantity' => 1],
    ['unit_price_sar' => 26.00, 'quantity' => 1],
], 140, [
    ['quantity' => '3', 'unit_price_sar' => '9.95'],
    ['quantity' => '2', 'unit_price_sar' => '26.00'],
]);
assert_shein_same(5, $totals['item_count'], 'quantity totals');
assert_shein_same(11459.00, $totals['cart_total_yer'], 'quantity line totals at saved rate');
assert_shein_same(4179.00, $totals['items'][0]['line_total_yer'], 'quantity three line total');
assert_shein_same(7280.00, $totals['items'][1]['line_total_yer'], 'quantity two line total');
assert_shein_same(9.95, $totals['items'][0]['imported_unit_price_sar'], 'imported price remains preserved');
$adjustment = yaman_shein_app_total_adjustment(100.00, 14000.00, 90.00, 140);
assert_shein_same(-10.00, $adjustment['account_discount_sar'], 'app discount SAR');
assert_shein_same(-1400.00, $adjustment['account_discount_yer'], 'app discount YER');
assert_shein_same(12600.00, $adjustment['effective_total_yer'], 'app total drives order total');
$automaticAdjustment = yaman_shein_app_total_adjustment(92.22, 12910.80, null, 140, true);
assert_shein_same(92.22, $automaticAdjustment['app_total_sar'], 'automatic app total is prefilled with computed cart SAR');
assert_shein_same(12910.80, $automaticAdjustment['effective_total_yer'], 'automatic app total preserves exact computed YER amount');
$sarPair = yaman_shein_checkout_total_pair(92.22, 12910.80, 92.22, 'SAR', 140);
assert_shein_same(92.22, $sarPair['app_total_sar'], 'SAR input preserves SAR checkout value');
assert_shein_same(12910.80, $sarPair['app_total_yer'], 'SAR input converts to YER at imported rate');
$yerPair = yaman_shein_checkout_total_pair(92.22, 12910.80, 12910.81, 'YER', 140);
assert_shein_same(12910.81, $yerPair['app_total_yer'], 'YER input remains exact after rounding to order currency');
assert_shein_same(0.01, $yerPair['account_discount_yer'], 'YER override drives the saved order adjustment');
assert_shein_same(0.01, round(yaman_calculate_order_totals($yerPair['effective_total_yer'], 0, 0, 0)['total'] - 12910.80, 2), 'YER override becomes the order/journal total');
$blankPair = yaman_shein_checkout_total_pair(92.22, 12910.80, null, 'SAR', 140, true);
assert_shein_same(92.22, $blankPair['app_total_sar'], 'blank checkout field falls back to computed SAR total');
assert_shein_same(12910.80, $blankPair['app_total_yer'], 'blank checkout field falls back to computed YER total');
$autoOrder = yaman_calculate_order_totals($automaticAdjustment['effective_total_yer'], 0, 0, 0);
assert_shein_same(12910.80, $autoOrder['total'], 'automatic order total and journal receivable basis agree');
$manualOrderAdjustment = yaman_shein_app_total_adjustment(100.00, 14000.00, 90.00, 140, false);
$manualOrder = yaman_calculate_order_totals($manualOrderAdjustment['effective_total_yer'], 0, 0, 0);
assert_shein_same(12600.00, $manualOrder['total'], 'manual app override drives saved order and journal total');
$expanded = yaman_shein_expand_order_lines(array_fill(0, 7, ['sku'=>'sku']), 10);
assert_shein_same(10, count($expanded), 'SHEIN import expands to declared line count');
assert_shein_same(7, count(array_filter($expanded, static fn(array $line): bool => $line['sku'] !== '')), 'SHEIN import retains seven filled SKU lines');
$expanded[7]['sku'] = 'manual-sku';
assert_shein_same(8, count(array_filter($expanded, static fn(array $line): bool => $line['sku'] !== '')), 'Filling a placeholder advances SKU column numerator by one');
$sevenFetched = array_fill(0, 7, ['goods_sn' => 'SHEIN-SKU', 'unit_price_sar' => 1.0, 'quantity' => 1]);
$threeBlankManual = [
    7 => ['name' => '', 'sku' => '', 'unit_price_sar' => '', 'quantity' => ''],
    8 => ['name' => '', 'sku' => '', 'unit_price_sar' => '', 'quantity' => ''],
    9 => ['name' => '', 'sku' => '', 'unit_price_sar' => '', 'quantity' => ''],
];
$tenLines = yaman_shein_recalculate_items(yaman_shein_append_manual_rows($sevenFetched, $threeBlankManual, 140), 140, $threeBlankManual);
$tenLineSkuCount = yaman_shein_sku_line_counts($tenLines['items']);
assert_shein_same(10, $tenLineSkuCount['total'], 'Three added blank product rows make ten lines');
assert_shein_same(7, $tenLineSkuCount['filled'], 'Seven fetched SKUs over ten lines read 7/10');
$oneFilledManual = $threeBlankManual;
$oneFilledManual[7]['sku'] = 'MANUAL-8';
$eightOfTen = yaman_shein_recalculate_items(yaman_shein_append_manual_rows($sevenFetched, $oneFilledManual, 140), 140, $oneFilledManual);
$eightOfTenSkuCount = yaman_shein_sku_line_counts($eightOfTen['items']);
assert_shein_same(8, $eightOfTenSkuCount['filled'], 'Filling one blank line advances SKU count to 8/10');
$removedOne = [0 => ['removed' => '1']];
$afterRemove = yaman_shein_recalculate_items($sevenFetched, 140, $removedOne);
assert_shein_same(6, count($afterRemove['items']), 'Removing an unwanted imported line excludes it from saved totals and rows');
$mixedSubmission = $threeBlankManual;
$mixedSubmission[0] = ['removed' => '1'];
$mixedSubmission[7] = ['name' => 'Manual item', 'sku' => 'MANUAL-8', 'unit_price_sar' => '2.00', 'quantity' => '2'];
$mixedRows = yaman_shein_recalculate_items(yaman_shein_append_manual_rows($sevenFetched, $mixedSubmission, 140), 140, $mixedSubmission);
assert_shein_same(9, count($mixedRows['items']), 'Manual rows remain aligned after an imported line is removed');
assert_shein_same('MANUAL-8', $mixedRows['items'][6]['goods_sn'], 'The manual SKU remains attached to its row after imported-row removal');
assert_shein_same(2, $mixedRows['items'][6]['quantity'], 'The manual quantity remains attached to its row after imported-row removal');
$expandedMore = yaman_shein_expand_order_lines(array_fill(0, 12, ['sku'=>'sku']), 10);
assert_shein_same(12, count($expandedMore), 'Imported products beyond requested count are kept');
$filteredRows = yaman_shein_filter_valid_order_items([
    ['name' => '', 'goods_sn' => '', 'unit_price_sar' => 0, 'quantity' => 1],
    ['name' => 'Valid SKU row', 'goods_sn' => 'SKU-1', 'unit_price_sar' => 0, 'quantity' => 1],
    ['name' => 'Valid priced row', 'goods_sn' => '', 'unit_price_sar' => 2.5, 'quantity' => 1],
    ['name' => '', 'goods_sn' => '', 'unit_price_sar' => 2.5, 'quantity' => 1],
]);
assert_shein_same(2, count($filteredRows['items']), 'Only valid named rows with SKU or positive price are savable');
assert_shein_same(1, count($filteredRows['errors']), 'Partially entered invalid rows are reported');
assert_shein_same(47161, yaman_portal_order_total_and_deposit(188640.20)['minimum_deposit'], 'minimum deposit rounds up');

$_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$token]['created_at'] = time() - YAMAN_SHEIN_IMPORT_TTL_SECONDS - 1;
assert_shein_same(null, yaman_shein_get_import($token, 'portal', 325), 'expired snapshot rejected');

echo "SHEIN session ownership, quantity, totals, and deposit checks passed.\n";
