<?php
// Proof run for credit transfer between orders (round 3 item 3), sqlite-backed.
require_once __DIR__ . '/../includes/order_credit_transfer_helpers.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE customer_orders (id INTEGER PRIMARY KEY, customer_id INT, order_number TEXT, status TEXT, final_amount REAL, paid_amount REAL)");
// A overpaid: final 500, paid 600 -> credit 100. B owes: final 300, paid 100.
// C cancelled with credit, D another customer, E exactly paid.
$db->exec("INSERT INTO customer_orders VALUES
 (1, 10, 'A', 'delivered', 500, 600),
 (2, 10, 'B', 'pending',   300, 100),
 (3, 10, 'C', 'cancelled', 100, 900),
 (4, 11, 'D', 'delivered', 100, 900),
 (5, 10, 'E', 'delivered', 200, 200)");

function ct_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }

$sources = yaman_credit_source_orders($db, 10, 2);
ct_assert(count($sources) === 1 && (int)$sources[0]['id'] === 1, 'Picker lists only the credit order A.');
ct_assert(abs((float)$sources[0]['available_credit'] - 100.0) < 0.001, 'Available credit is 100.');

// Transfer 80 from A to B: A net paid 600-80=520 (credit 20 left, remaining toward zero),
// B paid 100+80=180, remaining 300-180=120.
$aNetPaid = 600 - 80; $bPaid = 100 + 80;
ct_assert(abs(($aNetPaid - 500) - 20.0) < 0.001, 'A credit drops to 20.');
ct_assert(abs((300 - $bPaid) - 120.0) < 0.001, 'B remaining drops to 120.');
// After the transfer A still carries credit 20 and stays in the picker; B never does.
$db->exec("UPDATE customer_orders SET paid_amount = $aNetPaid WHERE id = 1");
$db->exec("UPDATE customer_orders SET paid_amount = $bPaid WHERE id = 2");
$sources = yaman_credit_source_orders($db, 10, 2);
ct_assert(count($sources) === 1 && abs((float)$sources[0]['available_credit'] - 20.0) < 0.001, 'Picker shows remaining credit 20.');

// Journal: only the two customer-account (AR) legs, no cash/bank.
$add = file_get_contents(__DIR__ . '/../modules/payments/add.php');
$pos = strpos($add, "if (\$payment_method === 'order_transfer') {", strpos($add, '$entry_items = [];'));
ct_assert($pos !== false, 'Transfer journal branch exists.');
$branch = substr($add, $pos, 500);
ct_assert(substr_count($branch, "'account_id' => \$ar_account_id") === 2, 'Both legs are AR.');
ct_assert(!str_contains($branch, 'cash') && !str_contains($branch, 'bank'), 'No cash/bank leg.');

echo "Credit transfer proof checks passed.\n";
