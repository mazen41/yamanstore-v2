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
        $revenueReversalId=yaman_reverse_order_revenue($db,$orderId,date('Y-m-d'),'عكس إيراد إلغاء الطلب #' . $number,$userId);
        if ($revenueReversalId) {
            // Legacy revenue entries may predate COGS. Create the matching cost
            // entry before reversing both sides in this same transaction.
            yaman_post_order_cogs($db,$order,$userId);
            yaman_reverse_active_order_cogs($db,$orderId,date('Y-m-d'),'عكس تكلفة المبيعات لإلغاء الطلب #' . $number,$userId);
        } else {
            $activeCogs=$db->prepare("SELECT 1 FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=? AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id)) LIMIT 1 FOR UPDATE");
            $activeCogs->execute([$orderId]);
            if ($activeCogs->fetchColumn()) throw new RuntimeException('تعذر إلغاء الطلب: قيد تكلفة المبيعات غير مرتبط بقيد إيراد نشط. راجع القيود قبل المتابعة.');
        }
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
        $restoredRevenue=yaman_restore_order_revenue($db,$orderId,'إعادة إثبات إيراد الطلب #' . $number,$userId);
        if ($restoredRevenue) yaman_post_order_cogs($db,$order,$userId);
        $db->prepare("UPDATE customer_invoices SET status='issued',updated_at=NOW() WHERE order_id=?")->execute([$orderId]);
    }

    if (!$newCancelled && yaman_order_status_is_delivered($db,$newStatus)) {
        // The sale is final on delivery. COGS may not have posted at
        // create/approve time when the cost source (purchase group/basket)
        // was only linked afterwards, so post it here -- exactly once,
        // guarded inside yaman_post_order_cogs -- provided the revenue
        // entry it belongs to is active.
        $activeRevenue=$db->prepare("SELECT 1 FROM journal_entries je WHERE je.source_module='orders' AND je.source_id=?
            AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_reversal' AND r.source_id=je.id
                AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_reversal_reversal' AND rr.source_id=r.id))
            LIMIT 1 FOR UPDATE");
        $activeRevenue->execute([$orderId]);
        if ($activeRevenue->fetchColumn()) yaman_post_order_cogs($db,$order,$userId);
    }
}

function yaman_reverse_active_order_cogs(PDO $db, int $orderId, string $entryDate, string $description, int $userId): ?int
{
    $stmt = $db->prepare("SELECT je.id FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=?
        AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id
            AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id))
        ORDER BY je.id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$orderId]);
    $entryId = (int)$stmt->fetchColumn();
    if ($entryId < 1) return null;
    $linesStmt = $db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
    $linesStmt->execute([$entryId]);
    $lines = [];
    foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) $lines[] = ['account_id'=>(int)$line['account_id'],'type'=>$line['type']==='debit'?'credit':'debit','amount'=>(float)$line['amount']];
    if (!$lines) throw new RuntimeException('قيد تكلفة المبيعات لا يحتوي تفاصيل.');
    return create_journal_entry($db, $entryDate, $description, $lines, 'orders_cogs_reversal', $entryId, $userId);
}

