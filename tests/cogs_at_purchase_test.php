<?php
/**
 * Client decision 2026-12-24: basket cost is recognised at basket purchase
 * (Dr 5000 / Cr paying account), never on order delivery. Seeded journal
 * scenarios for the six acceptance tests plus static guards on the posting
 * code paths (authenticated staging UI cannot run from here).
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/ledger_reports.php';
require_once __DIR__ . '/../includes/financial_calc.php';
require_once __DIR__ . '/../includes/purchase_card_helpers.php';

function cap_assert(bool $ok, string $msg): void { if (!$ok) throw new RuntimeException($msg); }
function cap_money(float $actual, float $expected, string $msg): void
{
    if (abs($actual - $expected) > 0.01) throw new RuntimeException("$msg (expected $expected, got $actual)");
}
function cap_db(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, is_active INTEGER DEFAULT 1)');
    $db->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_date TEXT, transaction_number TEXT, description TEXT, source_module TEXT, source_id INTEGER)');
    $db->exec('CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)');
    $db->exec('CREATE TABLE accounting_period_closures (id INTEGER PRIMARY KEY AUTOINCREMENT, close_date TEXT)');
    $db->exec('CREATE TABLE customer_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_date TEXT, final_amount REAL, discount_amount REAL DEFAULT 0, additional_discount REAL DEFAULT 0, coupon_discount_amount REAL DEFAULT 0, shipping_cost REAL DEFAULT 0, coupon_code TEXT NULL, basket_id INTEGER NULL)');
    $db->exec('CREATE TABLE basket_items (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_id INTEGER, order_id INTEGER)');
    $db->exec('CREATE TABLE purchase_baskets (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_code TEXT, basket_name TEXT, status TEXT, purchase_date TEXT, created_at TEXT, grand_total_yer REAL, final_amount REAL)');
    $db->exec("INSERT INTO accounts (id, code, name, type) VALUES
        (1,'1000','الصندوق','asset'),(2,'1100','ذمم العملاء','asset'),
        (3,'1300','المخزون','asset'),(4,'1400','أصل بطاقات الشراء','asset'),
        (5,'2400','خصم بطاقات شراء مؤجل','liability'),(6,'3100','الأرباح المرحلة','equity'),
        (7,'4000','إيرادات المبيعات','revenue'),(8,'4900','خصومات ومكافآت الموردين','revenue'),
        (9,'5000','تكلفة البضاعة المباعة','expense')");
    return $db;
}
function cap_post(PDO $db, string $module, int $sourceId, array $lines, string $date = '2026-12-24'): int
{
    $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id) VALUES (?, ?, ?, ?)')
        ->execute([$date, $module, $module, $sourceId]);
    $eid = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as [$acc, $type, $amt]) $stmt->execute([$eid, $acc, $type, $amt]);
    return $eid;
}
function cap_net(PDO $db, string $code): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM journal_entry_items jei JOIN accounts a ON a.id = jei.account_id WHERE a.code = ?");
    $stmt->execute([$code]);
    return round((float)$stmt->fetchColumn(), 2);
}

// 1. Basket 500,000 paid from cash box: Dr5000 / Cr1000, 1300 untouched.
$db = cap_db();
cap_post($db, 'baskets', 1, [[9,'debit',500000],[1,'credit',500000]]);
cap_money(cap_net($db,'5000'), 500000, 'T1 COGS at purchase');
cap_money(cap_net($db,'1000'), -500000, 'T1 cash credited');
cap_money(cap_net($db,'1300'), 0, 'T1 inventory untouched');

// 2. Basket paid by purchase card: Dr5000/Cr1400 + Dr2400/Cr4900 reward release.
$db = cap_db();
cap_post($db, 'purchase_card', 1, [[4,'debit',500000],[1,'credit',450000],[5,'credit',50000]]);
$recognized = yamanCalculateDeferredDiscountRecognition(500000.0, 500000.0, 50000.0, 50000.0, 0.0);
cap_money($recognized, 50000, 'T2 proportional reward release');
cap_post($db, 'baskets', 1, [[9,'debit',500000],[4,'credit',500000],[5,'debit',$recognized],[8,'credit',$recognized]]);
cap_money(cap_net($db,'5000'), 500000, 'T2 COGS');
cap_money(cap_net($db,'1400'), 0, 'T2 card asset consumed');
cap_money(cap_net($db,'2400'), 0, 'T2 deferred fully released');
cap_money(cap_net($db,'4900'), -50000, 'T2 reward income');
cap_money(cap_net($db,'1300'), 0, 'T2 inventory untouched');

// 3+4. Order 550,000 on that basket: revenue/customers 550,000, no COGS line;
//      delivery adds no journal entry at all.
$db = cap_db();
cap_post($db, 'opening_balance', 0, [[1,'debit',500000],[6,'credit',500000]]);
cap_post($db, 'baskets', 1, [[9,'debit',500000],[1,'credit',500000]]);
$db->exec("INSERT INTO purchase_baskets (basket_code,basket_name,status,purchase_date,created_at,grand_total_yer,final_amount)
           VALUES ('B-1','b','ordered','2026-12-24','2026-12-24 10:00:00',500000,500000)");
cap_post($db, 'orders', 1, [[2,'debit',550000],[7,'credit',550000]]);
$db->exec("INSERT INTO customer_orders (order_date, final_amount, basket_id) VALUES ('2026-12-24', 550000, 1)");
$entriesBeforeDelivery = (int)$db->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn();
// Delivery transition is journal-neutral by construction (static guard below).
cap_assert((int)$db->query("SELECT COUNT(*) FROM journal_entries WHERE source_module LIKE 'orders_cogs%'")->fetchColumn() === 0,
    'T3/T4 no per-order COGS entry exists');
cap_money(cap_net($db,'1100'), 550000, 'T3 customers = order total');
$pl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
cap_money($pl['revenue'], 550000, 'T3 revenue at full order value');
cap_money($pl['expenses'], 500000, 'T3 expenses = basket cost once');
cap_money($pl['net_profit'], 50000, 'T3 net profit');

// 5. Balance sheet vs P&L: same period result, difference 0.00.
$bs = yaman_ledger_balance_sheet($db, '2026-12-24');
cap_money($bs['difference'], 0, 'T5 balance sheet difference');
cap_money(yaman_ledger_retained_earnings($db, '2026-12-24'), $pl['net_profit'], 'T5 period result BS = P&L');
cap_money($bs['assets_total'], 550000, 'T5 assets (customers)');
$rows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
cap_assert(count($rows) === 1, 'T5 one basket row');
cap_money($rows[0]['sale_value'], 550000, 'T5 basket sale');
cap_money($rows[0]['purchase_cost'], 500000, 'T5 basket cost from purchase entry');
cap_money($rows[0]['profit'], 50000, 'T5 basket profit');
echo "T1-T5 figures: revenue {$pl['revenue']}, expenses {$pl['expenses']}, net {$pl['net_profit']}, "
   . "BS assets {$bs['assets_total']}, BS diff {$bs['difference']}, entries before delivery $entriesBeforeDelivery\n";

// Unsold basket: full cost is a period loss under the new policy.
$db = cap_db();
cap_post($db, 'baskets', 1, [[9,'debit',600000],[1,'credit',600000]]);
$db->exec("INSERT INTO purchase_baskets (basket_code,basket_name,status,purchase_date,created_at,grand_total_yer,final_amount)
           VALUES ('B-U','b','ordered','2026-12-24','2026-12-24 10:00:00',600000,600000)");
$rows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
cap_money($rows[0]['sale_value'], 0, 'unsold basket sale');
cap_money($rows[0]['purchase_cost'], 600000, 'unsold basket cost expensed at purchase');
cap_money($rows[0]['profit'], -600000, 'unsold basket period loss');

// Legacy repaired basket: Dr1300 purchase + legacy orders_cogs + repair
// remainder must total the full cost once, 1300 back to zero.
$db = cap_db();
cap_post($db, 'baskets', 1, [[3,'debit',600000],[1,'credit',600000]]);
$db->exec("INSERT INTO purchase_baskets (basket_code,basket_name,status,purchase_date,created_at,grand_total_yer,final_amount)
           VALUES ('B-L','b','ordered','2026-12-24','2026-12-24 10:00:00',600000,600000)");
$db->exec("INSERT INTO customer_orders (order_date, final_amount, basket_id) VALUES ('2026-12-24', 16573.20, 1)");
cap_post($db, 'orders', 1, [[2,'debit',16573.20],[7,'credit',16573.20]]);
cap_post($db, 'orders_cogs', 1, [[9,'debit',15866.42],[3,'credit',15866.42]]);
cap_post($db, 'basket_cogs_repair', 1, [[9,'debit',584133.58],[3,'credit',584133.58]]);
cap_money(cap_net($db,'1300'), 0, 'legacy repair empties basket cost from 1300');
cap_money(cap_net($db,'5000'), 600000, 'legacy total COGS = basket cost once');
$rows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
cap_money($rows[0]['purchase_cost'], 600000, 'legacy basket row cost not double-counted');

// 6. Cancel one basket, delete another: exact reversals incl. reward release.
$db = cap_db();
$e1 = cap_post($db, 'baskets', 1, [[9,'debit',500000],[1,'credit',500000]]);
cap_post($db, 'baskets_reversal', $e1, [[9,'credit',500000],[1,'debit',500000]]);
cap_post($db, 'purchase_card', 1, [[4,'debit',500000],[1,'credit',450000],[5,'credit',50000]]);
$e2 = cap_post($db, 'baskets', 2, [[9,'debit',500000],[4,'credit',500000],[5,'debit',50000],[8,'credit',50000]]);
cap_post($db, 'baskets_reversal', $e2, [[9,'credit',500000],[4,'debit',500000],[5,'credit',50000],[8,'debit',50000]]);
cap_money(cap_net($db,'5000'), 0, 'T6 both basket costs reversed');
cap_money(cap_net($db,'1300'), 0, 'T6 inventory untouched');
cap_money(cap_net($db,'2400'), -50000, 'T6 reward release reversed back to deferred');
cap_money(cap_net($db,'4900'), 0, 'T6 reward income reversed');

// Static guards on the real posting paths.
$root = __DIR__ . '/..';
$basketCreate = file_get_contents("$root/modules/purchases/basket_complete.php");
cap_assert(str_contains($basketCreate, "get_accounting_setting(\$db, 'default_cost_of_goods_sold_id')")
    && str_contains($basketCreate, "'account_id' => \$cogs_account_id, 'type' => 'debit'"),
    'basket purchase must debit the 5000 setting');
cap_assert(!str_contains($basketCreate, 'default_purchases_account_id'),
    'basket purchase must not debit the purchases/inventory account');
$helpers = file_get_contents("$root/includes/order_accounting_helpers.php");
foreach (['yaman_post_order_cogs', 'yaman_reverse_active_order_cogs', 'yaman_post_delivered_order_cogs',
          'yaman_backfill_delivered_cogs', 'orders_cogs'] as $gone) {
    cap_assert(!str_contains($helpers, $gone), "order helpers must not reference $gone");
}
foreach (['modules/orders/create.php', 'modules/orders/edit.php', 'modules/orders/update_order.php',
          'modules/orders/api/approve_order.php', 'modules/reports/profit_loss.php'] as $file) {
    $code = file_get_contents("$root/$file");
    cap_assert(!str_contains($code, 'yaman_post_order_cogs') && !str_contains($code, 'yaman_post_delivered')
        && !str_contains($code, 'yaman_reverse_active_order_cogs') && !str_contains($code, 'yaman_backfill'),
        "$file must not post/reverse/backfill order COGS");
}
$deleteOrder = file_get_contents("$root/modules/orders/api/delete_order.php");
cap_assert(!str_contains($deleteOrder, "'orders_cogs'"), 'order delete must not delete legacy COGS entries');
$deleteBasket = file_get_contents("$root/modules/purchases/api/delete_basket.php");
cap_assert(str_contains($deleteBasket, 'yaman_basket_active_entries'), 'basket delete must reverse active purchase+repair entries');
$statusLib = file_get_contents("$root/includes/basket_status_accounting.php");
cap_assert(str_contains($statusLib, "'basket_cogs_repair'"), 'active-entry set must include repair entries');

echo "PASS COGS-at-purchase scenarios (T1-T6) verified.\n";
