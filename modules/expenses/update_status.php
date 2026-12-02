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
require_once '../../includes/account_helpers.php';
yaman_csrf_require_post();
if (!hasPermission($_SESSION['user_id'], 'expenses', 'edit') && !isUserAdmin($_SESSION['user_id'], $db)) {
    http_response_code(403); echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية تعديل المصروفات.']); exit();
}
yaman_setup_gate_response($db, true);
$id = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT);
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
    $currency = strtoupper((string)($expense['currency'] ?: 'YER'));
    if (!in_array($currency, ['YER','SAR'], true)) throw new RuntimeException('عملة المصروف غير مدعومة.');
    $rate = 1.0;
    if ($currency === 'SAR') {
        $rateStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='exchange_rate_sar_yer'");
        $rateStmt->execute();
        $rate = (float)$rateStmt->fetchColumn();
        if ($rate <= 0) throw new RuntimeException('سعر صرف SAR إلى YER غير مضبوط.');
    }
    $baseAmount = round($amount * $rate, 2);

    if ($wasApproved && !$willApprove) {
        if ($expense['payment_method'] === 'cash') {
            // Sync the mirror before reversing the journal so the helper does
            // not apply the same refund twice to its ledger-derived balance.
            yamanPostCashMovement($db, $amount, 'in', 'عكس مصروف ' . $expense['expense_number'], (int)$_SESSION['user_id']);
        }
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
        }
    } elseif (!$wasApproved && $willApprove) {
        $latest_approval = $db->prepare("SELECT id FROM journal_entries WHERE source_module = 'expenses' AND source_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $latest_approval->execute([(int)$id]);
        $latest_approval_id = (int)$latest_approval->fetchColumn();
        if ($latest_approval_id > 0) {
            $latest_reversal = $db->prepare("SELECT id FROM journal_entries WHERE source_module = 'expenses_reversal' AND source_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $latest_reversal->execute([$latest_approval_id]);
            if (!$latest_reversal->fetchColumn()) {
                throw new RuntimeException('قيد اعتماد المصروف السابق ما زال فعالاً؛ لم يتم إنشاء قيد مكرر.');
            }
        }
        $category = $db->prepare('SELECT ec.category_name, ec.account_id, a.type, a.is_active AS account_active FROM expense_categories ec LEFT JOIN accounts a ON a.id=ec.account_id WHERE ec.id = ? AND ec.is_active = 1');
        $category->execute([(int)$expense['category_id']]);
        $categoryRow = $category->fetch(PDO::FETCH_ASSOC);
        $debitId = (int)($categoryRow['account_id'] ?? 0);
        if (!$debitId || !$categoryRow || $categoryRow['type'] !== 'expense' || !(int)$categoryRow['account_active']) {
            throw new RuntimeException('فئة المصروف «' . ($categoryRow['category_name'] ?? $expense['category_id']) . '» غير مربوطة بحساب مصروف نشط. اربطها أولاً ثم أعد الاعتماد.');
        }
        if ($expense['payment_method'] === 'bank_transfer' && !empty($expense['bank_account_id'])) {
            $bank = $db->prepare('SELECT id, current_balance, currency FROM bank_accounts WHERE id = ? AND is_active = 1 FOR UPDATE');
            $bank->execute([(int)$expense['bank_account_id']]); $bankRow = $bank->fetch(PDO::FETCH_ASSOC);
            if (!$bankRow) throw new RuntimeException('الحساب البنكي غير موجود أو غير نشط.');
            if (strtoupper($bankRow['currency']) !== strtoupper($expense['currency'])) throw new RuntimeException('عملة المصروف لا تطابق عملة الحساب البنكي.');
            $creditId = resolveBankChartAccountId($db, (int)$bankRow['id']);
            if (get_account_type($db, $creditId) !== 'asset') throw new RuntimeException('اربط الحساب البنكي بحساب أصل نشط.');
            $ledgerBalance = getChartAccountBalance($db, $creditId, 'asset');
            if ($ledgerBalance + 0.009 < $baseAmount) throw new RuntimeException('الرصيد المحاسبي في البنك غير كافٍ.');
            $after = (float)$bankRow['current_balance'] - $amount;
            if ($after < -0.009) throw new RuntimeException('رصيد الحساب البنكي غير كافٍ.');
            $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$after, $bankRow['id']]);
            $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)")
                ->execute([$bankRow['id'], $amount, $bankRow['current_balance'], $after, 'مصروف ' . $expense['expense_number'], $_SESSION['user_id']]);
        } else {
            if ($currency !== 'YER') throw new RuntimeException('مصروفات الصندوق تُسجل بالريال اليمني فقط.');
            $creditId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
            if (!$creditId) throw new RuntimeException('حدد حساب الصندوق في إعدادات الربط المحاسبي.');
            yamanPostCashMovement($db, $amount, 'out', 'مصروف ' . $expense['expense_number'], (int)$_SESSION['user_id']);
        }
        $categoryNameStmt = $db->prepare('SELECT category_name FROM expense_categories WHERE id = ?');
        $categoryNameStmt->execute([(int)$expense['category_id']]);
        $categoryName = (string)($categoryNameStmt->fetchColumn() ?: 'مصروف');
        $description = 'مصروف رقم ' . $expense['expense_number'] . ' - ' . $categoryName;
        if (trim((string)($expense['vendor_name'] ?? '')) !== '') $description .= ' - ' . trim((string)$expense['vendor_name']);
        if (trim((string)($expense['description'] ?? '')) !== '') $description .= ' - ' . trim((string)$expense['description']);
        create_journal_entry($db, $expense['expense_date'], $description, [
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
