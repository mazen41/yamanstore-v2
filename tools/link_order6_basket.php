<?php
/**
 * One-off staging tool: link order 6 to a purchase basket so COGS posts.
 * Default: read-only listing. Mutates only with basket_id + confirm=1.
 * DELETE THIS FILE after use.
 */
declare(strict_types=1);
const LINK_TOKEN = '8da466e9647a0d86d37de39a2b1ffcba';
const ORDER_ID = 6;

$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if ($host !== 'staging.yamanstore.org') { http_response_code(403); exit('Staging only.'); }
if (!hash_equals(LINK_TOKEN, (string)($_GET['token'] ?? ''))) { http_response_code(403); exit('Bad token.'); }

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/order_accounting_helpers.php';
header('Content-Type: text/plain; charset=utf-8');

$orderStmt = $db->prepare('SELECT id, order_number, status, final_amount, basket_id, purchase_group_id FROM customer_orders WHERE id=?');
$orderStmt->execute([ORDER_ID]);
$order = $orderStmt->fetch(PDO::FETCH_ASSOC);
if (!$order) exit("Order 6 not found.\n");
echo "Order: " . json_encode($order, JSON_UNESCAPED_UNICODE) . "\n";
$links = $db->prepare('SELECT id, basket_id, quantity, unit_price, total_price FROM basket_items WHERE order_id=?');
$links->execute([ORDER_ID]);
echo "basket_items links: " . json_encode($links->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) . "\n\n";

$baskets = $db->query("SELECT id, basket_code, basket_name, status, purchase_group_id, final_amount, estimated_total, total_items, created_at
    FROM purchase_baskets ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
echo "Candidate baskets (id | code | name | status | group | final_amount | estimated_total | items | created):\n";
foreach ($baskets as $b) {
    echo implode(' | ', [$b['id'], $b['basket_code'], $b['basket_name'], $b['status'], $b['purchase_group_id'], $b['final_amount'], $b['estimated_total'], $b['total_items'], $b['created_at']]) . "\n";
}

$basketId = (int)($_GET['basket_id'] ?? 0);
if ($basketId < 1 || ($_GET['confirm'] ?? '') !== '1') {
    echo "\nRead-only. To link: add &basket_id=<id>&confirm=1\n";
    exit;
}
$check = $db->prepare('SELECT id, purchase_group_id FROM purchase_baskets WHERE id=?');
$check->execute([$basketId]);
$basket = $check->fetch(PDO::FETCH_ASSOC);
if (!$basket) exit("\nBasket $basketId not found. Nothing changed.\n");

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1) {
    $userId = (int)$db->query('SELECT id FROM users WHERE is_admin=1 ORDER BY id LIMIT 1')->fetchColumn();
}
$db->beginTransaction();
try {
    $db->prepare('UPDATE customer_orders SET basket_id=?, purchase_group_id=COALESCE(purchase_group_id, ?) WHERE id=?')
        ->execute([$basketId, $basket['purchase_group_id'], ORDER_ID]);
    $fresh = $db->prepare('SELECT * FROM customer_orders WHERE id=? FOR UPDATE');
    $fresh->execute([ORDER_ID]);
    $entryId = yaman_post_delivered_order_cogs($db, $fresh->fetch(PDO::FETCH_ASSOC), $userId);
    $db->commit();
    echo "\nLinked order 6 to basket $basketId. COGS entry: " . ($entryId ? "#$entryId" : 'none posted (already posted, or no resolvable cost/revenue)') . "\n";
    echo "Now DELETE tools/link_order6_basket.php from the server/repo.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo "\nFailed, rolled back: " . $e->getMessage() . "\n";
}
