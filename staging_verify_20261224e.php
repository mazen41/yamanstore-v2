<?php
// One-off read-only verification: cash-flow financing presentation + account
// currency/1205 confirmations. Token-guarded, staging host only, writes
// nothing. Stubbed after use.
if (($_SERVER['HTTP_HOST'] ?? '') !== 'staging.yamanstore.org') { http_response_code(404); exit; }
if (!hash_equals('81745ec1bd481a127df500be91817083', (string)($_GET['t'] ?? ''))) { http_response_code(404); exit; }
header('Content-Type: application/json; charset=utf-8');
set_exception_handler(static function ($e) { http_response_code(200); echo json_encode(['error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]); });
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/account_helpers.php';
require_once __DIR__ . '/includes/reporting_movements.php';
require_once __DIR__ . '/includes/ledger_reports.php';
$out = [];

// New cash-flow presentation for the day in question.
$out['cash_flow_2026-12-24'] = yaman_cash_flow($db, '2026-12-24', '2026-12-24');
// Capital before range: next day opening must carry the balance in.
$next = yaman_cash_flow($db, '2026-12-25', '2026-12-25');
$out['cash_flow_2026-12-25_opening_closing'] = [$next['opening_balance'], $next['closing_balance'], $next['total_financing']];

// Every entry touching cash/bank accounts: source + counterpart code/type.
$ids = array_map(static fn($a) => (int)$a['id'], yaman_cash_account_ids($db));
$in = implode(',', $ids);
$out['cash_entries'] = $db->query(
    "SELECT je.id, je.entry_date, je.source_module,
        SUM(CASE WHEN jei.account_id IN ({$in}) THEN CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END ELSE 0 END) cash_delta,
        GROUP_CONCAT(DISTINCT CASE WHEN jei.account_id IN ({$in}) THEN NULL ELSE CONCAT(a.code,'/',a.type) END) counters
     FROM journal_entries je JOIN journal_entry_items jei ON jei.entry_id=je.id
     JOIN accounts a ON a.id=jei.account_id
     GROUP BY je.id, je.entry_date, je.source_module HAVING ABS(cash_delta) > 0.005
     ORDER BY je.entry_date, je.id")->fetchAll(PDO::FETCH_ASSOC);

// Books unchanged proof.
$out['journal'] = [
    'entries' => (int)$db->query("SELECT COUNT(*) FROM journal_entries")->fetchColumn(),
    'lines' => (int)$db->query("SELECT COUNT(*) FROM journal_entry_items")->fetchColumn(),
    'entries_md5' => $db->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',id,entry_date,COALESCE(source_module,''),COALESCE(description,'')) ORDER BY id SEPARATOR ';')) FROM journal_entries")->fetchColumn(),
    'lines_md5' => $db->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',id,entry_id,account_id,type,amount) ORDER BY id SEPARATOR ';')) FROM journal_entry_items")->fetchColumn(),
];
$tb = $db->query("SELECT SUM(CASE WHEN type='debit' THEN amount ELSE 0 END) d, SUM(CASE WHEN type='credit' THEN amount ELSE 0 END) c FROM journal_entry_items")->fetch(PDO::FETCH_ASSOC);
$out['trial_balance_gross'] = [round((float)$tb['d'], 2), round((float)$tb['c'], 2)];
$pl = yaman_ledger_profit_loss($db, '2026-12-01', '2026-12-31');
$out['pl_dec'] = ['revenue' => round($pl['revenue'], 2), 'purchases' => round($pl['purchases'], 2),
    'operating_expenses' => round($pl['operating_expenses'], 2), 'net' => round($pl['net_profit'], 2)];
$bs = yaman_ledger_balance_sheet($db, '2026-12-31');
$out['bs'] = ['period_result' => round(yaman_ledger_retained_earnings($db, '2026-12-31'), 2),
    'difference' => round($bs['difference'], 2)];

// Account 1205 current state + journal footprint.
$acc = $db->query("SELECT id, code, name, type, currency, is_active FROM accounts WHERE code='1205'")->fetch(PDO::FETCH_ASSOC);
if ($acc) {
    $stmt = $db->prepare("SELECT COUNT(*) line_count, COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE -amount END),0) net FROM journal_entry_items WHERE account_id=?");
    $stmt->execute([(int)$acc['id']]);
    $acc['journal'] = $stmt->fetch(PDO::FETCH_ASSOC);
}
$out['account_1205'] = $acc;
$out['account_2400'] = $db->query("SELECT id, code, name, type, currency, is_active FROM accounts WHERE code='2400'")->fetch(PDO::FETCH_ASSOC);

// Currency distribution + column default.
$out['currency_distribution'] = $db->query(
    "SELECT COALESCE(NULLIF(currency,''),'(empty)') cur, COUNT(*) n FROM accounts GROUP BY cur ORDER BY cur")->fetchAll(PDO::FETCH_ASSOC);
$out['accounts_total'] = (int)$db->query("SELECT COUNT(*) FROM accounts")->fetchColumn();
$out['currency_column_default'] = $db->query(
    "SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='accounts' AND COLUMN_NAME='currency'")->fetchColumn();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
