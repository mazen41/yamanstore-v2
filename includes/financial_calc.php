<?php
// Shared financial calculations for P&L, financial index and report cards (P4).
// Read-only: these functions never change stored data.
//
// Owner decisions (27-11-2026):
//   REVENUE  = posted revenue and contra-revenue journal lines by entry date.
//   EXPENSES = posted expense journal lines by entry date.
//   BASKET PROFIT = posted sale revenue minus posted COGS of the basket's orders, per basket (F8).
//   COUPONS  = show both the discount given and the profit after coupons.
//
// Decisions still to confirm with the owner (default used, change here if needed):
//   - Basket cost excludes baskets with status 'cancelled' or 'rejected'.
//   - Basket period uses purchase_date, falling back to created_at.

const PL_BASKET_EXCLUDED_STATUSES = ['cancelled', 'rejected'];

/** Net revenue and discounts posted to the general ledger for the period. */
function calcOrdersRevenue(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE
        WHEN a.type = 'revenue' AND jei.type = 'credit' THEN jei.amount
        WHEN a.type = 'revenue' AND jei.type = 'debit' THEN -jei.amount
        WHEN a.type = 'contra_revenue' AND jei.type = 'debit' THEN -jei.amount
        WHEN a.type = 'contra_revenue' AND jei.type = 'credit' THEN jei.amount
        ELSE 0 END), 0)
        FROM journal_entry_items jei
        JOIN journal_entries je ON je.id = jei.entry_id
        JOIN accounts a ON a.id = jei.account_id
        WHERE a.type IN ('revenue', 'contra_revenue') AND COALESCE(je.source_module, '') NOT IN ('year_close','year_close_reversal') AND je.entry_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Final amount (after discounts) of all orders in the period. Info only. */
