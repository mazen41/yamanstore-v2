<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/backup_tools.php';
if (empty($_SESSION['user_id']) || !isUserAdmin($_SESSION['user_id'], $db)) { http_response_code(403); exit('ليس لديك صلاحية لتنزيل النسخة.'); }
$name = (string)($_GET['file'] ?? '');
$prefix = DB_NAME . '_pre_restore_';
if (!preg_match('/^[A-Za-z0-9_-]+\.sql\.gz$/', $name) || !str_starts_with($name, $prefix)) { http_response_code(400); exit('اسم ملف غير صالح.'); }
try { $dir = yaman_backup_directory(); } catch (Throwable $e) { http_response_code(500); exit('مجلد النسخ الاحتياطية غير متاح.'); }
$path = realpath($dir . DIRECTORY_SEPARATOR . $name);
if (!$path || dirname($path) !== $dir || !is_file($path)) { http_response_code(404); exit('النسخة المطلوبة غير موجودة.'); }
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/gzip');
header('Content-Disposition: attachment; filename="' . basename($path) . '"');
header('Content-Length: ' . filesize($path));
readfile($path);
