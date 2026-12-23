<?php
// Proof: delegate client delete with orders + pagination on every delegate list.
declare(strict_types=1);
require_once __DIR__ . '/../includes/delegate_sorting.php';

function dp_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }

// Every delegate list page paginates.
foreach (['clients.php', 'index.php', 'client.php', 'order.php'] as $page) {
    $src = file_get_contents(__DIR__ . '/../customer_portal/delegate_sorting/' . $page);
    dp_assert(str_contains($src, 'ds_paginate('), "$page paginates its list.");
    dp_assert(str_contains($src, 'ds_pagination_html('), "$page renders pagination links.");
}

// Two clients, two orders each; delete one client that owns orders.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$db->exec('CREATE TABLE delegate_clients (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_customer_id INTEGER, name TEXT, phone TEXT, notes TEXT, is_active INTEGER DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE delegate_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_customer_id INTEGER, delegate_client_id INTEGER, order_number TEXT, shein_link TEXT, extra_link TEXT, pieces INTEGER DEFAULT 0, total_yer REAL DEFAULT 0, exchange_rate REAL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE delegate_order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_order_id INTEGER, product_name TEXT, sku TEXT DEFAULT \'\', image_url TEXT, variant TEXT, qty INTEGER DEFAULT 1, price_sar REAL DEFAULT 0, price_yer REAL DEFAULT 0, is_sorted INTEGER DEFAULT 0, sorted_at TEXT, sorted_by INTEGER, unsorted_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE delegate_sorting_log (id INTEGER PRIMARY KEY AUTOINCREMENT, delegate_order_item_id INTEGER, action TEXT, actor_type TEXT DEFAULT \'delegate\', admin_user_id INTEGER, delegate_customer_id INTEGER, client_id INTEGER, sku TEXT DEFAULT \'\', created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$cart = ['exchange_rate_sar_yer' => 425.0, 'items' => [
    ['title' => 'قميص', 'goods_sn' => 'SKU-1', 'quantity' => 1, 'unit_price_sar' => 10, 'unit_price_yer' => 4250],
]];
$cA = (int)ds_save_client($db, 1, ['name' => 'عميل أول'])['id'];
$cB = (int)ds_save_client($db, 1, ['name' => 'عميل ثانٍ'])['id'];
foreach ([$cA, $cA, $cB, $cB] as $cid) {
    $r = ds_create_order($db, 1, $cid, 'https://onelink.shein.com/x', '', $cart);
    dp_assert($r['ok'] === true, 'Order created.');
}
dp_assert((int)$db->query('SELECT COUNT(*) FROM delegate_orders')->fetchColumn() === 4, 'Four orders exist.');

$del = ds_delete_client($db, 1, $cA);
dp_assert($del['ok'] === true && (int)$del['deleted_orders'] === 2, 'Client deleted with its 2 orders.');
dp_assert((int)$db->query('SELECT COUNT(*) FROM delegate_orders WHERE delegate_client_id=' . $cA)->fetchColumn() === 0, 'No orphan orders.');
dp_assert((int)$db->query('SELECT COUNT(*) FROM delegate_order_items i LEFT JOIN delegate_orders o ON o.id=i.delegate_order_id WHERE o.id IS NULL')->fetchColumn() === 0, 'No orphan lines.');
dp_assert((int)$db->query('SELECT COUNT(*) FROM delegate_orders WHERE delegate_client_id=' . $cB)->fetchColumn() === 2, 'Other client untouched.');

// Pagination across >1 page of clients.
for ($i = 0; $i < 25; $i++) ds_save_client($db, 1, ['name' => 'عميل ' . $i]);
$clients = ds_list_clients($db, 1, '');
$p1 = ds_paginate($clients, 1, 20);
$p2 = ds_paginate($clients, 2, 20);
dp_assert($p1['total_pages'] === 2 && count($p1['items']) === 20 && count($p2['items']) === count($clients) - 20, 'Client list pages at 20.');

echo "Delegate client delete + pagination proof passed.\n";