function calcOrdersFinalTotal(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(final_amount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Manual + additional discounts in the period. Info only. */
function calcOrdersDiscounts(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(discount_amount + additional_discount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Coupon discount given in the period. */
function calcCouponDiscounts(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(coupon_discount_amount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Shipping charged on orders in the period. Info only (not added to revenue). */
function calcShippingRevenue(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(shipping_cost), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Expenses posted to the general ledger for the period. */
function calcApprovedExpenses(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END), 0)
        FROM journal_entry_items jei
        JOIN journal_entries je ON je.id = jei.entry_id
        JOIN accounts a ON a.id = jei.account_id
        WHERE a.type = 'expense' AND COALESCE(je.source_module, '') NOT IN ('year_close','year_close_reversal') AND je.entry_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/**
 * Per-basket profit rows from the SAME posted journal entries and period as
 * the P&L headline (yaman_ledger_profit_loss): sale = net revenue /
 * contra-revenue lines of the basket's orders, cost = net expense lines
 * (posted COGS) of those orders, reversals included with their signs.
 * A basket that was bought but whose orders have not sold yet therefore
 * shows 0 / 0 / 0 -- its purchase cost is inventory, not a period loss --
 * instead of contradicting the P&L with sale 0 / cost 600,000 / -600,000.
 * Orders are attributed to a basket by customer_orders.basket_id, falling
 * back to their basket_items link. Journal lines of orders with no basket
 * (and non-order revenue/expenses) are the residual the P&L page shows
 * under the table, so basket sums + residual = P&L revenue/expenses.
 * Baskets bought in the period are listed even with no journal activity.
 */
function getBasketProfitRows(PDO $db, string $from, string $to): array
{
    $excluded = PL_BASKET_EXCLUDED_STATUSES;
    $placeholders = implode(',', array_fill(0, count($excluded), '?'));
    $sql = "
        SELECT
            pb.id,
            pb.basket_code,
            pb.basket_name,
            pb.status,
            COALESCE(pb.purchase_date, DATE(pb.created_at)) AS basket_date,
            COALESCE(act.sale_value, 0) AS sale_value,
            COALESCE(act.purchase_cost, 0) AS purchase_cost
        FROM purchase_baskets pb
        LEFT JOIN (
            SELECT
                MAX(COALESCE(o.basket_id, (SELECT MIN(bi.basket_id) FROM basket_items bi WHERE bi.order_id = o.id))) AS basket_id,
                SUM(CASE
                    WHEN a.type = 'revenue' THEN CASE WHEN jei.type = 'credit' THEN jei.amount ELSE -jei.amount END
                    WHEN a.type = 'contra_revenue' THEN CASE WHEN jei.type = 'debit' THEN -jei.amount ELSE jei.amount END
                    ELSE 0 END) AS sale_value,
                SUM(CASE
                    WHEN a.type = 'expense' THEN CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END
                    ELSE 0 END) AS purchase_cost
            FROM journal_entries je
            LEFT JOIN journal_entries orig
                ON orig.id = je.source_id
               AND je.source_module IN ('orders_reversal', 'orders_cogs_reversal')
            LEFT JOIN journal_entries rev
                ON rev.id = je.source_id
               AND je.source_module IN ('orders_reversal_reversal', 'orders_cogs_reversal_reversal')
            LEFT JOIN journal_entries orig2 ON orig2.id = rev.source_id
            JOIN customer_orders o ON o.id = CASE
                WHEN je.source_module IN ('orders', 'orders_cogs') THEN je.source_id
                WHEN je.source_module IN ('orders_reversal', 'orders_cogs_reversal') THEN orig.source_id
                ELSE orig2.source_id END
            JOIN journal_entry_items jei ON jei.entry_id = je.id
            JOIN accounts a ON a.id = jei.account_id
            WHERE je.source_module IN ('orders', 'orders_reversal', 'orders_reversal_reversal',
                                       'orders_cogs', 'orders_cogs_reversal', 'orders_cogs_reversal_reversal')
              AND je.entry_date BETWEEN ? AND ?
              AND a.type IN ('revenue', 'contra_revenue', 'expense')
            GROUP BY COALESCE(o.basket_id, (SELECT MIN(bi.basket_id) FROM basket_items bi WHERE bi.order_id = o.id))
        ) act ON act.basket_id = pb.id
        WHERE pb.status NOT IN ($placeholders)
          AND (COALESCE(pb.purchase_date, DATE(pb.created_at)) BETWEEN ? AND ? OR act.basket_id IS NOT NULL)
        ORDER BY basket_date DESC, pb.id DESC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge([$from, $to], $excluded, [$from, $to]));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['sale_value'] = round((float)$r['sale_value'], 2);
        $r['purchase_cost'] = round((float)$r['purchase_cost'], 2);
        $r['profit'] = round($r['sale_value'] - $r['purchase_cost'], 2);
    }
    unset($r);
    return $rows;
}

/** Sum of basket profit rows. */
function calcBasketsProfit(PDO $db, string $from, string $to): float
{
    return array_sum(array_column(getBasketProfitRows($db, $from, $to), 'profit'));
}

/**
 * Per-coupon rows: orders used, discount given, and the final amount after the coupon.
 */
function getCouponRows(PDO $db, string $from, string $to): array
{
    $stmt = $db->prepare("
        SELECT
            coupon_code,
            COUNT(*) AS orders_affected,
            COALESCE(SUM(coupon_discount_amount), 0) AS discount_given,
            COALESCE(SUM(final_amount), 0) AS final_after_coupon
        FROM customer_orders
        WHERE order_date BETWEEN ? AND ?
          AND coupon_code IS NOT NULL AND coupon_code <> ''
        GROUP BY coupon_code
        ORDER BY discount_given DESC
    ");
    $stmt->execute([$from, $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['discount_given'] = (float)$r['discount_given'];
        $r['final_after_coupon'] = (float)$r['final_after_coupon'];
    }
    unset($r);
    return $rows;
}

/**
 * Full P&L numbers for one period. Every page that shows revenue, expenses or profit should use this.
 * Net profit = posted revenue less posted expenses. Basket profit and coupons are shown as detail,
 * not added again, so nothing is counted twice.
 */
function getProfitReport(PDO $db, string $from, string $to): array
{
    $revenue = calcOrdersRevenue($db, $from, $to);
    $expenses = calcApprovedExpenses($db, $from, $to);
    $net = $revenue - $expenses;

    // Basket rows are posted journal detail (sale revenue / COGS) already reflected above; never deduct again.
    $basket_rows = getBasketProfitRows($db, $from, $to);
    $basket_cost = array_sum(array_column($basket_rows, 'purchase_cost'));

    return [
        'from' => $from,
        'to' => $to,
        'revenue' => $revenue,
        'expenses' => $expenses,
        'net_profit' => $net,
        'margin' => $revenue > 0 ? ($net / $revenue) * 100 : 0.0,
        'basket_cost' => $basket_cost,
        'net_after_basket_cost' => $net,
        'orders_final_total' => calcOrdersFinalTotal($db, $from, $to),
        'discounts' => calcOrdersDiscounts($db, $from, $to),
        'coupon_discounts' => calcCouponDiscounts($db, $from, $to),
        'shipping' => calcShippingRevenue($db, $from, $to),
        'baskets_profit' => array_sum(array_column($basket_rows, 'profit')),
    ];
}
