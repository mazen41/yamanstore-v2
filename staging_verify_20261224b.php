<?php
// One-off staging verification + repair. Token-guarded, staging host only.
// Default action=check is read-only. action=backup dumps DB outside web root.
// action=repair_rate&confirm=1 fixes approval item YER totals to configured rate.
// action=seed_statuses&confirm=1 inserts default basket statuses (idempotent).
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'staging.yamanstore.org') { http_response_code(403); exit("staging only\n"); }
if (!hash_equals('5c58c880d01ea709b6fef54d66be038f', (string)($_GET['token'] ?? ''))) { http_response_code(403); exit("bad token\n"); }
require_once __DIR__ . '/config/database.php';
$action = (string)($_GET['action'] ?? 'check');
$confirm = (string)($_GET['confirm'] ?? '') === '1';

function out($label, $rows): void {
    echo "== {$label} ==\n";
    foreach ((array)$rows as $r) echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    if (!$rows) echo "(none)\n";
}

if ($action === 'backup') {
    $docroot = realpath(__DIR__);
    $dir = null;
    foreach ([dirname($docroot, 2) . '/backups', dirname($docroot) . '/backups', '/root/backups'] as $c) {
        if (str_starts_with($c, $docroot)) continue;
        if (!is_dir($c)) @mkdir($c, 0700, true);
        if (is_dir($c) && is_writable($c)) { $dir = $c; break; }
    }
    if ($dir === null) { http_response_code(500); exit("no writable non-web backup directory\n"); }
    $stamp = date('Ymd-His');
    $path = $dir . '/yaman-staging-' . $stamp . '.sql.gz';
    $gz = gzopen($path, 'wb9');
    if (!$gz) { http_response_code(500); exit("cannot open backup file\n"); }
    gzwrite($gz, "-- Yaman staging backup {$stamp}\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $totalRows = 0;
    foreach ($tables as $table) {
        $create = $db->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM);
        gzwrite($gz, "\nDROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n");
        $stmt = $db->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols = implode(',', array_map(static fn($c) => '`' . $c . '`', array_keys($row)));
            $vals = implode(',', array_map(static fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), array_values($row)));
            gzwrite($gz, "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals});\n");
            $totalRows++;
        }
    }
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);
    chmod($path, 0600);
    echo "BACKUP_OK path={$path} size=" . filesize($path) . " tables=" . count($tables) . " rows={$totalRows}\n";
    exit;
}

if ($action === 'guard_check') {
    require_once __DIR__ . '/includes/basket_status_accounting.php';
    out('linked_live_orders_basket2', yaman_basket_linked_live_orders($db, 2));
    try { yaman_basket_assert_no_live_linked_orders($db, 2, 'إلغاء'); echo "GUARD_NOT_TRIGGERED\n"; }
    catch (DomainException $e) { echo 'GUARD_TRIGGERED: ' . $e->getMessage() . "\n"; }
    out('dropdown_statuses', yaman_basket_statuses($db));
    exit;
}

$rate = (float)$db->query("SELECT setting_value FROM system_settings WHERE setting_key='exchange_rate_sar_yer' LIMIT 1")->fetchColumn();
echo "configured_rate={$rate}\n";

