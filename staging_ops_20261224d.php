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
        // mysqldump on this host needs --no-tablespaces (no PROCESS privilege).
        $dir = '/home/yamanstg/backups';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $path = $dir . '/yaman-staging-20261224-reports_' . date('Ymd_His') . '.sql.gz';
        $env = getenv(); $env['MYSQL_PWD'] = (string)DB_PASS;
        $proc = proc_open(['mysqldump','--host='.DB_HOST,'--user='.DB_USER,'--single-transaction','--quick',
            '--routines','--triggers','--events','--hex-blob','--no-tablespaces',
            '--default-character-set=utf8mb4', DB_NAME],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, $env);
        if (!is_resource($proc)) throw new RuntimeException('mysqldump start failed');
        fclose($pipes[0]);
        $gz = gzopen($path, 'wb6');
        while (!feof($pipes[1])) { $chunk = fread($pipes[1], 1048576); if ($chunk) gzwrite($gz, $chunk); }
        gzclose($gz);
        $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_file($path) || filesize($path) < 1000) { @unlink($path); throw new RuntimeException('mysqldump failed: ' . $err); }
        chmod($path, 0600);
        $out['backup_path'] = $path;
        $out['backup_size'] = filesize($path);
        $out['tables'] = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
        $out['mode'] = substr(sprintf('%o', fileperms($path)), -4);
    } elseif ($action === 'apply') {
        // Data fixes only: currency tags + activate client's three accounts.
        // Requires the backup file from action=backup to exist.
        $backups = glob('/home/yamanstg/backups/yaman-staging-20261224-reports*') ?: [];
        if (!$backups) throw new RuntimeException('backup missing');
        $out['backup_found'] = basename(end($backups)); @chmod(end($backups), 0600); $out['backup_mode'] = substr(sprintf('%o', fileperms(end($backups))), -4);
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
        // 1205 carries its SAR tag in the name while chart currency is YER
        // and it has no journal lines: align the name tag to YER chart.
        $u1205 = $db->prepare("UPDATE accounts SET name='بنك العمقي' WHERE code='1205' AND name='بنك العمقي SAR' AND UPPER(COALESCE(currency,''))='YER'");
        $u1205->execute(); $out['fixed_1205_name'] = $u1205->rowCount();
        // Column default SAR is why 2400 was born mistagged; default to YER.
        try { $db->exec("ALTER TABLE accounts ALTER COLUMN currency SET DEFAULT 'YER'"); $out['currency_default_set_yer'] = true; }
        catch (Throwable $e) { $out['currency_default_error'] = $e->getMessage(); }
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
        if ($db->inTransaction()) $db->commit(); // ALTER above implicitly commits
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
    if ($action === 'verify_log') {
        // Replicate bank_accounts_report.php row assembly + running balances.
        $rows = [];
        foreach ([['bank_transactions','bank_account_id'],['bank_account_transactions','account_id'],['cash_transactions',null]] as [$table,$keyCol]) {
            try {
                foreach ($db->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $type = strtolower((string)($r['transaction_type'] ?? $r['type'] ?? ''));
                    $sign = in_array($type,['transfer_in','deposit','in'],true) ? 1
                        : (in_array($type,['transfer_out','withdraw','withdrawal','out'],true) ? -1 : 0);
                    $rows[] = ['table'=>$table,'id'=>(int)($r['id']??0),'type'=>$type,
                        'date'=>(string)($r['transaction_date'] ?? $r['created_at'] ?? $r['date'] ?? ''),
                        'account_key'=>$table.':'.($keyCol ? ($r[$keyCol] ?? 'none') : 'cash'),
                        'seq'=>(int)($r['id']??0),'signed_amount'=>$sign*abs((float)($r['amount']??0))];
                }
            } catch (Throwable $e) { $out['log_errors'][$table] = $e->getMessage(); }
        }
        $signedByKey=[]; foreach($rows as $r) $signedByKey[$r['account_key']]=($signedByKey[$r['account_key']]??0)+$r['signed_amount'];
        $cashActual=(float)$db->query("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) FROM journal_entry_items jei JOIN accounts a ON a.id=jei.account_id WHERE a.code='1000'")->fetchColumn();
        $openings=[]; foreach($signedByKey as $k=>$sum) $openings[$k]=round(($k==='cash_transactions:cash'?$cashActual:$sum)-$sum,2);
        $out['log_openings']=$openings;
        $rows = yaman_running_balances($rows, $openings);
        $bad = 0;
        foreach ($rows as $r) if (abs($r['balance_before'] + $r['signed_amount'] - $r['balance_after']) > 0.005) $bad++;
        $out['log_rows'] = $rows; $out['log_bad_rows'] = $bad; $out['log_row_count'] = count($rows);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    try { if ($db->inTransaction()) $db->rollBack(); } catch (Throwable $ignored) {}
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
