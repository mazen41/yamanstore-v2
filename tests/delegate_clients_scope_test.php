<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/delegate_clients_helpers.php';

function dc_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-12-04 20:00:00', 0);

$pdo->exec('
    CREATE TABLE customers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        is_sorting_delegate INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE delegate_customers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        delegate_customer_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        phone TEXT NULL,
        whatsapp TEXT NULL,
        notes TEXT NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE UNIQUE INDEX uq_delegate_customers_owner_phone ON delegate_customers (delegate_customer_id, phone);
    CREATE TABLE customer_orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_number TEXT NOT NULL,
        customer_id INTEGER NOT NULL,
        delegate_customer_id INTEGER NULL,
        status TEXT NOT NULL DEFAULT "new",
        final_amount REAL NOT NULL DEFAULT 0,
        paid_amount REAL NOT NULL DEFAULT 0
    );
');

// Seed Delegate A (id=1), Delegate B (id=2), Non-delegate C (id=3)
$pdo->exec("INSERT INTO customers (id, name, is_sorting_delegate) VALUES (1, 'Delegate A', 1), (2, 'Delegate B', 1), (3, 'Regular C', 0)");

// 1. Add client for Delegate A (name required, phone optional)
$emptyName = yaman_delegate_save_client($pdo, 1, ['name' => '   ']);
dc_assert(!$emptyName['success'] && $emptyName['status'] === 422, 'Empty client name must be rejected.');

$c1 = yaman_delegate_save_client($pdo, 1, ['name' => 'Client A1', 'phone' => '777111222', 'whatsapp' => '777111222']);
dc_assert($c1['success'] && $c1['client_id'] > 0, 'Delegate A should add Client A1.');

// Multiple clients with NULL phone allowed
$c2 = yaman_delegate_save_client($pdo, 1, ['name' => 'Client A2 NoPhone', 'phone' => '']);
$c3 = yaman_delegate_save_client($pdo, 1, ['name' => 'Client A3 NoPhone', 'phone' => null]);
dc_assert($c2['success'] && $c3['success'], 'Multiple clients without phone must be allowed.');

// Duplicate phone for same delegate blocked
$dup = yaman_delegate_save_client($pdo, 1, ['name' => 'Dup Phone', 'phone' => '777111222']);
dc_assert(!$dup['success'] && $dup['status'] === 422, 'Duplicate phone for same delegate must be blocked.');

// Same phone allowed for Delegate B
$b1 = yaman_delegate_save_client($pdo, 2, ['name' => 'Client B1', 'phone' => '777111222']);
dc_assert($b1['success'], 'Same phone under Delegate B must be allowed.');

// 2. Ownership checks: Delegate A cannot fetch, edit, or toggle Delegate B's client
dc_assert(yaman_delegate_get_client($pdo, 1, (int)$b1['client_id']) === null, 'Delegate A cannot access Delegate B client.');
$forgedEdit = yaman_delegate_save_client($pdo, 1, ['name' => 'Hacked'], (int)$b1['client_id']);
dc_assert(!$forgedEdit['success'] && $forgedEdit['status'] === 403 && $forgedEdit['message'] === 'غير مصرح', 'Forged edit must return 403 غير مصرح.');
$forgedToggle = yaman_delegate_toggle_client($pdo, 1, (int)$b1['client_id'], 0);
dc_assert(!$forgedToggle['success'] && $forgedToggle['status'] === 403, 'Forged toggle must return 403.');

// 3. Order scoping: Delegate A owns order 1 (self) & order 2 (Client A1); Delegate B owns order 3; Regular C owns order 4
$pdo->exec("
    INSERT INTO customer_orders (id, order_number, customer_id, delegate_customer_id, status, final_amount, paid_amount) VALUES
    (1, 'ORD-1', 1, NULL, 'new', 1000, 0),
    (2, 'ORD-2', 1, {$c1['client_id']}, 'new', 2000, 500),
    (3, 'ORD-3', 2, {$b1['client_id']}, 'new', 3000, 0),
    (4, 'ORD-4', 3, NULL, 'new', 4000, 0),
    (5, 'ORD-5', 1, {$b1['client_id']}, 'new', 5000, 0)
");

$listA = yaman_delegate_list_clients($pdo, 1);
dc_assert(count($listA) === 3, 'Delegate A should see only his 3 clients.');
$a1Row = array_values(array_filter($listA, static fn($r) => (int)$r['id'] === (int)$c1['client_id']))[0];
dc_assert((int)$a1Row['orders_count'] === 1 && (float)$a1Row['total_amount'] === 2000.0 && (float)$a1Row['remaining_amount'] === 1500.0, 'Client A1 totals must match.');

dc_assert(yaman_delegate_order_in_scope($pdo, 1, 1)['ok'] === true, 'Delegate A own self order in scope.');
dc_assert(yaman_delegate_order_in_scope($pdo, 1, 2)['ok'] === true, 'Delegate A client order in scope.');
dc_assert(yaman_delegate_order_in_scope($pdo, 1, 3)['status'] === 403, 'Delegate B order must be 403 for Delegate A.');
dc_assert(yaman_delegate_order_in_scope($pdo, 1, 4)['status'] === 403, 'Regular customer order must be 403 for Delegate A.');
dc_assert(yaman_delegate_order_in_scope($pdo, 1, 5)['status'] === 403, 'Order with forged foreign delegate_customer_id must be 403.');

// 4. Delete order guardrails
$ord1 = yaman_delegate_order_in_scope($pdo, 1, 1)['order'];
$ord2 = yaman_delegate_order_in_scope($pdo, 1, 2)['order'];
$ord3 = $pdo->query('SELECT * FROM customer_orders WHERE id = 3')->fetch(PDO::FETCH_ASSOC);

dc_assert(yaman_delegate_can_delete_order($ord1, 1, 0)['allowed'] === true, 'Unpaid new unsorted own order can be deleted.');
dc_assert(yaman_delegate_can_delete_order($ord1, 1, 1)['allowed'] === false, 'Sorted order cannot be deleted.');
dc_assert(yaman_delegate_can_delete_order($ord2, 1, 0)['allowed'] === false, 'Paid order cannot be deleted.');
dc_assert(yaman_delegate_can_delete_order($ord3, 1, 0)['status'] === 403, 'Foreign order delete must be 403.');
$ord1['status'] = 'processing';
dc_assert(yaman_delegate_can_delete_order($ord1, 1, 0)['allowed'] === false, 'Non-new order cannot be deleted.');

// 5. Endpoint & static checks for non-delegate rejection and removal of edit link
$clientsPageSrc = file_get_contents(__DIR__ . '/../customer_portal/delegate_clients.php');
dc_assert(str_contains($clientsPageSrc, "is_sorting_delegate") && str_contains($clientsPageSrc, "'غير مصرح'"), 'delegate_clients.php must block non-delegates with غير مصرح.');
$sortingPageSrc = file_get_contents(__DIR__ . '/../customer_portal/sorting_portal.php');
dc_assert(!str_contains($sortingPageSrc, 'modules/orders/edit.php'), 'sorting_portal.php must not link to modules/orders/edit.php.');

echo "Delegate clients and scoping checks passed.\n";