function yaman_post_order_cogs(PDO $db, array $order, int $userId): ?int
{
    $orderId = (int)$order['id'];
    if ($orderId < 1) throw new InvalidArgumentException('معرف الطلب غير صالح لحساب تكلفة المبيعات.');

    $orderLock=$db->prepare('SELECT * FROM customer_orders WHERE id=? FOR UPDATE');
    $orderLock->execute([$orderId]);
    $freshOrder=$orderLock->fetch(PDO::FETCH_ASSOC);
    if (!$freshOrder) throw new RuntimeException('الطلب غير موجود لحساب تكلفة المبيعات.');
    $order=array_merge($order,$freshOrder);

    // Code guard and the unique (order_id, entry_type) key protect retries.
    $active = $db->prepare("SELECT je.id FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=?
        AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id
            AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id))
        ORDER BY je.id DESC LIMIT 1 FOR UPDATE");
    $active->execute([$orderId]);
    if ((int)$active->fetchColumn() > 0) return null;

    $cost = yaman_order_cost_from_lines($db, $orderId);
    if ($cost === null) $cost = yaman_order_cost_from_purchase_group($db, $order);
    if ($cost === null) $cost = yaman_order_cost_from_basket($db, $order);
    if ($cost === null || $cost <= 0) {
        return null;
    }
    $inventoryId = (int)(get_accounting_setting($db, 'default_inventory_asset_id') ?: 0);
    $cogsId = (int)(get_accounting_setting($db, 'default_cost_of_goods_sold_id') ?: 0);
    if (!$inventoryId || get_account_type($db, $inventoryId) !== 'asset' || !$cogsId || get_account_type($db, $cogsId) !== 'expense') {
        throw new RuntimeException('اربط حساب المخزون 1300 وتكلفة المبيعات 5000 في إعدادات المحاسبة أولاً.');
    }
    $entryId=create_journal_entry($db, date('Y-m-d'), 'تكلفة مبيعات الطلب ' . (string)$order['order_number'], [
        ['account_id'=>$cogsId,'type'=>'debit','amount'=>$cost],
        ['account_id'=>$inventoryId,'type'=>'credit','amount'=>$cost],
    ], 'orders_cogs', $orderId, $userId);
    $marker=$db->prepare("INSERT INTO order_accounting_postings (order_id,entry_type,journal_entry_id) VALUES (?,'cogs',?) ON DUPLICATE KEY UPDATE journal_entry_id=VALUES(journal_entry_id),updated_at=CURRENT_TIMESTAMP");
    $marker->execute([$orderId,$entryId]);
    return $entryId;
}

/** Return the recorded line cost when every non-empty order line has a valid cost. */
function yaman_order_cost_from_lines(PDO $db, int $orderId): ?float
{
    $columns=$db->query('SHOW COLUMNS FROM order_items')->fetchAll(PDO::FETCH_COLUMN);
    $costColumn=null;
    foreach (['cost_price','unit_cost','unit_purchase_price','purchase_cost'] as $candidate) {
        if (in_array($candidate,$columns,true)) { $costColumn=$candidate; break; }
    }
    if ($costColumn===null) return null;
    $sql="SELECT quantity,`$costColumn` AS line_cost FROM order_items WHERE order_id=?";
    $stmt=$db->prepare($sql); $stmt->execute([$orderId]); $lines=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$lines) return null;
    $sum=0.0; $seen=false;
    foreach ($lines as $line) {
        if ($line['line_cost']===null || $line['line_cost']==='') return null;
        $unit=(float)$line['line_cost']; $qty=(int)$line['quantity'];
        if (!is_finite($unit) || $unit<0 || $qty<0) throw new RuntimeException('تكلفة أحد بنود الطلب أو كميته غير صالحة؛ راجع بيانات التكلفة قبل الاعتماد.');
        // cost_price defaults to 0 when no purchase cost was recorded for a
        // line. That must not mask the purchase-group/basket cost.
        if ($qty>0 && $unit<=0) return null;
        $sum += $unit*$qty; $seen=true;
    }
    $sum=round($sum,2);
    return ($seen && $sum>0) ? $sum : null;
}

