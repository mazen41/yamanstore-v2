<?php
/**
 * Basket/P&L reconciliation under COGS-at-purchase (2026-12-24, supersedes
 * the F8 delivery-COGS shape): the P&L basket table reads the same posted
 * journals as the headline; an unsold 600,000 basket shows sale 0 / cost
 * 600,000 / profit -600,000 because its cost was expensed at purchase;
 * basket sums + residual = P&L revenue/expenses.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/financial_calc.php';
require_once __DIR__ . '/../includes/ledger_reports.php';

function f8_assert(bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); }
function f8_money(float $actual, float $expected, string $msg): void
{
    if (abs($actual - $expected) > 0.01) throw new RuntimeException("$msg (expected $expected, got $actual)");
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_date TEXT, transaction_number TEXT, description TEXT, source_module TEXT, source_id INTEGER)');
$db->exec('CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)');
$db->exec('CREATE TABLE accounting_period_closures (id INTEGER PRIMARY KEY AUTOINCREMENT, close_date TEXT)');
$db->exec('CREATE TABLE customer_orders (id INTEGER PRIMARY KEY, order_number TEXT, status TEXT, final_amount REAL, basket_id INTEGER NULL, purchase_group_id INTEGER NULL, order_date TEXT, discount_amount REAL DEFAULT 0, additional_discount REAL DEFAULT 0, coupon_discount_amount REAL DEFAULT 0, shipping_cost REAL DEFAULT 0, coupon_code TEXT NULL)');
$db->exec('CREATE TABLE purchase_baskets (id INTEGER PRIMARY KEY, basket_code TEXT, basket_name TEXT, status TEXT, purchase_date TEXT, created_at TEXT, grand_total_yer REAL, final_amount REAL, purchase_group_id INTEGER NULL)');
$db->exec('CREATE TABLE basket_items (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_id INTEGER, order_id INTEGER, quantity INTEGER, unit_price REAL, total_price REAL)');
$db->exec("INSERT INTO accounts (id, code, name, type) VALUES
    (1,'1000','الصندوق','asset'),(2,'1100','ذمم العملاء','asset'),(3,'1300','المخزون','asset'),
    (6,'4000','إيرادات المبيعات','revenue'),(8,'5000','تكلفة البضاعة المباعة','expense'),
    (9,'5200','مصروفات تشغيلية','expense')");

$post = function (string $module, int $sourceId, array $lines) use ($db): int {
    $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id) VALUES (?, ?, ?, ?)')
        ->execute(['2026-12-24', $module, $module, $sourceId]);
    $eid = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as [$acc, $type, $amt]) $stmt->execute([$eid, $acc, $type, $amt]);
    return $eid;
};

// Unsold basket bought for 600,000: cost expensed at purchase.
$db->exec("INSERT INTO purchase_baskets VALUES (1,'BASKET-20261224-032855','b1','ordered','2026-12-24','2026-12-24 03:28:55',600000,600000,NULL)");
$post('baskets', 1, [[8,'debit',600000],[1,'credit',600000]]);
// Basket 2 bought for 20,000; ORD-6 linked only via basket_items, revenue posted.
$db->exec("INSERT INTO purchase_baskets VALUES (2,'B-2','b2','ordered','2026-12-20','2026-12-20 10:00:00',0,20000,NULL)");
$post('baskets', 2, [[8,'debit',20000],[1,'credit',20000]]);
$db->exec("INSERT INTO customer_orders (id,order_number,status,final_amount,basket_id,purchase_group_id,order_date) VALUES (6,'ORD-6','delivered',16573.20,NULL,NULL,'2026-12-24')");
$db->exec("INSERT INTO basket_items (basket_id, order_id, quantity, unit_price, total_price) VALUES (2,6,1,16573.20,16573.20)");
$post('orders', 6, [[2,'debit',16573.20],[6,'credit',16573.20]]);
// Unlinked order revenue + operating expense = residual.
$db->exec("INSERT INTO customer_orders (id,order_number,status,final_amount,basket_id,purchase_group_id,order_date) VALUES (8,'ORD-8','delivered',1000,NULL,NULL,'2026-12-24')");
$post('orders', 8, [[2,'debit',1000],[6,'credit',1000]]);
$post('expenses', 1, [[9,'debit',100],[1,'credit',100]]);

$rows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
$byCode = array_column($rows, null, 'basket_code');
f8_assert(isset($byCode['BASKET-20261224-032855'], $byCode['B-2']), 'both period baskets listed');
f8_money($byCode['BASKET-20261224-032855']['sale_value'], 0, 'unsold basket sale');
f8_money($byCode['BASKET-20261224-032855']['purchase_cost'], 600000, 'unsold basket cost expensed at purchase');
f8_money($byCode['BASKET-20261224-032855']['profit'], -600000, 'unsold basket period loss');
f8_money($byCode['B-2']['sale_value'], 16573.20, 'basket sale from posted revenue (basket_items link)');
f8_money($byCode['B-2']['purchase_cost'], 20000, 'basket cost from purchase entry');
f8_money($byCode['B-2']['profit'], -3426.80, 'basket profit');

$pl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
$basketSale = array_sum(array_column($rows, 'sale_value'));
$basketCost = array_sum(array_column($rows, 'purchase_cost'));
f8_money($pl['revenue'], 17573.20, 'P&L revenue');
f8_money($pl['expenses'], 620100, 'P&L expenses');
f8_money($pl['revenue'] - $basketSale, 1000, 'residual revenue is the unlinked order');
f8_money($pl['expenses'] - $basketCost, 100, 'residual expenses = operating expense only');

// Static guards: no delivery backfill/warning path remains on the P&L page.
$plPage = file_get_contents(__DIR__ . '/../modules/reports/profit_loss.php');
f8_assert(!str_contains($plPage, 'yaman_backfill_delivered_cogs'), 'P&L must not backfill COGS');
f8_assert(!str_contains($plPage, 'yaman_delivered_orders_without_cogs'), 'P&L must not warn about delivered-without-COGS');
f8_assert(str_contains($plPage, 'تُثبت على حساب 5000 لحظة الشراء وتظهر في المشتريات لا في المصروفات التشغيلية'), 'P&L note must state cost recognised at purchase as purchases');

echo "Basket COGS-at-purchase reconciliation checks passed.\n";
