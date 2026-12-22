<?php
$files = [
    __DIR__ . '/../modules/sorting/index.php',
    __DIR__ . '/../modules/sorting/ajax_scan.php',
    __DIR__ . '/../modules/sorting/api.php',
    __DIR__ . '/../customer_portal/delegate_sorting/scan.php',
    __DIR__ . '/../includes/delegate_sorting.php',
    __DIR__ . '/../api/sync-actions.php',
    __DIR__ . '/../api/undo-sort.php',
    __DIR__ . '/../api/sort-purchase-group.php',
    __DIR__ . '/../api/scan/upload.php',
];

foreach ($files as $file) {
    $src = file_get_contents($file);
    if ($src === false) {
        throw new RuntimeException("Missing file: $file");
    }
    if (preg_match('/UPDATE\s+(?:customer_orders|delegate_orders|orders)\s+SET\b[^;]*\bstatus\b/i', $src)) {
        throw new RuntimeException("Sorting code must never update order status in $file");
    }
}

echo "Sorting order-status invariant checks passed.\n";
