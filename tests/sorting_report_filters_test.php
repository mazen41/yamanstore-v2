<?php
require __DIR__ . '/../includes/sorting_report_lib.php';
$fail = 0;
$check = function ($cond, $msg) use (&$fail) { if (!$cond) { echo "FAIL: $msg\n"; $fail++; } };

$f = sr_filters(['preset'=>'custom','date_from'=>'2026-12-10','date_to'=>'2026-12-01','sort_state'=>'partial',
    'sku'=>'sk2','min_pieces'=>'3','max_pieces'=>'9','has_damaged'=>'1','basket_id'=>'2','sort'=>'evil','page'=>'0'], false);
$check($f['date_from'] === '2026-12-01' && $f['date_to'] === '2026-12-10', 'custom range swapped');
$check($f['sort'] === 'date' && $f['page'] === 1, 'whitelist sort/page');
[$w, $p] = sr_where($f, false);
$check(str_contains($w, 'oi.shein_sku LIKE ?') && str_contains($w, 'order_damaged_items'), 'admin sku+damaged');
$check(str_contains($w, 'HAVING') && str_contains($w, "SUM(status = 'scanned') > 0"), 'partial having');
$check(count($p) === 6, 'admin params count');

$f2 = sr_filters(['preset'=>'today','has_damaged'=>'1','basket_id'=>'5','order_status'=>'delivered','phone'=>'010'], true);
$check($f2['date_from'] === $f2['date_to'], 'today preset');
$check($f2['has_damaged'] === 0 && $f2['basket_id'] === 0 && $f2['order_status'] === '', 'delegate drops admin-only filters');
[$w2] = sr_where($f2, true);
$check(!str_contains($w2, 'price') && !str_contains($w2, 'total_yer') && !str_contains(sr_from(true), 'price'), 'delegate no money');
$check(str_contains($w2, 'c.phone LIKE ?'), 'delegate phone');

echo $fail ? "$fail failures\n" : "sorting_report_filters_test PASS\n";
exit($fail ? 1 : 0);
