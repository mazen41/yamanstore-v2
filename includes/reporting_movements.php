<?php
/** Read-only movement reports built from posted journal lines. */

function yaman_cash_account_ids(PDO $db): array
{
    // Codes may carry Arabic-Indic digits in old rows; normalise in PHP.
    $out = [];
    foreach ($db->query("SELECT id, code, name FROM accounts WHERE type='asset' ORDER BY code, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $code = function_exists('normalizeArabicDigits') ? normalizeArabicDigits((string)$row['code']) : (string)$row['code'];
        if ($code === '1000' || preg_match('/^12\d\d$/', $code)) {
            $row['code'] = $code;
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * Every journal line touching one account, in date order, with the running
 * balance (debit - credit, asset convention) after each line. Optional date
 * range: opening balance is the net of all lines before $fromDate.
 */
function yaman_cash_ledger_rows(PDO $db, int $accountId, ?string $fromDate, ?string $toDate): array
{
    $opening = 0.0;
    if ($fromDate !== null) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
            FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id
            WHERE jei.account_id=? AND je.entry_date < ?");
        $stmt->execute([$accountId, $fromDate]);
        $opening = round((float)$stmt->fetchColumn(), 2);
    }
    $where = 'jei.account_id = ?';
    $params = [$accountId];
    if ($fromDate !== null) { $where .= ' AND je.entry_date >= ?'; $params[] = $fromDate; }
    if ($toDate !== null) { $where .= ' AND je.entry_date <= ?'; $params[] = $toDate; }
    $stmt = $db->prepare("SELECT je.id entry_id, je.entry_date, je.description, je.source_module, je.source_id,
            jei.id line_id, jei.type, jei.amount
        FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id
        WHERE {$where} ORDER BY je.entry_date, je.id, jei.id");
    $stmt->execute($params);
    $counterStmt = $db->prepare("SELECT a.code, a.name FROM journal_entry_items j2
        JOIN accounts a ON a.id=j2.account_id WHERE j2.entry_id=? AND j2.account_id <> ?");
    $rows = [];
    $balance = $opening;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $signed = $row['type'] === 'debit' ? (float)$row['amount'] : -(float)$row['amount'];
        $balance = round($balance + $signed, 2);
        $counterStmt->execute([(int)$row['entry_id'], $accountId]);
        $row['counter_accounts'] = implode('، ', array_map(
            static fn($c) => '[' . $c['code'] . '] ' . $c['name'], $counterStmt->fetchAll(PDO::FETCH_ASSOC)));
        $row['signed_amount'] = round($signed, 2);
        $row['balance_after'] = $balance;
        $rows[] = $row;
    }
    return ['opening_balance' => $opening, 'rows' => $rows, 'closing_balance' => $balance,
            'row_count' => count($rows)];
}

function yaman_cash_flow_category(string $sourceModule, array $counterCodes, array $counterTypes, bool $isIn): string
{
    $src = strtolower($sourceModule);
    // Capital / opening-balance money is financing, never a period operating
    // inflow: equity counterpart (3xxx), or an opening/capital source. This
    // also catches owner cash deposits/withdrawals booked against capital.
    if (str_contains($src, 'opening') || str_contains($src, 'capital')
        || in_array('equity', $counterTypes, true)
        || array_filter($counterCodes, static fn($c) => preg_match('/^3\d\d\d$/', (string)$c))) {
        return 'financing';
    }
    if (str_contains($src, 'refund') || str_contains($src, 'payout')) return 'payouts';
    if (str_contains($src, 'basket')) return 'basket_purchases';
    if (str_contains($src, 'purchase_card') || str_contains($src, 'card')) return 'card_purchases';
    if (str_contains($src, 'universal_transfer') || str_contains($src, 'transfer')) return $isIn ? 'transfers_in' : 'transfers_out';
    if (str_contains($src, 'cash_withdraw')) return 'transfers_out';
    if (str_contains($src, 'cash_deposit')) return 'deposits';
    if (str_contains($src, 'expense')) return 'expenses';
    if (in_array('1100', $counterCodes, true) || str_contains($src, 'payment')) {
        return $isIn ? 'customer_payments' : 'payouts';
    }
    if (in_array('5000', $counterCodes, true)) return 'basket_purchases';
    if (in_array('expense', $counterTypes, true)) return 'expenses';
    return $isIn ? 'other_in' : 'other_out';
}

/**
 * Simple cash flow statement from the journal over cash (1000) + bank (12xx)
 * chart accounts. Internal cash<->bank transfers net to zero and are skipped.
 * opening_balance is carried in from lines dated before the range; capital /
 * opening-balance entries dated inside the range sit in their own financing
 * section, so opening + in - out + total_financing = closing always.
 */
function yaman_cash_flow(PDO $db, string $fromDate, string $toDate): array
{
    $accounts = yaman_cash_account_ids($db);
    $ids = array_map(static fn($a) => (int)$a['id'], $accounts);
    $result = ['accounts' => $accounts, 'from' => $fromDate, 'to' => $toDate,
        'opening_balance' => 0.0, 'closing_balance' => 0.0,
        'in' => ['customer_payments'=>0.0,'deposits'=>0.0,'transfers_in'=>0.0,'other_in'=>0.0],
        'out' => ['basket_purchases'=>0.0,'card_purchases'=>0.0,'expenses'=>0.0,'transfers_out'=>0.0,'payouts'=>0.0,'other_out'=>0.0],
        'financing' => ['capital_in'=>0.0,'capital_out'=>0.0],
        'total_in' => 0.0, 'total_out' => 0.0, 'total_financing' => 0.0];
    if (!$ids) return $result;
    $in = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id
        WHERE jei.account_id IN ({$in}) AND je.entry_date < ?");
    $stmt->execute([...$ids, $fromDate]);
    $result['opening_balance'] = round((float)$stmt->fetchColumn(), 2);

    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id
        WHERE jei.account_id IN ({$in}) AND je.entry_date <= ?");
    $stmt->execute([...$ids, $toDate]);
    $result['closing_balance'] = round((float)$stmt->fetchColumn(), 2);

    // Per-entry net cash delta + counterparty accounts for classification.
    $stmt = $db->prepare("SELECT je.id, je.source_module,
            SUM(CASE WHEN jei.account_id IN ({$in}) THEN CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END ELSE 0 END) cash_delta
        FROM journal_entries je JOIN journal_entry_items jei ON jei.entry_id=je.id
        WHERE je.entry_date BETWEEN ? AND ?
        GROUP BY je.id, je.source_module HAVING ABS(cash_delta) > 0.005 ORDER BY je.entry_date, je.id");
    $stmt->execute([...$ids, $fromDate, $toDate]);
    $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $counterStmt = $db->prepare("SELECT a.code, a.type FROM journal_entry_items jei
        JOIN accounts a ON a.id=jei.account_id WHERE jei.entry_id=? AND jei.account_id NOT IN ({$in})");
    foreach ($entries as $entry) {
        $delta = round((float)$entry['cash_delta'], 2);
        $counterStmt->execute([(int)$entry['id'], ...$ids]);
        $counters = $counterStmt->fetchAll(PDO::FETCH_ASSOC);
        $codes = array_map(static fn($c) => function_exists('normalizeArabicDigits')
            ? normalizeArabicDigits((string)$c['code']) : (string)$c['code'], $counters);
        $types = array_column($counters, 'type');
        $isIn = $delta > 0;
        $src = (string)($entry['source_module'] ?? '');
        $cat = yaman_cash_flow_category($src, $codes, $types, $isIn);
        if ($cat === 'financing') {
            // Separate financing section: opening/capital money dated inside
            // the range still reconciles opening -> closing, but is never
            // mixed into operating in/out. Dated before the range it is
            // already inside opening_balance and never reaches this loop.
            // Signed delta, so a financing reversal nets automatically.
            if ($isIn) $result['financing']['capital_in'] = round($result['financing']['capital_in'] + $delta, 2);
            else $result['financing']['capital_out'] = round($result['financing']['capital_out'] - $delta, 2);
            $result['total_financing'] = round($result['total_financing'] + $delta, 2);
        } elseif (str_contains(strtolower($src), 'reversal')) {
            // A reversal nets against its original category instead of
            // inflating the opposite side (basket 999.60 + reversal = 0).
            if ($isIn) { $result['out'][$cat] = round(($result['out'][$cat] ?? 0) - $delta, 2); $result['total_out'] = round($result['total_out'] - $delta, 2); }
            else { $result['in'][$cat] = round(($result['in'][$cat] ?? 0) + $delta, 2); $result['total_in'] = round($result['total_in'] + $delta, 2); }
        } elseif ($isIn) { $result['in'][$cat] = round(($result['in'][$cat] ?? 0) + $delta, 2); $result['total_in'] = round($result['total_in'] + $delta, 2); }
        else { $result['out'][$cat] = round(($result['out'][$cat] ?? 0) - $delta, 2); $result['total_out'] = round($result['total_out'] - $delta, 2); }
    }
    return $result;
}

/**
 * Running before/after balances for the comprehensive movement log.
 * Rows: each with account_key, date, seq, signed_amount. Computed per
 * account in date order over ALL rows (before any display filtering).
 */
function yaman_running_balances(array $rows, array $openings = []): array
{
    $order = array_keys($rows);
    usort($order, static function ($a, $b) use ($rows) {
        $cmp = strcmp((string)$rows[$a]['date'], (string)$rows[$b]['date']);
        if ($cmp !== 0) return $cmp;
        return ((int)($rows[$a]['seq'] ?? 0)) <=> ((int)($rows[$b]['seq'] ?? 0));
    });
    $balances = [];
    foreach ($order as $i) {
        $key = (string)$rows[$i]['account_key'];
        $before = $balances[$key] ?? (float)($openings[$key] ?? 0.0);
        $after = round($before + (float)$rows[$i]['signed_amount'], 2);
        $rows[$i]['balance_before'] = round($before, 2);
        $rows[$i]['balance_after'] = $after;
        $balances[$key] = $after;
    }
    return $rows;
}
