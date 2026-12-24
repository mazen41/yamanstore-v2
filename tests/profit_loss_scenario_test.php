<?php
/**
 * Profit & Loss verification test for Item 6:
 * Proves:
 *  - Purchase card bought for 450,000 with 50,000 supplier profit (500,000 balance) is an asset (0 profit at purchase)
 *  - Basket paid 500,000 from the card deducts COGS once (500,000) and realizes 50,000 supplier profit
 *  - Order for 550,000 records 550,000 revenue -> order profit 50,000 + card profit 50,000 = 100,000 total profit
 *  - Operating expenses are subtracted (never added)
 *  - Margin = net_profit / revenue * 100
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/ledger_reports.php';
require_once __DIR__ . '/../includes/financial_calc.php';
require_once __DIR__ . '/../includes/purchase_card_helpers.php';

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
    (1, '1000', 'الصندوق', 'asset'),
    (2, '1100', 'ذمم العملاء', 'asset'),
    (3, '1300', 'المخزون', 'asset'),
    (4, '1400', 'أصل بطاقات الشراء', 'asset'),
    (5, '2400', 'خصم بطاقات شراء مؤجل', 'liability'),
    (6, '4000', 'إيرادات المبيعات', 'revenue'),
    (7, '4900', 'خصومات ومكافآت الموردين', 'revenue'),
    (8, '5000', 'تكلفة المبيعات', 'expense'),
    (9, '5200', 'مصروفات تشغيلية', 'expense')
");

$post = function (string $date, string $module, int $sourceId, array $lines) use ($db): void {
    $db->prepare('INSERT INTO journal_entries (entry_date, transaction_number, description, source_module, source_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$date, 'TX-' . $module . '-' . $sourceId, $module, $module, $sourceId]);
    $eid = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as [$accId, $type, $amt]) {
        $stmt->execute([$eid, $accId, $type, $amt]);
    }
};

// 1. Card bought: 450,000 cash -> 500,000 card asset + 50,000 deferred discount liability
$post('2026-12-01', 'purchase_cards', 1, [
    [4, 'debit', 500000.00],
    [1, 'credit', 450000.00],
    [5, 'credit', 50000.00],
]);

$plCardOnly = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
if (abs($plCardOnly['revenue'] - 0.0) > 0.01 || abs($plCardOnly['expenses'] - 0.0) > 0.01 || abs($plCardOnly['net_profit'] - 0.0) > 0.01) {
    fwrite(STDERR, "FAIL: Card purchase should yield 0 profit before spend\n");
    exit(1);
}

// 2. Basket paid 500,000 from card: Inventory 1300 debited 500,000, Card 1400 credited 500,000,
//    Deferred discount 2400 debited 50,000, Supplier profit 4900 credited 50,000
$recognized = yamanCalculateDeferredDiscountRecognition(500000.0, 500000.0, 50000.0, 50000.0, 0.0);
if (abs($recognized - 50000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Deferred discount recognition expected 50000, got $recognized\n");
    exit(1);
}
$post('2026-12-02', 'baskets', 1, [
    [3, 'debit', 500000.00],
    [4, 'credit', 500000.00],
    [5, 'debit', 50000.00],
    [7, 'credit', 50000.00],
]);
$db->exec("INSERT INTO purchase_baskets (basket_code, basket_name, status, purchase_date, created_at, grand_total_yer, final_amount) VALUES ('B-1', 'Basket 1', 'completed', '2026-12-02', '2026-12-02 10:00:00', 500000, 500000)");

// 3. Order 550,000 + COGS 500,000 (deducted once)
$post('2026-12-03', 'orders', 1, [
    [2, 'debit', 550000.00],
    [6, 'credit', 550000.00],
]);
$post('2026-12-03', 'orders_cogs', 1, [
    [8, 'debit', 500000.00],
    [3, 'credit', 500000.00],
]);
$db->exec("INSERT INTO customer_orders (order_date, final_amount, basket_id) VALUES ('2026-12-03', 550000, 1)");

$ledgerPl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
$calcPl = getProfitReport($db, '2026-12-01', '2026-12-31');
$margin = $ledgerPl['revenue'] > 0 ? ($ledgerPl['net_profit'] / $ledgerPl['revenue']) * 100 : 0.0;

echo sprintf(
    "Scenario (Order 550,000 | Card 450,000 + 50,000 | Basket 500,000):\n" .
    "  Revenue:    %.2f\n" .
    "  Expenses:   %.2f\n" .
    "  Net Profit: %.2f\n" .
    "  Margin:     %.2f%%\n" .
    "  net_after_basket_cost (no double deduction): %.2f\n",
    $ledgerPl['revenue'],
    $ledgerPl['expenses'],
    $ledgerPl['net_profit'],
    $margin,
    $calcPl['net_after_basket_cost']
);

if (abs($ledgerPl['revenue'] - 600000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Expected revenue 600000, got {$ledgerPl['revenue']}\n");
    exit(1);
}
if (abs($ledgerPl['expenses'] - 500000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Expected expenses 500000, got {$ledgerPl['expenses']}\n");
    exit(1);
}
if (abs($ledgerPl['net_profit'] - 100000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Expected net_profit 100000, got {$ledgerPl['net_profit']}\n");
    exit(1);
}
if (abs($calcPl['net_after_basket_cost'] - 100000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Expected net_after_basket_cost 100000 (no double COGS), got {$calcPl['net_after_basket_cost']}\n");
    exit(1);
}

// Basket table reads the same posted journals: sale 550,000 / COGS 500,000 / profit 50,000.
$basketRows = getBasketProfitRows($db, '2026-12-01', '2026-12-31');
if (count($basketRows) !== 1 || abs($basketRows[0]['sale_value'] - 550000.0) > 0.01
    || abs($basketRows[0]['purchase_cost'] - 500000.0) > 0.01 || abs($basketRows[0]['profit'] - 50000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Basket row must come from posted journals, got " . json_encode($basketRows) . "\n");
    exit(1);
}

// 4. Add operating expense 10,000 -> must subtract, yielding 90,000
$post('2026-12-04', 'expenses', 1, [
    [9, 'debit', 10000.00],
    [1, 'credit', 10000.00],
]);
$afterExp = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
if (abs($afterExp['net_profit'] - 90000.0) > 0.01) {
    fwrite(STDERR, "FAIL: Expected net_profit 90000 after 10k expense, got {$afterExp['net_profit']}\n");
    exit(1);
}

echo "PASS  All Item 6 P&L and purchase card scenarios verified.\n";
