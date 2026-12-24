<?php
// only_full_group_by shape guards (P&L 1055 hotfix, 2026-12-24): grouped
// queries wrap non-aggregated expressions in MAX(). The legacy per-order
// COGS cost resolution was removed with COGS-at-purchase.
$fc=file_get_contents(__DIR__.'/../includes/financial_calc.php');
$pl=file_get_contents(__DIR__.'/../modules/reports/profit_loss.php');
$h=file_get_contents(__DIR__.'/../includes/order_accounting_helpers.php');
$ok=str_contains($fc,'MAX(COALESCE(o.basket_id') && str_contains($pl,'MAX(COALESCE(ec.category_name')
 && !str_contains($h,'function yaman_order_cost_from_basket_items');
echo $ok?"PASS pl_group_by_shape\n":"FAIL pl_group_by_shape\n"; exit($ok?0:1);
