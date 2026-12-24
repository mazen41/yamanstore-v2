<?php
/**
 * Round5-4 regression: a basket that belongs to a purchase group must
 * allocate its cost pool across ALL non-cancelled orders in the group
 * (direct purchase_group_id, group-basket basket_id, or basket_items into a
 * group basket), not only across the orders linked to that one basket.
 * Staging shape: order 6 (16,573.20) was the sole order linked to a
 * 600,000 basket in a group whose orders total 610,154.20, so it was
 * charged the whole 600,000 as COGS (entry 29) instead of
 * 16,573.20 / 610,154.20 * 600,000 = 16,297.39.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/order_accounting_helpers.php';

function cogs_group_assert(bool $cond, string $msg): void
{
    if (!$cond) throw new RuntimeException($msg);
}
function cogs_group_money(?float $actual, float $expected, string $msg): void
{
    if ($actual === null || abs($actual - $expected) > 0.01) {
        throw new RuntimeException("$msg (expected $expected, got " . var_export($actual, true) . ')');
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE customer_orders (id INTEGER PRIMARY KEY, order_number TEXT, status TEXT, final_amount REAL, basket_id INTEGER NULL, purchase_group_id INTEGER NULL)');
$db->exec('CREATE TABLE purchase_baskets (id INTEGER PRIMARY KEY, basket_code TEXT, status TEXT, grand_total_yer REAL, final_amount REAL, purchase_group_id INTEGER NULL)');
$db->exec('CREATE TABLE basket_items (id INTEGER PRIMARY KEY AUTOINCREMENT, basket_id INTEGER, order_id INTEGER, quantity INTEGER, unit_price REAL, total_price REAL)');

// Basket 10: the 600,000 pool, in purchase group 5. Basket 11: another
// group-5 basket with no recorded pool of its own.
$db->exec("INSERT INTO purchase_baskets VALUES (10,'B-10','ordered',600000,600000,5)");
$db->exec("INSERT INTO purchase_baskets VALUES (11,'B-11','ordered',0,0,5)");
// Basket 12: no purchase group, pool 9,000, one sole linked order.
$db->exec("INSERT INTO purchase_baskets VALUES (12,'B-12','ordered',9000,9000,NULL)");

// Order 6: sole order linked to basket 10, value 16,573.20.
$db->exec("INSERT INTO customer_orders VALUES (6,'ORD-6','delivered',16573.20,10,NULL)");
// Rest of group 5, linked every way there is: direct group id, a group
// basket's basket_id, and basket_items into a group basket.
// 16,573.20 + 300,000 + 200,000 + 93,581 = 610,154.20 (the staging total).
$db->exec("INSERT INTO customer_orders VALUES (20,'ORD-20','delivered',300000,NULL,5)");
$db->exec("INSERT INTO customer_orders VALUES (21,'ORD-21','new',200000,11,NULL)");
$db->exec("INSERT INTO customer_orders VALUES (22,'ORD-22','new',93581,NULL,NULL)");
$db->exec("INSERT INTO basket_items (basket_id, order_id, quantity, unit_price, total_price) VALUES (11,22,1,0,0)");
// Excluded from the denominator: cancelled and returned group orders, and
// an order outside the group entirely.
$db->exec("INSERT INTO customer_orders VALUES (23,'ORD-23','cancelled',999999,NULL,5)");
$db->exec("INSERT INTO customer_orders VALUES (24,'ORD-24','returned',888888,NULL,5)");
$db->exec("INSERT INTO customer_orders VALUES (25,'ORD-25','delivered',777777,NULL,NULL)");
// Sole order of the group-less basket 12.
$db->exec("INSERT INTO customer_orders VALUES (26,'ORD-26','delivered',4000,12,NULL)");

$ord6 = $db->query('SELECT * FROM customer_orders WHERE id=6')->fetch(PDO::FETCH_ASSOC);

// Denominator: all four live group orders, however linked; nothing else.
[$cnt, $total] = yaman_purchase_group_order_denominator($db, 5, 6);
cogs_group_assert($cnt === 4, "group denominator count must be 4, got $cnt");
cogs_group_money($total, 610154.20, 'group denominator total');

// The fix: order 6 gets its group share of the basket pool, not the pool.
$expected = round(16573.20 / 610154.20 * 600000, 2); // 16,297.39
cogs_group_money($expected, 16297.39, 'expected share arithmetic');
$share = yaman_order_cost_from_baskets($db, $ord6);
cogs_group_money($share, $expected, 'order 6 basket cost must use the group denominator');
cogs_group_assert($share < 600000, 'order 6 must never be charged the whole 600,000 pool');

// A basket with no purchase group still allocates across its own linked
// orders only: its sole linked order takes the pool.
$ord26 = $db->query('SELECT * FROM customer_orders WHERE id=26')->fetch(PDO::FETCH_ASSOC);
cogs_group_money(yaman_order_cost_from_baskets($db, $ord26), 9000.0, 'group-less sole linked order takes its basket pool');

// Allocate guard: never the whole pool when the denominator is larger.
cogs_group_assert(yaman_allocate_pool_cost(600000, 0, 610154.20, 1) === null,
    'zero-value order with a larger denominator must not take the whole pool');
cogs_group_money(yaman_allocate_pool_cost(600000, 16573.20, 610154.20, 4), $expected,
    'proportional share against the group denominator');
cogs_group_money(yaman_allocate_pool_cost(1000, 2000, 1000, 1), 1000.0,
    'allocation is capped at the pool when the denominator is inconsistent');
cogs_group_money(yaman_allocate_pool_cost(1000, 0, 0, 1), 1000.0,
    'truly sole linked order still takes the pool');
cogs_group_money(yaman_allocate_pool_cost(1000, 0, 0, 4), 250.0,
    'zero-value orders still split equally');

echo "COGS purchase-group denominator checks passed.\n";
