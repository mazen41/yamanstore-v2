<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([]);
    exit();
}

require_once '../../../config/database.php';
require_once '../../../includes/check_permissions.php';

$userId = (int)$_SESSION['user_id'];
if (!hasPermission($userId, 'orders', 'add')) {
    http_response_code(403);
    echo json_encode([]);
    exit();
}

$query = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($query, 'UTF-8') < 2) {
    echo json_encode([]);
    exit();
}

try {
    $stmt = $db->prepare("SELECT c.id, c.name, c.customer_code, c.mobile_number, c.whatsapp_number, c.email,
            c.city_name, c.currency, ct.id AS type_id, ct.name AS type_name,
            ct.discount_percentage AS type_discount
        FROM customers c
        LEFT JOIN customer_types ct ON ct.id = c.customer_type_id
        WHERE c.is_active = 1
          AND (c.name LIKE ? OR c.customer_code LIKE ? OR c.mobile_number LIKE ? OR c.whatsapp_number LIKE ?)
        ORDER BY c.name
        LIMIT 30");
    $like = '%' . $query . '%';
    $stmt->execute([$like, $like, $like, $like]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('Order customer search failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([]);
}
