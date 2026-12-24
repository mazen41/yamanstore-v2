<?php
/** Read-only financial statements built exclusively from posted journal lines. */
function yaman_ledger_account_balances(PDO $db, string $toDate, ?string $fromDate = null): array
{
    $dateSql = $fromDate === null ? 'je.entry_date <= ?' : 'je.entry_date BETWEEN ? AND ?';
    $params = $fromDate === null ? [$toDate] : [$fromDate, $toDate];
    $stmt = $db->prepare("SELECT a.id, a.code, a.name, a.type,
            COALESCE(SUM(CASE WHEN je.id IS NOT NULL AND jei.type='debit' THEN jei.amount ELSE 0 END),0) debit,
            COALESCE(SUM(CASE WHEN je.id IS NOT NULL AND jei.type='credit' THEN jei.amount ELSE 0 END),0) credit
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id
        LEFT JOIN journal_entries je ON je.id=jei.entry_id AND {$dateSql}
        WHERE a.is_active=1 GROUP BY a.id,a.code,a.name,a.type ORDER BY a.code,a.id");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['debit'] = (float)$row['debit']; $row['credit'] = (float)$row['credit'];
        $row['balance'] = in_array($row['type'], ['asset','expense','contra_revenue'], true)
            ? $row['debit'] - $row['credit'] : $row['credit'] - $row['debit'];
    }
    unset($row);
    return $rows;
}

function yaman_ledger_unbalanced_entries(PDO $db, string $toDate, ?string $fromDate = null): array
{
    $dateSql = $fromDate === null ? 'je.entry_date <= ?' : 'je.entry_date BETWEEN ? AND ?';
    $params = $fromDate === null ? [$toDate] : [$fromDate, $toDate];
    $stmt = $db->prepare("SELECT je.id, je.entry_date, je.transaction_number, je.description,
        COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0) debit,
        COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0) credit
        FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id
        WHERE {$dateSql} GROUP BY je.id,je.entry_date,je.transaction_number,je.description
        HAVING ABS(debit-credit)>0.01 ORDER BY je.entry_date,je.id");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function yaman_ledger_profit_loss(PDO $db, string $fromDate, string $toDate): array
{
    $stmt = $db->prepare("SELECT a.type,
        COALESCE(SUM(CASE WHEN a.type='revenue' THEN CASE WHEN jei.type='credit' THEN jei.amount ELSE -jei.amount END
                         WHEN a.type='contra_revenue' THEN CASE WHEN jei.type='debit' THEN -jei.amount ELSE jei.amount END
                         WHEN a.type='expense' THEN CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END
                         ELSE 0 END),0) AS amount
        FROM accounts a JOIN journal_entry_items jei ON jei.account_id=a.id
        JOIN journal_entries je ON je.id=jei.entry_id
        WHERE a.type IN ('revenue','contra_revenue','expense') AND je.entry_date BETWEEN ? AND ?
        AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal') GROUP BY a.type");
    $stmt->execute([$fromDate,$toDate]);
    $amounts = ['revenue'=>0.0,'contra_revenue'=>0.0,'expense'=>0.0];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $amounts[$row['type']] = (float)$row['amount'];
    $netRevenue = $amounts['revenue'] + $amounts['contra_revenue'];
    $creditStmt = $db->prepare("SELECT a.code,a.name,
        SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE -jei.amount END) AS credit_balance
        FROM accounts a JOIN journal_entry_items jei ON jei.account_id=a.id
        JOIN journal_entries je ON je.id=jei.entry_id
        WHERE a.type='expense' AND je.entry_date BETWEEN ? AND ?
          AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')
        GROUP BY a.id,a.code,a.name
        HAVING credit_balance>0.005 ORDER BY a.code");
    $creditStmt->execute([$fromDate,$toDate]);
    // Basket cost (account 5000) is purchases, not an operating expense:
    // split it out for the P&L grouping. The account itself is not renamed,
    // 'expenses' keeps the total expense-type figure for existing callers,
    // and net = revenue - purchases - operating expenses, unchanged.
    $purchasesStmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM accounts a JOIN journal_entry_items jei ON jei.account_id=a.id
        JOIN journal_entries je ON je.id=jei.entry_id
        WHERE a.type='expense' AND a.code='5000' AND je.entry_date BETWEEN ? AND ?
        AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')");
    $purchasesStmt->execute([$fromDate,$toDate]);
    $purchases = (float)$purchasesStmt->fetchColumn();
    return ['revenue'=>$netRevenue,'gross_revenue'=>$amounts['revenue'],'contra_revenue'=>$amounts['contra_revenue'],
        'purchases'=>$purchases,'operating_expenses'=>$amounts['expense']-$purchases,
        'expenses'=>$amounts['expense'],'net_profit'=>$netRevenue-$purchases-($amounts['expense']-$purchases),
        'credit_expense_accounts'=>$creditStmt->fetchAll(PDO::FETCH_ASSOC)];
}

function yaman_ledger_retained_earnings(PDO $db, string $toDate): float
{
    // Closed periods are already represented by the equity posting in the
    // balance sheet. Add only income earned after the latest close date.
    $closed = $db->prepare('SELECT MAX(close_date) FROM accounting_period_closures WHERE close_date <= ?');
    $closed->execute([$toDate]);
    $lastCloseDate = $closed->fetchColumn();
    $fromDate = $lastCloseDate ? date('Y-m-d', strtotime($lastCloseDate . ' +1 day')) : '1900-01-01';
    if ($fromDate > $toDate) return 0.0;

    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE
        WHEN a.type='revenue' THEN CASE WHEN jei.type='credit' THEN jei.amount ELSE -jei.amount END
        WHEN a.type='contra_revenue' THEN CASE WHEN jei.type='debit' THEN -jei.amount ELSE jei.amount END
        WHEN a.type='expense' THEN CASE WHEN jei.type='debit' THEN -jei.amount ELSE jei.amount END
        ELSE 0 END),0)
        FROM accounts a JOIN journal_entry_items jei ON jei.account_id=a.id
        JOIN journal_entries je ON je.id=jei.entry_id
        WHERE a.type IN ('revenue','contra_revenue','expense')
          AND je.entry_date BETWEEN ? AND ? AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')");
    $stmt->execute([$fromDate, $toDate]);
    return (float)$stmt->fetchColumn();
}

