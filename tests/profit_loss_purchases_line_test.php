<?php
// Issue 3: basket cost (5000) is purchases, not an operating expense.
// Seeded with today's staging figures: revenue 633,333.33, purchases
// 500,000.00, operating expenses 0.00, net 133,333.33, and the balance
// sheet period result must read the same 133,333.33.
require_once __DIR__ . '/../includes/ledger_reports.php';

function plp_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function plp_money(float $actual, float $expected, string $label): void
{
    plp_assert(abs($actual - $expected) < 0.005, "{$label}: expected {$expected}, got {$actual}");
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_date TEXT, transaction_number TEXT, description TEXT, source_module TEXT, source_id INTEGER)');
$db->exec('CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, account_id INTEGER, type TEXT, amount REAL)');
$db->exec('CREATE TABLE accounting_period_closures (id INTEGER PRIMARY KEY AUTOINCREMENT, close_date TEXT)');
$db->exec("INSERT INTO accounts (id, code, name, type) VALUES
    (1, '1000', 'الصندوق', 'asset'),
    (2, '1100', 'ذمم العملاء', 'asset'),
    (6, '4000', 'إيرادات المبيعات', 'revenue'),
    (8, '5000', 'تكلفة المبيعات', 'expense'),
    (9, '5200', 'مصروفات تشغيلية', 'expense')");

$post = function (string $module, array $lines) use ($db): void {
    $db->prepare('INSERT INTO journal_entries (entry_date, transaction_number, description, source_module, source_id) VALUES (?, ?, ?, ?, 1)')
        ->execute(['2026-12-24', 'TX-' . $module, $module, $module]);
    $eid = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as [$accId, $type, $amt]) $stmt->execute([$eid, $accId, $type, $amt]);
};

// Order revenue 633,333.33; basket purchase cost 500,000 on 5000.
$post('orders', [[2, 'debit', 633333.33], [6, 'credit', 633333.33]]);
$post('baskets', [[8, 'debit', 500000.00], [1, 'credit', 500000.00]]);

$pl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
plp_money($pl['revenue'], 633333.33, 'revenue');
plp_money($pl['purchases'], 500000.00, 'purchases (5000)');
plp_money($pl['operating_expenses'], 0.00, 'operating expenses');
plp_money($pl['net_profit'], 133333.33, 'net = revenue - purchases - opex');
plp_money(yaman_ledger_retained_earnings($db, '2026-12-31'), 133333.33, 'BS period result = P&L net');
$bs = yaman_ledger_balance_sheet($db, '2026-12-31');
$periodLine = null;
foreach ($bs['equity'] as $row) if (str_contains($row['name'], 'نتيجة الفترة')) $periodLine = $row['value'];
plp_assert($periodLine !== null, 'Balance sheet must carry the period result line.');
plp_money((float)$periodLine, $pl['net_profit'], 'BS period line = P&L net');

// A real operating expense lands in opex only; purchases unchanged.
$post('expenses', [[9, 'debit', 10000.00], [1, 'credit', 10000.00]]);
$pl2 = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
plp_money($pl2['purchases'], 500000.00, 'purchases unchanged by opex');
plp_money($pl2['operating_expenses'], 10000.00, 'operating expenses after 10k expense');
plp_money($pl2['net_profit'], 123333.33, 'net after opex');

// Page wiring: exact label under revenue, opex card, 5000 excluded from
// the expenses-by-category detail, recognised-at-purchase note kept,
// account 5000 not renamed anywhere in the change.
$page = file_get_contents(__DIR__ . '/../modules/reports/profit_loss.php');
plp_assert(str_contains($page, 'المشتريات (تكلفة سلال الشراء)'), 'Purchases line must carry the exact label.');
plp_assert(strpos($page, 'إجمالي الإيرادات المسجلة محاسبياً') < strpos($page, 'المشتريات (تكلفة سلال الشراء)'),
    'Purchases line must sit directly after the revenue block.');
plp_assert(strpos($page, 'المشتريات (تكلفة سلال الشراء)') < strpos($page, 'المصروفات التشغيلية'),
    'Operating expenses block must follow purchases.');
plp_assert(str_contains($page, "a.code <> '5000'"), 'Expenses-by-category must exclude 5000.');
plp_assert(str_contains($page, 'تكلفة البضاعة المباعة (5000) تُثبت في دفتر اليومية عند شراء سلة الشراء'),
    'Recognised-at-purchase note must stay.');
plp_assert(!str_contains($page, 'إجمالي المصروفات المسجلة محاسبياً'), 'Old expenses headline must be gone.');

echo "P&L purchases-line checks passed: revenue 633,333.33, purchases 500,000.00, opex 0.00, net 133,333.33 = BS period result.\n";
