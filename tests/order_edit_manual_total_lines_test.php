<?php
require_once __DIR__ . '/../includes/order_edit_totals.php';
function mt_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
// ORD-2: stored subtotal 100,000 at order level, one SKU line total 0.
// Edit: qty 3 x unit 100,000 -> posted line 300,000. Subtotal must be 300,000, not 400,000.
$original = [['id' => 7, 'total_price' => 0]];
$posted = [['id' => 7, 'total' => 300000]];
mt_assert(abs(yaman_order_edit_subtotal_after_line_changes(100000, $original, $posted, [], false, 0.0, true) - 300000) < 0.001, 'Priced lines replace stale manual total.');
// Unpriced edit keeps stored manual total.
mt_assert(abs(yaman_order_edit_subtotal_after_line_changes(100000, $original, [['id' => 7, 'total' => 0]], []) - 100000) < 0.001, 'Unpriced lines keep manual total.');
// Normal priced order: delta method unchanged (SHEIN adjustment preserved).
$orig2 = [['id' => 1, 'total_price' => 500000]];
mt_assert(abs(yaman_order_edit_subtotal_after_line_changes(500000, $orig2, [['id' => 1, 'total' => 550000]], []) - 550000) < 0.001, 'Delta method for priced orders.');
mt_assert(abs(yaman_order_edit_subtotal_after_line_changes(510000, $orig2, [['id' => 1, 'total' => 550000]], []) - 560000) < 0.001, 'SHEIN adjustment preserved without the manual flag.');
echo "Order edit manual-total checks passed.\n";
