<?php
// modules/orders/ajax/save_approval_shein.php
// Stores a SHEIN basket fetched from the approval page on that pending approval.
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once '../../../config/database.php';
if (!defined('YAMAN_SKIP_ROUTE_PERMISSION')) define('YAMAN_SKIP_ROUTE_PERMISSION', true);
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/csrf.php';
require_once '../../../includes/shein_cart_session.php';
require_once '../../../includes/approval_shein_basket.php';

function approval_shein_respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    approval_shein_respond(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
}

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    approval_shein_respond(['success' => false, 'message' => 'انتهت الجلسة؛ سجّل الدخول مرة أخرى'], 401);
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || !hash_equals(yaman_csrf_token(), $csrf)) {
    approval_shein_respond(['success' => false, 'message' => 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة'], 403);
}
if (!canApproveOrderApprovals($userId)) {
    approval_shein_respond(['success' => false, 'message' => 'ليس لديك صلاحية اعتماد الطلبات'], 403);
}

$request = json_decode((string)file_get_contents('php://input'), true);
$request = is_array($request) ? $request : [];
$approvalId = (int)($request['approval_id'] ?? 0);
$importToken = trim((string)($request['import_token'] ?? ''));
if ($approvalId <= 0 || $importToken === '') {
    approval_shein_respond(['success' => false, 'message' => 'بيانات الطلب أو السلة غير مكتملة'], 422);
}

try {
    $approvalStmt = $db->prepare('SELECT id, status FROM order_approvals WHERE id = ? LIMIT 1');
    $approvalStmt->execute([$approvalId]);
    $approval = $approvalStmt->fetch(PDO::FETCH_ASSOC);
    if (!$approval || $approval['status'] !== 'pending') {
        approval_shein_respond(['success' => false, 'message' => 'الطلب غير موجود أو تمت معالجته بالفعل'], 422);
    }

    $rowsStmt = $db->prepare('SELECT product_link, shein_sku FROM order_approval_items WHERE approval_id = ?');
    $rowsStmt->execute([$approvalId]);
    $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
    $basketLink = yaman_approval_basket_link($rows);
    if ($basketLink === '') {
        approval_shein_respond(['success' => false, 'message' => 'لا يوجد رابط سلة SHEIN صالح في هذا الطلب'], 422);
    }

    $entry = yaman_shein_get_import($importToken, 'admin', $userId);
    $cart = is_array($entry['cart'] ?? null) ? $entry['cart'] : null;
    if (!$cart || empty($cart['items']) || !is_array($cart['items'])) {
        approval_shein_respond(['success' => false, 'message' => 'انتهت صلاحية جلب السلة؛ اضغط جلب SHEIN مرة أخرى'], 422);
    }
    if ((string)($cart['share_url'] ?? '') !== $basketLink) {
        approval_shein_respond(['success' => false, 'message' => 'السلة المجلوبة لا تطابق رابط هذا الطلب؛ اضغط جلب SHEIN مرة أخرى'], 422);
    }
    $exchangeRate = (float)($cart['exchange_rate_sar_yer'] ?? 0);
    if (!is_finite($exchangeRate) || $exchangeRate <= 0) {
        approval_shein_respond(['success' => false, 'message' => 'سعر الصرف غير مضبوط في إعدادات النظام'], 422);
    }

    $count = yaman_approval_store_shein_items($db, $approvalId, $cart['items'], $basketLink, $exchangeRate);
    unset($_SESSION['shein_cart_imports'][$importToken]);

    approval_shein_respond(['success' => true, 'item_count' => $count, 'message' => 'تم جلب ' . $count . ' منتج من السلة وحفظه في الطلب']);
} catch (Throwable $e) {
    error_log('Approval SHEIN save failed: ' . $e->getMessage());
    approval_shein_respond(['success' => false, 'message' => 'تعذر حفظ منتجات السلة في الطلب'], 500);
}