if ($action === 'seed_statuses') {
    $defaults = [
        ['pending', 'Pending', 'قيد الانتظار', 0],
        ['ordered', 'Ordered', 'تم الطلب', 1],
        ['purchased', 'Purchased', 'تم الشراء', 0],
        ['received', 'Received', 'تم الاستلام', 0],
        ['under_review', 'Under review', 'قيد المراجعة', 0],
        ['approved', 'Approved', 'معتمد', 0],
        ['cancelled', 'Cancelled', 'ملغي', 0],
        ['rejected', 'Rejected', 'مرفوض', 0],
        ['draft', 'Draft', 'مسودة', 0],
    ];
    if (!$confirm) { echo "DRY seed_statuses: would INSERT IGNORE " . count($defaults) . " defaults\n"; exit; }
    $stmt = $db->prepare('INSERT IGNORE INTO purchase_basket_statuses (status_key, status_name_en, status_name_ar, is_default) VALUES (?,?,?,?)');
    $inserted = 0;
    foreach ($defaults as $d) { $stmt->execute($d); $inserted += $stmt->rowCount(); }
    echo "SEEDED inserted={$inserted}\n";
    out('statuses_after', $db->query('SELECT * FROM purchase_basket_statuses ORDER BY is_default DESC, id')->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// Approvals with SHEIN rows: stored total vs SAR*qty*rate
$approvals = $db->query(
    "SELECT oa.id, oa.status, oa.shein_exchange_rate_sar_yer, oa.subtotal_amount, oa.total_after_discounts, oa.final_order_id,
            COUNT(ai.id) AS shein_rows,
            SUM(ai.total) AS stored_total,
            SUM(ROUND(ai.unit_price_sar * ai.item_count * {$rate}, 2)) AS rate_total,
            SUM(ai.unit_price_sar * ai.item_count) AS sar_total
     FROM order_approvals oa JOIN order_approval_items ai ON ai.approval_id = oa.id
     WHERE ai.shein_sku IS NOT NULL AND ai.shein_sku <> ''
     GROUP BY oa.id ORDER BY oa.id"
)->fetchAll(PDO::FETCH_ASSOC);
out('approvals_shein', $approvals);
out('approval_items_shein', $db->query(
    "SELECT id, approval_id, shein_sku, unit_price_sar, unit_price_yer, item_count, total,
            ROUND(unit_price_sar * item_count * {$rate}, 2) AS rate_total, shein_quantity_available
     FROM order_approval_items WHERE shein_sku IS NOT NULL AND shein_sku <> '' ORDER BY approval_id, id"
)->fetchAll(PDO::FETCH_ASSOC));

if ($action === 'repair_rate') {
    $rows = $db->query(
        "SELECT ai.id, ai.approval_id, ai.total AS old_total,
                ROUND(ai.unit_price_sar * ai.item_count * {$rate}, 2) AS new_total,
                ROUND(ai.unit_price_sar * {$rate}, 2) AS new_unit_yer
         FROM order_approval_items ai JOIN order_approvals oa ON oa.id = ai.approval_id
         WHERE oa.status = 'pending' AND ai.shein_sku IS NOT NULL AND ai.shein_sku <> ''
           AND ai.unit_price_sar IS NOT NULL AND ai.unit_price_sar > 0
           AND ABS(ai.total - ROUND(ai.unit_price_sar * ai.item_count * {$rate}, 2)) > 0.009
         ORDER BY ai.approval_id, ai.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    out($confirm ? 'repair_rate_applying' : 'repair_rate_dry_run', $rows);
    if ($confirm) {
        $db->beginTransaction();
        $upd = $db->prepare('UPDATE order_approval_items SET total = ?, unit_price_yer = ? WHERE id = ?');
        foreach ($rows as $r) $upd->execute([$r['new_total'], $r['new_unit_yer'], $r['id']]);
        $db->prepare("UPDATE order_approvals SET shein_exchange_rate_sar_yer = ? WHERE status='pending'")->execute([$rate]);
        // Header totals follow the repaired lines (minus stored discounts).
        $db->exec("UPDATE order_approvals oa SET
            oa.subtotal_amount = (SELECT COALESCE(SUM(total),0) FROM order_approval_items WHERE approval_id = oa.id),
            oa.total_after_discounts = GREATEST(0, (SELECT COALESCE(SUM(total),0) FROM order_approval_items WHERE approval_id = oa.id)
                - COALESCE(oa.automatic_discount_amount,0) - COALESCE(oa.coupon_discount_amount,0))
            WHERE oa.status='pending' AND oa.id IN (SELECT DISTINCT approval_id FROM order_approval_items WHERE shein_sku IS NOT NULL AND shein_sku <> '')");
        $db->commit();
        echo 'REPAIRED rows=' . count($rows) . "\n";
        out('approvals_after', $db->query(
            "SELECT oa.id, oa.status, SUM(ai.total) AS stored_total,
                    SUM(ROUND(ai.unit_price_sar * ai.item_count * {$rate}, 2)) AS rate_total
             FROM order_approvals oa JOIN order_approval_items ai ON ai.approval_id = oa.id
             WHERE ai.shein_sku IS NOT NULL AND ai.shein_sku <> '' GROUP BY oa.id ORDER BY oa.id"
        )->fetchAll(PDO::FETCH_ASSOC));
    }
    exit;
}

out('basket_statuses_table', $db->query('SELECT * FROM purchase_basket_statuses ORDER BY is_default DESC, id')->fetchAll(PDO::FETCH_ASSOC));
out('baskets', $db->query('SELECT id, basket_code, basket_name, status, purchase_group_id, final_amount, payment_source_type FROM purchase_baskets ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
out('orders', $db->query('SELECT id, order_number, status, basket_id, purchase_group_id, subtotal_amount, final_amount FROM customer_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
out('basket_items_links', $db->query('SELECT basket_id, order_id, COUNT(*) AS n FROM basket_items WHERE order_id IS NOT NULL GROUP BY basket_id, order_id')->fetchAll(PDO::FETCH_ASSOC));
try { out('journal_90_110', $db->query(
    "SELECT je.id, je.entry_date, je.source_module, je.source_id, je.description,
            GROUP_CONCAT(CONCAT(a.code, ':', jei.type, ':', jei.amount) ORDER BY jei.id SEPARATOR ' | ') AS entry_lines
     FROM journal_entries je JOIN journal_entry_items jei ON jei.entry_id = je.id
     JOIN accounts a ON a.id = jei.account_id
     WHERE je.id >= 90 GROUP BY je.id ORDER BY je.id"
)->fetchAll(PDO::FETCH_ASSOC));
// 1300 net per basket across basket-sourced entries and their reversals
out('account_1300_by_basket', $db->query(
    "SELECT pb.id AS basket_id, pb.basket_code, pb.status,
            COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net_1300
     FROM purchase_baskets pb
     LEFT JOIN journal_entries je ON (
        (je.source_module IN ('baskets','basket_cogs_repair') AND je.source_id = pb.id)
        OR (je.source_module IN ('baskets_reversal','basket_cogs_repair_reversal','baskets_cancel_reversal','basket_cogs_repair_cancel_reversal')
            AND je.source_id IN (SELECT id FROM journal_entries WHERE source_module IN ('baskets','basket_cogs_repair') AND source_id = pb.id))
     )
     LEFT JOIN journal_entry_items jei ON jei.entry_id = je.id
        AND jei.account_id = (SELECT id FROM accounts WHERE code='1300' ORDER BY id LIMIT 1)
     GROUP BY pb.id ORDER BY pb.id"
)->fetchAll(PDO::FETCH_ASSOC));
out('account_1300_total', $db->query(
    "SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net_1300_all
     FROM journal_entry_items jei WHERE jei.account_id = (SELECT id FROM accounts WHERE code='1300' ORDER BY id LIMIT 1)"
)->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) { echo "SECTION_ERROR: " . $e->getMessage() . "\n"; }
echo "CHECK_DONE\n";
