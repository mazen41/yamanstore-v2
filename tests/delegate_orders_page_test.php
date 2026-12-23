<?php
function dop_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
$index = file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/index.php');
foreach (['طلب جديد', 'فرز الأوردات', 'عميل جديد'] as $btn) {
    dop_assert(str_contains($index, $btn), "Button $btn present.");
}
foreach (['رقم الطلب', 'العميل', 'القطع', 'المفروز', 'غير المفروز', 'الحالة', 'الإجراءات'] as $col) {
    dop_assert(str_contains($index, $col), "Column $col present.");
}
dop_assert(str_contains($index, '>تعديل</a>') && str_contains($index, '>حذف</button>'), 'Row actions تعديل/حذف.');
foreach (['ds-stats', 'dsOrderSearch', 'معلومات الطلب', 'حذف الطلب'] as $gone) {
    dop_assert(!str_contains($index, $gone), "Removed chrome: $gone.");
}
$sorting = file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/sorting.php');
foreach (['scanInput', 'scannerVideo', 'sortDateFrom', 'sortDateTo', 'sortOrderStatus', 'productsFilterTabs', 'productsTableBody', 'tableSearchInput'] as $id) {
    dop_assert(str_contains($sorting, $id), "Sorting element $id present.");
}
foreach (['purchaseGroup', 'مجموعة الشراء', 'torch', 'zoom', 'autoSort', 'flash'] as $gone) {
    dop_assert(!str_contains($sorting, $gone), "Sorting page has no $gone.");
}
echo "Delegate orders page checks passed.\n";
