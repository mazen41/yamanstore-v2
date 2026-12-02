<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/csrf.php';
yaman_csrf_require_post();

// Check permission
if (!hasPermission($_SESSION['user_id'], 'bank_accounts', 'edit')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية للتعديل';
    header('Location: index.php');
    exit();
}

$page_title = 'تعديل الحسابات البنكية';
$error_message = '';
$id = intval($_GET['id'] ?? 0);

// Fetch item
try {
    $stmt = $db->prepare("SELECT * FROM bank_accounts WHERE id = ?");
    $stmt->execute([$id]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$item) {
        $_SESSION['error_message'] = 'العنصر غير موجود';
        header('Location: index.php');
        exit();
    }
} catch (PDOException $e) {
    $_SESSION['error_message'] = 'حدث خطأ: ' . $e->getMessage();
    header('Location: index.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $currency = strtoupper(trim($_POST['currency'] ?? ''));
        if (!in_array($currency, ['YER', 'SAR'], true)) throw new Exception('عملة الحساب غير مدعومة. اختر YER أو SAR.');
        $chart_id = (int)($_POST['chart_account_id'] ?? 0);
        if ($chart_id <= 0) throw new Exception('اربط الحساب البنكي بحساب محاسبي.');
        $account = $db->prepare("SELECT id, currency FROM accounts WHERE id = ? AND type = 'asset' AND is_active = 1");
        $account->execute([$chart_id]);
        $chart = $account->fetch(PDO::FETCH_ASSOC);
        if (!$chart || strtoupper((string)$chart['currency']) !== $currency) throw new Exception('يجب أن يكون الحساب المحاسبي نشطاً ومن نفس العملة.');
        $column = bankChartLinkColumn($db);
        if ($column === null) throw new Exception('تحديث قاعدة البيانات مطلوب لربط الحسابات البنكية.');
        $duplicate = $db->prepare("SELECT COUNT(*) FROM bank_accounts WHERE is_active=1 AND `$column`=? AND id<>?");
        $duplicate->execute([$chart_id, $id]);
        if ((int)$duplicate->fetchColumn() > 0) throw new Exception('هذا الحساب المحاسبي مرتبط ببنك آخر. اختر حساب أصل مستقل لكل بنك.');
        $db->prepare("UPDATE bank_accounts SET currency = ?, `$column` = ? WHERE id = ?")
            ->execute([$currency, $chart_id, $id]);
        $_SESSION['success_message'] = 'تم التعديل بنجاح';
        header('Location: index.php');
        exit();
    } catch (Throwable $e) {
        $error_message = $e->getMessage();
    }
}

include '../../includes/header.php';
?>

<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8" dir="rtl">
    <div class="bg-white rounded-xl shadow-lg p-8">
        <h1 class="text-2xl font-bold text-gray-900 mb-6">تعديل الحسابات البنكية</h1>
        <?php if ($error_message !== ''): ?><div class="bg-red-100 text-red-800 p-3 rounded mb-4"><?php echo htmlspecialchars($error_message); ?></div><?php endif; ?>
        
        <form method="POST" class="space-y-6">
            <?php echo yaman_csrf_field(); ?>
            <!-- Add your form fields here -->
            
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">العملة</label>
                <select name="currency" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                    <option value="YER" <?php echo ($item['currency'] ?? '') == 'YER' ? 'selected' : ''; ?>>ريال يمني (YER)</option>
                    <option value="SAR" <?php echo ($item['currency'] ?? '') == 'SAR' ? 'selected' : ''; ?>>ريال سعودي (SAR)</option>
                </select>
            </div>
            <?php $link_column = bankChartLinkColumn($db); if ($link_column !== null): ?>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">الحساب المحاسبي المرتبط</label>
                <select name="chart_account_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 bg-white">
                    <option value="">-- اختر حساباً محاسبياً --</option>
                    <?php foreach (getAccountsForSelect($db) as $acc): if ($acc['type'] !== 'asset') continue; ?>
                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)($item[$link_column] ?? 0) === (int)$acc['id']) ? 'selected' : ''; ?>>[<?php echo htmlspecialchars($acc['code']); ?>] <?php echo htmlspecialchars($acc['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            
            <div class="flex gap-4">
                <button type="submit" class="flex-1 bg-blue-600 text-white px-6 py-3 rounded-lg hover:bg-blue-700 font-semibold">
                    <i class="fas fa-save ml-2"></i>
                    حفظ التعديلات
                </button>
                <a href="index.php" class="flex-1 text-center bg-gray-200 text-gray-700 px-6 py-3 rounded-lg hover:bg-gray-300 font-semibold">
                    <i class="fas fa-times ml-2"></i>
                    إلغاء
                </a>
            </div>
        </form>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
