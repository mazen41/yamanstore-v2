<?php
/** Basket status-cancel accounting: cancel reverses purchase+repair+reward,
 *  un-cancel re-posts, repeats are no-ops. Seeded sqlite scenarios. */
declare(strict_types=1);

function get_accounting_setting(PDO $db, string $key) { return $key === 'default_cash_account_id' ? 1 : null; }
function getChartAccountBalance(PDO $db, int $id, string $type): float {
    $s = $db->prepare("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE -amount END),0) FROM journal_entry_items WHERE account_id=?");
    $s->execute([$id]); return round((float)$s->fetchColumn(), 2);
}
function resolveBankChartAccountId(PDO $db, int $bankId): int { return 10; }
require_once __DIR__ . '/../includes/basket_status_accounting.php';

function bsc_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
function bsc_money(float $a, float $e, string $m): void { if (abs($a-$e) > 0.01) throw new RuntimeException("$m expected $e got $a"); }
function bsc_db(): PDO {
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, type TEXT)');
    $db->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_date TEXT, description TEXT, source_module TEXT, source_id INTEGER)');
    $db->exec('CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)');
    $db->exec('CREATE TABLE purchase_baskets (id INTEGER PRIMARY KEY, basket_code TEXT, status TEXT, final_amount REAL, final_price_override REAL, payment_source_type TEXT, payment_source_id INTEGER, updated_at TEXT, purchase_group_id INTEGER)');
    $db->exec('CREATE TABLE purchase_cards (id INTEGER PRIMARY KEY, balance REAL, purchase_amount REAL, deferred_discount_initial REAL, deferred_discount_remaining REAL, closed_at TEXT)');
    $db->exec('CREATE TABLE purchase_card_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, purchase_card_id INTEGER, transaction_type TEXT, amount REAL, balance_before REAL, balance_after REAL, reference_type TEXT, reference_id INTEGER, description TEXT, created_by INTEGER)');
    $db->exec('CREATE TABLE bank_accounts (id INTEGER PRIMARY KEY, bank_name TEXT, currency TEXT, current_balance REAL, is_active INTEGER DEFAULT 1)');
    $db->exec('CREATE TABLE bank_account_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER, transaction_type TEXT, amount REAL, balance_before REAL, balance_after REAL, description TEXT, created_by INTEGER)');
    $db->exec('CREATE TABLE customer_orders (id INTEGER PRIMARY KEY, order_number TEXT, status TEXT, basket_id INTEGER, purchase_group_id INTEGER)');
    $db->exec('CREATE TABLE basket_items (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_id INTEGER, order_id INTEGER)');
    $db->exec('CREATE TABLE cash_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, amount REAL, type TEXT, description TEXT, created_by INTEGER)');
    $db->exec("INSERT INTO accounts VALUES (1,'1000','asset'),(3,'1300','asset'),(4,'1400','asset'),(5,'2400','liability'),(8,'4900','revenue'),(9,'5000','expense'),(10,'1010','asset')");
    return $db;
}
function bsc_post(PDO $db, string $module, int $source, array $lines): int {
    $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id) VALUES (date(),?,?,?)')->execute([$module,$module,$source]);
    $id=(int)$db->lastInsertId();
    $s=$db->prepare('INSERT INTO journal_entry_items (entry_id,account_id,type,amount) VALUES (?,?,?,?)');
    foreach($lines as [$a,$t,$amt]) $s->execute([$id,$a,$t,$amt]);
    return $id;
}
function bsc_net(PDO $db, string $code): float {
    $s=$db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) FROM journal_entry_items jei JOIN accounts a ON a.id=jei.account_id WHERE a.code=?");
    $s->execute([$code]); return round((float)$s->fetchColumn(),2);
}
function bsc_entries(PDO $db): int { return (int)$db->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn(); }

