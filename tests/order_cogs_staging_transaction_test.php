<?php
/**
 * Superseded 2026-12-24: there is no per-order COGS posting to simulate on
 * staging any more. Basket cost posts at basket purchase; delivery, cancel
 * and delete of an order touch neither 5000 nor 1300. Seeded figures live
 * in tests/cogs_at_purchase_test.php.
 */
$helpers = file_get_contents(__DIR__ . '/../includes/order_accounting_helpers.php');
foreach (['yaman_post_order_cogs', 'yaman_reverse_active_order_cogs'] as $gone) {
    if (str_contains($helpers, "function $gone")) {
        throw new RuntimeException("$gone must stay removed.");
    }
}
echo "Order COGS posting removal checks passed.\n";
