<?php
// Static regression checks for the 2026-12-24 COGS-at-purchase policy:
// basket purchase debits 5000; no order path posts/reverses COGS; the
// unique order_accounting_postings marker is no longer written through.
$root = __DIR__ . '/..';
function cogs_posting_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$basketCreate = file_get_contents("$root/modules/purchases/basket_complete.php");
$basketEdit = file_get_contents("$root/modules/purchases/edit_basket.php");
foreach (['create' => $basketCreate, 'edit' => $basketEdit] as $label => $code) {
    cogs_posting_assert(str_contains($code, "'default_cost_of_goods_sold_id'"),
        "Basket $label must debit the COGS (5000) setting.");
    cogs_posting_assert(!str_contains($code, "'default_purchases_account_id'"),
        "Basket $label must not debit the purchases/inventory account.");
}
$helpers = file_get_contents("$root/includes/order_accounting_helpers.php");
foreach (['yaman_post_order_cogs', 'yaman_reverse_active_order_cogs', 'yaman_post_delivered_order_cogs',
          'yaman_backfill_delivered_cogs', 'yaman_delivered_orders_without_cogs',
          'order_accounting_postings', "'orders_cogs'"] as $gone) {
    cogs_posting_assert(!str_contains($helpers, $gone), "Order helpers must not reference $gone.");
}
cogs_posting_assert(str_contains($helpers, 'Delivery posts no journal entry'),
    'Delivery must be journal-neutral.');
foreach (['modules/orders/create.php', 'modules/orders/edit.php', 'modules/orders/update_order.php',
          'modules/orders/api/approve_order.php', 'modules/reports/profit_loss.php'] as $file) {
    $code = file_get_contents("$root/$file");
    cogs_posting_assert(!preg_match('/yaman_(post_order_cogs|post_delivered|reverse_active_order_cogs|backfill)/', $code),
        "$file must not post/reverse/backfill order COGS.");
}
$deleteBasket = file_get_contents("$root/modules/purchases/api/delete_basket.php");
cogs_posting_assert(str_contains($deleteBasket, "'basket_cogs_repair'"),
    'Basket delete must reverse COGS repair entries exactly too.');
echo "COGS-at-purchase posting checks passed.\n";
