<?php
// Seeded proof: cash ledger lists every 1000 line, cash flow ties, running balances.
require_once __DIR__ . '/../includes/account_helpers.php';
require_once __DIR__ . '/../includes/reporting_movements.php';
function rm_assert($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); } echo "ok: $msg\n"; }

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, currency TEXT, is_active INTEGER)");
$db->exec("CREATE TABLE journal_entries (id INTEGER PRIMARY KEY, entry_date TEXT, description TEXT, source_module TEXT, source_id INTEGER)");
$db->exec("CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)");
$db->exec("INSERT INTO accounts VALUES (1,'1000','الصندوق','asset','YER',1),(2,'1205','بنك العمقي','asset','YER',1),
 (3,'3000','رأس المال','equity','YER',1),(4,'1400','بطاقات','asset','YER',1),(5,'1100','العملاء','asset','YER',1),
 (6,'5000','تكلفة','expense','YER',1),(7,'5100','مصروفات','expense','YER',1)");
// 8 cash movements mirroring staging: +500k opening, -500k card, -999.60 basket,
// +999.60 reversal, +20k customer, -10k expense, +? deposit, -? withdraw -> 10,000
$entries = [
 [1,'2026-12-01','opening_balance',[[1,'debit',500000],[3,'credit',500000]]],
 [2,'2026-12-02','purchase_card',[[4,'debit',500000],[1,'credit',500000]]],
 [3,'2026-12-03','baskets',[[6,'debit',999.60],[1,'credit',999.60]]],
 [4,'2026-12-03','baskets_reversal',[[1,'debit',999.60],[6,'credit',999.60]]],
 [5,'2026-12-04','payment',[[1,'debit',20000],[5,'credit',20000]]],
 [6,'2026-12-05','expense',[[7,'debit',10000],[1,'credit',10000]]],
 [7,'2026-12-06','cash_deposit',[[1,'debit',5000],[3,'credit',5000]]],
 [8,'2026-12-07','cash_withdraw',[[3,'debit',5000],[1,'credit',5000]]],
 [9,'2026-12-08','universal_transfer',[[2,'debit',3000],[1,'credit',3000]]], // internal cash->bank
];
foreach ($entries as [$id,$date,$src,$lines]) {
    $db->prepare("INSERT INTO journal_entries VALUES (?,?,?, ?,NULL)")->execute([$id,$date,"e$id",$src]);
    foreach ($lines as [$acc,$type,$amt]) $db->prepare("INSERT INTO journal_entry_items (entry_id,account_id,type,amount) VALUES (?,?,?,?)")->execute([$id,$acc,$type,$amt]);
}
$ledger = yaman_cash_ledger_rows($db, 1, null, null);
rm_assert($ledger['row_count'] === 9, 'cash ledger lists every 1000 line (9)');
rm_assert(abs($ledger['closing_balance'] - 7000) < 0.005, 'cash closing 7,000 after internal transfer');
$expected = [500000,0,-999.60,0,20000,10000,15000,10000,7000];
foreach ($ledger['rows'] as $i => $row) rm_assert(abs($row['balance_after'] - $expected[$i]) < 0.005, "running balance row $i = {$expected[$i]}");
$filtered = yaman_cash_ledger_rows($db, 1, '2026-12-04', '2026-12-05');
rm_assert(abs($filtered['opening_balance']) < 0.005 && $filtered['row_count'] === 2 && abs($filtered['closing_balance']-10000)<0.005, 'date filter opening/rows/closing');

$flow = yaman_cash_flow($db, '1900-01-01', '2026-12-31');
rm_assert(abs($flow['closing_balance'] - 10000) < 0.005, 'cash flow closing = cash+bank 10,000');
rm_assert(abs($flow['opening_balance']) < 0.005, 'cash flow opening 0 all-time');
rm_assert(abs($flow['opening_balance'] + $flow['total_in'] - $flow['total_out'] + $flow['total_financing'] - $flow['closing_balance']) < 0.005, 'opening+in-out+financing=closing');
rm_assert(abs($flow['in']['customer_payments'] - 20000) < 0.005, 'customer payments 20,000');
rm_assert(abs($flow['out']['card_purchases'] - 500000) < 0.005, 'card purchases 500,000');
rm_assert(abs($flow['out']['expenses'] - 10000) < 0.005, 'expenses 10,000');
// Capital is financing, not operating in: 500k opening + 5k owner deposit in,
// 5k owner withdraw out; operating in is customer money only.
rm_assert(abs($flow['financing']['capital_in'] - 505000) < 0.005, 'financing capital in 505,000');
rm_assert(abs($flow['financing']['capital_out'] - 5000) < 0.005, 'financing capital out 5,000');
rm_assert(abs($flow['total_financing'] - 500000) < 0.005, 'net financing 500,000');
rm_assert(abs($flow['total_in'] - 20000) < 0.005 && abs($flow['in']['deposits']) < 0.005, 'operating in excludes capital/deposit-against-capital');
// Capital entry inside the range: own financing line, opening stays 0.
$capDay = yaman_cash_flow($db, '2026-12-01', '2026-12-01');
rm_assert(abs($capDay['opening_balance']) < 0.005 && abs($capDay['total_in']) < 0.005 && abs($capDay['total_out']) < 0.005
    && abs($capDay['total_financing'] - 500000) < 0.005 && abs($capDay['closing_balance'] - 500000) < 0.005,
    'capital-in-range: opening 0, financing 500,000, closing 500,000');
// Capital before the range: carried in opening, not listed again.
$after = yaman_cash_flow($db, '2026-12-02', '2026-12-07');
rm_assert(abs($after['opening_balance'] - 500000) < 0.005, 'capital-before-range opening carried in 500,000');
rm_assert(abs($after['financing']['capital_in'] - 5000) < 0.005 && abs($after['total_financing']) < 0.005,
    'capital-before-range not double counted (only owner deposit/withdraw)');
rm_assert(abs($after['opening_balance'] + $after['total_in'] - $after['total_out'] + $after['total_financing'] - $after['closing_balance']) < 0.005
    && abs($after['closing_balance'] - 10000) < 0.005, 'after-range reconciles to closing 10,000');
$today = yaman_cash_flow($db, '2026-12-08', '2026-12-08');
rm_assert(abs($today['opening_balance'] - 10000) < 0.005 && abs($today['closing_balance'] - 10000) < 0.005
    && abs($today['total_in']) < 0.005 && abs($today['total_out']) < 0.005, 'internal transfer day nets zero');

$rows = yaman_running_balances([
 ['account_key'=>'bank:1','date'=>'2026-12-02','seq'=>2,'signed_amount'=>-30],
 ['account_key'=>'bank:1','date'=>'2026-12-01','seq'=>1,'signed_amount'=>100],
 ['account_key'=>'cash','date'=>'2026-12-01','seq'=>3,'signed_amount'=>50],
]);
foreach ($rows as $r) rm_assert(abs($r['balance_before'] + $r['signed_amount'] - $r['balance_after']) < 0.005, 'before+amount=after');
rm_assert(abs($rows[0]['balance_before'] - 100) < 0.005 && abs($rows[0]['balance_after'] - 70) < 0.005, 'per-account date order');
echo "ALL PASS\n";
