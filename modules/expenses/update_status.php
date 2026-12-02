<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(401); echo json_encode(['success' => false, 'message' => 'غير مصرح']); exit();
}
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
yaman_csrf_require_post();
if (!hasPermission($_SESSION['user_id'], 'expenses', 'edit')) {
    http_response_code(403); echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية تعديل المصروفات.']); exit();
}
yaman_setup_gate_response($db, true);
$id = filter_input(INPUT_POST, 'expense_id', FILTER_VALIDATE_INT);
$newStatus = (string)($_POST['new_status'] ?? '');
if (!$id || !in_array($newStatus, ['pending','approved','rejected'], true)) {
    http_response_code(422); echo json_encode(['success' => false, 'message' => 'البيانات غير صالحة.']); exit();
}
try {
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM expenses WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$expense) throw new RuntimeException('المصروف غير موجود.');
    if ($expense['status'] === $newStatus) { $db->commit(); echo json_encode(['success' => true]); exit(); }
    $wasApproved = in_array($expense['status'], ['approved','paid'], true);
    $willApprove = $newStatus === 'approved';
    $amount = (float)$expense['amount'];
    if ($amount <= 0) throw new RuntimeException('مبلغ المصروف غير صالح.');

    if ($wasApproved && !$willApprove) {
        $reversal_id = reverse_latest_journal_entry_by_source($db, 'expenses', (int)$id, date('Y-m-d'), 'عكس اعتماد المصروف ' . $expense['expense_number'], (int)$_SESSION['user_id']);
        if (!$reversal_id) throw new RuntimeException('لا يوجد قيد محاسبي لاعتماده سابقاً؛ لم يتم تغيير الحالة.');
        if ($expense['payment_method'] === 'bank_transfer' && !empty($expense['bank_account_id'])) {
            $bank = $db->prepare('SELECT current_balance FROM bank_accounts WHERE id = ? FOR UPDATE');
            $bank->execute([(int)$expense['bank_account_id']]);
            $before = $bank->fetchColumn();
            if ($before === false) throw new RuntimeException('الحساب البنكي غير موجود.');
            $after = (float)$before + $amount;
            $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$after, (int)$expense['bank_account_id']]);
            $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'deposit', ?, ?, ?, ?, ?)")
                ->execute([(int)$expense['bank_account_id'], $amount, $before, $after, 'عكس مصروف ' . $expense['expense_number'], $_SESSION['user_id']]);
        } elseif ($expense['payment_method'] === 'cash') {
            $cash = $db->prepare("SELECT id, current_balance FROM bank_accounts WHERE bank_name = 'الصندوق' AND is_active = 1 ORDER BY id LIMIT 1 FOR UPDATE");
            $cash->execute(); $row = $cash->fetch(PDO::FETCH_ASSOC);
            if ($row) $db->prepare('UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?')->execute([$amount, $row['id']]);
        }
    } elseif (!$wasApproved && $willApprove) {
        $prior_reversal = $db->prepare("SELECT rev.id FROM journal_entries rev JOIN journal_entries original ON rev.source_module = 'expenses_reversal' AND rev.source_id = original.id WHERE original.source_module = 'expenses' AND original.source_id = ? LIMIT 1 FOR UPDATE");
        $prior_reversal->execute([(int)$id]);
        if ($prior_reversal->fetchColumn()) throw new RuntimeException('سبق عكس قيد هذا المصروف؛ راجع الحسابات قبل إعادة اعتماده.');
        $category = $db->prepare('SELECT account_id FROM expense_categories WHERE id = ? AND is_active = 1');
        $category->execute([(int)$expense['category_id']]);
        $debitId = (int)$category->fetchColumn();
        if (!$debitId) throw new RuntimeException('اربط فئة المصروف بحساب محاسبي أولاً.');
        if ($expense['payment_method'] === 'bank_transfer' && !empty($expense['bank_account_id'])) {
            $bank = $db->prepare('SELECT id, current_balance, account_id, currency FROM bank_accounts WHERE id = ? AND is_active = 1 FOR UPDATE');
            $bank->execute([(int)$expense['bank_account_id']]); $bankRow = $bank->fetch(PDO::FETCH_ASSOC);
            if (!$bankRow || empty($bankRow['account_id'])) throw new RuntimeException('اربط الحساب البنكي بحساب محاسبي أولاً.');
            if (strtoupper($bankRow['currency']) !== strtoupper($expense['currency'])) throw new RuntimeException('عملة المصروف لا تطابق عملة الحساب البنكي.');
            $creditId = (int)$bankRow['account_id'];
            $after = (float)$bankRow['current_balance'] - $amount;
            if ($after < -0.009) throw new RuntimeException('رصيد الحساب البنكي غير كافٍ.');
            $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$after, $bankRow['id']]);
            $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)")
                ->execute([$bankRow['id'], $amount, $bankRow['current_balance'], $after, 'مصروف ' . $expense['expense_number'], $_SESSION['user_id']]);
        } else {
            $creditId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
            if (!$creditId) throw new RuntimeException('حدد حساب الصندوق في إعدادات الربط المحاسبي.');
        }
        $rate = 1.0;
        if ($expense['currency'] !== 'YER') {
            if ($expense['currency'] !== 'SAR') throw new RuntimeException('عملة المصروف غير مدعومة.');
            $key = 'exchange_rate_sar_yer';
            $rateStmt = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
            $rateStmt->execute([$key]); $rate = (float)$rateStmt->fetchColumn();
            if ($rate <= 0) throw new RuntimeException('سعر صرف العملة غير مضبوط.');
        }
        $baseAmount = round($amount * $rate, 2);
        create_journal_entry($db, $expense['expense_date'], 'مصروف ' . $expense['expense_number'], [
            ['account_id' => $debitId, 'type' => 'debit', 'amount' => $baseAmount],
            ['account_id' => $creditId, 'type' => 'credit', 'amount' => $baseAmount],
        ], 'expenses', (int)$id, (int)$_SESSION['user_id']);
    }
    $db->prepare('UPDATE expenses SET status = ?, approved_by = ?, approved_at = CASE WHEN ? = \'approved\' THEN NOW() ELSE approved_at END WHERE id = ?')
        ->execute([$newStatus, $willApprove ? $_SESSION['user_id'] : $expense['approved_by'], $newStatus, $id]);
    $db->commit();
    echo json_encode(['success' => true, 'message' => 'تم تحديث الحالة والقيود المالية.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('expense status update failed: ' . $e->getMessage());
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'تعذر تحديث الحالة.'], JSON_UNESCAPED_UNICODE);
}
