<?php
// Issue 1: unfilled pieces-raised rows ("منتج يدوي", no SKU, no price)
// must drop on edit save instead of blocking it — including placeholder
// rows persisted by earlier saves. SKU rows always save, even at zero.
require_once __DIR__ . '/../includes/order_edit_totals.php';

function ph_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function ph_kept(array $rows): array
{
    return array_values(array_filter($rows, static fn($r) => !yaman_order_edit_row_is_empty_placeholder($r)));
}

$real1 = ['id' => 1, 'name' => 'منتج أول', 'sku' => '', 'unit_price' => '600', 'total' => '600.00', 'quantity' => 1];
$real2 = ['id' => 2, 'name' => 'منتج ثانٍ', 'sku' => '', 'unit_price' => '600', 'total' => '600.00', 'quantity' => 1];

// 1) Raise عدد القطع 2 -> 4, save unchanged: the two unfilled manual rows
//    (blank name as the JS template posts them, or the placeholder name)
//    drop; the order keeps its 2 real rows and pieces settle at 2.
$raised = [$real1, $real2,
    ['id' => 0, 'name' => '', 'sku' => '', 'unit_price' => '', 'total' => '0.00', 'quantity' => 1, 'manual_line' => '1'],
    ['id' => 0, 'name' => 'منتج يدوي', 'sku' => '', 'unit_price' => '', 'total' => '0.00', 'quantity' => 1, 'manual_line' => '1'],
];
$kept = ph_kept($raised);
ph_assert(count($kept) === 2, 'Raise 2->4 unchanged must keep only the 2 real rows.');
ph_assert(yaman_order_edit_pieces_of_kept_rows($kept) === 2, 'Pieces must settle at the remaining rows (2).');

// 2) Fill one new row with a price: it saves as a third row.
$filled = $raised;
$filled[2]['unit_price'] = '250';
$filled[2]['total'] = '250.00';
$kept = ph_kept($filled);
ph_assert(count($kept) === 3, 'A priced manual row must save as a third row.');
ph_assert(yaman_order_edit_pieces_of_kept_rows($kept) === 3, 'Pieces must equal the 3 remaining rows.');

// 3) Clear the price on a fetched SHEIN SKU row: still a real row, saves.
$skuRow = ['id' => 9, 'name' => 'SHEIN dress', 'sku' => 'sk123', 'unit_price_sar' => '', 'total' => '0.00', 'quantity' => 1];
ph_assert(!yaman_order_edit_row_is_empty_placeholder($skuRow), 'SKU row at zero price must never be dropped.');
ph_assert(count(ph_kept([$real1, $skuRow])) === 2, 'Cleared-price SKU row must save alongside the rest.');

// 4) No-change save on a plain manual order with persisted placeholder
//    rows (stored ids, placeholder name, no SKU, zero price): they drop,
//    so the save proceeds and deletes them; pieces = real rows.
$persisted = [$real1, $real2,
    ['id' => 31, 'name' => 'منتج يدوي', 'sku' => '', 'unit_price' => '', 'total' => '0.00', 'quantity' => 1],
    ['id' => 32, 'name' => 'منتج يدوي', 'sku' => null, 'unit_price' => '0', 'total' => '0', 'quantity' => 1],
];
$kept = ph_kept($persisted);
ph_assert(count($kept) === 2, 'Persisted placeholder rows must drop on a no-change save.');
ph_assert(yaman_order_edit_pieces_of_kept_rows($kept) === 2, 'Pieces must equal the remaining real rows.');

// A custom-named row with no SKU and no price is not a placeholder: the
// name-and-(SKU-or-price) rule still applies to it (visible banner).
ph_assert(!yaman_order_edit_row_is_empty_placeholder(
    ['id' => 0, 'name' => 'منتج مخصص', 'sku' => '', 'unit_price' => '', 'total' => '0.00', 'manual_line' => '1']
), 'Custom-named unpriced row must stay subject to validation.');

// Wiring in edit.php: drop in the save filter, pieces normalised, no
// synthesised placeholder rows, cleared SKU price saved at zero.
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
ph_assert(str_contains($edit, 'yaman_order_edit_row_is_empty_placeholder($item)'), 'Save filter must drop placeholder rows.');
ph_assert(str_contains($edit, '$postedTotalPieces = yaman_order_edit_pieces_of_kept_rows($posted_items, $flatBaselinePieces);'), 'Pieces must settle on remaining rows.');
ph_assert(!str_contains($edit, "'name' => 'منتج يدوي', 'quantity' => 1, 'unit_price' => ''"), 'Server must not synthesise placeholder rows.');
ph_assert(str_contains($edit, 'Price cleared on a fetched SKU row'), 'Cleared SKU price must save at zero server-side.');
ph_assert(str_contains($edit, 'A SKU row with its price cleared saves at zero.'), 'Cleared SKU price must not trip client validation.');

echo "Order edit placeholder-row checks passed (4 scenarios).\n";