// Card basket 500,000 + reward 50,000: cancel, cancel again, un-cancel, un-cancel again.
$db = bsc_db();
$db->exec("INSERT INTO purchase_baskets VALUES (1,'B1','ordered',500000,NULL,'purchase_card',7,NULL,NULL)");
$db->exec("INSERT INTO purchase_cards VALUES (7,500000,500000,50000,0,NULL)"); // after purchase: balance spent from 1,000,000
bsc_post($db,'baskets',1,[[9,'debit',500000],[4,'credit',500000],[5,'debit',50000],[8,'credit',50000]]);
$r=yaman_basket_set_status($db,1,'cancelled',1);
bsc_assert($r['action']==='cancelled' && count($r['posted_entry_ids'])===1,'cancel posts one reversal');
bsc_money(bsc_net($db,'5000'),0,'cancel 5000 net'); bsc_money(bsc_net($db,'1400'),0,'cancel 1400 net');
bsc_money(bsc_net($db,'2400'),0,'cancel 2400 net'); bsc_money(bsc_net($db,'4900'),0,'cancel 4900 net');
$card=$db->query('SELECT * FROM purchase_cards WHERE id=7')->fetch(PDO::FETCH_ASSOC);
bsc_money((float)$card['balance'],1000000,'card balance restored'); bsc_money((float)$card['purchase_amount'],0,'card purchase_amount restored');
bsc_money((float)$card['deferred_discount_remaining'],50000,'deferred restored');
$n=bsc_entries($db);
$r=yaman_basket_set_status($db,1,'cancelled',1);
bsc_assert($r['action']==='none' && bsc_entries($db)===$n,'cancel again is no-op');
$r=yaman_basket_set_status($db,1,'rejected',1);
bsc_assert($r['action']==='none' && bsc_entries($db)===$n,'void->void is no-op');
$r=yaman_basket_set_status($db,1,'ordered',1);
bsc_assert($r['action']==='uncancelled','un-cancel reposts');
bsc_money(bsc_net($db,'5000'),500000,'uncancel 5000'); bsc_money(bsc_net($db,'1400'),-500000,'uncancel 1400');
bsc_money(bsc_net($db,'2400'),50000,'uncancel 2400'); bsc_money(bsc_net($db,'4900'),-50000,'uncancel 4900');
$card=$db->query('SELECT * FROM purchase_cards WHERE id=7')->fetch(PDO::FETCH_ASSOC);
bsc_money((float)$card['balance'],500000,'card re-deducted'); bsc_money((float)$card['deferred_discount_remaining'],0,'deferred re-recognised');
$n=bsc_entries($db);
$r=yaman_basket_set_status($db,1,'ordered',1);
bsc_assert($r['action']==='none' && bsc_entries($db)===$n,'un-cancel again is no-op');
// Second cancel reverses only the repost generation.
yaman_basket_set_status($db,1,'cancelled',1);
bsc_money(bsc_net($db,'5000'),0,'second cancel 5000 net');
yaman_basket_set_status($db,1,'ordered',1);
bsc_money(bsc_net($db,'5000'),500000,'second uncancel 5000 once');

// Repaired legacy basket: purchase Dr1300 + repair Dr5000/Cr1300.
$db = bsc_db();
$db->exec("INSERT INTO purchase_baskets VALUES (2,'B2','ordered',600000,NULL,NULL,NULL,NULL,NULL)");
bsc_post($db,'baskets',2,[[3,'debit',600000],[10,'credit',600000]]);
bsc_post($db,'basket_cogs_repair',2,[[9,'debit',600000],[3,'credit',600000]]);
$r=yaman_basket_set_status($db,2,'cancelled',1);
bsc_assert(count($r['posted_entry_ids'])===2,'repaired cancel reverses both entries');
bsc_money(bsc_net($db,'5000'),0,'repaired cancel 5000'); bsc_money(bsc_net($db,'1300'),0,'repaired cancel 1300');
yaman_basket_set_status($db,2,'ordered',1);
bsc_money(bsc_net($db,'5000'),600000,'repaired uncancel 5000'); bsc_money(bsc_net($db,'1300'),0,'repaired uncancel 1300 net');

// Cash basket: cancel restores mirror, un-cancel re-deducts.
$db = bsc_db();
$db->exec("INSERT INTO purchase_baskets VALUES (3,'B3','ordered',500000,NULL,'cash_box',1,NULL,NULL)");
$db->exec("INSERT INTO bank_accounts VALUES (1,'الصندوق','YER',0,1)");
bsc_post($db,'opening_balance',0,[[1,'debit',500000]]);
bsc_post($db,'baskets',3,[[9,'debit',500000],[1,'credit',500000]]);
yaman_basket_set_status($db,3,'cancelled',1);
bsc_money((float)$db->query('SELECT current_balance FROM bank_accounts WHERE id=1')->fetchColumn(),500000,'cash mirror restored');
yaman_basket_set_status($db,3,'ordered',1);
bsc_money((float)$db->query('SELECT current_balance FROM bank_accounts WHERE id=1')->fetchColumn(),0,'cash mirror re-deducted');
bsc_money(bsc_net($db,'1000'),0,'cash 1000 back to opening minus purchase');


