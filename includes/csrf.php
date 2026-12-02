<?php
/** Session-backed CSRF helpers for administrative form submissions. */
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function yaman_csrf_token(): string
{
    return $_SESSION['csrf_token'] ?? '';
}

function yaman_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(yaman_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function yaman_csrf_require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($submitted) || !hash_equals(yaman_csrf_token(), $submitted)) {
        http_response_code(403);
        exit('انتهت صلاحية رمز الأمان. حدّث الصفحة ثم أعد المحاولة.');
    }
}