function yaman_ledger_balance_sheet(PDO $db, string $asOf): array
{
    $accounts = yaman_ledger_account_balances($db, $asOf);
    $assets=[]; $liabilities=[]; $equity=[];
    foreach ($accounts as $row) {
        if (abs($row['balance']) < 0.005) continue;
        $item=['code'=>$row['code'],'name'=>$row['name'],'value'=>$row['balance']];
        if (in_array($row['type'], ['asset','contra_asset'], true)) $assets[]=$item;
        elseif ($row['type']==='liability') $liabilities[]=$item;
        elseif ($row['type']==='equity') $equity[]=$item;
    }
    $earnings = yaman_ledger_retained_earnings($db, $asOf);
    $equity[]=['code'=>'','name'=>'نتيجة الفترة الحالية منذ آخر إقفال','value'=>$earnings];
    $sum = static fn(array $rows): float => array_sum(array_column($rows,'value'));
    $assetsTotal=$sum($assets); $liabilitiesTotal=$sum($liabilities); $equityTotal=$sum($equity);
    $imbalances=yaman_ledger_unbalanced_entries($db,$asOf);
    return ['assets'=>$assets,'liabilities'=>$liabilities,'equity'=>$equity,'assets_total'=>$assetsTotal,
        'liabilities_total'=>$liabilitiesTotal,'equity_total'=>$equityTotal,
        'difference'=>$assetsTotal-$liabilitiesTotal-$equityTotal,'unbalanced_entries'=>$imbalances];
}
