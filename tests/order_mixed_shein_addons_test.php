<?php
require_once __DIR__ . '/../includes/order_totals.php';
require_once __DIR__ . '/../includes/order_edit_totals.php';
require_once __DIR__ . '/../includes/shein_cart_item_view.php';

function mixed_assert(bool $cond, string $msg): void {
    if (!$cond) throw new RuntimeException($msg);
}

// 1. Addons price adds to final total
$totals = yaman_calculate_order_totals(5000.0, 0.0, 0.0, 0.0, 250.0);
mixed_assert($totals['total'] === 5250.0, 'addons_price must be added to final total');

// 2. Case A combined total (5000 fetched + 2000 manual = 7000, addons = 0)
$caseA = yaman_calculate_order_totals(7000.0, 0.0, 0.0, 0.0, 0.0);
mixed_assert($caseA['total'] === 7000.0, 'Case A total must equal 7000');

// 3. Edit financial change detection catches addons_price changes
mixed_assert(
    yaman_order_edit_financial_figures_changed(['addons_price' => 0], ['addons_price' => 150]),
    'Changing addons_price must trigger journal repost'
);

// 4. Generic manual line renders in YER without 0.00 SAR
$card = yaman_shein_render_readonly_card([
    'product_name' => 'قطع يدوية',
    'quantity' => 10,
    'unit_price' => 200.0,
    'total_price' => 2000.0,
    'unit_price_sar' => null,
    'shein_sku' => null,
]);
mixed_assert(str_contains($card, 'قطع يدوية'), 'Generic manual line title must render');
mixed_assert(str_contains($card, '2,000.00 YER'), 'Generic manual line total must render in YER');
mixed_assert(!str_contains($card, '0.00 <span>SAR</span>'), 'Generic manual line must not show 0.00 SAR');

echo "Mixed SHEIN + manual + addons_price checks passed.\n";
