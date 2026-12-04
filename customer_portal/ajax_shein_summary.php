<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
set_time_limit(70);
header('Content-Type: application/json; charset=utf-8');

function yaman_portal_summary_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    yaman_portal_summary_json(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/shein_cart_session.php';
require_once __DIR__ . '/portal_helpers.php';

$raw = (string)file_get_contents('php://input');
$request = json_decode($raw, true);
if (!is_array($request)) {
    $request = $_POST;
}

$portalToken = trim((string)($request['portal_token'] ?? $_GET['token'] ?? ''));
if ($portalToken === '') {
    yaman_portal_summary_json(['success' => false, 'message' => 'رابط الدخول غير صالح أو منتهي'], 401);
}

$custStmt = $db->prepare('SELECT id, customer_type_id, currency FROM customers WHERE portal_token = ? AND is_active = 1 LIMIT 1');
$custStmt->execute([$portalToken]);
$customer = $custStmt->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    yaman_portal_summary_json(['success' => false, 'message' => 'رابط الدخول غير صالح أو منتهي'], 401);
}

$csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $request['csrf_token'] ?? '');
if ($csrf === '' || !hash_equals(yaman_csrf_token(), $csrf)) {
    yaman_portal_summary_json(['success' => false, 'message' => 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة'], 403);
}

$customerId = (int)$customer['id'];

// Per-token rate limit: max 10 fetches per 5 minutes, 3s minimum cooldown.
$now = time();
$bucket = $_SESSION['portal_shein_rate_limit'][$customerId] ?? [];
$bucket = array_values(array_filter(is_array($bucket) ? $bucket : [], static fn($ts): bool => is_int($ts) && $ts > ($now - 300)));
if ($bucket && ($now - end($bucket)) < 3) {
    yaman_portal_summary_json(['success' => false, 'message' => 'يرجى الانتظار قليلاً قبل إعادة محاولة جلب السلة'], 429);
}
if (count($bucket) >= 10) {
    yaman_portal_summary_json(['success' => false, 'message' => 'تم تجاوز الحد المسموح لطلبات جلب السلة؛ حاول بعد قليل'], 429);
}
$bucket[] = $now;
$_SESSION['portal_shein_rate_limit'][$customerId] = $bucket;

$url = trim((string)($request['url'] ?? ''));
if (!yaman_shein_is_valid_url($url)) {
    yaman_portal_summary_json(['success' => false, 'message' => 'أدخل رابط سلة SHEIN صالحًا (مثل https://onelink.shein.com/...)'], 422);
}

try {
    $result = yaman_shein_fetch_and_convert_cart($db, $url);
    if (empty($result['success'])) {
        $msg = (string)($result['message'] ?? 'تعذر جلب السلة');
        if (stripos($msg, 'HTTP غير متاح') !== false) {
            $msg = 'الرابط غير صالح أو منتهي';
        }
        yaman_portal_summary_json(['success' => false, 'message' => $msg], 422);
    }

    $itemCount = (int)($result['item_count'] ?? 0);
    $subtotalYer = round((float)($result['cart_total_yer'] ?? 0), 2);
    if ($itemCount < 1 || $subtotalYer <= 0) {
        yaman_portal_summary_json(['success' => false, 'message' => 'السلة فارغة أو لا تحتوي على منتجات'], 422);
    }

    $discountResult = getTieredCustomerDiscount($db, $customer['customer_type_id'] ?? null, $subtotalYer, 'YER');
    $autoDiscountPct = (float)($discountResult['discount_percentage'] ?? 0);
    $autoDiscountAmount = round($subtotalYer * ($autoDiscountPct / 100), 2);
    $portalTotals = yaman_portal_order_total_and_deposit($subtotalYer, $autoDiscountAmount, 0.0);
    $orderTotalYer = round((float)$portalTotals['final_total'], 2);

    $_SESSION['portal_shein_summaries'][$customerId] = [
        'url' => $url,
        'item_count' => $itemCount,
        'subtotal_yer' => $subtotalYer,
        'order_total_yer' => $orderTotalYer,
        'created_at' => $now,
    ];

    // Strict response: ONLY item_count and order_total_yer (no products, no SAR, no rate, no internal adjustments).
    yaman_portal_summary_json([
        'success' => true,
        'item_count' => $itemCount,
        'order_total_yer' => $orderTotalYer,
    ]);
} catch (Throwable $e) {
    error_log('Portal SHEIN summary fetch error: ' . $e->getMessage());
    $msg = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
        ? $e->getMessage()
        : 'تعذر جلب بيانات السلة؛ حاول مرة أخرى';
    yaman_portal_summary_json(['success' => false, 'message' => $msg], 422);
}
