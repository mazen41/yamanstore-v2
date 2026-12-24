<?php
// Year-close preview shared by the page preview and the actual posting,
// so what is previewed is exactly what posts.

function yc_preview(PDO $db, int $year): array {
    $retainedId = (int)(get_accounting_setting($db, 'default_retained_earnings_id') ?: 0);
    $retained = null;
    if ($retainedId > 0) {
        $s = $db->prepare("SELECT id, code, name FROM accounts WHERE id = ? AND is_active = 1 AND type = 'equity'");
        $s->execute([$retainedId]);
        $retained = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-01-01', $year + 1);
    $balances = $db->prepare("SELECT a.id, a.code, a.name, a.type,
            SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END) AS debit_balance
        FROM accounts a JOIN journal_entry_items jei ON jei.account_id = a.id
        JOIN journal_entries je ON je.id = jei.entry_id
        WHERE a.type IN ('revenue','contra_revenue','expense')
          AND je.entry_date >= ? AND je.entry_date < ?
          AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')
        GROUP BY a.id, a.code, a.name, a.type HAVING ABS(debit_balance) > 0.005
        ORDER BY a.code");
    $balances->execute([$from, $to]);
    $lines = []; $items = []; $netDebit = 0.0;
    foreach ($balances->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $balance = (float)$row['debit_balance'];
        $amount = abs($balance);
        $type = $balance > 0 ? 'credit' : 'debit';
        $items[] = ['account_id' => (int)$row['id'], 'type' => $type, 'amount' => $amount];
        $lines[] = ['code' => $row['code'], 'name' => $row['name'], 'account_type' => $row['type'],
                    'debit' => $type === 'debit' ? $amount : 0.0,
                    'credit' => $type === 'credit' ? $amount : 0.0, 'is_retained' => false];
        $netDebit += $type === 'debit' ? $amount : -$amount;
    }
    // Net profit transferred = revenue - expenses = -netDebit of clearing lines.
    $netProfit = -$netDebit;
    if (abs($netDebit) > 0.005 && $retained) {
        $type = $netDebit >= 0 ? 'credit' : 'debit';
        $items[] = ['account_id' => (int)$retained['id'], 'type' => $type, 'amount' => abs($netDebit)];
        $lines[] = ['code' => $retained['code'], 'name' => $retained['name'], 'account_type' => 'equity',
                    'debit' => $type === 'debit' ? abs($netDebit) : 0.0,
                    'credit' => $type === 'credit' ? abs($netDebit) : 0.0, 'is_retained' => true];
    }
    return [
        'entry_date' => $year . '-12-31',
        'description' => 'إقفال السنة المالية ' . $year,
        'lines' => $lines, 'items' => $items,
        'net_profit' => $netProfit,
        'retained' => $retained,
        'total_debit' => array_sum(array_column($lines, 'debit')),
        'total_credit' => array_sum(array_column($lines, 'credit')),
    ];
}

/** Test flag: OFF by default. ON only via env YAMAN_ALLOW_CURRENT_YEAR_CLOSE=1
 *  or on the staging host. Production host never matches. */
function yc_test_flag(): bool {
    if (getenv('YAMAN_ALLOW_CURRENT_YEAR_CLOSE') === '1') return true;
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    return $host === 'staging.yamanstore.org';
}
