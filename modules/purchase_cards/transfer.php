<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/accounting_setup.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/purchase_card_helpers.php';
yaman_csrf_require_post();
yamanEnsurePurchaseCardDeferredSchema($db);
if (!hasPermission($_SESSION['user_id'], 'purchase_cards', 'edit')) {
    http_response_code(403);
    exit('ليس لديك صلاحية لتحويل أرصدة بطاقات الشراء.');
}

$page_title = 'تحويل رصيد بين البطاقات';
$error_message = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    yaman_setup_gate_response($db);
    $from_card_id = filter_var($_POST['from_card'] ?? '', FILTER_VALIDATE_INT);
    $to_card_id = filter_var($_POST['to_card'] ?? '', FILTER_VALIDATE_INT);
    $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_FLOAT);

    if ($from_card_id === false || $to_card_id === false || $amount === false) {
        $error_message = 'بيانات التحويل غير صالحة.';
    } elseif ($from_card_id === $to_card_id) {
        $error_message = 'لا يمكن التحويل إلى نفس البطاقة.';
    } elseif ($amount <= 0) {
        $error_message = 'يجب أن يكون مبلغ التحويل أكبر من صفر.';
    } else {
        try {
            $db->beginTransaction();

            // Lock both cards in id order so concurrent cross-transfers cannot race.
            $stmt = $db->prepare("SELECT id, card_number, balance, currency, closed_at FROM purchase_cards WHERE id IN (?, ?) ORDER BY id FOR UPDATE");
            $stmt->execute([$from_card_id, $to_card_id]);
            $locked_cards = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $by_id = [];
            foreach ($locked_cards as $locked) $by_id[(int)$locked['id']] = $locked;
            if (!isset($by_id[$from_card_id], $by_id[$to_card_id])) throw new Exception('إحدى البطاقتين غير موجودة.');
            $from_card = $by_id[$from_card_id];
            $to_card = $by_id[$to_card_id];
            if (!empty($from_card['closed_at']) || !empty($to_card['closed_at'])) throw new Exception('لا يمكن التحويل من بطاقة مغلقة أو إليها.');
            if ($from_card['currency'] !== $to_card['currency']) throw new Exception('لا يمكن التحويل بين بطاقتين بعملتين مختلفتين.');
            if ($amount > (float)$from_card['balance']) throw new Exception('الرصيد في البطاقة المصدر غير كافٍ.');
            $from_after = (float)$from_card['balance'] - $amount;
            $to_after = (float)$to_card['balance'] + $amount;
            $db->prepare("UPDATE purchase_cards SET balance = ? WHERE id = ?")->execute([$from_after, $from_card_id]);
            $db->prepare("UPDATE purchase_cards SET balance = ? WHERE id = ?")->execute([$to_after, $to_card_id]);
            $log = $db->prepare("INSERT INTO purchase_card_transactions (purchase_card_id, transaction_type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by) VALUES (?, ?, ?, ?, ?, 'purchase_card_transfer', ?, ?, ?)");
            $log->execute([$from_card_id, 'transfer_out', $amount, $from_card['balance'], $from_after, $to_card_id, 'تحويل إلى البطاقة ' . $to_card['card_number'], $_SESSION['user_id']]);
            $log->execute([$to_card_id, 'transfer_in', $amount, $to_card['balance'], $to_after, $from_card_id, 'استلام من البطاقة ' . $from_card['card_number'], $_SESSION['user_id']]);
            $db->commit();
            $success_message = 'تم تحويل الرصيد وتسجيل الحركة على البطاقتين.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Purchase card transfer failed: ' . $e->getMessage());
            $error_message = $e->getMessage();
        }
    }
}

// Fetch all cards for the dropdowns
try {
    $stmt = $db->query("SELECT id, card_number, card_name, balance FROM purchase_cards ORDER BY card_name");
    $cards = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $cards = [];
    $error_message = 'لا يمكن تحميل البطاقات.';
}


include '../../includes/header.php';
?>

<div class="min-h-screen bg-gray-50 py-6" dir="rtl">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">

        <div class="bg-gradient-to-r from-purple-600 to-pink-700 shadow-xl rounded-2xl mb-8 overflow-hidden">
            <div class="px-8 py-6">
                <h1 class="text-3xl font-bold text-white">
                    <i class="fas fa-random mr-3"></i>
                    تحويل رصيد
                </h1>
            </div>
        </div>

        <?php if ($success_message): ?>
            <div class="bg-amber-100 border-r-4 border-amber-500 text-amber-700 p-4 rounded-lg mb-6 shadow-md">
                <p class="font-medium"><?php echo $success_message; ?></p>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="bg-red-100 border-r-4 border-red-500 text-red-700 p-4 rounded-lg mb-6 shadow-md">
                <p class="font-medium"><?php echo $error_message; ?></p>
            </div>
        <?php endif; ?>

        <form method="POST" class="bg-white rounded-xl shadow-lg p-8 space-y-6">
            <?php echo yaman_csrf_field(); ?>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">من البطاقة</label>
                <select name="from_card" required class="w-full px-4 py-2 border-2 border-gray-300 rounded-lg focus:ring-2 focus:ring-purple-500">
                    <option value="">-- اختر بطاقة --</option>
                    <?php foreach ($cards as $card): ?>
                        <option value="<?php echo $card['id']; ?>">
                            <?php echo htmlspecialchars($card['card_name']) . " (" . htmlspecialchars($card['card_number']) . ") - الرصيد: " . htmlspecialchars(number_format($card['balance'], 2)) . " ر.س"; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">إلى البطاقة</label>
                <select name="to_card" required class="w-full px-4 py-2 border-2 border-gray-300 rounded-lg focus:ring-2 focus:ring-purple-500">
                    <option value="">-- اختر بطاقة --</option>
                    <?php foreach ($cards as $card): ?>
                        <option value="<?php echo $card['id']; ?>"><?php echo htmlspecialchars($card['card_name']) . " (" . htmlspecialchars($card['card_number']) . ")"; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">المبلغ</label>
                <input type="number" step="0.01" name="amount" required class="w-full px-4 py-2 border-2 border-gray-300 rounded-lg focus:ring-2 focus:ring-purple-500">
            </div>
            <div class="flex gap-4 pt-4">
                <button type="submit" class="flex-1 bg-gradient-to-r from-purple-600 to-pink-600 text-white px-6 py-3 rounded-lg font-bold">
                    <i class="fas fa-check-circle ml-2"></i>
                    تأكيد التحويل
                </button>
                <a href="index.php" class="flex-1 bg-gray-200 text-gray-700 px-6 py-3 rounded-lg font-bold text-center">
                    <i class="fas fa-arrow-right ml-2"></i>
                    العودة
                </a>
            </div>
        </form>

    </div>
</div>

<?php include '../../includes/footer.php'; ?>
