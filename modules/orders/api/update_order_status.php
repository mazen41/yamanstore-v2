<?php
/**
 * API Endpoint: Update Customer Order Status
 * Path: /modules/orders/api/update_order_status.php
 * FINAL CORRECTION:
 * - Inserts the Arabic status name (status_name_ar) into the history table's `status` column.
 * - Creates the readable note in the `notes` column.
 */
session_start();
header('Content-Type: application/json');

require_once '../../../config/database.php';
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/csrf.php';
require_once '../../../includes/accounting_functions.php';
yaman_csrf_require_post();

// --- 1. SECURITY & PERMISSIONS ---
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit();
}

$user_id = $_SESSION['user_id'];
if (!hasPermission($user_id, 'orders', 'edit')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لتعديل الطلبات.']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit();
}
yaman_setup_gate_response($db, true);

// --- 2. INPUT & VALIDATION ---
try {
    $input = json_decode(file_get_contents('php://input'), true);

    $order_id = intval($input['order_id'] ?? 0);
    $new_status_key = trim($input['status'] ?? '');

    if (empty($order_id) || empty($new_status_key)) {
        throw new Exception('معرف الطلب أو الحالة مفقود.');
    }

    // Validate the new status key and get its Arabic name at the same time
    $stmt = $db->prepare("SELECT status_name_ar FROM customer_order_statuses WHERE status_key = ?");
    $stmt->execute([$new_status_key]);
    $new_status_name_ar = $stmt->fetchColumn();
    if (!$new_status_name_ar) {
        throw new Exception('الحالة المحددة غير صالحة.');
    }

    // --- 3. DATABASE TRANSACTION ---
    $db->beginTransaction();

    // Get the current (old) status key from the main order table
    $old_status_stmt = $db->prepare("SELECT status, order_number, paid_amount FROM customer_orders WHERE id = ? FOR UPDATE");
    $old_status_stmt->execute([$order_id]);
    $order_row = $old_status_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order_row) throw new Exception('الطلب غير موجود.');
    $old_status_key = $order_row['status'];

    // Proceed only if the status is actually different
    if ($old_status_key !== $new_status_key) {

        $is_cancellation = (bool)preg_match('/cancel|cancell|ملغ|إلغاء|الغاء/iu', $new_status_key . ' ' . $new_status_name_ar);
        if ($is_cancellation) {
            // Reverse the original order posting instead of deleting it, keeping
            // the audit trail intact and preventing a cancelled invoice from
            // remaining due. Collected funds become a customer credit balance.
            $already_reversed = $db->prepare("SELECT id FROM journal_entries WHERE source_module = 'order_cancel_reversal' AND source_id = ? LIMIT 1 FOR UPDATE");
            $already_reversed->execute([$order_id]);
            $reversal_exists = (bool)$already_reversed->fetchColumn();

            $original_lines = $db->prepare("SELECT jei.account_id, jei.type, jei.amount
                FROM journal_entries je
                JOIN journal_entry_items jei ON jei.entry_id = je.id
                WHERE je.id = (
                    SELECT active_entry.id
                    FROM journal_entries active_entry
                    WHERE active_entry.source_module = 'orders'
                      AND active_entry.source_id = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM journal_entries superseding
                          WHERE superseding.source_module = 'orders_reversal'
                            AND superseding.source_id = active_entry.id
                      )
                    ORDER BY active_entry.id DESC
                    LIMIT 1
                )");
            $original_lines->execute([$order_id]);
            $reversal_items = [];
            foreach ($original_lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $reversal_items[] = [
                    'account_id' => (int)$line['account_id'],
                    'type' => $line['type'] === 'debit' ? 'credit' : 'debit',
                    'amount' => (float)$line['amount'],
                ];
            }

            $paid_amount = max(0, (float)$order_row['paid_amount']);
            if ($paid_amount > 0.009 && !$reversal_exists) {
                $ar_id = get_accounting_setting($db, 'default_accounts_receivable_id');
                $customer_credit_id = get_accounting_setting($db, 'default_customer_deposit_liability_id');
                if (empty($ar_id) || empty($customer_credit_id)) {
                    throw new Exception('لا يمكن إلغاء طلب عليه دفعات قبل ربط حسابات العملاء المستحقة وحساب رصيد العميل في إعدادات المحاسبة.');
                }
                $reversal_items[] = ['account_id' => (int)$ar_id, 'type' => 'debit', 'amount' => $paid_amount];
                $reversal_items[] = ['account_id' => (int)$customer_credit_id, 'type' => 'credit', 'amount' => $paid_amount];
            }

            if ($reversal_items && !$reversal_exists) {
                create_journal_entry(
                    $db,
                    date('Y-m-d'),
                    'عكس إلغاء الطلب #' . $order_row['order_number'],
                    $reversal_items,
                    'order_cancel_reversal',
                    $order_id,
                    $user_id
                );
            }
            $db->prepare("UPDATE customer_invoices SET status = 'cancelled', updated_at = NOW() WHERE order_id = ?")->execute([$order_id]);
        }
        
        // Step 1: Update the main `customer_orders` table.
        // THIS MUST USE THE `status_key` FOR THE APPLICATION TO WORK CORRECTLY.
        $update_stmt = $db->prepare("UPDATE customer_orders SET status = ?, updated_at = NOW() WHERE id = ?");
        if (!$update_stmt->execute([$new_status_key, $order_id])) {
            throw new Exception('فشل تحديث حالة الطلب.');
        }

        // Step 2: Get the Arabic name for the OLD status to build our note
        $old_status_name_ar = $old_status_key; // Default to the key if not found
        if (!empty($old_status_key)) {
            $old_name_stmt = $db->prepare("SELECT status_name_ar FROM customer_order_statuses WHERE status_key = ?");
            $old_name_stmt->execute([$old_status_key]);
            $fetched_old_name = $old_name_stmt->fetchColumn();
            if ($fetched_old_name) {
                $old_status_name_ar = $fetched_old_name;
            }
        } else {
            $old_status_name_ar = 'لا يوجد'; // Text for when there was no previous status
        }
        
        // Step 3: Create the human-readable note in Arabic
        $note_text = "تم تغيير الحالة من '{$old_status_name_ar}' إلى '{$new_status_name_ar}'.";

        // Step 4: Insert the record into the history table
        $history_stmt = $db->prepare(
            "INSERT INTO order_state_history (order_id, status, changed_by_id, notes, created_at) 
             VALUES (?, ?, ?, ?, NOW())"
        );
        
        // *** THE ONLY CHANGE IS IN THIS LINE ***
        // We now pass the Arabic name ($new_status_name_ar) to be inserted into the history table's 'status' column.
        if (!$history_stmt->execute([$order_id, $new_status_name_ar, $user_id, $note_text])) {
            throw new Exception('فشل تسجيل سجل الحالة.');
        }
    }

    // Commit the transaction
    $db->commit();

    echo json_encode(['success' => true, 'message' => 'تم تحديث حالة الطلب بنجاح.']);

} catch (Exception $e) {
    // If anything goes wrong, roll back the transaction
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>
