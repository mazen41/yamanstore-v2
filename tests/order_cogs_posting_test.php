<?php
// Static regression checks for COGS posting (P0-3). The DB-backed scenario
// lives in tests/order_cogs_staging_transaction_test.php (staging, rollback).
$helpers = file_get_contents(__DIR__ . '/../includes/order_accounting_helpers.php');

function cogs_posting_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Delivery is the transition that makes the sale final: it must post COGS
// when create/approve could not (cost source linked afterwards).
cogs_posting_assert(str_contains($helpers, 'yaman_order_status_is_delivered($db,$newStatus)'), 'Delivered transition must trigger COGS posting.');
// Zero line cost = not recorded; it must fall through to the group cost.
cogs_posting_assert(str_contains($helpers, 'if ($qty>0 && $unit<=0) return null;'), 'Zero line cost must not mask the purchase-group cost.');
// Group pool covers purchases + inventory mappings, with basket-total fallback.
cogs_posting_assert(str_contains($helpers, "'default_purchases_account_id'"), 'Group cost pool must include the purchases account.');
cogs_posting_assert(str_contains($helpers, 'COALESCE(NULLIF(grand_total_yer,0), final_amount, 0)'), 'Group cost must fall back to recorded basket totals (stored 0 must not mask final_amount).');
// F8: orders linked to a basket only via basket_items must still resolve cost.
cogs_posting_assert(str_contains($helpers, 'FROM basket_items WHERE order_id=?'), 'Basket cost resolution must include the basket_items link.');
// Exactly once: active-entry guard + unique posting marker stay in place.
cogs_posting_assert(str_contains($helpers, "je.source_module='orders_cogs'"), 'Active COGS guard must remain.');
cogs_posting_assert(str_contains($helpers, 'ON DUPLICATE KEY UPDATE journal_entry_id=VALUES(journal_entry_id)'), 'Unique COGS posting marker must remain.');
// Cancel reverses COGS; missing cost posts nothing and does not block.
cogs_posting_assert(str_contains($helpers, 'yaman_reverse_active_order_cogs($db,$orderId'), 'Cancel must reverse active COGS.');

echo "COGS posting trigger/fallback checks passed.\n";
