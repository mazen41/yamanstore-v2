<?php
declare(strict_types=1);

// Common guard for Delegate Sorting JSON endpoints.
// Checks: POST only, CSRF header, active delegate by portal_token, JSON body.
// Returns [delegate row, decoded body]. Every endpoint then scopes its ids to delegate id.

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/csrf.php';
require_once __DIR__ . '/../../../includes/delegate_sorting.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

set_exception_handler(static function (Throwable $e): void {
    error_log('[delegate_sorting_ajax] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    ds_json(['success' => false, 'message' => 'تعذر تنفيذ الطلب بسبب خطأ في الخادم؛ لم تُحفظ أي تغييرات. حاول مرة أخرى، وأبلغ الدعم إن تكرر.'], 500);
});

function ds_ajax_begin(PDO $db): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        ds_json(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
    }
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($csrf) || !hash_equals(yaman_csrf_token(), $csrf)) {
        ds_json(['success' => false, 'message' => 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة'], 403);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    $delegate = ds_auth_delegate($db, (string)($body['portal_token'] ?? ''));
    if ($delegate === null) {
        ds_json(['success' => false, 'message' => 'غير مصرح'], 403);
    }
    return [$delegate, $body];
}
