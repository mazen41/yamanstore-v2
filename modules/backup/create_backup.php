<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/backup_tools.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); exit('طريقة الطلب غير مسموحة.'); }
yaman_csrf_require_post();
if (empty($_SESSION['user_id']) || !isUserAdmin($_SESSION['user_id'], $db)) { http_response_code(403); exit('ليس لديك صلاحية لتنزيل النسخة الاحتياطية.'); }

try {
    $file = yaman_create_database_backup(DB_NAME . '_backup');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
} catch (Throwable $e) {
    error_log('Database backup failed: ' . $e->getMessage());
    http_response_code(500);
    exit('تعذر إنشاء النسخة الاحتياطية. راجع سجل أخطاء الخادم.');
}
