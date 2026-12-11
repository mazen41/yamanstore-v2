<?php
// Shared helpers for chart-of-accounts dropdowns (P2).

/**
 * Convert Arabic-Indic (٠-٩) and Persian (۰-۹) digits to Western 0-9.
 * Used on save and on display so codes sort and match consistently.
 */
function normalizeArabicDigits($value)
{
    return strtr((string)$value, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ]);
}

/**
 * Every active chart account, of every type, ordered by normalized code.
 * Single-currency system: an empty currency is treated as YER.
 */
function getAccountsForSelect(PDO $db)
{
    // Balance comes from journal lines (P3), not the stored current_balance column.
    $stmt = $db->query("
        SELECT a.id, a.code, a.name, a.type, a.currency,
               COALESCE(SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE 0 END), 0) AS total_debit,
               COALESCE(SUM(CASE WHEN jei.type = 'credit' THEN jei.amount ELSE 0 END), 0) AS total_credit
        FROM accounts a
        LEFT JOIN journal_entry_items jei ON jei.account_id = a.id
        WHERE a.is_active = 1
        GROUP BY a.id, a.code, a.name, a.type, a.currency
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['code'] = normalizeArabicDigits($row['code']);
        if (trim((string)($row['currency'] ?? '')) === '') {
            $row['currency'] = 'YER';
        }
        $row['current_balance'] = journalBalanceByNature($row['type'], (float)$row['total_debit'], (float)$row['total_credit']);
    }
    unset($row);

    usort($rows, function ($a, $b) {
        return strnatcmp($a['code'], $b['code']);
    });

    return $rows;
}

/**
 * Balance in the account's normal direction (same rule as modules/financial/accounts.php):
 * asset and expense = debit - credit; everything else = credit - debit.
 */
function journalBalanceByNature($type, $total_debit, $total_credit)
{
    return in_array($type, ['asset', 'expense'], true)
        ? (float)$total_debit - (float)$total_credit
        : (float)$total_credit - (float)$total_debit;
}

/**
 * Current balance of one chart account, from its journal lines.
 */
