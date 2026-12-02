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
// This endpoint authenticates either an order-authorized admin or a portal
// customer through its active customer token; the module-only route guard
// would reject portal customers before that endpoint-specific check runs.
if (!defined('YAMAN_SKIP_ROUTE_PERMISSION')) define('YAMAN_SKIP_ROUTE_PERMISSION', true);
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/csrf.php';

$request = json_decode(file_get_contents('php://input'), true);
$request = is_array($request) ? $request : [];
$userId = (int)($_SESSION['user_id'] ?? 0);
$isAuthorizedAdmin = $userId > 0 && hasPermission($userId, 'orders', 'add');
$portalCustomerId = 0;
if (!$isAuthorizedAdmin && !empty($request['portal_token'])) {
    $portalStmt = $db->prepare('SELECT id FROM customers WHERE portal_token = ? AND is_active = 1 LIMIT 1');
    $portalStmt->execute([trim((string)$request['portal_token'])]);
    $portalCustomerId = (int)$portalStmt->fetchColumn();
}
if (!$isAuthorizedAdmin && $portalCustomerId <= 0) {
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
$parts = parse_url($url);
if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || !in_array(strtolower($parts['host'] ?? ''), ['onelink.shein.com', 'm.shein.com', 'ar.shein.com'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'أدخل رابط سلة SHEIN صالحًا'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $rateStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $rateStmt->execute();
    $exchangeRate = (float)$rateStmt->fetchColumn();
    if (!is_finite($exchangeRate) || $exchangeRate <= 0) {
        throw new RuntimeException('سعر صرف الريال السعودي إلى اليمني غير مضبوط في إعدادات النظام');
    }

    $python = getenv('YAMAN_PYTHON_BIN') ?: 'python';
    $script = realpath(__DIR__ . '/../../../tools/shein_cart_extract.py');
    if (!$script || !is_file($script)) throw new RuntimeException('ملف مستخرج سلة SHEIN غير موجود');

    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([$python, $script], $descriptor, $pipes, dirname(__DIR__, 3));
    if (!is_resource($process)) throw new RuntimeException('تعذر تشغيل Python');
    fwrite($pipes[0], json_encode(['url' => $url], JSON_UNESCAPED_SLASHES));
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + 60;
    $childExitCode = null;
    do {
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        $processStatus = proc_get_status($process);
        if (!$processStatus['running']) {
            $childExitCode = (int)$processStatus['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            throw new RuntimeException('انتهت مهلة جلب سلة SHEIN بعد 60 ثانية؛ حاول مرة أخرى');
        }
        usleep(100000);
    } while (true);
    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closedExitCode = proc_close($process);
    $exitCode = is_int($childExitCode) && $childExitCode >= 0 ? $childExitCode : $closedExitCode;
    $result = json_decode($stdout, true);
    if ($exitCode !== 0 || !is_array($result)) {
        error_log('SHEIN cart Python extraction failed: ' . substr((string)$stderr, 0, 1000));
        throw new RuntimeException('تعذر تشغيل مستخرج سلة SHEIN؛ تأكد من تثبيت Playwright وChromium في Python الخاص بالخادم');
    }
    if (empty($result['success'])) {
        http_response_code(422);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();
    }

    $cartTotalSar = (float)$result['cart_total_sar'];
    $result['cart_total_yer'] = round($cartTotalSar * $exchangeRate, 2);
    $result['exchange_rate_sar_yer'] = $exchangeRate;
    $result['share_url'] = $url;
    $result['items'] = array_map(static function (array $item) use ($exchangeRate): array {
        $item['unit_price_yer'] = round((float)$item['unit_price_sar'] * $exchangeRate, 2);
        return $item;
    }, $result['items']);
    $result['cart_total_yer'] = round(array_sum(array_map(static function (array $item): float {
        return round((float)$item['unit_price_yer'] * max(1, (int)$item['quantity']), 2);
    }, $result['items'])), 2);

    // Keep the authoritative scrape in the session. The order POST uses this
    // server copy instead of trusting client-edited prices or product IDs.
    if (empty($_SESSION['shein_cart_imports']) || !is_array($_SESSION['shein_cart_imports'])) {
        $_SESSION['shein_cart_imports'] = [];
    }
    foreach ($_SESSION['shein_cart_imports'] as $key => $entry) {
        if (($entry['created_at'] ?? 0) < time() - 3600) unset($_SESSION['shein_cart_imports'][$key]);
    }
    $token = bin2hex(random_bytes(24));
    $_SESSION['shein_cart_imports'][$token] = [
        'created_at' => time(),
        'cart' => $result,
        'portal_customer_id' => $portalCustomerId > 0 ? $portalCustomerId : null,
    ];
    $result['import_token'] = $token;
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(422);
    error_log('SHEIN cart import error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
