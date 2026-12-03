<?php
// includes/customer_refund_helpers.php (P8)
// ONE place for "how much do we owe a customer".
//
// owed(order) = max(0, paid_amount - final_amount - SUM(customer_refund_allocations for that order))
// Any positive customer credit remains payable, including credit on cancelled orders.
// Revenue is NOT changed by this: revenue stays = paid_amount.
// The status "تم الفرز" is a normal status and stays included.

const CR_THRESHOLD = 0.01;

/**
 * Orders that we still owe money on, optionally for one customer.
 * Pass $lock = true (inside a transaction) to lock the order rows FOR UPDATE.
 */
function crOrderDueAmount(float $paid, float $final, float $allocated): float
{
    return round(max(0.0, $paid - $final - $allocated), 3);
}

function crOrderRemainingDisplay(float $final, float $paid, float $allocated): float
{
    return $final > $paid ? round($final - $paid, 3) : -crOrderDueAmount($paid, $final, $allocated);
}

function crValidatePayoutAmount(float $amount, float $due, float $available, string $currency = 'YER'): float
{
    if (!is_finite($amount) || $amount <= 0) throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
    if (strtoupper(trim($currency)) !== 'YER') throw new RuntimeException('دفع مستحقات العملاء متاح بالريال اليمني فقط.');
    if ($due <= CR_THRESHOLD) throw new RuntimeException('لا توجد مبالغ مستحقة لهذا العميل.');
    if ($available <= 0) throw new RuntimeException('رصيد الصندوق غير كافٍ للدفع.');
    $amount = round($amount, 3);
    if ($amount > $due + 0.0005) throw new RuntimeException('المبلغ أكبر من المستحق للعميل (' . number_format($due, 3) . ').');
    if ($amount > $available + 0.0005) throw new RuntimeException('المبلغ أكبر من الرصيد النقدي المتاح (' . number_format($available, 2) . ').');
    return $amount;
}

function crBuildCashPayoutLines(int $liabilityAccountId, int $cashAccountId, float $amount): array
{
    return [
        ['account_id' => $liabilityAccountId, 'type' => 'debit', 'amount' => round($amount, 3)],
        ['account_id' => $cashAccountId, 'type' => 'credit', 'amount' => round($amount, 3)],
    ];
}

/** Consume a confirmation token exactly once; shared by bank and cash payout flows. */
function crConsumeFormToken(array &$session, string $token, string $key = 'cr_form_token'): bool
{
    $expected = (string)($session[$key] ?? '');
    unset($session[$key]);
    return $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

function crOwedOrders(PDO $db, ?int $customer_id = null, bool $lock = false): array
{
    $sql = "
        SELECT o.id, o.order_number, o.customer_id, o.order_date, o.status,
               o.final_amount, o.paid_amount,
               COALESCE(a.alloc, 0) AS allocated
        FROM customer_orders o
        LEFT JOIN (
            SELECT order_id, SUM(amount) AS alloc
            FROM customer_refund_allocations
            GROUP BY order_id
        ) a ON a.order_id = o.id
        WHERE 1=1";
    $params = [];
    if ($customer_id !== null) {
        $sql .= " AND o.customer_id = ?";
        $params[] = $customer_id;
    }
    $sql .= " ORDER BY o.order_date ASC, o.id ASC";
    if ($lock) {
        $sql .= " FOR UPDATE";
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) $row['owed'] = crOrderDueAmount((float)$row['paid_amount'], (float)$row['final_amount'], (float)$row['allocated']);
    unset($row);
    return array_values(array_filter($rows, static fn(array $row): bool => $row['owed'] > CR_THRESHOLD));
}

/** Customer due subledger: overpayments posted to 2200 less refunds allocated to each order. */
function crOrderDue(PDO $db, int $order_id): float
{
    $stmt = $db->prepare("SELECT o.paid_amount,o.final_amount,COALESCE(a.alloc, 0) AS allocated
        FROM customer_orders o
        LEFT JOIN (SELECT order_id, SUM(amount) AS alloc FROM customer_refund_allocations GROUP BY order_id) a ON a.order_id=o.id
        WHERE o.id=?");
    $stmt->execute([$order_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? crOrderDueAmount((float)$row['paid_amount'], (float)$row['final_amount'], (float)$row['allocated']) : 0.0;
}

/** Customers we owe money to, with their total owed. */
function crCustomersOwed(PDO $db): array
{
    $rows = crOwedOrders($db);
    $by = [];
    foreach ($rows as $r) {
        $cid = (int)$r['customer_id'];
        if (!isset($by[$cid])) $by[$cid] = ['customer_id' => $cid, 'total_owed' => 0.0, 'orders' => 0];
        $by[$cid]['total_owed'] += (float)$r['owed'];
        $by[$cid]['orders']++;
    }
    if (!$by) return [];
    $ids = array_keys($by);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, name FROM customers WHERE id IN ($in)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $by[(int)$c['id']]['name'] = $c['name'];
    }
    usort($by, fn($a, $b) => $b['total_owed'] <=> $a['total_owed']);
    return array_values($by);
}

/**
 * Spread $amount over the owed orders, oldest first.
 * Returns [ [order_id, amount], ... ]. Sum equals $amount when $amount <= total owed.
 */
function crAllocate(array $owed_orders, float $amount): array
{
    $out = [];
    $remaining = round($amount, 3);
    foreach ($owed_orders as $o) {
        if ($remaining <= 0) break;
        $take = round(min((float)$o['owed'], $remaining), 3);
        if ($take > 0) {
            $out[] = ['order_id' => (int)$o['id'], 'amount' => $take];
            $remaining = round($remaining - $take, 3);
        }
    }
    return $out;
}

/** Total of all amounts we still owe customers (positive number). */
function crTotalOwed(PDO $db): float
{
    $t = 0.0;
    foreach (crOwedOrders($db) as $r) $t += (float)$r['owed'];
    return round($t, 3);
}