/** Allocate the active inventory purchases in a purchase group by order value. */
function yaman_order_cost_from_purchase_group(PDO $db, array $order): ?float
{
    $groupId=(int)($order['purchase_group_id']??0);
    if ($groupId<1 && !empty($order['basket_id'])) {
        $stmt=$db->prepare('SELECT purchase_group_id FROM purchase_baskets WHERE id=?');
        $stmt->execute([(int)$order['basket_id']]); $groupId=(int)$stmt->fetchColumn();
    }
    if ($groupId<1) return null;
    $inventoryId=(int)(get_accounting_setting($db,'default_inventory_asset_id')?:0);
    $purchasesId=(int)(get_accounting_setting($db,'default_purchases_account_id')?:0);
    $poolAccountIds=array_values(array_unique(array_filter([$inventoryId,$purchasesId])));
    $pool=0.0;
    if ($poolAccountIds) {
        $placeholders=implode(',',array_fill(0,count($poolAccountIds),'?'));
        $poolStmt=$db->prepare("SELECT COALESCE(SUM(CASE WHEN ji.type='debit' THEN ji.amount ELSE -ji.amount END),0)
            FROM journal_entries je JOIN journal_entry_items ji ON ji.entry_id=je.id JOIN purchase_baskets pb ON pb.id=je.source_id
            WHERE je.source_module='baskets' AND pb.purchase_group_id=? AND ji.account_id IN ($placeholders)
              AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='baskets_reversal' AND r.source_id=je.id
                AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='baskets_reversal_reversal' AND rr.source_id=r.id))");
        $poolStmt->execute(array_merge([$groupId],$poolAccountIds)); $pool=round((float)$poolStmt->fetchColumn(),2);
    }
    if ($pool<=0) {
        // No journal pool (e.g. basket saved before accounting was linked):
        // use the baskets' recorded purchase totals for the group.
        $basketStmt=$db->prepare("SELECT COALESCE(SUM(COALESCE(grand_total_yer, final_amount, 0)),0)
            FROM purchase_baskets WHERE purchase_group_id=? AND COALESCE(status,'') NOT IN ('cancelled','canceled','rejected')");
        $basketStmt->execute([$groupId]); $pool=round((float)$basketStmt->fetchColumn(),2);
    }
    $orderId=(int)($order['id']??0);
    $valueStmt=$db->prepare("SELECT COALESCE(SUM(final_amount),0) FROM customer_orders WHERE purchase_group_id=? AND (status NOT IN ('cancelled','canceled','returned') OR id=?)");
    $valueStmt->execute([$groupId,$orderId]); $groupValue=(float)$valueStmt->fetchColumn();
    $orderValue=(float)($order['final_amount']??0);
    if ($pool<=0 || $groupValue<=0 || $orderValue<=0) return null;
    return round($pool*($orderValue/$groupValue),2);
}

/** F8: direct basket cost when the basket has no purchase group. */
function yaman_order_cost_from_basket(PDO $db, array $order): ?float
{
    $basketId = (int)($order['basket_id'] ?? 0);
    if ($basketId < 1) return null;
    $stmt = $db->prepare("SELECT COALESCE(grand_total_yer, final_amount, 0) FROM purchase_baskets WHERE id=?");
    $stmt->execute([$basketId]);
    $pool = round((float)$stmt->fetchColumn(), 2);
    if ($pool <= 0) return null;
    $val = $db->prepare("SELECT COALESCE(SUM(final_amount),0) FROM customer_orders WHERE basket_id=? AND status NOT IN ('cancelled','canceled','returned')");
    $val->execute([$basketId]);
    $basketValue = (float)$val->fetchColumn();
    $orderValue = (float)($order['final_amount'] ?? 0);
    if ($basketValue <= 0 || $orderValue <= 0) return $pool;
    return round($pool * ($orderValue / $basketValue), 2);
}

/** F8: backfill COGS for already-delivered orders that never posted it. Idempotent. */
function yaman_backfill_delivered_cogs(PDO $db, int $userId): int
{
    $rows = $db->query("SELECT o.* FROM customer_orders o
        WHERE EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_module='orders' AND je.source_id=o.id)
          AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=o.id)
        ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
    $posted = 0;
    foreach ($rows as $order) {
        if (!yaman_order_status_is_delivered($db, (string)$order['status'])) continue;
        if (yaman_order_status_is_cancelled($db, (string)$order['status'])) continue;
        try { if (yaman_post_order_cogs($db, $order, $userId)) $posted++; } catch (Throwable $e) { /* leave for manual review */ }
    }
    return $posted;
}
