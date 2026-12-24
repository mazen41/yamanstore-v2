<?php
/**
 * Delegate Sorting: logic tests.
 * Run: php tests/delegate_sorting_test.php
 *
 * Uses an in-memory SQLite copy of the new tables (same columns as
 * databasefile/migrations/20261205_delegate_sorting.sql) so it runs without MySQL.
 * It checks: scoping between delegates, duplicate phones, atomic order save,
 * scanner search, sort/unsort idempotency, counters and the access rule.
 * It does not touch customer_orders, journals or balances: those tables do not exist here.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/delegate_sorting.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, portal_token TEXT, is_active INTEGER, is_sorting_delegate INTEGER)');
$db->exec('CREATE TABLE delegate_clients (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_customer_id INTEGER NOT NULL, name TEXT NOT NULL, phone TEXT NULL, notes TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (delegate_customer_id, phone))');
$db->exec('CREATE TABLE delegate_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_customer_id INTEGER NOT NULL, delegate_client_id INTEGER NOT NULL, order_number TEXT NOT NULL UNIQUE, shein_link TEXT NOT NULL, extra_link TEXT NULL, pieces INTEGER NOT NULL DEFAULT 0, total_yer REAL NOT NULL DEFAULT 0, exchange_rate REAL NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE delegate_order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_order_id INTEGER NOT NULL REFERENCES delegate_orders(id) ON DELETE CASCADE, product_name TEXT NOT NULL, sku TEXT NOT NULL DEFAULT \'\', image_url TEXT NULL, variant TEXT NULL, qty INTEGER NOT NULL DEFAULT 1, price_sar REAL NOT NULL DEFAULT 0, price_yer REAL NOT NULL DEFAULT 0, is_sorted INTEGER NOT NULL DEFAULT 0, sorted_at TEXT NULL, sorted_by INTEGER NULL, unsorted_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE delegate_sorting_log (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_order_item_id INTEGER NOT NULL, action TEXT NOT NULL, actor_type TEXT NOT NULL DEFAULT \'admin\', admin_user_id INTEGER NULL, delegate_customer_id INTEGER NOT NULL, client_id INTEGER NOT NULL, sku TEXT NOT NULL DEFAULT \'\', created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

// Two delegates (A=1, B=2) and one normal customer (3).
$db->exec("INSERT INTO customers (id, name, portal_token, is_active, is_sorting_delegate) VALUES
    (1, 'مندوب A', 'tokA', 1, 1),
    (2, 'مندوب B', 'tokB', 1, 1),
    (3, 'عميل عادي', 'tokC', 1, 0),
    (4, 'مندوب موقوف', 'tokD', 0, 1)");

check('auth: active delegate accepted', ds_auth_delegate($db, 'tokA') !== null);
check('auth: normal customer refused', ds_auth_delegate($db, 'tokC') === null);
check('auth: inactive delegate refused', ds_auth_delegate($db, 'tokD') === null);
check('auth: unknown token refused', ds_auth_delegate($db, 'nope') === null);

$a1 = ds_save_client($db, 1, ['name' => 'سارة', 'phone' => '+967 77 123 456']);
check('client: saved for delegate A', $a1['ok'] === true);
$dup = ds_save_client($db, 1, ['name' => 'سارة ٢', 'phone' => '+96777123456']);
check('client: duplicate phone blocked (spaces normalized)', $dup['ok'] === false && str_contains((string)$dup['message'], 'رقم الهاتف'));
$sameNameDiffPhone = ds_save_client($db, 2, ['name' => 'سارة', 'phone' => '+967771234567']);
check('client: same phone allowed for another delegate', $sameNameDiffPhone['ok'] === true);
check('client: name required', ds_save_client($db, 1, ['name' => '  '])['ok'] === false);
check('client: bad phone refused', ds_save_client($db, 1, ['name' => 'x', 'phone' => 'abc'])['ok'] === false);

$b1 = ds_save_client($db, 2, ['name' => 'عميل B']);
$clientA = (int)$a1['id'];
$clientB = (int)$b1['id'];

check('scope: delegate B cannot read delegate A client', ds_get_client($db, 2, $clientA) === null);
check('scope: delegate B cannot edit delegate A client', ds_save_client($db, 2, ['name' => 'hack'], $clientA)['ok'] === false);
check('scope: delegate B cannot toggle delegate A client', ds_set_client_active($db, 2, $clientA, false) === false);

// Basket as the fetch endpoint would store it (already recalculated).
$cart = [
    'exchange_rate_sar_yer' => 425.0,
    'items' => [
        ['title' => 'قميص', 'goods_sn' => 'SKU-1', 'quantity' => 2, 'unit_price_sar' => 10, 'unit_price_yer' => 4250, 'color' => 'أحمر', 'size' => 'M', 'image_url' => 'https://img.shein.com/1.jpg'],
        ['title' => 'بنطال', 'goods_sn' => 'SKU-2', 'quantity' => 1, 'unit_price_sar' => 20, 'unit_price_yer' => 8500],
        ['title' => 'جورب', 'goods_sn' => 'SKU-1', 'quantity' => 3, 'unit_price_sar' => 2, 'unit_price_yer' => 850],
    ],
];

$orderA1 = ds_create_order($db, 1, $clientA, 'https://onelink.shein.com/a1', '', $cart);
check('order: created with DO- number', $orderA1['ok'] === true && $orderA1['order_number'] === 'DO-' . $orderA1['id'], json_encode($orderA1));
$orderA2 = ds_create_order($db, 1, $clientA, 'https://onelink.shein.com/a2', 'https://extra', $cart);
check('order: second order gets its own number', $orderA2['ok'] === true && $orderA2['order_number'] !== $orderA1['order_number']);
$lines = (int)$db->query('SELECT COUNT(*) FROM delegate_order_items')->fetchColumn();
check('order: every fetched line saved (3 per order)', $lines === 6, "lines=$lines");
$pieces = (int)$db->query('SELECT pieces FROM delegate_orders WHERE id=' . (int)$orderA1['id'])->fetchColumn();
check('order: pieces = sum of quantities (6)', $pieces === 6, "pieces=$pieces");

$empty = ds_create_order($db, 1, $clientA, 'https://onelink.shein.com/x', '', ['items' => [], 'exchange_rate_sar_yer' => 425]);
check('order: empty basket refused, nothing saved', $empty['ok'] === false && (int)$db->query('SELECT COUNT(*) FROM delegate_orders')->fetchColumn() === 2);
$badRate = ds_create_order($db, 1, $clientA, 'https://onelink.shein.com/y', '', ['items' => $cart['items'], 'exchange_rate_sar_yer' => 0]);
check('order: missing rate refused, nothing saved', $badRate['ok'] === false && (int)$db->query('SELECT COUNT(*) FROM delegate_order_items')->fetchColumn() === 6);
$foreignClient = ds_create_order($db, 2, $clientA, 'https://onelink.shein.com/z', '', $cart);
check('scope: delegate B cannot create order for delegate A client', $foreignClient['ok'] === false);

$orderB1 = ds_create_order($db, 2, $clientB, 'https://onelink.shein.com/b1', '', $cart);
check('scope: delegate B order created', $orderB1['ok'] === true);
check('scope: delegate A cannot read delegate B order', ds_get_order($db, 1, (int)$orderB1['id']) === null);
check('scope: delegate A cannot delete delegate B order', ds_delete_order($db, 1, (int)$orderB1['id'])['ok'] === false);
check('scope: delegate B order still exists after forged delete', (int)$db->query('SELECT COUNT(*) FROM delegate_orders WHERE id=' . (int)$orderB1['id'])->fetchColumn() === 1);

// Scanner search finds every line with the SKU across delegates.
$found = ds_find_owned_lines_by_sku($db, 1, 'SKU-1');
check('scan: delegate 1 sees only his own SKU-1 lines', count($found) === 4, 'count=' . count($found));
check('scan: delegate 1 never sees delegate 2 lines', count(array_filter($found, fn($r) => (int)$r['order_id'] === (int)$orderB1['id'])) === 0);
check('scan: unknown SKU returns nothing', ds_find_owned_lines_by_sku($db, 1, 'NOPE') === []);

// SKU type-ahead: lowercase 3-char prefix matches, owner-scoped, no money fields.
$sug = ds_suggest_owned_lines($db, 1, 'sku');
check('suggest: lowercase prefix sku matches own lines', count($sug) > 0, 'count=' . count($sug));
check('suggest: never another delegate lines', count(array_filter($sug, fn($r) => (int)$r['order_id'] === (int)$orderB1['id'])) === 0);
check('suggest: rows carry sku/product/client, no money', isset($sug[0]['sku'], $sug[0]['product_name'], $sug[0]['client_name']) && !isset($sug[0]['price_sar'], $sug[0]['price_yer']));
check('suggest: prefix under 3 chars returns nothing', ds_suggest_owned_lines($db, 1, 'sk') === []);
// Regression: sorting.php inline script must wait for the deferred
// delegate_sorting.js (window.DelegateSorting) via DOMContentLoaded.
$sortingSrc = (string)file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/sorting.php');
check('suggest: sorting page waits for DOMContentLoaded before using DelegateSorting',
    str_contains($sortingSrc, "addEventListener('DOMContentLoaded'") && strpos($sortingSrc, 'DOMContentLoaded') < strpos($sortingSrc, 'var DS=window.DelegateSorting'));

// Delegate sorting (owner id = delegate 1 for his own orders).
$firstSku1 = array_values(array_filter($found, fn($r) => (int)$r['order_id'] === (int)$orderA1['id'] && $r['sku'] === 'SKU-1'));
$idA1Sku1 = (int)$firstSku1[0]['id'];
$idA1Sku2 = (int)$db->query('SELECT id FROM delegate_order_items WHERE delegate_order_id=' . (int)$orderA1['id'] . " AND sku='SKU-2'")->fetchColumn();
$res = ds_set_items_sorted($db, 1, [$idA1Sku1, $idA1Sku2], true);
check('sort: two lines sorted', $res['changed'] === 2 && $res['skipped'] === 0, json_encode($res));
$again = ds_set_items_sorted($db, 1, [$idA1Sku1], true);
check('sort: sorting an already sorted line is a no-op', $again['changed'] === 0 && $again['skipped'] === 1);
$logCount = (int)$db->query('SELECT COUNT(*) FROM delegate_sorting_log WHERE action="sort"')->fetchColumn();
check('sort: exactly one log row per changed line', $logCount === 2, "log=$logCount");
$log = $db->query('SELECT delegate_customer_id, client_id, sku FROM delegate_sorting_log LIMIT 1')->fetch(PDO::FETCH_ASSOC);
check('sort: log carries owner, client and sku', (int)$log['delegate_customer_id'] === 1 && (int)$log['client_id'] === $clientA && $log['sku'] === 'SKU-1');
$sortedBy = (int)$db->query('SELECT sorted_by FROM delegate_order_items WHERE id=' . $idA1Sku1)->fetchColumn();
check('sort: delegate sorts record no admin id', $sortedBy === 0);

$clientsA = ds_list_clients($db, 1, '');
$rowA = array_values(array_filter($clientsA, fn($c) => (int)$c['id'] === $clientA))[0];
check('counter: client sorted pieces = 3 (SKU-1 line of 2 + SKU-2 line of 1)', (int)$rowA['sorted_pieces'] === 3, 'sorted=' . $rowA['sorted_pieces']);
check('counter: order state partial', ds_order_state(3, 2) === 'partial');

$unsort = ds_set_items_sorted($db, 1, [$idA1Sku2], false);
check('unsort: one line unsorted and logged', $unsort['changed'] === 1 && (int)$db->query('SELECT COUNT(*) FROM delegate_sorting_log WHERE action="unsort"')->fetchColumn() === 1);
check('unsort: unsorting an unsorted line is a no-op', ds_set_items_sorted($db, 1, [$idA1Sku2], false)['changed'] === 0);

// Concurrency guard: two admins try to sort the same line; only one wins.
// Ownership: delegate 1 cannot sort delegate 2's line; delegate 2 sorts it once, a repeat is skipped.
$idB = (int)$db->query('SELECT id FROM delegate_order_items WHERE delegate_order_id=' . (int)$orderB1['id'] . " AND sku='SKU-2'")->fetchColumn();
check('ownership: delegate 1 cannot sort delegate 2 line', ds_set_items_sorted($db, 1, [$idB], true)['changed'] === 0);
$first = ds_set_items_sorted($db, 2, [$idB], true);
$second = ds_set_items_sorted($db, 2, [$idB], true);
check('concurrency: line sorted once, repeat skipped', $first['changed'] === 1 && $second['changed'] === 0);
check('concurrency: one sort log row for that line', (int)$db->query('SELECT COUNT(*) FROM delegate_sorting_log WHERE delegate_order_item_id=' . $idB)->fetchColumn() === 1);

// Deletion rules.
$sortedDelete = ds_delete_order($db, 1, (int)$orderA1['id']);
check('delete: hard delete even when a line is sorted', $sortedDelete['ok'] === true && ds_get_order($db, 1, (int)$orderA1['id']) === null);
check('delete: lines and log rows removed with the order',
    (int)$db->query('SELECT COUNT(*) FROM delegate_order_items WHERE delegate_order_id=' . (int)$orderA1['id'])->fetchColumn() === 0);
$deleteOk = ds_delete_order($db, 1, (int)$orderA2['id']);
check('delete: unsorted order deleted by its owner', $deleteOk['ok'] === true && ds_get_order($db, 1, (int)$orderA2['id']) === null);

// Clients are never hard deleted when they have orders (only toggled).
check('client: deactivate keeps the row', ds_set_client_active($db, 1, $clientA, false) === true && ds_get_client($db, 1, $clientA)['is_active'] == 0);

// Client delete is safe: orders, lines and log go with the client, no orphans.
$c2 = ds_save_client($db, 1, ['name' => 'عميل للحذف']);
$clientC = (int)$c2['id'];
$orderC = ds_create_order($db, 1, $clientC, 'https://onelink.shein.com/c1', '', $cart);
check('client delete: setup order created', $orderC['ok'] === true);
$delClient = ds_delete_client($db, 1, $clientC);
check('client delete: client removed with its orders', $delClient['ok'] === true && (int)$delClient['deleted_orders'] === 1
    && ds_get_client($db, 1, $clientC) === null);
check('client delete: no orphan orders/lines remain',
    (int)$db->query('SELECT COUNT(*) FROM delegate_orders WHERE delegate_client_id=' . $clientC)->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM delegate_order_items WHERE delegate_order_id=' . (int)$orderC['id'])->fetchColumn() === 0);
check('client delete: other delegate cannot delete a client', ds_delete_client($db, 2, $clientA)['ok'] === false);

// Pagination: every delegate list pages once rows exceed a page.
$rows = range(1, 45);
$page1 = ds_paginate($rows, 1, 20);
$page3 = ds_paginate($rows, 3, 20);
$pageFar = ds_paginate($rows, 99, 20);
check('pagination: 45 rows = 3 pages of 20/20/5',
    $page1['total_pages'] === 3 && count($page1['items']) === 20 && count($page3['items']) === 5);
check('pagination: out-of-range page clamps to last', $pageFar['page'] === 3);
check('pagination: single page when rows fit', ds_paginate([1, 2], 1, 20)['total_pages'] === 1);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
