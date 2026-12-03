<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/check_permissions.php';
require_once __DIR__ . '/../../../includes/csrf.php';

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
}
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0 || !hasPermission($userId, 'customers', 'edit')) {
    respond(['success' => false, 'message' => 'ليس لديك صلاحية لتعديل ميزة فرز المندوب'], 403);
}
yaman_csrf_require_post();

$body = json_decode(file_get_contents('php://input'), true);
$body = is_array($body) ? $body : $_POST;
$state = filter_var($body['state'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($state, [0, 1], true)) {
    respond(['success' => false, 'message' => 'الحالة المطلوبة غير صالحة'], 422);
}

try {
    if (($body['action'] ?? '') === 'bulk') {
        $stmt = $db->prepare('UPDATE customers SET is_sorting_delegate = ?, updated_at = updated_at WHERE is_sorting_delegate <> ?');
        $stmt->execute([$state, $state]);
        $changed = $stmt->rowCount();
        $message = $state === 1
            ? "تم تفعيل الفرز لـ {$changed} عميل"
            : "تم تعطيل الفرز لـ {$changed} عميل";
        respond(['success' => true, 'state' => $state, 'changed_count' => $changed, 'message' => $message]);
    }

    $customerId = filter_var($body['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($customerId === false || $customerId === null) {
        respond(['success' => false, 'message' => 'العميل المحدد غير صالح'], 422);
    }
    $stmt = $db->prepare(
        'UPDATE customers SET is_sorting_delegate = ?, updated_at = updated_at WHERE id = ? AND is_sorting_delegate <> ?'
    );
    $stmt->execute([$state, $customerId, $state]);
    $changed = $stmt->rowCount();
    $check = $db->prepare('SELECT is_sorting_delegate FROM customers WHERE id = ? LIMIT 1');
    $check->execute([$customerId]);
    $savedState = $check->fetchColumn();
    if ($savedState === false) {
        respond(['success' => false, 'message' => 'العميل غير موجود'], 404);
    }
    $message = (int)$savedState === 1 ? 'تم تفعيل فرز المندوب' : 'تم تعطيل فرز المندوب';
    respond(['success' => true, 'state' => (int)$savedState, 'changed_count' => $changed, 'message' => $message]);
} catch (Throwable $e) {
    error_log('Customer delegate sorting toggle failed: ' . $e->getMessage());
    respond(['success' => false, 'message' => 'تعذر تحديث ميزة فرز المندوب'], 500);
}
