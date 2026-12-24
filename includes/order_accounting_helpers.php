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
        // was only linked afterwards, so post it here.
        $order['status']=$newStatus;
        yaman_post_delivered_order_cogs($db,$order,$userId);
    }
}

/**
 * Post COGS for a delivered (تم التسليم), non-cancelled order whose revenue
 * entry is active. Exactly once: yaman_post_order_cogs() refuses when an
 * active orders_cogs entry already exists, so re-saving a delivered order,
 * repeating the status transition, or re-running the backfill never doubles
 * the cost. Returns the new entry id, or null when nothing was posted
 * (not delivered, cancelled, no active revenue, already posted, or no
 * resolvable cost source -- the last case is surfaced by
 * yaman_delivered_orders_without_cogs()).
 */
function yaman_post_delivered_order_cogs(PDO $db, array $order, int $userId): ?int
{
    $orderId=(int)($order['id']??0);
    if ($orderId<1) return null;
    $status=(string)($order['status']??'');
    if (yaman_order_status_is_cancelled($db,$status)) return null;
    if (!yaman_order_status_is_delivered($db,$status)) return null;
    $activeRevenue=$db->prepare("SELECT 1 FROM journal_entries je WHERE je.source_module='orders' AND je.source_id=?
        AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_reversal' AND r.source_id=je.id
            AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_reversal_reversal' AND rr.source_id=r.id))
        LIMIT 1 FOR UPDATE");
    $activeRevenue->execute([$orderId]);
    if (!$activeRevenue->fetchColumn()) return null;
    return yaman_post_order_cogs($db,$order,$userId);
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
    if ($cost === null) $cost = yaman_order_cost_from_basket_items($db, $orderId);
    if ($cost === null) $cost = yaman_order_cost_from_baskets($db, $order);
    if ($cost === null) $cost = yaman_order_cost_from_purchase_group($db, $order);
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

/**
 * Share of a basket/group purchase-cost pool attributable to one order,
 * allocated by order value (final_amount). Falls back to an equal split
 * when values cannot allocate (e.g. a zero-value delivered order), and to
 * the whole pool when the order is the only known link. Null = no cost.
 */
function yaman_allocate_pool_cost(float $pool, float $orderValue, float $linkedTotal, int $linkedCount): ?float
{
    if (!is_finite($pool) || $pool <= 0) return null;
    // Proportional share, capped at the pool: an allocation can never exceed
    // the pool, and when the denominator is larger than this order's value
    // the share is strictly less than the whole pool.
    if ($orderValue > 0 && $linkedTotal > 0) return round(min($pool, $pool * ($orderValue / $linkedTotal)), 2);
    if ($linkedCount > 1) return round($pool / $linkedCount, 2);
    // Guard: a denominator larger than this order's value means other orders
    // share the pool, so never fall through to charging the whole pool to
    // this order (the order-6 / 600,000 COGS bug). No proportion can be
    // computed without an order value, so report no cost instead and let
    // yaman_delivered_orders_without_cogs() surface it.
    if ($linkedTotal > max(0.0, $orderValue)) return null;
    return round($pool, 2);
}

/**
 * Denominator for allocating a purchase-group cost pool: [count, total value]
 * of every non-cancelled order bought through the group, however it is
 * linked -- directly (customer_orders.purchase_group_id), through a group
 * basket (customer_orders.basket_id), or through basket_items rows pointing
 * at a group basket. The order being costed is always included, even if
 * cancelled/returned, so its own value is never missing from the total.
 */
function yaman_purchase_group_order_denominator(PDO $db, int $groupId, int $orderId): array
{
    $valueStmt=$db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(final_amount),0) AS total
        FROM customer_orders
        WHERE (purchase_group_id=?
            OR basket_id IN (SELECT id FROM purchase_baskets WHERE purchase_group_id=?)
            OR id IN (SELECT bi.order_id FROM basket_items bi JOIN purchase_baskets pb ON pb.id=bi.basket_id WHERE pb.purchase_group_id=?))
          AND (status NOT IN ('cancelled','canceled','returned') OR id=?)");
    $valueStmt->execute([$groupId,$groupId,$groupId,$orderId]);
    $row=$valueStmt->fetch(PDO::FETCH_ASSOC) ?: ['cnt'=>0,'total'=>0];
    return [(int)$row['cnt'], (float)$row['total']];
}

/**
 * Basket ids an order's lines were bought in: the direct
 * customer_orders.basket_id link PLUS basket_items rows. F8 root cause:
 * orders linked to a basket only through basket_items (basket_id and
 * purchase_group_id both NULL, and order_items has no cost column) resolved
 * no cost source at all, so delivered orders silently posted no COGS while
 * the basket showed its full purchase cost with zero sale value.
 */
function yaman_order_basket_ids(PDO $db, array $order): array
{
    $ids = [];
    if (!empty($order['basket_id'])) $ids[] = (int)$order['basket_id'];
    try {
        $stmt = $db->prepare('SELECT DISTINCT basket_id FROM basket_items WHERE order_id=?');
        $stmt->execute([(int)($order['id'] ?? 0)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $basketId) $ids[] = (int)$basketId;
    } catch (Throwable $e) {
        error_log('COGS basket_items lookup failed: ' . $e->getMessage());
    }
    return array_values(array_unique(array_filter($ids)));
}

/** Recorded purchase-cost pool of one basket (YER). A stored 0 grand total must not mask final_amount. */
function yaman_basket_cost_pool(PDO $db, int $basketId): float
{
    $stmt = $db->prepare("SELECT COALESCE(NULLIF(grand_total_yer,0), NULLIF(final_amount,0), 0)
        FROM purchase_baskets WHERE id=? AND COALESCE(status,'') NOT IN ('cancelled','canceled','rejected')");
    $stmt->execute([$basketId]);
    return round((float)$stmt->fetchColumn(), 2);
}

/** Recorded basket_items cost for this order (total_price per basket link). */
function yaman_order_cost_from_basket_items(PDO $db, int $orderId): ?float
{
    try {
        $stmt = $db->prepare('SELECT COALESCE(SUM(total_price),0) FROM basket_items WHERE order_id=? AND total_price>0');
        $stmt->execute([$orderId]);
        $sum = round((float)$stmt->fetchColumn(), 2);
        return $sum > 0 ? $sum : null;
    } catch (Throwable $e) {
        error_log('COGS basket_items cost lookup failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * COGS from the basket cost of the order's lines: for every basket the
 * order is linked to (directly or via basket_items), allocate that
 * basket's purchase-cost pool across the orders it was bought for.
 *
 * When the basket belongs to a purchase group, the denominator is every
 * non-cancelled order in the group (yaman_purchase_group_order_denominator),
 * not just the orders linked to this one basket: the basket is one purchase
 * for the whole group, so the sole basket-linked order must not be charged
 * the basket's entire pool (order 6 was charged the full 600,000 that way
 * when its group denominator was 610,154.20 against its 16,573.20 value).
 * Only a basket with no purchase group allocates across its own linked
 * orders.
 */
function yaman_order_cost_from_baskets(PDO $db, array $order): ?float
{
    $orderId = (int)($order['id'] ?? 0);
    $orderValue = (float)($order['final_amount'] ?? 0);
    $total = 0.0;
    $seen = false;
    foreach (yaman_order_basket_ids($db, $order) as $basketId) {
        $pool = yaman_basket_cost_pool($db, $basketId);
        if ($pool <= 0) continue;
        $groupStmt = $db->prepare('SELECT purchase_group_id FROM purchase_baskets WHERE id=?');
        $groupStmt->execute([$basketId]);
        $groupId = (int)$groupStmt->fetchColumn();
        if ($groupId > 0) {
            [$linkedCount, $linkedTotal] = yaman_purchase_group_order_denominator($db, $groupId, $orderId);
        } else {
            $linked = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(final_amount),0) AS total
                FROM customer_orders
                WHERE (basket_id=? OR id IN (SELECT order_id FROM basket_items WHERE basket_id=?))
                  AND (status NOT IN ('cancelled','canceled','returned') OR id=?)");
            $linked->execute([$basketId, $basketId, $orderId]);
            $row = $linked->fetch(PDO::FETCH_ASSOC) ?: ['cnt'=>0,'total'=>0];
            $linkedCount = (int)$row['cnt'];
            $linkedTotal = (float)$row['total'];
        }
        $share = yaman_allocate_pool_cost($pool, $orderValue, $linkedTotal, $linkedCount);
        if ($share !== null && $share > 0) { $total += $share; $seen = true; }
    }
    return $seen ? round($total, 2) : null;
}

/** Allocate the active inventory purchases in a purchase group by order value. */
function yaman_order_cost_from_purchase_group(PDO $db, array $order): ?float
{
    $groupId=(int)($order['purchase_group_id']??0);
    if ($groupId<1) {
        foreach (yaman_order_basket_ids($db,$order) as $basketId) {
            $stmt=$db->prepare('SELECT purchase_group_id FROM purchase_baskets WHERE id=?');
            $stmt->execute([$basketId]); $groupId=(int)$stmt->fetchColumn();
            if ($groupId>0) break;
        }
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
        $basketStmt=$db->prepare("SELECT COALESCE(SUM(COALESCE(NULLIF(grand_total_yer,0), final_amount, 0)),0)
            FROM purchase_baskets WHERE purchase_group_id=? AND COALESCE(status,'') NOT IN ('cancelled','canceled','rejected')");
        $basketStmt->execute([$groupId]); $pool=round((float)$basketStmt->fetchColumn(),2);
    }
    $orderId=(int)($order['id']??0);
    // Denominator covers every order bought through the group, however it is
    // linked: directly, through a group basket, or through basket_items.
    [$linkedCount,$linkedTotal]=yaman_purchase_group_order_denominator($db,$groupId,$orderId);
    return yaman_allocate_pool_cost($pool,(float)($order['final_amount']??0),$linkedTotal,$linkedCount);
}

/** Active (not reversed) COGS existence, as a reusable SQL fragment on alias o. */
function yaman_active_cogs_exists_sql(): string
{
    return "EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=o.id
        AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id
            AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id)))";
}

/** Delivered, non-cancelled orders with no active COGS entry. Cached status lookups. */
function yaman_delivered_orders_without_cogs(PDO $db, int $limit = 50): array
{
    $rows = $db->query("SELECT o.id, o.order_number, o.status, o.final_amount, o.basket_id, o.purchase_group_id
        FROM customer_orders o WHERE NOT " . yaman_active_cogs_exists_sql() . " ORDER BY o.id")
        ->fetchAll(PDO::FETCH_ASSOC);
    $flags = [];
    $missing = [];
    foreach ($rows as $order) {
        $status = (string)$order['status'];
        if (!isset($flags[$status])) {
            $flags[$status] = !yaman_order_status_is_cancelled($db, $status)
                && yaman_order_status_is_delivered($db, $status);
        }
        if (!$flags[$status]) continue;
        $missing[] = $order;
        if ($limit > 0 && count($missing) >= $limit) break;
    }
    return $missing;
}

/**
 * Backfill COGS for already-delivered orders that never posted it (or whose
 * COGS was reversed). Idempotent via the active-entry guard in
 * yaman_post_order_cogs(); orders still missing afterwards are returned by
 * yaman_delivered_orders_without_cogs() for the P&L warning list.
 */
function yaman_backfill_delivered_cogs(PDO $db, int $userId): int
{
    $posted = 0;
    foreach (yaman_delivered_orders_without_cogs($db, 0) as $order) {
        try {
            if (yaman_post_delivered_order_cogs($db, $order, $userId)) $posted++;
        } catch (Throwable $e) {
            error_log('COGS backfill failed for order ' . (int)$order['id'] . ': ' . $e->getMessage());
        }
    }
    return $posted;
}
