<?php
/**
 * modules/sorting/ajax_delegate.php
 *
 * Admin scanner support for Delegate Sorting lines (delegate_order_items).
 *
 *   action=search  (GET or POST) sku=<string>          -> every delegate line with that SKU
 *   action=sort    (POST JSON ids=[...])               -> marks lines sorted (permission: sorting edit)
 *   action=unsort  (POST JSON ids=[...])               -> marks lines unsorted (permission: sorting edit)
 *
 * Only the admin sorts. Delegates never reach this file.
 * Writes go through ds_set_items_sorted(): atomic per line, logged in delegate_sorting_log.
 */

session_start();
header('Content-Type: application/json; charset=utf-8');

function delegate_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isset($_SESSION['user_id'])) {
    delegate_json(['success' => false, 'message' => 'انتهت الجلسة؛ سجّل الدخول مرة أخرى'], 401);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/check_permissions.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/delegate_sorting.php';

$userId = (int)$_SESSION['user_id'];
if (!hasPermission($userId, 'sorting', 'view') && !hasPermission($userId, 'sorting', 'edit')) {
    delegate_json(['success' => false, 'message' => 'ليس لديك صلاحية الفرز'], 403);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
// Action comes from the query string (?action=) or from the JSON body. Both are accepted.
$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
if (!is_array($jsonBody)) {
    $jsonBody = [];
}
$action = (string)($_REQUEST['action'] ?? $jsonBody['action'] ?? '');
if ($action === 'sort_selected') {
    $action = 'sort';
}

if ($action === 'search') {
    $sku = trim((string)($_REQUEST['sku'] ?? ''));
    if ($sku === '') {
        delegate_json(['success' => false, 'message' => 'يرجى إدخال SKU صالح'], 422);
    }
    $rows = ds_find_lines_by_sku($db, $sku);
    $lines = [];
    foreach ($rows as $r) {
        $lines[] = [
            'id' => (int)$r['id'],
            'sku' => (string)$r['sku'],
            'product_name' => (string)$r['product_name'],
            'image_url' => (string)($r['image_url'] ?? ''),
            'variant' => (string)($r['variant'] ?? ''),
            'qty' => (int)$r['qty'],
            'is_sorted' => (int)$r['is_sorted'] === 1,
            'sorted_at' => $r['sorted_at'],
            'order_number' => (string)$r['order_number'],
            'delegate_name' => (string)$r['delegate_name'],
            'client_name' => (string)$r['client_name'],
        ];
    }
    delegate_json([
        'success' => true,
        'sku' => $sku,
        'lines' => $lines,
        'message' => $lines ? '' : 'لا توجد طلبات مندوبين بهذا SKU',
    ]);
}

if ($action === 'sort' || $action === 'unsort') {
    if ($method !== 'POST') {
        delegate_json(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
    }
    if (!hasPermission($userId, 'sorting', 'edit')) {
        delegate_json(['success' => false, 'message' => 'ليس لديك صلاحية تعديل الفرز'], 403);
    }
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($csrf) || !hash_equals(yaman_csrf_token(), $csrf)) {
        delegate_json(['success' => false, 'message' => 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة'], 403);
    }
    $ids = is_array($jsonBody['ids'] ?? null) ? $jsonBody['ids'] : [];
    if ($ids === []) {
        delegate_json(['success' => false, 'message' => 'لم تحدد أي منتج'], 422);
    }
    try {
        $res = ds_set_items_sorted($db, $userId, $ids, $action === 'sort');
    } catch (Throwable $e) {
        error_log('delegate sorting failed: ' . $e->getMessage());
        delegate_json(['success' => false, 'message' => 'تعذر تنفيذ الفرز؛ لم يتغير أي منتج'], 500);
    }
    $verb = $action === 'sort' ? 'فرز' : 'إلغاء فرز';
    delegate_json([
        'success' => true,
        'changed' => $res['changed'],
        'skipped' => $res['skipped'],
        'message' => $res['changed'] . ' منتج: تم ' . $verb . ' · تخطّي ' . $res['skipped'] . ' (بالفعل أو غير موجود)',
    ]);
}

delegate_json(['success' => false, 'message' => 'إجراء غير معروف'], 400);
