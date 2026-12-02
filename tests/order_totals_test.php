<?php
require_once __DIR__ . '/../includes/order_totals.php';

$totals = yaman_calculate_order_totals(1301.53, 0, 0, 0);
$yer = round($totals['net'] * 140, 2);
if ($yer !== 182214.20) {
    throw new RuntimeException('SAR to YER conversion at the configured sample rate must round to 182214.20.');
}

$taxed = yaman_calculate_order_totals(1000, 100, 0, 15);
if ($taxed['net'] !== 900.0 || $taxed['tax'] !== 135.0 || $taxed['total'] !== 1035.0) {
    throw new RuntimeException('Shared subtotal, discount, VAT and total calculation is inconsistent.');
}

echo "Shared order totals checks passed.\n";
