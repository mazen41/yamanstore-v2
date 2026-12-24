<?php
/**
 * F8 regression: delivered order linked to its basket only via basket_items
 * (customer_orders.basket_id / purchase_group_id NULL -- the ORD-6 shape)
 * must resolve a basket cost; the P&L basket table must read the same posted
 * journal entries as the headline, so an unsold 600,000 basket shows
 * 0/0/0 (inventory), not sale 0 / cost 600,000 / profit -600,000; and
 * delivered orders with no active COGS entry are flagged.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/financial_calc.php';
require_once __DIR__ . '/../includes/ledger_reports.php';
require_once __DIR__ . '/../includes/order_accounting_helpers.php';

function f8_assert(bool $cond, string $msg): void
{
    if (!$cond) throw new RuntimeException($msg);
}
function f8_money(float $actual, float $expected, string $msg): void
{
    if (abs($actual - $expected) > 0.01) throw new RuntimeException("$msg (expected $expected, got $actual)");
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_date TEXT, transaction_number TEXT, description TEXT, source_module TEXT, source_id INTEGER)');
$db->exec('CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)');
$db->exec('CREATE TABLE customer_orders (id INTEGER PRIMARY KEY, order_number TEXT, status TEXT, final_amount REAL, basket_id INTEGER NULL, purchase_group_id INTEGER NULL, order_date TEXT)');
$db->exec('CREATE TABLE purchase_baskets (id INTEGER PRIMARY KEY, basket_code TEXT, basket_name TEXT, status TEXT, purchase_date TEXT, created_at TEXT, grand_total_yer REAL, final_amount REAL, purchase_group_id INTEGER NULL)');
$db->exec('CREATE TABLE basket_items (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_id INTEGER, order_id INTEGER, quantity INTEGER, unit_price REAL, total_price REAL)');
$db->exec('CREATE TABLE customer_order_statuses (status_key TEXT, status_name_ar TEXT)');
$db->exec("INSERT INTO accounts (id, code, name, type) VALUES
    (2,'1100','ذمم العملاء','asset'),(3,'1300','المخزون','asset'),
    (6,'4000','إيرادات المبيعات','revenue'),(8,'5000','تكلفة المبيعات','expense'),
    (9,'5200','مصروفات تشغيلية','expense')");
$db->exec("INSERT INTO customer_order_statuses VALUES ('delivered','تم التسليم'),('new','جديد'),('cancelled','ملغي')");

$post = function (string $module, int $sourceId, array $lines) use ($db): int {
    $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id) VALUES (?, ?, ?, ?)')
        ->execute(['2026-12-24', $module, $module, $sourceId]);
    $eid = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as [$acc, $type, $amt]) $stmt->execute([$eid, $acc, $type, $amt]);
    return $eid;
};

// Basket bought for 600,000, no orders linked at all (the reported row).
$db->exec("INSERT INTO purchase_baskets VALUES (1,'BASKET-20261224-032855','b1','ordered','2026-12-24','2026-12-24 03:28:55',600000,600000,NULL)");
// Basket 2 pool 20,000; ORD-6 (delivered, 16,573.20) linked ONLY via basket_items,
// plus a second linked order of 30,000. grand_total_yer stored as 0 must not mask final_amount.
$db->exec("INSERT INTO purchase_baskets VALUES (2,'B-2','b2','ordered','2026-12-20','2026-12-20 10:00:00',0,20000,NULL)");
$db->exec("INSERT INTO customer_orders VALUES (6,'ORD-6','delivered',16573.20,NULL,NULL,'2026-12-24')");
$db->exec("INSERT INTO customer_orders VALUES (7,'ORD-7','new',30000,NULL,NULL,'2026-12-24')");
$db->exec("INSERT INTO basket_items (basket_id, order_id, quantity, unit_price, total_price) VALUES (2,6,1,16573.20,16573.20),(2,7,1,30000,30000)");

// (a) Cost resolution for the basket_items-only delivered order.
$ord6 = $db->query('SELECT * FROM customer_orders WHERE id=6')->fetch(PDO::FETCH_ASSOC);
f8_assert(yaman_order_basket_ids($db, $ord6) === [2], 'basket_items link must be discovered');
$expectedCogs = round(20000 * 16573.20 / 46573.20, 2);
f8_money((float)yaman_order_cost_from_baskets($db, $ord6), $expectedCogs, 'ORD-6 basket cost allocation');
// Allocation edges: no pool, equal split, sole link.
f8_assert(yaman_allocate_pool_cost(0, 100, 100, 1) === null, 'zero pool allocates nothing');
f8_money((float)yaman_allocate_pool_cost(1000, 0, 0, 4), 250.0, 'zero-value orders split equally');
f8_money((float)yaman_allocate_pool_cost(1000, 0, 0, 1), 1000.0, 'sole linked order takes the pool');

// Posted journals: ORD-6 revenue + its COGS, an unlinked order, one operating expense.
$post('orders', 6, [[2,'debit',16573.20],[6,'credit',16573.20]]);
$post('orders_cogs', 6, [[8,'debit',$expectedCogs],[3,'credit',$expectedCogs]]);
$db->exec("INSERT INTO customer_orders VALUES (8,'ORD-8','delivered',1000,NULL,NULL,'2026-12-24')");
$post('orders', 8, [[2,'debit',1000],[6,'credit',1000]]);
$post('orders_cogs', 8, [[8,'debit',400],[3,'credit',400]]);
$post('expenses', 1, [[9,'debit',100],[2,'credit',100]]);

// (b) Basket table from posted journals; sums + residual = P&L headline.
$rows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
$byCode = array_column($rows, null, 'basket_code');
f8_assert(isset($byCode['BASKET-20261224-032855'], $byCode['B-2']), 'both period baskets listed');
f8_money($byCode['BASKET-20261224-032855']['sale_value'], 0, 'unsold basket sale');
f8_money($byCode['BASKET-20261224-032855']['purchase_cost'], 0, 'unsold basket cost is inventory, not period COGS');
f8_money($byCode['BASKET-20261224-032855']['profit'], 0, 'unsold basket profit must not be -600000');
f8_money($byCode['B-2']['sale_value'], 16573.20, 'basket sale from posted revenue');
f8_money($byCode['B-2']['purchase_cost'], $expectedCogs, 'basket cost from posted COGS');
$pl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
$basketSale = array_sum(array_column($rows, 'sale_value'));
$basketCost = array_sum(array_column($rows, 'purchase_cost'));
f8_money($basketSale + ($pl['revenue'] - $basketSale), $pl['revenue'], 'basket sale + residual = P&L revenue');
f8_money($pl['revenue'] - $basketSale, 1000, 'residual revenue is the unlinked order');
f8_money($pl['expenses'] - $basketCost, 500, 'residual expenses = unlinked COGS + operating expense');

// (c) Warning list: delivered without active COGS only.
$db->exec("INSERT INTO customer_orders VALUES (9,'ORD-9','delivered',5000,NULL,NULL,'2026-12-24')");
$db->exec("INSERT INTO customer_orders VALUES (10,'ORD-10','cancelled',5000,NULL,NULL,'2026-12-24')");
$db->exec("INSERT INTO customer_orders VALUES (11,'ORD-11','delivered',5000,NULL,NULL,'2026-12-24')");
$cogs11 = $post('orders_cogs', 11, [[8,'debit',900],[3,'credit',900]]);
$post('orders_cogs_reversal', $cogs11, [[3,'debit',900],[8,'credit',900]]);
$missing = array_column(yaman_delivered_orders_without_cogs($db), 'order_number');
f8_assert($missing === ['ORD-9', 'ORD-11'], 'flag delivered-no-COGS and reversed-COGS only, got ' . json_encode($missing));

// Static guards: re-save hook + idempotence guard stay wired.
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
f8_assert(str_contains($edit, 'yaman_post_delivered_order_cogs('), 'order edit re-save must post missing delivered COGS');
$helpers = file_get_contents(__DIR__ . '/../includes/order_accounting_helpers.php');
f8_assert(str_contains($helpers, "je.source_module='orders_cogs'"), 'active COGS guard (no double post) must remain');
$plPage = file_get_contents(__DIR__ . '/../modules/reports/profit_loss.php');
f8_assert(str_contains($plPage, 'yaman_delivered_orders_without_cogs'), 'P&L must show the delivered-without-COGS warning list');

echo "F8 COGS basket reconciliation checks passed.\n";
