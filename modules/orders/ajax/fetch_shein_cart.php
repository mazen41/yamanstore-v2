<?php
session_start();
set_time_limit(70);
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], JSON_UNESCAPED_UNICODE);
    exit();
}

require_once '../../../config/database.php';
require_once '../../../includes/shein_cart_session.php';
// This endpoint authenticates either an order-authorized admin or a portal
// customer through its active customer token; the module-only route guard
// would reject portal customers before that endpoint-specific check runs.
if (!defined('YAMAN_SKIP_ROUTE_PERMISSION')) define('YAMAN_SKIP_ROUTE_PERMISSION', true);
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/csrf.php';

$request = json_decode(file_get_contents('php://input'), true);
$request = is_array($request) ? $request : [];
$userId = (int)($_SESSION['user_id'] ?? 0);
$isAuthorizedAdmin = $userId > 0 && (hasPermission($userId, 'orders', 'add') || canApproveOrderApprovals($userId));
$portalToken = trim((string)($request['portal_token'] ?? ''));
$portalCustomerId = 0;
if ($portalToken !== '') {
    $portalStmt = $db->prepare('SELECT id FROM customers WHERE portal_token = ? AND is_active = 1 LIMIT 1');
    $portalStmt->execute([$portalToken]);
    $portalCustomerId = (int)$portalStmt->fetchColumn();
}
if (($portalToken !== '' && $portalCustomerId <= 0) || (!$isAuthorizedAdmin && $portalCustomerId <= 0)) {
    http_response_code($userId > 0 ? 403 : 401);
    echo json_encode(['success' => false, 'message' => 'انتهت صلاحية رابط العميل أو لا تملك صلاحية جلب السلة'], JSON_UNESCAPED_UNICODE);
    exit();
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || !hash_equals(yaman_csrf_token(), $csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة'], JSON_UNESCAPED_UNICODE);
    exit();
}
$url = trim((string)($request['url'] ?? ''));
if (!yaman_shein_is_valid_url($url)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'أدخل رابط سلة SHEIN صالحًا'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $result = yaman_shein_fetch_and_convert_cart($db, $url);
    if (empty($result['success'])) {
        http_response_code(422);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();
    }

    // Keep the authoritative scrape in the session. The order POST uses this
    // server copy instead of trusting client-edited prices or product IDs.
    $token = bin2hex(random_bytes(24));
    $ownerType = $portalCustomerId > 0 ? 'portal' : 'admin';
    $ownerId = $portalCustomerId > 0 ? $portalCustomerId : $userId;
    yaman_shein_store_import($token, $result, $ownerType, $ownerId);
    $result['import_token'] = $token;
    if ($portalCustomerId > 0) {
        // Delegate portal shows no money at all: strip every price, currency,
        // exchange-rate, total, discount and remaining field from the payload
        // sent to the browser. The session copy above keeps the full cart.
        $stripMoney = static function ($value) use (&$stripMoney) {
            if (!is_array($value)) return $value;
            $out = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && preg_match('/price|sar|yer|exchange|total|discount|remaining|amount|currency|cost/i', $key)) continue;
                $out[$key] = $stripMoney($item);
            }
            return $out;
        };
        $result = $stripMoney($result);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(422);
    error_log('SHEIN cart import error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
