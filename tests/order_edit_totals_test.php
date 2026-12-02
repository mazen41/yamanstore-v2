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

echo "Order edit totals regression checks passed.\n";
