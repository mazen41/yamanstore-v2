<?php
// Delegate portal must show no money anywhere.
function nm_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
$files = array_merge(
    glob(__DIR__ . '/../customer_portal/delegate_sorting/*.php'),
    glob(__DIR__ . '/../customer_portal/delegate_sorting/ajax/*.php'),
    [__DIR__ . '/../assets/js/delegate_sorting.js', __DIR__ . '/../assets/js/delegate_live.js']
);
foreach ($files as $file) {
    $src = file_get_contents($file);
    foreach (['SAR', 'YER', 'ريال', 'سعر الصرف', 'الخصم', 'المتبقي:', 'unit_price', 'price_sar', 'price_yer', 'total_yer', 'exchange_rate'] as $term) {
        nm_assert(!str_contains($src, $term), basename($file) . " must not contain '$term'.");
    }
}
$fetch = file_get_contents(__DIR__ . '/../modules/orders/ajax/fetch_shein_cart.php');
nm_assert(str_contains($fetch, 'Delegate portal shows no money at all'), 'Fetch payload strips money for delegates.');
nm_assert(str_contains($fetch, 'price|sar|yer|exchange|total|discount|remaining|amount|currency|cost'), 'Strip covers all money keys.');
$layout = file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/_layout.php');
nm_assert(str_contains($layout, 'filemtime'), 'Delegate assets cache-busted.');
echo "Delegate no-money checks passed.\n";
