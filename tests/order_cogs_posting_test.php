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
// The repair path is retired for new purchases (single Dr5000-at-purchase
// path), but a historical basket_cogs_repair entry already in the books
// must stay exactly reversible on delete/cancel/edit — otherwise 5000/1300
// would not net to zero. Reversal is centralised in
// includes/basket_status_accounting.php (yaman_basket_active_entries).
$deleteBasket = file_get_contents("$root/modules/purchases/api/delete_basket.php");
cogs_posting_assert(str_contains($deleteBasket, 'yaman_basket_active_entries($db,(int)$basket_id)'),
    'Basket delete must reverse every active basket entry (purchase + historical repair) via the shared helper.');
cogs_posting_assert(str_contains($deleteBasket, ".'_reversal'"),
    'Basket delete must post each reversal under its own source module (basket_cogs_repair_reversal for a repair entry).');
$statusAccounting = file_get_contents("$root/includes/basket_status_accounting.php");
cogs_posting_assert(str_contains($statusAccounting, "'baskets', 'basket_cogs_repair'"),
    'Active basket entries must include historical COGS repair entries so delete/cancel reverse them.');
cogs_posting_assert(str_contains($statusAccounting, 'basket_cogs_repair_cancel_reversal'),
    'Status-cancel must reverse historical COGS repair entries too.');
// Behavioural proof: an in-force repair entry is active (so delete/cancel
// reverse it); an already-reversed one is not (no double reversal).
require_once "$root/includes/basket_status_accounting.php";
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY, source_module TEXT, source_id INTEGER)');
$ins = $pdo->prepare('INSERT INTO journal_entries (id, source_module, source_id) VALUES (?, ?, ?)');
$ins->execute([1, 'baskets', 7]);                    // purchase entry
$ins->execute([2, 'basket_cogs_repair', 7]);         // historical repair, in force
$ins->execute([3, 'basket_cogs_repair', 8]);         // historical repair, already reversed
$ins->execute([4, 'basket_cogs_repair_reversal', 3]);
$active7 = array_map(static fn($r) => (int)$r['id'], yaman_basket_active_entries($pdo, 7));
cogs_posting_assert($active7 === [1, 2],
    'Delete/cancel must reverse the in-force historical repair entry alongside the purchase entry.');
$active8 = array_map(static fn($r) => (int)$r['id'], yaman_basket_active_entries($pdo, 8));
cogs_posting_assert($active8 === [],
    'An already-reversed repair entry must not be reversed again.');
// No new repair entry is ever created: canonical create never mentions the
// repair module, canonical edit only selects/reverses existing ones, and
// the legacy nested duplicate (the old 1300 path) redirects, posting nothing.
cogs_posting_assert(!str_contains($basketCreate, 'basket_cogs_repair'),
    'Basket purchase must not create a COGS repair entry; cost posts straight to 5000.');
cogs_posting_assert(str_contains($basketEdit, "'basket_cogs_repair_reversal'") && !preg_match("/,\s*'basket_cogs_repair'\s*,/", $basketEdit),
    'Basket edit must only reverse historical repair entries, never create a new one.');
foreach (['basket_complete.php', 'edit_basket.php'] as $legacyFile) {
    $legacy = file_get_contents("$root/modules/purchases/purchases/$legacyFile");
    cogs_posting_assert(str_contains($legacy, "header('Location: ../$legacyFile") && !str_contains($legacy, 'create_journal_entry'),
        "Legacy nested $legacyFile must redirect to canonical and post nothing.");
}
echo "COGS-at-purchase posting checks passed.\n";