// Linked live customer orders block cancel/delete; cancelled ones do not.
$db = bsc_db();
$db->exec("INSERT INTO purchase_baskets VALUES (4,'B4','ordered',500000,NULL,NULL,NULL,NULL,NULL)");
bsc_post($db,'baskets',4,[[9,'debit',500000],[10,'credit',500000]]);
$db->exec("INSERT INTO customer_orders VALUES (41,'ORD-41','delivered',4,NULL),(42,'ORD-42','new',NULL,NULL),(43,'ORD-43','cancelled',4,NULL),(44,'ORD-44','ملغي',NULL,NULL)");
$db->exec("INSERT INTO basket_items (basket_id,order_id) VALUES (4,42),(4,44)");
$n=bsc_entries($db);
try { yaman_basket_set_status($db,4,'cancelled',1); bsc_assert(false,'cancel with live linked orders must refuse'); }
catch (DomainException $e) {
    bsc_assert(str_contains($e->getMessage(),'ORD-41') && str_contains($e->getMessage(),'ORD-42'),'refusal names live linked orders');
    bsc_assert(!str_contains($e->getMessage(),'ORD-43') && !str_contains($e->getMessage(),'ORD-44'),'refusal omits cancelled orders');
}
bsc_assert($db->query('SELECT status FROM purchase_baskets WHERE id=4')->fetchColumn()==='ordered','refused cancel leaves status');
bsc_assert(bsc_entries($db)===$n,'refused cancel posts no journal');
bsc_money(bsc_net($db,'5000'),500000,'refused cancel keeps cost');
try { yaman_basket_assert_no_live_linked_orders($db,4,'حذف'); bsc_assert(false,'delete guard must refuse'); }
catch (DomainException $e) { bsc_assert(str_contains($e->getMessage(),'حذف') && str_contains($e->getMessage(),'ORD-41'),'delete refusal names orders'); }
try { yaman_basket_set_status($db,4,'rejected',1); bsc_assert(false,'rejected with live linked orders must refuse'); }
catch (DomainException $e) { bsc_assert(true,'rejected refused'); }
// Once every linked order is cancelled, cancel is allowed.
$db->exec("UPDATE customer_orders SET status='cancelled' WHERE id IN (41,42)");
yaman_basket_assert_no_live_linked_orders($db,4,'حذف');
$r=yaman_basket_set_status($db,4,'cancelled',1);
bsc_assert($r['action']==='cancelled','cancel allowed when all linked cancelled');
bsc_money(bsc_net($db,'5000'),0,'allowed cancel reverses cost');
// Un-cancel unaffected by linked orders.
$db->exec("UPDATE customer_orders SET status='delivered' WHERE id=41");
$r=yaman_basket_set_status($db,4,'ordered',1);
bsc_assert($r['action']==='uncancelled','un-cancel unaffected by linked orders');

// Empty statuses table must not render an empty dropdown.
$db2 = bsc_db();
$fallback = yaman_basket_statuses($db2);
bsc_assert(count($fallback) >= 8, 'fallback statuses returned when table missing/empty');
bsc_assert(in_array('cancelled', array_column($fallback,'status_key'), true), 'fallback includes cancelled');
bsc_assert(yaman_basket_status_known($db2, 'cancelled'), 'default status key accepted');
bsc_assert(!yaman_basket_status_known($db2, 'nope_nope'), 'unknown status key refused');
$db2->exec('CREATE TABLE purchase_basket_statuses (id INTEGER PRIMARY KEY, status_key TEXT, status_name_ar TEXT, is_default INTEGER)');
bsc_assert(count(yaman_basket_statuses($db2)) >= 8, 'fallback when table exists but empty');
$db2->exec("INSERT INTO purchase_basket_statuses VALUES (1,'ordered','تم الطلب',1)");
$keys = array_column(yaman_basket_statuses($db2),'status_key');
bsc_assert(in_array('cancelled',$keys,true) && in_array('rejected',$keys,true), 'void statuses always present');

// Group-only linkage (staging ORD-1 / basket 2 shape): basket_id NULL,
// no basket_items row, shared purchase_group_id. Must still block.
$db = bsc_db();
$db->exec("INSERT INTO purchase_baskets (id,basket_code,status,final_amount,purchase_group_id) VALUES (2,'B2','ordered',500000,1)");
bsc_post($db,'baskets',2,[[9,'debit',500000],[10,'credit',500000]]);
$db->exec("INSERT INTO customer_orders (id,order_number,status,basket_id,purchase_group_id) VALUES (1,'1','new',NULL,1)");
$n=bsc_entries($db);
try { yaman_basket_set_status($db,2,'cancelled',1); bsc_assert(false,'group-linked cancel must refuse'); }
catch (DomainException $e) { bsc_assert(str_contains($e->getMessage(),'1 (#1)'),'group refusal names ORD-1'); }
bsc_assert($db->query('SELECT status FROM purchase_baskets WHERE id=2')->fetchColumn()==='ordered','group refusal leaves status');
bsc_assert(bsc_entries($db)===$n,'group refusal posts no journal');
try { yaman_basket_assert_no_live_linked_orders($db,2,'حذف'); bsc_assert(false,'group delete guard must refuse'); }
catch (DomainException $e) { bsc_assert(true,'group delete refused'); }
$db->exec("UPDATE customer_orders SET status='cancelled' WHERE id=1");
$r=yaman_basket_set_status($db,2,'cancelled',1);
bsc_assert($r['action']==='cancelled','group cancel allowed once order cancelled');

echo "basket status-cancel checks passed.\n";
