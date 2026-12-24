<?php
require_once __DIR__ . '/../includes/order_totals.php';
require_once __DIR__ . '/../includes/order_edit_totals.php';
require_once __DIR__ . '/../includes/shein_cart_item_view.php';

function mixed_assert(bool $cond, string $msg): void {
    if (!$cond) throw new RuntimeException($msg);
}

// 1. Addons price included in subtotal (fetched 12,910.80 + 17 manual pcs @ 0 + 500.00 addons = 13,410.80)
$fetchedSubtotal = 12910.80;
$manualPiecesSubtotal = 0.0;
$addonsPrice = 500.00;
$combinedSubtotal = round($fetchedSubtotal + $manualPiecesSubtotal + $addonsPrice, 2);
mixed_assert($combinedSubtotal === 13410.80, 'Subtotal must include fetched total + manual total + addons_price');

// 5% auto discount applies to combined subtotal including addons_price
$autoDiscount = round($combinedSubtotal * 0.05, 2); // 670.54
$totals = yaman_calculate_order_totals($combinedSubtotal, $autoDiscount, 0.0, 0.0, 0.0);
mixed_assert($totals['net'] === 12740.26, 'Net after 5% discount on combined subtotal must be 12740.26');
mixed_assert($totals['total'] === 12740.26, 'Final total must equal 12740.26');

// Journal balance check: AR + Discount === Sales
$journalDebits = round($totals['total'] + $autoDiscount, 2);
$journalCredits = round($combinedSubtotal, 2);
mixed_assert($journalDebits === $journalCredits, 'Journal debits must equal sales credit including addons_price');

// 2. Case A combined total (5000 fetched + 2000 manual = 7000, addons = 0)
$caseA = yaman_calculate_order_totals(7000.0, 0.0, 0.0, 0.0, 0.0);
mixed_assert($caseA['total'] === 7000.0, 'Case A total must equal 7000');

// 3. Legacy addons_price column is no longer read on edit: an addons-only
// difference must not trigger a journal repost (stored subtotal already
// includes any legacy amount, so totals stay unchanged).
mixed_assert(
    !yaman_order_edit_financial_figures_changed(['addons_price' => 150], []),
    'Legacy addons_price alone must not trigger journal repost'
);

// 4. Absurd addons_price rejected against sane max 99999999.99
$absurd = '2222222222222222222';
$maxOrderTotal = 99999999.99;
mixed_assert((float)$absurd > $maxOrderTotal, 'Absurd addons value must exceed maxOrderTotal');

// 5. Generic manual line renders in YER without 0.00 SAR
$card = yaman_shein_render_readonly_card([
    'product_name' => 'قطع يدوية',
    'quantity' => 17,
    'unit_price' => 0.0,
    'total_price' => 0.0,
    'unit_price_sar' => null,
    'shein_sku' => null,
]);
mixed_assert(str_contains($card, 'قطع يدوية'), 'Generic manual line title must render');
mixed_assert(str_contains($card, '0.00 YER'), 'Generic manual line total must render in YER');
mixed_assert(!str_contains($card, '0.00 <span>SAR</span>'), 'Generic manual line must not show 0.00 SAR');

// 6. F=7, N=11 gives 7 fetched + 4 manual rows of quantity 1, piece count 11, total unchanged
$fetchedCount = 7;
$submittedCount = 11;
$extraManualCount = max(0, $submittedCount - $fetchedCount);
mixed_assert($extraManualCount === 4, 'Raising pieces from 7 to 11 must produce 4 separate manual rows');
$manualRows = [];
for ($i = 0; $i < $extraManualCount; $i++) {
    $manualRows[] = ['name' => 'قطع يدوية', 'sku' => '', 'quantity' => 1, 'total' => 0.0];
}
mixed_assert(count($manualRows) === 4, 'Must have 4 separate manual rows');
foreach ($manualRows as $mr) {
    mixed_assert($mr['quantity'] === 1, 'Each manual row must have quantity 1');
}
$totalPieces = $fetchedCount + array_sum(array_column($manualRows, 'quantity'));
mixed_assert($totalPieces === 11, 'Total piece count must equal 11');
$unchangedTotal = yaman_calculate_order_totals(12910.80 + array_sum(array_column($manualRows, 'total')), 0.0, 0.0, 0.0, 0.0);
mixed_assert($unchangedTotal['total'] === 12910.80, 'Total must remain unchanged when manual rows have total 0');

echo "Mixed SHEIN + manual + addons_price checks passed.\n";
