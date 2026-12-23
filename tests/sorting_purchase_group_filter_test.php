<?php
function spg_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
$page = file_get_contents(__DIR__ . '/../modules/sorting/index.php');
spg_assert(str_contains($page, 'purchaseGroupSelect'), 'Group dropdown present.');
spg_assert(str_contains($page, "purchase_group_id: state.purchaseGroupId"), 'Table request carries group filter.');
spg_assert(str_contains($page, "searchParams.set('purchase_group_id'"), 'Selection kept in URL.');
spg_assert(str_contains($page, "get('purchase_group_id')"), 'Linked filter restored on load.');
$ajax = file_get_contents(__DIR__ . '/../modules/sorting/ajax_scan.php');
spg_assert(str_contains($ajax, 'COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?'), 'Backend filters by group.');
foreach (['date_from', 'date_to', 'order_status'] as $f) {
    spg_assert(str_contains($page, $f), "Filter $f still sent with group filter.");
}
$delegate = file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/sorting.php');
spg_assert(!str_contains($delegate, 'purchase_group'), 'Delegate orders have no purchase group; filter stays out.');
echo "Sorting purchase-group filter checks passed.\n";
