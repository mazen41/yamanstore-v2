<?php
$page = file_get_contents(__DIR__ . '/../modules/customers/index.php');
$fail = 0;
foreach (['حالة العملاء','كل الميزات','تفعيل الفرز للكل','تعطيل الفرز للكل'] as $gone)
    if (str_contains($page, $gone)) { echo "FAIL bulk card/button still present: $gone\n"; $fail++; }
foreach (['ميزة محددة','value="self_order">الطلب الذاتي','value="no_deposit">بدون دفعة أولى',
          'value="show_shop">عرض المتجر','value="delegate_sorting">فرز المندوب',
          "'delegate_sorting' => ['column' => 'is_sorting_delegate'"] as $need)
    if (!str_contains($page, $need)) { echo "FAIL missing: $need\n"; $fail++; }
$shop = strpos($page, 'عرض المتجر</th>'); $sort = strpos($page, 'فرز المندوب</th>'); $orders = strpos($page, 'الطلبات</th>');
if (!($shop < $sort && $sort < $orders)) { echo "FAIL فرز المندوب column not next to عرض المتجر\n"; $fail++; }
echo $fail ? "$fail failures\n" : "customers_feature_select_test PASS\n";
exit($fail ? 1 : 0);
