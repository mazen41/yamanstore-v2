<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/order_credit_transfer_helpers.php';
require_once '../../includes/csrf.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('طريقة الطلب غير مسموحة.');
}
yaman_csrf_require_post();
yaman_setup_gate_response($db);

// Enforce permission: only users with payments_edit can delete
if (!hasPermission($_SESSION['user_id'], 'payments', 'edit')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لحذف المدفوعات';
    header('Location: index.php');
    exit();
}

$payment_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

if ($payment_id <= 0) {
    header('Location: index.php');
    exit();
}

try {
    // Audit table for deleted payments (same pattern as deleted_orders_log).
    // DDL runs before the transaction: MySQL implicitly commits DDL.
    $db->exec("CREATE TABLE IF NOT EXISTS deleted_payments_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        payment_id INT NOT NULL,
        payment_number VARCHAR(50) NOT NULL DEFAULT '',
        customer_id INT NULL,
        invoice_id INT NULL,
        source_order_id INT NULL,
        amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        payment_method VARCHAR(50) NOT NULL DEFAULT '',
        journal_entry_ids TEXT NOT NULL,
        reversal_entry_ids TEXT NOT NULL,
        deleted_by INT NOT NULL,
        deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_deleted_payments_payment (payment_id),
        KEY idx_deleted_payments_date (deleted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->beginTransaction();

    // Load payment row
    $stmt = $db->prepare("SELECT * FROM customer_payments WHERE id = ? FOR UPDATE");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        $db->rollBack();
        $_SESSION['error_message'] = 'الدفعة غير موجودة';
        header('Location: index.php');
        exit();
    }

    $invoice_id      = $payment['invoice_id'] ?? null;
    $bank_account_id = $payment['payment_method'] === 'transfer' ? ($payment['bank_account_id'] ?? null) : null;
    $customer_card_id = $payment['payment_method'] === 'customer_card' ? ($payment['customer_card_id'] ?? null) : null;
    $amount          = (float)($payment['amount'] ?? 0);

    // Check if the payment is linked to an invoice
    if (!empty($invoice_id)) {
        // ===================================================================
        // START: *** NEW LOGIC TO UPDATE ORDER'S PAID AMOUNT ***
        // ===================================================================
        // 1) Find the order associated with the invoice
        $order_stmt = $db->prepare("SELECT order_id FROM customer_invoices WHERE id = ?");
        $order_stmt->execute([$invoice_id]);
        $order_id = $order_stmt->fetchColumn();

        // 2) If an order is found and the payment amount is > 0, decrease the order's paid_amount
        if ($order_id && $amount > 0) {
            // Use GREATEST(0, ...) to prevent paid_amount from ever being negative
            $update_order_stmt = $db->prepare(
                "UPDATE customer_orders 
                 SET paid_amount = GREATEST(0, COALESCE(paid_amount, 0) - ?) 
                 WHERE id = ?"
            );
            $update_order_stmt->execute([$amount, $order_id]);
        }
        // ===================================================================
        // END: *** NEW LOGIC TO UPDATE ORDER'S PAID AMOUNT ***
        // ===================================================================

        // 3) Reverse effect on invoice status
        // Get invoice total
        $inv_stmt = $db->prepare('SELECT total_amount FROM customer_invoices WHERE id = ? FOR UPDATE');
        $inv_stmt->execute([$invoice_id]);
        $invoice_total = $inv_stmt->fetchColumn();

        if ($invoice_total !== false) {
            // Sum payments excluding this one
            $paid_stmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ? AND id <> ?');
            $paid_stmt->execute([$invoice_id, $payment_id]);
            $total_paid = (float)$paid_stmt->fetchColumn();

            $new_status = 'pending';
            if ($total_paid <= 0) {
                $new_status = 'pending';
            } elseif ($total_paid + 0.001 >= $invoice_total) {
                $new_status = 'paid';
            } else {
                $new_status = 'partially_paid';
            }

            $update_inv = $db->prepare('UPDATE customer_invoices SET status = ?, updated_at = NOW() WHERE id = ?');
            $update_inv->execute([$new_status, $invoice_id]);
        }
    }

    // 4) Reverse bank account balance for transfer
    if (!empty($bank_account_id) && $amount > 0) {
        $bank_stmt = $db->prepare('SELECT current_balance, currency FROM bank_accounts WHERE id = ? AND is_active = 1 FOR UPDATE');
        $bank_stmt->execute([$bank_account_id]);
        $bank = $bank_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$bank) { $bank = ['current_balance' => $amount]; }
        $bank_before = (float)$bank['current_balance'];
        $bank_after = $bank_before - $amount;
        $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$bank_after, $bank_account_id]);
        $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)")
            ->execute([$bank_account_id, $amount, $bank_before, $bank_after, 'عكس حذف دفعة ' . $payment['payment_number'], $_SESSION['user_id']]);
    }

    if (!empty($customer_card_id) && $amount > 0) {
        $card_stmt = $db->prepare('SELECT current_balance FROM customer_cards WHERE id = ? FOR UPDATE');
        $card_stmt->execute([$customer_card_id]);
        $card_before = $card_stmt->fetchColumn();
        if ($card_before === false) $card_before = 0;
        $card_after = (float)$card_before + $amount;
        $db->prepare("UPDATE customer_cards SET current_balance = ?, status = 'active' WHERE id = ?")->execute([$card_after, $customer_card_id]);
        $db->prepare("INSERT INTO customer_card_transactions (card_id, transaction_type, amount, description, reference_id, created_by) VALUES (?, 'load', ?, ?, ?, ?)")
            ->execute([$customer_card_id, $amount, 'إرجاع قيمة الدفعة المحذوفة ' . $payment['payment_number'], $payment_id, $_SESSION['user_id']]);
    }

    if ($payment['payment_method'] === 'cash' && $amount > 0) {
        yamanPostCashMovement($db, $amount, 'out', 'عكس حذف دفعة ' . $payment['payment_number'], (int)$_SESSION['user_id']);
    }
    
    // 5) Reverse the payment's journal entry instead of deleting it, so the
    // audit trail survives and every account nets to zero (e.g. cash payment
    // Dr1000/Cr1100 reverses as Dr1100/Cr1000; no orphan 1000/1100 balance).
    // Only *active* entries are reversed: after an edit the chain is
    // original -> reversal -> corrected entry, and reversing the corrected
    // (active) entry alone nets the whole chain to zero. Reversing an
    // already-reversed entry again would double-count.
    // NOTE: subledger mirrors above (bank/card/cash) run before this reversal
    // on purpose: yamanPostCashMovement checks the pre-reversal ledger
    // balance and syncs the cash mirror from it.
    $jeAll = $db->prepare("SELECT id FROM journal_entries WHERE source_module = 'payments' AND source_id = ? ORDER BY id");
    $jeAll->execute([$payment_id]);
    $journalEntryIds = array_map('intval', $jeAll->fetchAll(PDO::FETCH_COLUMN));

    $jeActive = $db->prepare(
        "SELECT je.id FROM journal_entries je
         WHERE je.source_module = 'payments' AND je.source_id = ?
           AND NOT EXISTS (
               SELECT 1 FROM journal_entries r
               WHERE r.source_module = 'payments_reversal' AND r.source_id = je.id
                 AND NOT EXISTS (
                     SELECT 1 FROM journal_entries rr
                     WHERE rr.source_module = 'payments_reversal_reversal' AND rr.source_id = r.id
                 )
           )
         ORDER BY je.id FOR UPDATE"
    );
    $jeActive->execute([$payment_id]);
    $reversalEntryIds = [];
    foreach (array_map('intval', $jeActive->fetchAll(PDO::FETCH_COLUMN)) as $entryId) {
        $linesStmt = $db->prepare('SELECT account_id, type, amount FROM journal_entry_items WHERE entry_id = ? ORDER BY id');
        $linesStmt->execute([$entryId]);
        $reversalLines = [];
        foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $reversalLines[] = [
                'account_id' => (int)$line['account_id'],
                'type' => $line['type'] === 'debit' ? 'credit' : 'debit',
                'amount' => (float)$line['amount'],
            ];
        }
        if (!$reversalLines) {
            throw new RuntimeException('قيد الدفعة فارغ؛ لا يمكن حذفه بأمان.');
        }
        // create_journal_entry rejects an unbalanced reversal.
        $reversalEntryIds[] = create_journal_entry(
            $db,
            date('Y-m-d'),
            'عكس قيد حذف الدفعة ' . ($payment['payment_number'] ?? ('#' . $payment_id)),
            $reversalLines,
            'payments_reversal',
            $entryId,
            (int)$_SESSION['user_id']
        );
    }

    // 6) Delete the payment itself
    $del_stmt = $db->prepare('DELETE FROM customer_payments WHERE id = ?');
    $del_stmt->execute([$payment_id]);

    $source_order_id = (int)($payment['source_order_id'] ?? 0);
    if (!empty($invoice_id)) {
        yaman_recalculate_invoice_and_order_paid($db, (int)$invoice_id, 0);
    }
    if ($source_order_id > 0) {
        $src_inv_stmt = $db->prepare('SELECT id FROM customer_invoices WHERE order_id = ? ORDER BY id DESC LIMIT 1');
        $src_inv_stmt->execute([$source_order_id]);
        $src_inv_id = (int)$src_inv_stmt->fetchColumn();
        yaman_recalculate_invoice_and_order_paid($db, $src_inv_id, $source_order_id);
    }

    // Audit line: what was deleted, which journals it had, and which
    // reversal entries cancelled them. Same transaction as the delete.
    $db->prepare(
        'INSERT INTO deleted_payments_log
            (payment_id, payment_number, customer_id, invoice_id, source_order_id, amount, payment_method, journal_entry_ids, reversal_entry_ids, deleted_by, deleted_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute([
        $payment_id,
        (string)($payment['payment_number'] ?? ''),
        isset($payment['customer_id']) ? (int)$payment['customer_id'] : null,
        !empty($invoice_id) ? (int)$invoice_id : null,
        $source_order_id > 0 ? $source_order_id : null,
        $amount,
        (string)($payment['payment_method'] ?? ''),
        json_encode($journalEntryIds),
        json_encode($reversalEntryIds),
        (int)$_SESSION['user_id'],
    ]);

    $db->commit();

    $_SESSION['success_message'] = 'تم حذف الدفعة وعكس قيدها المحاسبي وتحديث مبلغ الطلب المدفوع بنجاح';

} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Payment deletion failed: ' . $e->getMessage());
    $_SESSION['error_message'] = 'تعذر حذف الدفعة. لم يتم تغيير القيود أو الأرصدة.';
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Payment deletion failed: ' . $e->getMessage());
    $_SESSION['error_message'] = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر حذف الدفعة.';
}

$redirect = in_array($_POST['redirect'] ?? '', ['index.php', 'customer_refund.php'], true) ? $_POST['redirect'] : 'index.php';
header('Location: ' . $redirect);
exit();
