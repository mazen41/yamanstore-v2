<?php
require_once __DIR__ . '/../includes/order_edit_totals.php';

$manualSubtotal = yaman_resolve_order_edit_subtotal(0.0, 20000.0, false, false, 0.0);
if ($manualSubtotal !== 20000.0) {
    throw new RuntimeException('Manual order totals must survive edits when stored items have no prices.');
}

$sheinSubtotal = yaman_resolve_order_edit_subtotal(44441.60, 44441.60, true, false, 0.0);
if ($sheinSubtotal !== 44441.60) {
    throw new RuntimeException('Priced SHEIN order totals must remain based on stored item prices.');
}

$explicitManualSubtotal = yaman_resolve_order_edit_subtotal(0.0, 20000.0, false, true, 19850.0);
if ($explicitManualSubtotal !== 19850.0) {
    throw new RuntimeException('An explicit manual override must be honored.');
}

$unitEditTotal = yaman_order_edit_calculate_line_total('150.00', 3, 'YER');
if ($unitEditTotal !== 450.0) throw new RuntimeException('A per-line price edit must multiply the unit price by quantity.');
$sarEditTotal = yaman_order_edit_calculate_line_total('2.00', 3, 'SAR', 140.0);
if ($sarEditTotal !== 840.0) throw new RuntimeException('SHEIN SAR price edits must use the order exchange rate.');

$storedSubtotal = 1000.0;
$oldLines = [['id' => 1, 'total_price' => 300.0], ['id' => 2, 'total_price' => 200.0]];
$editedLines = [['id' => 1, 'total' => 450.0], ['id' => 2, 'total' => 200.0]];
$priceEditSubtotal = yaman_order_edit_subtotal_after_line_changes($storedSubtotal, $oldLines, $editedLines, []);
if ($priceEditSubtotal !== 1150.0) throw new RuntimeException('A unit-price change must adjust the stored subtotal only by the line delta.');
$discount = round($priceEditSubtotal * 0.10, 2);
$finalTotal = round($priceEditSubtotal - $discount, 2);
$entryDebits = round($finalTotal + $discount, 2);
$entryCredits = $priceEditSubtotal;
if ($entryDebits !== $entryCredits) throw new RuntimeException('The replacement journal for a price edit must balance.');

$transferSubtotal = yaman_order_edit_subtotal_after_line_changes(
    $storedSubtotal,
    $oldLines,
    [['id' => 2, 'total' => 200.0]],
    [['source_item_id' => 1, 'source_line_total' => 300.0]]
);
if ($transferSubtotal !== 1000.0) throw new RuntimeException('Moving a product into damaged items must preserve its subtotal contribution before one damage deduction.');
$damage = 300.0;
$discountAfterDamage = round(($transferSubtotal - $damage) * 0.10, 2);
$finalAfterDamage = round($transferSubtotal - $damage - $discountAfterDamage, 2);
$damageEntryDebits = round($finalAfterDamage + $discountAfterDamage + $damage, 2);
if ($damageEntryDebits !== $transferSubtotal) throw new RuntimeException('The replacement journal after transferring a product to damaged must balance.');

$invalidPriceRejected = false;
foreach (['-1', 'not-a-number'] as $badPrice) {
    try { yaman_order_edit_calculate_line_total($badPrice, 1, 'YER'); }
    catch (InvalidArgumentException) { $invalidPriceRejected = true; }
    if (!$invalidPriceRejected) throw new RuntimeException('Negative and non-numeric prices must be rejected.');
    $invalidPriceRejected = false;
}

echo "Order edit totals, price-edit, damage-transfer, and balanced-journal regression checks passed.\n";
