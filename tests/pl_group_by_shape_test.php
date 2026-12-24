<?php
$fc=file_get_contents(__DIR__.'/../includes/financial_calc.php');
$pl=file_get_contents(__DIR__.'/../modules/reports/profit_loss.php');
$h=file_get_contents(__DIR__.'/../includes/order_accounting_helpers.php');
$ok=str_contains($fc,'MAX(COALESCE(o.basket_id') && str_contains($pl,'MAX(COALESCE(ec.category_name')
 && str_contains($h,'yaman_order_cost_from_basket_items');
echo $ok?"PASS pl_group_by_shape\n":"FAIL pl_group_by_shape\n"; exit($ok?0:1);
