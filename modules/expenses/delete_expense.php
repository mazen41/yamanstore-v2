<?php
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
yaman_setup_gate_response($db, true);
yaman_csrf_require_post();
if (!hasPermission($_SESSION['user_id'], 'expenses', 'delete')) {
    http_response_code(403);
    exit('ليس لديك صلاحية إلغاء المصروفات.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('طريقة الطلب غير مسموحة.'); }

$id = filter_input(INPUT_POST, 'expense_id', FILTER_VALIDATE_INT);
try {
    if (!$id) throw new RuntimeException('رقم المصروف غير صالح.');
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM expenses WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$expense) throw new RuntimeException('المصروف غير موجود.');
    if (!empty($expense['customer_id'])) throw new RuntimeException('لا يمكن إلغاء مصروف مرتبط بتسوية عميل من هذه الشاشة. استخدم إجراء رد المبلغ المخصص.');

    if ($expense['status'] === 'approved' || $expense['status'] === 'paid') {
        reverse_latest_journal_entry_by_source($db, 'expenses', (int)$id, date('Y-m-d'), 'عكس مصروف ' . $expense['expense_number'], (int)$_SESSION['user_id']);
        $amount = (float)$expense['amount'];
        if ($expense['payment_method'] === 'bank_transfer' && !empty($expense['bank_account_id'])) {
            $bank = $db->prepare('SELECT current_balance FROM bank_accounts WHERE id = ? FOR UPDATE');
            $bank->execute([(int)$expense['bank_account_id']]);
            $before = $bank->fetchColumn();
            if ($before === false) throw new RuntimeException('الحساب البنكي المرتبط بالمصروف غير موجود.');
            $after = (float)$before + $amount;
            $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$after, (int)$expense['bank_account_id']]);
            $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'deposit', ?, ?, ?, ?, ?)")
                ->execute([(int)$expense['bank_account_id'], $amount, $before, $after, 'عكس مصروف ' . $expense['expense_number'], $_SESSION['user_id']]);
        } elseif ($expense['payment_method'] === 'cash') {
            $cash = $db->prepare("SELECT id, current_balance FROM bank_accounts WHERE bank_name = 'الصندوق' AND is_active = 1 ORDER BY id LIMIT 1 FOR UPDATE");
            $cash->execute();
            $row = $cash->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $after = (float)$row['current_balance'] + $amount;
                $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$after, $row['id']]);
            }
        }
    }
    $db->prepare("UPDATE expenses SET status = 'rejected', updated_at = NOW() WHERE id = ?")->execute([$id]);
    $db->commit();
    $_SESSION['success_message'] = 'تم إلغاء المصروف مع حفظ سجل العملية وعكس القيد المالي.';
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('expense cancellation failed: ' . $e->getMessage());
    $_SESSION['error_message'] = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر إلغاء المصروف. راجع سجل الأخطاء.';
}
header('Location: index.php');
exit();
