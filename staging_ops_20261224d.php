<?php
// One-off staging ops for 2026-12-24 reports/accounts round. Token-guarded,
// staging host only. Stubbed 410 after use. Actions: before|backup|apply|after
if (strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]) !== 'staging.yamanstore.org') { http_response_code(404); exit; }
if (!hash_equals('221db4741bdcc563cc6256e9903ea645', (string)($_GET['t'] ?? ''))) { http_response_code(404); exit; }
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/ledger_reports.php';
require_once __DIR__ . '/includes/account_helpers.php';
$action = (string)($_GET['action'] ?? 'before');
$out = ['action' => $action];

function figures(PDO $db): array {
    $today = '2026-12-24';
    $tbDebit = 0.0; $tbCredit = 0.0;
    foreach (yaman_ledger_account_balances($db, $today) as $row) {
        $debitNormal = in_array($row['type'], ['asset','expense','contra_revenue'], true);
        $bal = $debitNormal ? $row['debit'] - $row['credit'] : $row['credit'] - $row['debit'];
        if ($bal > 0.005) { if ($debitNormal) $tbDebit += $bal; else $tbCredit += $bal; }
        elseif ($bal < -0.005) { if ($debitNormal) $tbCredit += abs($bal); else $tbDebit += abs($bal); }
    }
    $pl = yaman_ledger_profit_loss($db, '1900-01-01', $today);
    $bs = yaman_ledger_balance_sheet($db, $today);
    $journal = $db->query("SELECT COUNT(*) entries, COALESCE(SUM(id),0) id_sum FROM journal_entries")->fetch(PDO::FETCH_ASSOC);
    $lines = $db->query("SELECT COUNT(*) line_count, COALESCE(SUM(amount),0) amount_sum FROM journal_entry_items")->fetch(PDO::FETCH_ASSOC);
    $hash = $db->query("SELECT MD5(GROUP_CONCAT(CONCAT(id,':',entry_id,':',account_id,':',type,':',amount) ORDER BY id SEPARATOR '|')) h FROM journal_entry_items")->fetchColumn();
    $entryHash = $db->query("SELECT MD5(GROUP_CONCAT(CONCAT(id,':',entry_date,':',COALESCE(source_module,''),':',COALESCE(source_id,'')) ORDER BY id SEPARATOR '|')) h FROM journal_entries")->fetchColumn();
    return [
        'tb_debit' => round($tbDebit,2), 'tb_credit' => round($tbCredit,2),
        'pl' => ['revenue'=>round($pl['revenue'],2),'purchases'=>round($pl['purchases'],2),
                 'operating_expenses'=>round($pl['operating_expenses'],2),'net'=>round($pl['net_profit'],2)],
        'bs_period_result' => round((float)end($bs['equity'])['value'],2),
        'bs_difference' => round($bs['difference'],2),
        'journal_entries' => (int)$journal['entries'], 'journal_lines' => (int)$lines['line_count'],
        'journal_lines_hash' => $hash, 'journal_entries_hash' => $entryHash,
    ];
}

