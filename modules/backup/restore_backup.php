<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/backup_tools.php';

if (empty($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
if (!isUserAdmin($_SESSION['user_id'], $db)) { http_response_code(403); exit('استعادة النسخ الاحتياطية متاحة لمدير النظام فقط.'); }
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    yaman_csrf_require_post();
    $restorePhrase = 'RESTORE ' . DB_NAME;
    $upload = $_FILES['backup_file'] ?? null;
    try {
        if (($_POST['confirm_text'] ?? '') !== $restorePhrase) throw new RuntimeException('اكتب عبارة التأكيد كما تظهر في النموذج.');
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
            throw new RuntimeException('اختر ملف SQL أو SQL.GZ صالحاً.');
        }
        $originalName = basename((string)($upload['name'] ?? ''));
        if (!preg_match('/\.(sql|sql\.gz)$/i', $originalName)) throw new RuntimeException('الصيغ المدعومة هي .sql و .sql.gz فقط.');
        if ((int)$upload['size'] <= 0 || (int)$upload['size'] > 512 * 1024 * 1024) throw new RuntimeException('حجم الملف يجب أن يكون بين 1 بايت و512 ميغابايت.');

        yaman_validate_uploaded_dump($upload['tmp_name'], str_ends_with(strtolower($originalName), '.gz'));
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    if ($error === '') {
        $staged = '';
        try {
            $staged = yaman_backup_directory() . DIRECTORY_SEPARATOR . 'incoming_' . bin2hex(random_bytes(12)) . (str_ends_with(strtolower($originalName), '.gz') ? '.sql.gz' : '.sql');
            if (!move_uploaded_file($upload['tmp_name'], $staged)) throw new RuntimeException('تعذر تجهيز ملف النسخة.');
            yaman_validate_uploaded_dump($staged, str_ends_with(strtolower($originalName), '.gz'));
            $preRestoreBackup = yaman_create_database_backup(DB_NAME . '_pre_restore');
            try {
                yaman_restore_database_backup($staged);
                $_SESSION['backup_restore_success'] = 'تمت الاستعادة. تم حفظ نسخة ما قبل الاستعادة: ' . basename($preRestoreBackup);
                header('Location: backup.php?restored=1');
                exit();
            } catch (Throwable $restoreError) {
                try {
                    yaman_restore_database_backup($preRestoreBackup);
                    throw new RuntimeException('فشلت الاستعادة المطلوبة، وأعيدت قاعدة البيانات تلقائياً إلى نسخة ما قبل الاستعادة (' . basename($preRestoreBackup) . '). السبب: ' . $restoreError->getMessage());
                } catch (Throwable $rollbackError) {
                    if (str_contains($rollbackError->getMessage(), 'أعيدت قاعدة البيانات')) throw $rollbackError;
                    throw new RuntimeException('فشلت الاستعادة وفشلت إعادة النسخة السابقة. أوقف استخدام النظام واتصل بالمسؤول فوراً. نسخة الإنقاذ: ' . basename($preRestoreBackup) . '. تفاصيل سجل الخادم: ' . $rollbackError->getMessage(), 0, $restoreError);
                }
            }
        } catch (Throwable $e) {
            error_log('Database restore operation failed: ' . $e->getMessage());
            $error = $e->getMessage();
        } finally {
            if ($staged !== '' && is_file($staged)) @unlink($staged);
        }
    }
}

$page_title = 'استعادة قاعدة البيانات';
include '../../includes/header.php';
?>
<div class="max-w-3xl mx-auto px-4 py-8" dir="rtl">
  <div class="bg-white rounded-xl shadow p-6">
    <h1 class="text-2xl font-bold mb-4">استعادة قاعدة البيانات</h1>
    <div class="mb-6 rounded-lg border border-red-300 bg-red-50 p-4 text-red-900">
      <strong>إجراء يستبدل بيانات قاعدة البيانات الحالية.</strong>
      <p class="mt-2">سيُنشأ ملف إنقاذ مضغوط خارج مجلد الموقع قبل الاستعادة. إذا فشل الاستيراد، سيحاول النظام إعادة النسخة السابقة تلقائياً. لا تغلق الصفحة أثناء التنفيذ.</p>
    </div>
    <?php if ($error !== ''): ?><div class="mb-4 rounded bg-red-100 p-3 text-red-800"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <form method="POST" enctype="multipart/form-data" class="space-y-4">
      <?php echo yaman_csrf_field(); ?>
      <div><label class="block font-semibold mb-1" for="backup_file">ملف قاعدة البيانات (.sql أو .sql.gz)</label><input class="block w-full" type="file" id="backup_file" name="backup_file" accept=".sql,.gz" required></div>
      <div><label class="block font-semibold mb-1" for="confirm_text">اكتب العبارة التالية للتأكيد: <code><?php echo htmlspecialchars('RESTORE ' . DB_NAME, ENT_QUOTES, 'UTF-8'); ?></code></label><input class="w-full rounded border p-2" id="confirm_text" name="confirm_text" autocomplete="off" required></div>
      <button class="rounded bg-red-700 px-4 py-2 font-semibold text-white" type="submit">استبدال قاعدة البيانات واستعادتها</button>
      <a class="mr-3 text-blue-700 underline" href="backup.php">إلغاء والعودة</a>
    </form>
  </div>
</div>
<?php include '../../includes/footer.php'; ?>
