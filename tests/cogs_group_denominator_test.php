<?php
/**
 * Superseded 2026-12-24: per-order COGS allocation by purchase-group
 * denominator no longer exists -- basket cost is expensed whole at basket
 * purchase, so no allocation (and no order-6-style share) can occur.
 */
$helpers = file_get_contents(__DIR__ . '/../includes/order_accounting_helpers.php');
foreach (['yaman_allocate_pool_cost', 'yaman_purchase_group_order_denominator',
          'yaman_order_cost_from_baskets', 'yaman_order_cost_from_purchase_group'] as $gone) {
    if (str_contains($helpers, "function $gone")) {
        throw new RuntimeException("Legacy COGS allocation $gone must stay removed.");
    }
}
echo "Legacy COGS allocation removal checks passed.\n";
