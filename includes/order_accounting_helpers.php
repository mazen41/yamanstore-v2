<?php

require_once __DIR__ . '/order_credit_transfer_helpers.php';

function yaman_order_is_cancelled(array $order): bool
{
    return in_array(strtolower(trim((string)($order['status'] ?? ''))), ['cancelled', 'canceled', 'ملغي', 'ملغى'], true);
}

function yaman_order_remaining(array $order): float
{
    if (yaman_order_is_cancelled($order)) return 0.0;
    return round((float)($order['final_amount'] ?? 0) - (float)($order['paid_amount'] ?? 0), 2);
}

function yaman_customer_order_status_exists(PDO $db, string $statusKey): bool
{
    $stmt=$db->prepare('SELECT 1 FROM customer_order_statuses WHERE status_key=? LIMIT 1');
    $stmt->execute([$statusKey]);
    return (bool)$stmt->fetchColumn();
}

function yaman_assert_customer_order_status(PDO $db, string $statusKey): void
{
    if (!yaman_customer_order_status_exists($db,$statusKey)) {
        throw new InvalidArgumentException('حالة الطلب غير صالحة؛ اختر حالة موجودة في قائمة حالات الطلبات.');
    }
}

function yaman_order_status_is_cancelled(PDO $db, string $statusKey): bool
{
    if (preg_match('/cancel|cancell|ملغ|إلغاء|الغاء/iu', $statusKey)) return true;
    $stmt=$db->prepare('SELECT status_name_ar FROM customer_order_statuses WHERE status_key=? LIMIT 1');
    $stmt->execute([$statusKey]);
    return (bool)preg_match('/cancel|cancell|ملغ|إلغاء|الغاء/iu', $statusKey . ' ' . (string)$stmt->fetchColumn());
}

function yaman_order_status_is_delivered(PDO $db, string $statusKey): bool
{
    if (preg_match('/deliver|وصل|تسليم/iu', $statusKey)) return true;
    $stmt=$db->prepare('SELECT status_name_ar FROM customer_order_statuses WHERE status_key=? LIMIT 1');
    $stmt->execute([$statusKey]);
    return (bool)preg_match('/deliver|وصل|تسليم/iu', $statusKey . ' ' . (string)$stmt->fetchColumn());
}

function yaman_reverse_order_revenue(PDO $db, int $orderId, string $entryDate, string $description, int $userId): ?int
{
    $stmt = $db->prepare("SELECT je.id FROM journal_entries je
        WHERE je.source_module='orders' AND je.source_id=?
          AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_reversal' AND r.source_id=je.id
              AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_reversal_reversal' AND rr.source_id=r.id))
          AND NOT EXISTS (SELECT 1 FROM journal_entries c WHERE c.source_module='order_cancel_reversal' AND c.source_id=? AND c.id>je.id
              AND NOT EXISTS (SELECT 1 FROM journal_entries cr WHERE cr.source_module='order_cancel_reversal_reversal' AND cr.source_id=c.id))
        ORDER BY je.id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$orderId, $orderId]);
    $entryId = (int)$stmt->fetchColumn();
    if ($entryId < 1) return null;
    $linesStmt = $db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
    $linesStmt->execute([$entryId]);
    $reversal = [];
    foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $reversal[] = ['account_id'=>(int)$line['account_id'],'type'=>$line['type']==='debit'?'credit':'debit','amount'=>(float)$line['amount']];
    }
    if (!$reversal) throw new RuntimeException('القيد الأصلي لا يحتوي تفاصيل ولا يمكن عكسه بأمان.');
    return create_journal_entry($db, $entryDate, $description, $reversal, 'orders_reversal', $entryId, $userId);
}

function yaman_reverse_entry(PDO $db, int $entryId, string $sourceModule, int $sourceId, string $description, int $userId): ?int
{
    if ($entryId < 1) return null;
    $stmt=$db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
    $stmt->execute([$entryId]); $lines=[];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) $lines[]=['account_id'=>(int)$line['account_id'],'type'=>$line['type']==='debit'?'credit':'debit','amount'=>(float)$line['amount']];
    if (!$lines) throw new RuntimeException('القيد لا يحتوي تفاصيل ولا يمكن عكسه بأمان.');
    return create_journal_entry($db,date('Y-m-d'),$description,$lines,$sourceModule,$sourceId,$userId);
}

