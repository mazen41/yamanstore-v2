<?php
// /includes/accounting_functions.php
require_once __DIR__ . '/accounting_setup.php';

function get_accounting_setting(PDO $db, string $key) {
    $stmt = $db->prepare('SELECT setting_value FROM accounting_settings WHERE setting_key = ?');
    $stmt->execute([$key]);
    return $stmt->fetchColumn();
}

/** Create a balanced journal entry inside the caller's transaction. */
function create_journal_entry(PDO $db, string $entry_date, string $description, array $items, string $source_module, ?int $source_id, int $created_by): int
{
    if (!$items) throw new Exception('Journal entry must have at least one item.');
    if (!in_array($source_module, ['opening_balance','year_close'], true)) yaman_require_accounting_setup($db);
    if ($source_module === 'opening_balance') {
        $mapping = $db->query("SELECT setting_value FROM accounting_settings WHERE setting_key='default_owner_equity_id'")->fetchColumn();
        $equityId = filter_var($mapping, FILTER_VALIDATE_INT);
        if (!$equityId) throw new RuntimeException('حدد حساب رأس المال الصحيح في إعدادات الربط المحاسبي أولاً.');
        $equity = $db->prepare("SELECT type,is_active FROM accounts WHERE id=?");
        $equity->execute([(int)$equityId]);
        $equityAccount = $equity->fetch(PDO::FETCH_ASSOC);
        if (!$equityAccount || !(int)$equityAccount['is_active'] || $equityAccount['type'] !== 'equity') throw new RuntimeException('حساب موازنة الأرصدة الافتتاحية غير صالح.');
        $otherLineCount = 0;
        $account = $db->prepare("SELECT type,is_active FROM accounts WHERE id=?");
        foreach ($items as $item) {
            $accountId = (int)$item['account_id'];
            $account->execute([$accountId]);
            $row = $account->fetch(PDO::FETCH_ASSOC);
            if (!$row || !(int)$row['is_active']) throw new RuntimeException('يجب أن تكون جميع حسابات القيد الافتتاحي نشطة.');
            if ($accountId === (int)$equityId) {
                continue;
            }
            $expectedSide = $row['type'] === 'asset' ? 'debit' : (in_array($row['type'], ['liability','equity'], true) ? 'credit' : '');
            if ($expectedSide === '' || $item['type'] !== $expectedSide) throw new RuntimeException('الأصل يسجل مديناً والالتزام أو حقوق الملكية تسجل دائناً في الأرصدة الافتتاحية.');
            $otherLineCount++;
        }
        if ($otherLineCount < 1) throw new RuntimeException('أضف رصيداً افتتاحياً واحداً على الأقل بجانب حساب حقوق الملكية المستخدم للموازنة.');
    }
    if (!in_array($source_module, ['year_close','year_close_reversal'], true)) {
        try {
            $period = $db->prepare('SELECT close_date FROM accounting_period_closures WHERE close_date >= ? ORDER BY close_date DESC LIMIT 1 FOR UPDATE');
            $period->execute([$entry_date]);
            $closedThrough = $period->fetchColumn();
            if ($closedThrough) throw new Exception('الفترة المحاسبية مقفلة حتى ' . $closedThrough . '؛ لا يمكن إضافة قيد بتاريخ أقدم أو مساوٍ لها.');
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1146) throw new Exception('جدول إقفال الفترات غير جاهز. طبّق ترحيل accounting_period_closures أولاً.');
            throw $e;
        }
    }

    $debit = 0.0; $credit = 0.0;
    foreach ($items as $item) {
        if (!isset($item['account_id'], $item['type'], $item['amount']) || !in_array($item['type'], ['debit','credit'], true) || (float)$item['amount'] < 0) {
            throw new Exception('Invalid journal line.');
        }
        if ($item['type'] === 'debit') $debit += (float)$item['amount']; else $credit += (float)$item['amount'];
    }
    if (abs($debit - $credit) > 0.01) throw new Exception('Journal entry is not balanced. Debits: ' . number_format($debit, 2) . ', Credits: ' . number_format($credit, 2));

    try {
        $number = strtoupper(substr($source_module, 0, 3)) . '-' . date('Ymd') . '-' . bin2hex(random_bytes(5));
        $entry = $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id, created_by, transaction_number) VALUES (?, ?, ?, ?, ?, ?)');
        $entry->execute([$entry_date, $description, $source_module, $source_id, $created_by, $number]);
        $entryId = (int)$db->lastInsertId();
        $line = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
        foreach ($items as $item) if ((float)$item['amount'] > 0) $line->execute([$entryId, (int)$item['account_id'], $item['type'], (float)$item['amount']]);
        return $entryId;
    } catch (PDOException $e) {
        throw new Exception('Database error during journal entry creation: ' . $e->getMessage(), 0, $e);
    }
}

/** Legacy hard-delete helper; use reverse_latest_journal_entry_by_source for edits. */
function delete_journal_entry_by_source(PDO $db, string $source_module, int $source_id): bool {
    if (!$source_module || !$source_id) return false;
    try {
        $stmt = $db->prepare('SELECT id FROM journal_entries WHERE source_module = ? AND source_id = ?');
        $stmt->execute([$source_module, $source_id]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) return false;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM journal_entry_items WHERE entry_id IN ($marks)")->execute($ids);
        $delete = $db->prepare('DELETE FROM journal_entries WHERE source_module = ? AND source_id = ?');
        $delete->execute([$source_module, $source_id]);
        return $delete->rowCount() > 0;
    } catch (PDOException $e) {
        error_log('Failed to delete journal entry: ' . $e->getMessage());
        throw new Exception('Database error during journal entry deletion.', 0, $e);
    }
}

/** Preserve the audit trail and reverse only the most recent source entry. */
function reverse_latest_journal_entry_by_source(PDO $db, string $source_module, int $source_id, string $entry_date, string $description, int $created_by): ?int
{
    $stmt = $db->prepare('SELECT id FROM journal_entries WHERE source_module = ? AND source_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $stmt->execute([$source_module, $source_id]);
    $entryId = (int)$stmt->fetchColumn();
    if ($entryId <= 0) return null;
    $lines = $db->prepare('SELECT account_id, type, amount FROM journal_entry_items WHERE entry_id = ? ORDER BY id');
    $lines->execute([$entryId]);
    $reversal = [];
    foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $reversal[] = ['account_id' => (int)$line['account_id'], 'type' => $line['type'] === 'debit' ? 'credit' : 'debit', 'amount' => (float)$line['amount']];
    }
    if (!$reversal) throw new Exception('القيد الأصلي لا يحتوي تفاصيل ولا يمكن عكسه بأمان.');
    return create_journal_entry($db, $entry_date, $description, $reversal, $source_module . '_reversal', $entryId, $created_by);
}

function get_account_type(PDO $db, int $account_id): ?string {
    $stmt = $db->prepare('SELECT type FROM accounts WHERE id = ?');
    $stmt->execute([$account_id]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}