try {
    if ($action === 'backup') {
        require_once __DIR__ . '/includes/backup_tools.php';
        putenv('YAMAN_PRIVATE_BACKUP_DIR=/home/yamanstg/backups');
        $path = yaman_create_database_backup('yaman-staging-20261224-reports');
        $out['backup_path'] = $path;
        $out['backup_size'] = filesize($path);
        $out['tables'] = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
        $out['mode'] = substr(sprintf('%o', fileperms($path)), -4);
    } elseif ($action === 'apply') {
        // Data fixes only: currency tags + activate client's three accounts.
        // Requires the backup file from action=backup to exist.
        $backups = glob('/home/yamanstg/backups/yaman-staging-20261224-reports*') ?: [];
        if (!$backups) throw new RuntimeException('backup missing');
        $out['backup_found'] = basename(end($backups));
        $db->beginTransaction();
        $out['before_accounts'] = $db->query("SELECT id,code,name,type,currency,is_active FROM accounts ORDER BY code,id")->fetchAll(PDO::FETCH_ASSOC);
        // 2400 amounts are YER (deferred card rewards in YER base).
        $u1 = $db->prepare("UPDATE accounts SET currency='YER' WHERE code='2400' AND UPPER(COALESCE(currency,'')) <> 'YER'");
        $u1->execute(); $out['fixed_2400'] = $u1->rowCount();
        // Any other chart account tagged non-YER whose journal lines exist:
        // journal is YER base, so tag must be YER. Report them first in before.
        $others = $db->query("SELECT a.id,a.code,a.name,a.currency FROM accounts a WHERE UPPER(COALESCE(a.currency,'')) NOT IN ('','YER')
            AND EXISTS (SELECT 1 FROM journal_entry_items jei WHERE jei.account_id=a.id)")->fetchAll(PDO::FETCH_ASSOC);
        $out['other_non_yer_with_journal'] = $others;
        foreach ($others as $o) {
            $db->prepare("UPDATE accounts SET currency='YER' WHERE id=?")->execute([(int)$o['id']]);
        }
        // Bank mirror tags: bank linked to a YER chart account, tagged SAR,
        // with zero balance -> align to YER (no amount reinterpretation).
        try {
            $bankCols = $db->query("SHOW COLUMNS FROM bank_accounts")->fetchAll(PDO::FETCH_COLUMN);
            $linkCol = in_array('account_id', $bankCols, true) ? 'account_id' : (in_array('chart_account_id', $bankCols, true) ? 'chart_account_id' : null);
            $out['bank_link_column'] = $linkCol;
            if ($linkCol) {
                $banks = $db->query("SELECT b.id,b.bank_name,b.account_name,b.currency,b.current_balance,b.`$linkCol` chart_id,a.code chart_code,a.currency chart_currency
                    FROM bank_accounts b LEFT JOIN accounts a ON a.id=b.`$linkCol`")->fetchAll(PDO::FETCH_ASSOC);
                $out['banks_before'] = $banks;
                foreach ($banks as $b) {
                    if (strtoupper((string)$b['currency']) !== 'YER'
                        && strtoupper((string)($b['chart_currency'] ?? '')) === 'YER'
                        && abs((float)$b['current_balance']) < 0.005) {
                        $db->prepare("UPDATE bank_accounts SET currency='YER' WHERE id=?")->execute([(int)$b['id']]);
                        $out['fixed_banks'][] = $b['id'];
                    }
                }
            }
        } catch (Throwable $e) { $out['bank_error'] = $e->getMessage(); }
        // Activate client's three accounts by exact code+name.
        $targets = [['1','ديون'],['101','ابي ديون'],['1000004','ااااااااااااااا']];
        $out['activated'] = [];
        foreach ($targets as [$code,$name]) {
            $sel = $db->prepare("SELECT id,code,name,is_active FROM accounts WHERE code=? AND name=?");
            $sel->execute([$code,$name]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$row) { $out['activated'][] = ['code'=>$code,'found'=>false]; continue; }
            $upd = $db->prepare("UPDATE accounts SET is_active=1 WHERE id=? AND is_active=0");
            $upd->execute([(int)$row['id']]);
            $out['activated'][] = ['code'=>$code,'name'=>$name,'id'=>(int)$row['id'],'was_active'=>(int)$row['is_active'],'changed'=>$upd->rowCount()];
        }
        $db->commit();
        $out['after_accounts'] = $db->query("SELECT id,code,name,type,currency,is_active FROM accounts ORDER BY code,id")->fetchAll(PDO::FETCH_ASSOC);
    }
    // Common read-only report for before/after/apply
    $out['figures'] = figures($db);
    $out['accounts'] = $db->query("SELECT a.id,a.code,a.name,a.type,a.currency,a.is_active,
        COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0) debit,
        COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0) credit
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id
        GROUP BY a.id,a.code,a.name,a.type,a.currency,a.is_active ORDER BY a.code,a.id")->fetchAll(PDO::FETCH_ASSOC);
    try {
        $out['bank_accounts'] = $db->query("SELECT * FROM bank_accounts")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $out['bank_accounts_error'] = $e->getMessage(); }
    $out['accounts_currency_default'] = $db->query("SHOW COLUMNS FROM accounts LIKE 'currency'")->fetch(PDO::FETCH_ASSOC);
    $out['cash_lines'] = $db->query("SELECT je.id entry_id, je.entry_date, je.description, je.source_module, jei.type, jei.amount
        FROM journal_entries je JOIN journal_entry_items jei ON jei.entry_id=je.id
        JOIN accounts a ON a.id=jei.account_id WHERE a.code='1000'
        ORDER BY je.entry_date, je.id, jei.id")->fetchAll(PDO::FETCH_ASSOC);
    // Selector membership (same logic as getAccountsForSelect)
    $selectable = array_map(static fn($r) => $r['code'], getAccountsForSelect($db));
    $out['selector_codes'] = $selectable;
    $out['client_codes_in_selector'] = array_values(array_intersect(['1','101','1000004'], $selectable));
    // Cash flow via new lib if deployed
    if (is_file(__DIR__ . '/includes/reporting_movements.php')) {
        require_once __DIR__ . '/includes/reporting_movements.php';
        $out['cash_flow_today'] = yaman_cash_flow($db, '2026-12-24', '2026-12-24');
        $out['cash_flow_all'] = yaman_cash_flow($db, '1900-01-01', '2026-12-24');
        $cashId = (int)$db->query("SELECT id FROM accounts WHERE code='1000' LIMIT 1")->fetchColumn();
        $out['cash_ledger'] = yaman_cash_ledger_rows($db, $cashId, null, null);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