function getChartAccountBalance(PDO $db, int $account_id, string $type): float
{
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END), 0) AS total_debit,
               COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS total_credit
        FROM journal_entry_items WHERE account_id = ?
    ");
    $stmt->execute([$account_id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return journalBalanceByNature($type, $r['total_debit'], $r['total_credit']);
}

/** Convert supported account currency to the system's YER base currency. */
function yamanCurrencyToBase(PDO $db, float $amount, string $currency): float
{
    $currency = strtoupper(trim($currency));
    if ($currency === 'YER') return round($amount, 2);
    if ($currency !== 'SAR') throw new Exception('عملة الحساب غير مدعومة.');
    $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $stmt->execute();
    $rate = (float)$stmt->fetchColumn();
    if ($rate <= 0) throw new Exception('سعر صرف SAR إلى YER غير مضبوط.');
    return round($amount * $rate, 2);
}

/** Convert system-base YER amount to a supported account currency. */
function yamanBaseToCurrency(PDO $db, float $amount, string $currency): float
{
    $currency = strtoupper(trim($currency));
    if ($currency === 'YER') return round($amount, 2);
    if ($currency !== 'SAR') throw new Exception('عملة الحساب غير مدعومة.');
    $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $stmt->execute();
    $rate = (float)$stmt->fetchColumn();
    if ($rate <= 0) throw new Exception('سعر صرف SAR إلى YER غير مضبوط.');
    return round($amount / $rate, 2);
}

/** Mirror a cash receipt/payment into the cash register tables inside a caller transaction. */
function yamanPostCashMovement(PDO $db, float $amount, string $direction, string $description, int $userId, bool $syncMirrorFromLedger = true): void
{
    if (!in_array($direction, ['in', 'out'], true) || !is_finite($amount) || $amount <= 0) {
        throw new InvalidArgumentException('حركة الصندوق غير صالحة.');
    }
    $cashAccountId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
    if (!$cashAccountId || get_account_type($db, $cashAccountId) !== 'asset') {
        throw new RuntimeException('حساب الصندوق غير مربوط بحساب أصل نشط.');
    }
    $cashAccountLock = $db->prepare("SELECT id FROM accounts WHERE id = ? AND is_active = 1 AND type = 'asset' FOR UPDATE");
    $cashAccountLock->execute([$cashAccountId]);
    if (!$cashAccountLock->fetchColumn()) throw new RuntimeException('حساب الصندوق غير نشط.');
    $ledgerBefore = getChartAccountBalance($db, $cashAccountId, 'asset');
    if ($direction === 'out' && $ledgerBefore + 0.009 < $amount) {
        throw new RuntimeException('الرصيد المحاسبي للصندوق غير كافٍ.');
    }

    $cashBox = $db->prepare("SELECT id, current_balance FROM bank_accounts WHERE bank_name = 'الصندوق' AND is_active = 1 ORDER BY id LIMIT 1 FOR UPDATE");
    $cashBox->execute();
    $box = $cashBox->fetch(PDO::FETCH_ASSOC);
    if ($box) {
        // The journal is authoritative. Resync the display mirror from it so
        // opening balances entered before this mirror existed remain usable.
        $before = $syncMirrorFromLedger
            ? yamanBaseToCurrency($db, $ledgerBefore, (string)($box['currency'] ?: 'YER'))
            : (float)$box['current_balance'];
        $nativeAmount = yamanBaseToCurrency($db, $amount, (string)($box['currency'] ?: 'YER'));
        $after = $direction === 'in' ? $before + $nativeAmount : $before - $nativeAmount;
        if ($after < -0.009) throw new RuntimeException('الرصيد المسجل في صندوق النقد غير كافٍ.');
        $db->prepare('UPDATE bank_accounts SET current_balance = ?, updated_at = NOW() WHERE id = ?')->execute([$after, (int)$box['id']]);
    }
    $db->prepare('INSERT INTO cash_transactions (amount, type, description, created_by) VALUES (?, ?, ?, ?)')
        ->execute([$amount, $direction, $description, $userId]);
}

/** Post a balanced cash-box adjustment against a selected chart account.
 * Caller must hold an open DB transaction.
 */
function yamanPostCashBoxAdjustment(PDO $db, float $amount, string $direction, int $counterAccountId, string $note, int $userId): array
{
    if (!$db->inTransaction()) throw new RuntimeException('يجب تنفيذ حركة الصندوق داخل معاملة قاعدة بيانات.');
    if (!in_array($direction, ['cash_deposit', 'cash_withdraw'], true)) throw new InvalidArgumentException('نوع حركة الصندوق غير صالح.');
    if (!is_finite($amount) || $amount <= 0) throw new InvalidArgumentException('مبلغ الحركة يجب أن يكون أكبر من صفر.');
    if ($userId <= 0) throw new InvalidArgumentException('مستخدم الحركة غير صالح.');

    $cashAccountId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
    if ($cashAccountId <= 0) throw new RuntimeException('حساب الصندوق 1000 غير مربوط في إعدادات المحاسبة.');

    $accounts = $db->prepare("SELECT id, code, name, type, currency, is_active FROM accounts WHERE id IN (?, ?) FOR UPDATE");
    $accounts->execute([$cashAccountId, $counterAccountId]);
    $rows = [];
    foreach ($accounts->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[(int)$row['id']] = $row;
    $cash = $rows[$cashAccountId] ?? null;
    $counter = $rows[$counterAccountId] ?? null;
    if (!$cash || !(int)$cash['is_active'] || $cash['type'] !== 'asset' || normalizeArabicDigits($cash['code']) !== '1000') {
        throw new RuntimeException('حساب الصندوق النشط 1000 غير موجود أو غير مضبوط.');
    }
    if (!$counter || !(int)$counter['is_active']) throw new RuntimeException('اختر حساب مقابل نشطاً.');
    if ((int)$counter['id'] === $cashAccountId) throw new RuntimeException('لا يمكن اختيار الصندوق نفسه كحساب مقابل.');
    $cashCurrency = strtoupper(trim((string)($cash['currency'] ?? '')));
    if ($cashCurrency === '') $cashCurrency = 'YER';
    if ($cashCurrency !== 'YER') throw new RuntimeException('عملة حساب الصندوق يجب أن تكون YER (ريال يمني).');
    $counterCurrency = strtoupper(trim((string)($counter['currency'] ?? '')));
    if ($counterCurrency === '') $counterCurrency = 'YER';
    if ($counterCurrency !== $cashCurrency) throw new RuntimeException('يجب أن تطابق عملة الحساب المقابل عملة الصندوق (YER).');
    if (!in_array($counter['type'], ['asset','liability','equity','revenue'], true)) {
        throw new RuntimeException('نوع الحساب المقابل غير مدعوم.');
    }
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('المبلغ بعد التقريب يجب أن يكون أكبر من صفر.');
    $balanceBefore = round(getChartAccountBalance($db, $cashAccountId, 'asset'), 2);
    if ($direction === 'cash_withdraw' && $amount > $balanceBefore + 0.0001) {
        throw new RuntimeException('الرصيد النقدي غير كافٍ للسحب. الرصيد الحالي ' . number_format(max(0, $balanceBefore), 2, '.', ',') . ' ريال يمني.');
    }
    $description = $direction === 'cash_deposit' ? 'إيداع نقدي في الصندوق' : 'سحب نقدي من الصندوق';
    $note = trim($note);
    if ($note !== '') $description .= ' — ' . mb_substr($note, 0, 170, 'UTF-8');

    $entryId = create_journal_entry($db, date('Y-m-d'), $description, [
        ['account_id' => $cashAccountId, 'type' => $direction === 'cash_deposit' ? 'debit' : 'credit', 'amount' => $amount],
        ['account_id' => $counterAccountId, 'type' => $direction === 'cash_deposit' ? 'credit' : 'debit', 'amount' => $amount],
    ], $direction, null, $userId);

    $cashTransactionType=$direction==='cash_deposit'?'in':'out';
    $cashTransaction=$db->prepare('INSERT INTO cash_transactions (amount,type,description,created_by) VALUES (?,?,?,?)');
    $cashTransaction->execute([$amount,$cashTransactionType,$description,$userId]);
    $cashTransactionId=(int)$db->lastInsertId();
    if($cashTransactionId<1)throw new RuntimeException('تعذر إنشاء سجل حركة الصندوق.');

    $balanceAfter = round(getChartAccountBalance($db, $cashAccountId, 'asset'), 2);
    $db->prepare('UPDATE journal_entries SET source_id = ? WHERE id = ?')->execute([$cashTransactionId, $entryId]);
    return ['entry_id' => $entryId, 'cash_account_id' => $cashAccountId, 'counter_account_id' => $counterAccountId,
        'cash_transaction_id'=>$cashTransactionId,'description' => $description, 'balance_before' => $balanceBefore, 'balance_after' => $balanceAfter, 'amount' => $amount];
}

/** Build the balanced universal-transfer lines and enforce funds only for asset sources. */
function yamanBuildUniversalTransferJournalLines(int $fromAccountId, string $fromNature, int $toAccountId, string $toNature, float $amount, float $sourceBalance): array
{
    $allowedNatures = ['asset', 'liability', 'equity', 'revenue'];
    if (!in_array($fromNature, $allowedNatures, true) || !in_array($toNature, $allowedNatures, true)) {
        throw new RuntimeException('يجب أن يكون الحساب المصدر والهدف من الأصول أو الخصوم أو حقوق الملكية أو الإيرادات.');
    }
    if ($fromNature === 'asset' && $sourceBalance + 0.0005 < $amount) {
        throw new RuntimeException('الرصيد في الحساب المصدر غير كافٍ.');
    }
    return [
        ['account_id' => $toAccountId, 'type' => 'debit', 'amount' => round($amount, 2)],
        ['account_id' => $fromAccountId, 'type' => 'credit', 'amount' => round($amount, 2)],
    ];
}

/**
 * True once the nullable bank_accounts.chart_account_id column exists (P3 migration run).
 * Until then the code behaves as if no bank is linked.
 */
function bankChartLinkColumn(PDO $db): ?string
{
    static $column = null;
    static $checked = false;
    if (!$checked) {
        $stmt = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_accounts' AND COLUMN_NAME IN ('chart_account_id', 'account_id') ORDER BY FIELD(COLUMN_NAME, 'chart_account_id', 'account_id') LIMIT 1");
        $found = $stmt->fetchColumn();
        $column = $found ? (string)$found : null;
        $checked = true;
    }
    return $column;
}

function bankChartLinkColumnExists(PDO $db): bool
{
    return bankChartLinkColumn($db) !== null;
}

/**
 * Id of the chart account for code 1202 (بنك), the fallback for unlinked banks.
 */
function fallbackBankChartAccountId(PDO $db): int
{
    $stmt = $db->prepare("SELECT id FROM accounts WHERE code = ? LIMIT 1");
    $stmt->execute(['1202']);
    $id = $stmt->fetchColumn();
    if (!$id) {
        throw new Exception('حساب بنك 1202 غير موجود في دليل الحسابات.');
    }
    return (int)$id;
}

/**
 * Chart account a bank side posts to: its linked account, else 1202.
 */
function resolveBankChartAccountId(PDO $db, int $bank_id): int
{
    $linked = getLinkedBankChartAccountId($db, $bank_id);
    if ($linked !== null) return $linked;
    return fallbackBankChartAccountId($db);
}

function getLinkedBankChartAccountId(PDO $db, int $bank_id): ?int
{
    $column = bankChartLinkColumn($db);
    if ($column === null) return null;
    $stmt = $db->prepare("SELECT `$column` FROM bank_accounts WHERE id = ?");
    $stmt->execute([$bank_id]);
    $linked = $stmt->fetchColumn();
    return $linked ? (int)$linked : null;
}
