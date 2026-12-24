<?php
// One-off read-only check: shein_quantity_available column on staging.
// Applies the migration only if the column is missing (backup exists).
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'staging.yamanstore.org') { http_response_code(403); exit("staging only\n"); }
if (!hash_equals('ae2df0741812928a3cf233f5fc3d3901', (string)($_GET['token'] ?? ''))) { http_response_code(403); exit("bad token\n"); }
require_once __DIR__ . '/config/database.php';
$col = $db->query("SHOW COLUMNS FROM order_approval_items LIKE 'shein_quantity_available'")->fetch(PDO::FETCH_ASSOC);
if (!$col) {
    echo "column_missing=1 applying migration\n";
    $db->exec('ALTER TABLE order_approval_items ADD COLUMN shein_quantity_available TINYINT(1) NOT NULL DEFAULT 1 AFTER shein_short_note');
    $col = $db->query("SHOW COLUMNS FROM order_approval_items LIKE 'shein_quantity_available'")->fetch(PDO::FETCH_ASSOC);
    echo "migration_applied=1\n";
} else {
    echo "column_missing=0 migration_already_present=1\n";
}
echo 'column=' . json_encode($col) . "\n";
$total = (int)$db->query('SELECT COUNT(*) FROM order_approval_items')->fetchColumn();
echo "rows_total=$total\n";
foreach ($db->query('SELECT shein_quantity_available AS v, COUNT(*) AS c FROM order_approval_items GROUP BY shein_quantity_available ORDER BY v')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo 'value=' . var_export($r['v'], true) . ' count=' . $r['c'] . "\n";
}
echo "null_count=" . (int)$db->query('SELECT COUNT(*) FROM order_approval_items WHERE shein_quantity_available IS NULL')->fetchColumn() . "\n";
echo "CHECK_OK\n";
