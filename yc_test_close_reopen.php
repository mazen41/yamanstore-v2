<?php
// One-off staging test: close current year, inspect, reopen. DELETE after use.
$TOKEN = '46328ea1c9e88f86614a7c1f2c0704bf';
$host = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
if ($host !== 'staging.yamanstore.org') { http_response_code(403); exit('Staging only.'); }
if (!hash_equals($TOKEN, (string)($_GET['token'] ?? ''))) { http_response_code(403); exit('Bad token.'); }
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/accounting_functions.php';
require_once __DIR__ . '/includes/year_close_lib.php';
require_once __DIR__ . '/includes/ledger_reports.php';
header('Content-Type: text/plain; charset=UTF-8');
$year = (int)date('Y');
$action = $_GET['action'] ?? 'preview';
$confirm = ($_GET['confirm'] ?? '') === '1';

function yc_state(PDO $db, int $year): void {
    $tb = $db->query("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount END),0) d,
                             COALESCE(SUM(CASE WHEN type='credit' THEN amount END),0) c FROM journal_entry_items")->fetch(PDO::FETCH_ASSOC);
    echo "Trial balance (all entries): debit=" . number_format($tb['d'],2) . " credit=" . number_format($tb['c'],2)
       . " diff=" . number_format($tb['d']-$tb['c'],2) . "\n";
    $pl = $db->prepare("SELECT a.type, COALESCE(SUM(CASE WHEN je.id IS NULL THEN 0 WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) bal
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id
        LEFT JOIN journal_entries je ON je.id=jei.entry_id AND je.entry_date>=? AND je.entry_date<? AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')
        WHERE a.type IN ('revenue','contra_revenue','expense') GROUP BY a.type");
    $pl->execute(["$year-01-01", ($year+1) . '-01-01']);
    foreach ($pl->fetchAll(PDO::FETCH_ASSOC) as $r) echo "P&L {$r['type']} debit-balance=" . number_format($r['bal'],2) . "\n";
    $ret = $db->query("SELECT a.code,a.name,COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE -jei.amount END),0) bal
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id
        WHERE a.id=(SELECT setting_value FROM accounting_settings WHERE setting_key='default_retained_earnings_id')
        GROUP BY a.id")->fetch(PDO::FETCH_ASSOC);
    if ($ret) echo "Retained {$ret['code']} {$ret['name']} credit-balance=" . number_format($ret['bal'],2) . "\n";
    $lock = $db->query('SELECT fiscal_year, close_date, journal_entry_id FROM accounting_period_closures ORDER BY fiscal_year DESC')->fetchAll(PDO::FETCH_ASSOC);
    echo "Closures/locks: " . ($lock ? json_encode($lock, JSON_UNESCAPED_UNICODE) : 'none') . "\n";
    echo "Journal entries: " . $db->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn() . "\n";
    foreach (array_unique([date('Y-m-d'), "$year-12-31"]) as $asOf) {
        $bs = yaman_ledger_balance_sheet($db, $asOf);
        echo "Balance sheet as of $asOf: difference=" . number_format($bs['difference'],2)
           . " period-result=" . number_format(yaman_ledger_retained_earnings($db, $asOf),2) . "\n";
    }
    $pair = yc_latest_close_pair($db);
    echo "Latest close pair: " . ($pair ? json_encode($pair, JSON_UNESCAPED_UNICODE) : 'none') . "\n";
    echo "Lock behaviour: create_journal_entry rejects entry_date <= latest close_date (except year_close/year_close_reversal).\n";
}
function yc_lines(PDO $db, int $entryId): void {
    $s = $db->prepare("SELECT a.code,a.name,jei.type,jei.amount,je.entry_date,je.description
        FROM journal_entry_items jei JOIN accounts a ON a.id=jei.account_id JOIN journal_entries je ON je.id=jei.entry_id
        WHERE jei.entry_id=? ORDER BY jei.id");
    $s->execute([$entryId]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
        echo "  {$r['entry_date']} {$r['code']} {$r['name']} {$r['type']} " . number_format($r['amount'],2) . "\n";
}

echo "Year-close test script — year $year, action=$action, confirm=" . ($confirm ? 'yes' : 'no (read-only)') . "\n\n";
try {
    if ($action === 'preview') {
        $p = yc_preview($db, $year);
        echo "Preview entry {$p['entry_date']} \"{$p['description']}\" net profit transferred=" . number_format($p['net_profit'],2) . "\n";
        foreach ($p['lines'] as $l) echo "  {$l['code']} {$l['name']} debit=" . number_format($l['debit'],2) . " credit=" . number_format($l['credit'],2) . ($l['is_retained'] ? '  <-- retained earnings' : '') . "\n";
        echo "\n"; yc_state($db, $year);
        echo "\nTo close: add &action=close&confirm=1 ; then reopen: &action=reopen&confirm=1 ; purge pair: &action=purge (read-only) then &action=purge&confirm=1\n";
    } elseif ($action === 'close' && $confirm) {
        $db->beginTransaction();
        $exists = $db->prepare('SELECT id FROM accounting_period_closures WHERE fiscal_year=? FOR UPDATE');
        $exists->execute([$year]);
        if ($exists->fetchColumn()) throw new RuntimeException('Already closed.');
        $p = yc_preview($db, $year);
        if (!$p['items'] || !$p['retained']) throw new RuntimeException('Nothing to close or retained account unset.');
        $entryId = create_journal_entry($db, $p['entry_date'], $p['description'], $p['items'], 'year_close', $year, 1);
        $db->prepare('INSERT INTO accounting_period_closures (fiscal_year, close_date, closed_by, journal_entry_id) VALUES (?,?,1,?)')
           ->execute([$year, $p['entry_date'], $entryId]);
        $db->prepare('INSERT INTO fiscal_years (year,is_closed,closed_by,closed_at) VALUES (?,1,1,NOW())
                      ON DUPLICATE KEY UPDATE is_closed=1,closed_by=1,closed_at=NOW()')->execute([$year]);
        $db->commit();
        echo "CLOSED. Closing entry #$entryId lines:\n"; yc_lines($db, $entryId);
        echo "\nAfter close:\n"; yc_state($db, $year);
    } elseif ($action === 'reopen' && $confirm) {
        $db->beginTransaction();
        $last = $db->query('SELECT id,fiscal_year,journal_entry_id FROM accounting_period_closures ORDER BY fiscal_year DESC,id DESC LIMIT 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$last) throw new RuntimeException('Nothing closed.');
        $cd = $db->prepare('SELECT entry_date FROM journal_entries WHERE id=?'); $cd->execute([(int)$last['journal_entry_id']]);
        $revId = reverse_latest_journal_entry_by_source($db, 'year_close', (int)$last['fiscal_year'], $cd->fetchColumn() ?: ((int)$last['fiscal_year'] . '-12-31'),
            'عكس قيد إقفال السنة المالية ' . $last['fiscal_year'] . ' (إعادة فتح للاختبار)', 1);
        $db->prepare('DELETE FROM accounting_period_closures WHERE id=?')->execute([(int)$last['id']]);
        $db->prepare('UPDATE fiscal_years SET is_closed=0,closed_by=NULL,closed_at=NULL WHERE year=?')->execute([(int)$last['fiscal_year']]);
        $db->commit();
        echo "REOPENED year {$last['fiscal_year']}. Reversal entry #$revId lines:\n"; yc_lines($db, (int)$revId);
        echo "\nAfter reopen:\n"; yc_state($db, $year);
    } elseif ($action === 'purge') {
        $pair = yc_latest_close_pair($db);
        if (!$pair) { echo "No close pair to purge.\n\n"; yc_state($db, $year); }
        elseif (!$confirm) {
            echo "PURGE PREVIEW (read-only): would delete close entry #{$pair['close']['id']} ({$pair['close']['entry_date']}, year {$pair['close']['fiscal_year']})";
            foreach ($pair['reversals'] as $rv) echo " + reversal #{$rv['id']} ({$rv['entry_date']})";
            echo ", clear closure/lock/fiscal state, recompute nothing else.\nAdd &confirm=1 to execute.\n\n"; yc_state($db, $year);
        } else {
            $db->beginTransaction();
            $purged = yc_purge_latest_close_pair($db);
            $db->commit();
            echo "PURGED year {$purged['fiscal_year']}, deleted entries: " . implode(', ', $purged['deleted_entry_ids']) . "\n\nAfter purge:\n";
            yc_state($db, $year);
        }
    } else {
        echo "Read-only. Add &confirm=1 with action=close, action=reopen or action=purge to execute.\n\n"; yc_state($db, $year);
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo "ERROR: " . $e->getMessage() . "\n";
}
echo "\nDELETE this file after the test.\n";