function yaman_restore_order_revenue(PDO $db, int $orderId, string $description, int $userId): ?int
{
    $stmt=$db->prepare("SELECT r.id FROM journal_entries r
        JOIN journal_entries original ON original.id=r.source_id
        WHERE r.source_module='orders_reversal' AND original.source_module='orders' AND original.source_id=?
          AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_reversal_reversal' AND rr.source_id=r.id)
        ORDER BY r.id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$orderId]);
    $reversalId=(int)$stmt->fetchColumn();
    return $reversalId > 0
        ? yaman_reverse_entry($db,$reversalId,'orders_reversal_reversal',$reversalId,$description,$userId)
        : null;
}

/** Apply the journal side effects of an order status transition in the caller's transaction. */
function yaman_apply_order_status_accounting(PDO $db, array $order, string $newStatus, int $userId): void
{
    $orderId=(int)$order['id'];
    $oldStatus=(string)($order['status']??'');
    $oldCancelled=yaman_order_status_is_cancelled($db,$oldStatus);
    $newCancelled=yaman_order_status_is_cancelled($db,$newStatus);
    $number=(string)($order['order_number']??$orderId);

    if (!$oldCancelled && $newCancelled) {
        $restoredTransfers = yaman_reverse_outgoing_order_transfers($db, $orderId, 'عكس ترحيل رصيد لإلغاء الطلب #' . $number, $userId);
        if ($restoredTransfers > 0) {
            $order['paid_amount'] = round((float)($order['paid_amount'] ?? 0) + $restoredTransfers, 2);
        }
        // Basket cost was expensed to 5000 at basket purchase (client
        // decision 2026-12-24); cancelling an order touches neither 5000
        // nor 1300 -- only the customer/revenue reversal below.
        yaman_reverse_order_revenue($db,$orderId,date('Y-m-d'),'عكس إيراد إلغاء الطلب #' . $number,$userId);
        $paid=max(0.0,(float)($order['paid_amount']??0));
        if ($paid>0.009) {
            $ar=(int)(get_accounting_setting($db,'default_accounts_receivable_id')?:0);
            $credit=(int)(get_accounting_setting($db,'default_customer_deposit_liability_id')?:0);
            if (!$ar || !$credit) throw new RuntimeException('لا يمكن إلغاء طلب عليه دفعات قبل ربط حسابي العملاء المستحقة ورصيد العميل.');
            $activeCancel=$db->prepare("SELECT ce.id FROM journal_entries ce WHERE ce.source_module='order_cancel_reversal' AND ce.source_id=?
                AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='order_cancel_reversal_reversal' AND r.source_id=ce.id)
                ORDER BY ce.id DESC LIMIT 1 FOR UPDATE");
            $activeCancel->execute([$orderId]);
            if (!(int)$activeCancel->fetchColumn()) create_journal_entry($db,date('Y-m-d'),'تحويل دفعة العميل إلى رصيد عند إلغاء الطلب #' . $number,[
                ['account_id'=>$ar,'type'=>'debit','amount'=>$paid],['account_id'=>$credit,'type'=>'credit','amount'=>$paid]
            ],'order_cancel_reversal',$orderId,$userId);
        }
        $db->prepare("UPDATE customer_invoices SET status='cancelled',updated_at=NOW() WHERE order_id=?")->execute([$orderId]);
    } elseif ($oldCancelled && !$newCancelled) {
        $cancel=$db->prepare("SELECT ce.id FROM journal_entries ce WHERE ce.source_module='order_cancel_reversal' AND ce.source_id=?
            AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='order_cancel_reversal_reversal' AND r.source_id=ce.id)
            ORDER BY ce.id DESC LIMIT 1 FOR UPDATE");
        $cancel->execute([$orderId]);
        $cancelId=(int)$cancel->fetchColumn();
        if ($cancelId) yaman_reverse_entry($db,$cancelId,'order_cancel_reversal_reversal',$cancelId,'إعادة دفعة العميل بعد إلغاء إلغاء الطلب #' . $number,$userId);
        yaman_restore_order_revenue($db,$orderId,'إعادة إثبات إيراد الطلب #' . $number,$userId);
        $db->prepare("UPDATE customer_invoices SET status='issued',updated_at=NOW() WHERE order_id=?")->execute([$orderId]);
    }

    // Delivery posts no journal entry: basket cost hit 5000 at purchase.
}
