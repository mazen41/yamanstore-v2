<?php

require_once __DIR__ . '/accounting_functions.php';

/**
 * Ensure customer_payments supports source_order_id and 'order_transfer'.
 */
function yaman_ensure_payment_source_order_schema(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $colStmt = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'customer_payments' AND column_name = 'source_order_id'");
    if ((int)$colStmt->fetchColumn() === 0) {
        $db->exec("ALTER TABLE customer_payments ADD COLUMN source_order_id INT NULL AFTER invoice_id");
    }
    $enumStmt = $db->query("SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'customer_payments' AND column_name = 'payment_method'");
    $colType = (string)$enumStmt->fetchColumn();
    if ($colType !== '' && strpos($colType, "'order_transfer'") === false) {
        $db->exec("ALTER TABLE customer_payments MODIFY COLUMN payment_method ENUM('cash','transfer','credit_card','customer_card','check','other','order_transfer') NOT NULL DEFAULT 'cash'");
    }
    $checked = true;
}

/**
 * Recalculate an invoice's paid_amount, remaining_amount, and status from customer_payments,
 * and recalculate its parent order's paid_amount (incoming payments minus outgoing order transfers).
 */
function yaman_recalculate_invoice_and_order_paid(PDO $db, int $invoiceId, int $orderId = 0): void
{
    if ($invoiceId > 0) {
        $invStmt = $db->prepare("SELECT total_amount, order_id, status FROM customer_invoices WHERE id = ? FOR UPDATE");
        $invStmt->execute([$invoiceId]);
        $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
        if ($inv) {
            if ($orderId <= 0) {
                $orderId = (int)($inv['order_id'] ?? 0);
            }
            $paidStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE invoice_id = ?");
            $paidStmt->execute([$invoiceId]);
            $invPaid = round((float)$paidStmt->fetchColumn(), 2);

            $outStmt = $orderId > 0
                ? $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE source_order_id = ?")
                : null;
            $outgoing = 0.0;
            if ($outStmt) {
                $outStmt->execute([$orderId]);
                $outgoing = round((float)$outStmt->fetchColumn(), 2);
            }
            $netInvPaid = round(max(0.0, $invPaid - $outgoing), 2);
            $invTotal = round((float)($inv['total_amount'] ?? 0), 2);

            $newStatus = $inv['status'];
            if ($inv['status'] !== 'cancelled') {
                if ($netInvPaid <= 0) {
                    $newStatus = 'pending';
                } elseif ($netInvPaid >= ($invTotal - 0.01)) {
                    $newStatus = 'paid';
                } else {
                    $newStatus = 'partially_paid';
                }
            }
            $db->prepare("UPDATE customer_invoices SET paid_amount = ?, remaining_amount = GREATEST(0, total_amount - ?), status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$netInvPaid, $netInvPaid, $newStatus, $invoiceId]);
        }
    }

    if ($orderId > 0) {
        $inStmt = $db->prepare("
            SELECT COALESCE(SUM(cp.amount), 0)
            FROM customer_payments cp
            JOIN customer_invoices ci ON cp.invoice_id = ci.id
            WHERE ci.order_id = ?
        ");
        $inStmt->execute([$orderId]);
        $inSum = round((float)$inStmt->fetchColumn(), 2);

        $outStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE source_order_id = ?");
        $outStmt->execute([$orderId]);
        $outSum = round((float)$outStmt->fetchColumn(), 2);

        $netOrderPaid = round(max(0.0, $inSum - $outSum), 2);
        $db->prepare("UPDATE customer_orders SET paid_amount = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$netOrderPaid, $orderId]);
    }
}

/**
 * Reverse all outgoing credit transfers whose source_order_id = $sourceOrderId.
 * Returns total amount restored back to $sourceOrderId.
 */
function yaman_reverse_outgoing_order_transfers(PDO $db, int $sourceOrderId, string $reasonPrefix, int $userId): float
{
    yaman_ensure_payment_source_order_schema($db);

    $stmt = $db->prepare("SELECT * FROM customer_payments WHERE source_order_id = ? FOR UPDATE");
    $stmt->execute([$sourceOrderId]);
    $transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$transfers) {
        return 0.0;
    }

    $totalRestored = 0.0;
    foreach ($transfers as $tr) {
        $paymentId = (int)$tr['id'];
        $amount = round((float)($tr['amount'] ?? 0), 2);
        $targetInvoiceId = (int)($tr['invoice_id'] ?? 0);

        $reversalId = reverse_latest_journal_entry_by_source(
            $db,
            'payments',
            $paymentId,
            date('Y-m-d'),
            $reasonPrefix . ' (' . ($tr['payment_number'] ?? ('#' . $paymentId)) . ')',
            $userId
        );
        if (!$reversalId && $amount > 0) {
            throw new RuntimeException('تعذر عكس قيد ترحيل الرصيد رقم ' . ($tr['payment_number'] ?? $paymentId) . '.');
        }

        $db->prepare("DELETE FROM customer_payments WHERE id = ?")->execute([$paymentId]);

        if ($targetInvoiceId > 0) {
            yaman_recalculate_invoice_and_order_paid($db, $targetInvoiceId, 0);
        }

        $totalRestored = round($totalRestored + $amount, 2);
    }

    // Recalculate source order and its invoice(s) so credit returns to source order
    $srcInvStmt = $db->prepare("SELECT id FROM customer_invoices WHERE order_id = ? ORDER BY id DESC LIMIT 1");
    $srcInvStmt->execute([$sourceOrderId]);
    $srcInvId = (int)$srcInvStmt->fetchColumn();
    yaman_recalculate_invoice_and_order_paid($db, $srcInvId, $sourceOrderId);

    return $totalRestored;
}

/**
 * Orders of one customer that carry an available credit (paid > final),
 * excluding the target order and cancelled orders. Orders that still owe
 * money never belong in the credit-transfer picker.
 *
 * @return array<int, array<string, mixed>> rows with available_credit set
 */
function yaman_credit_source_orders(PDO $db, int $customerId, int $targetOrderId = 0): array
{
    $stmt = $db->prepare("
        SELECT id, order_number, final_amount, paid_amount
        FROM customer_orders
        WHERE customer_id = ?
          AND id <> ?
          AND LOWER(status) NOT IN ('cancelled', 'canceled', 'ملغي', 'ملغى')
          AND status NOT LIKE '%ملغ%'
          AND (COALESCE(paid_amount, 0) - COALESCE(final_amount, 0)) > 0.009
        ORDER BY id DESC
    ");
    $stmt->execute([$customerId, $targetOrderId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $credit = round((float)$row['paid_amount'] - (float)$row['final_amount'], 2);
        if ($credit > 0.009) {
            $row['available_credit'] = $credit;
            $out[] = $row;
        }
    }
    return $out;
}
