<?php
require_once __DIR__ . '/../includes/shein_cart_session.php';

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
assert_shein_same(47161, yaman_portal_order_total_and_deposit(188640.20)['minimum_deposit'], 'minimum deposit rounds up');

$_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$token]['created_at'] = time() - YAMAN_SHEIN_IMPORT_TTL_SECONDS - 1;
assert_shein_same(null, yaman_shein_get_import($token, 'portal', 325), 'expired snapshot rejected');

echo "SHEIN session ownership, quantity, totals, and deposit checks passed.\n";
