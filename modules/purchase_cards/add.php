<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/purchase_card_helpers.php';
yaman_csrf_require_post();

// Check permission
if (!hasPermission($_SESSION['user_id'], 'purchase_cards', 'add')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية للإضافة';
    header('Location: index.php');
    exit();
}

$page_title = 'إضافة بطاقات الشراء';
$success_message = '';
$error_message = '';

$deferred_account_id = yamanEnsurePurchaseCardDeferredSchema($db);
$paying_accounts = yamanGetCashAndBankAccountsForSelect($db);
$paying_accounts_map = [];
foreach ($paying_accounts as $pa) {
    $paying_accounts_map[(int)$pa['id']] = $pa;
}

// Keep simple local variables to repopulate the form on validation errors
$card_number = trim($_POST['card_number'] ?? '');
$card_name = trim($_POST['card_name'] ?? '');
$card_purchase_amount = $_POST['card_purchase_amount'] ?? '';
$purchase_fee = $_POST['purchase_fee'] ?? '0';
$initial_balance = $_POST['initial_balance'] ?? '';
$paying_account_id = (int)($_POST['paying_account_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    yaman_setup_gate_response($db);
    $errors = [];

    // Basic validation
    if ($card_number === '') {
        $errors[] = 'يرجى إدخال رقم البطاقة';
    }
    if ($card_name === '') {
        $errors[] = 'يرجى إدخال اسم البطاقة';
    }

    $card_purchase_amount_value = is_numeric($card_purchase_amount) ? (float)$card_purchase_amount : 0.0;
    if ($card_purchase_amount === '' || !is_numeric($card_purchase_amount) || !is_finite($card_purchase_amount_value) || $card_purchase_amount_value <= 0) {
        $errors[] = 'يرجى إدخال مبلغ شراء البطاقة بقيمة أكبر من صفر';
    }

    $purchase_fee_value = ($purchase_fee === '' || $purchase_fee === null) ? 0.0 : round((float)$purchase_fee, 2);
    if (!is_numeric($purchase_fee === '' ? '0' : $purchase_fee) || !is_finite($purchase_fee_value) || $purchase_fee_value < 0) {
        $errors[] = 'رسوم شراء البطاقة يجب أن تكون صفراً أو أكبر';
    }

    $initial_balance_value = is_numeric($initial_balance) ? (float)$initial_balance : 0.0;
    if ($initial_balance === '' || !is_numeric($initial_balance) || !is_finite($initial_balance_value) || $initial_balance_value < 0) {
        $errors[] = 'يرجى إدخال الرصيد المتاح للشراء (يمكن أن يساوي مبلغ الشراء أو أقل)';
    }
    if ($purchase_fee_value > 0 && abs($purchase_fee_value - $card_purchase_amount_value) <= 0.009) $errors[] = 'رسوم شراء البطاقة لا يمكن أن تساوي مبلغ شراء البطاقة، الرسوم مبلغ إضافي يدفع فوق سعر البطاقة.';
    if ($purchase_fee_value > 0 && $card_purchase_amount_value + $purchase_fee_value > $initial_balance_value + 0.01) $errors[] = 'رسوم البطاقة لا يمكن أن تجعل إجمالي المبلغ المدفوع يتجاوز قيمة البطاقة.';

    if ($paying_account_id <= 0 || !isset($paying_accounts_map[$paying_account_id])) {
        $errors[] = 'يرجى اختيار حساب الدفع';
    }

    if (empty($errors)) {
        try {
            // Ensure card_number is unique
            $check_stmt = $db->prepare('SELECT COUNT(*) FROM purchase_cards WHERE card_number = ?');
            $check_stmt->execute([$card_number]);
            if ($check_stmt->fetchColumn() > 0) {
                $errors[] = 'رقم البطاقة مستخدم من قبل، يرجى اختيار رقم آخر';
            }
        } catch (PDOException $e) {
            $errors[] = 'حدث خطأ أثناء التحقق من رقم البطاقة';
        }
    }

    if (!empty($errors)) {
        $error_message = implode(' • ', $errors);
    } else {
        try {
            // Insert new purchase card:
            // - card_purchase_amount = مبلغ شراء البطاقة
            // - purchase_fee         = رسوم شراء البطاقة
            // - initial_balance      = الرصيد المتاح للشراء (face value)
            // - purchase_amount      = 0 (يتم تحديثه عند استخدام البطاقة في الشراء)
            // - balance              = initial_balance (الرصيد الحالي، يتناقص مع كل عملية شراء)
            // - deferred_discount_*  = الفرق بين الرصيد الأولي ومبلغ الشراء (يُعترف به عند الاستهلاك)
            $deferred_discount_initial = round(max(0.0, $initial_balance_value - $card_purchase_amount_value), 2);
            $total_paid_from_account = round($card_purchase_amount_value + $purchase_fee_value, 2);

            $db->beginTransaction();
            $stmt = $db->prepare("INSERT INTO purchase_cards (card_number, card_name, card_purchase_amount, purchase_fee, paying_account_id, initial_balance, purchase_amount, balance, deferred_discount_initial, deferred_discount_remaining, created_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NOW())");
            $stmt->execute([
                $card_number,
                $card_name,
                $card_purchase_amount_value,
                $purchase_fee_value,
                $paying_account_id,
                $initial_balance_value,
                $initial_balance_value,
                $deferred_discount_initial,
                $deferred_discount_initial,
            ]);
            $card_id = (int)$db->lastInsertId();

            $asset_id = (int)(get_accounting_setting($db, 'default_purchase_card_asset_id') ?: 0);
            $cash_id = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
            if (!$asset_id || get_account_type($db, $asset_id) !== 'asset') {
                throw new Exception('اربط حساب أصل بطاقات الشراء (1400) قبل إنشاء البطاقة.');
            }
            if (get_account_type($db, $paying_account_id) !== 'asset') {
                throw new Exception('حساب الدفع المحدد يجب أن يكون حساب أصل نشط.');
            }

            $fee_account_id = (int)$db->query("SELECT id FROM accounts WHERE code = '5300' AND type = 'expense' AND is_active = 1 LIMIT 1")->fetchColumn();
            if (($purchase_fee_value > 0 || $card_purchase_amount_value > $initial_balance_value) && !$fee_account_id) {
                throw new Exception('حساب رسوم بطاقات الشراء 5300 غير موجود. طبّق ترحيل الحسابات الافتراضية.');
            }

            if ($cash_id > 0 && $paying_account_id === $cash_id && $total_paid_from_account > 0) {
                yamanPostCashMovement($db, $total_paid_from_account, 'out', 'شراء بطاقة مشتريات ' . $card_number, (int)$_SESSION['user_id']);
            } elseif ($total_paid_from_account > 0) {
                $bankLinkCol = bankChartLinkColumn($db);
                if ($bankLinkCol !== null) {
                    $bankRowStmt = $db->prepare("SELECT id, current_balance, currency FROM bank_accounts WHERE `$bankLinkCol` = ? AND is_active = 1 ORDER BY id LIMIT 1 FOR UPDATE");
                    $bankRowStmt->execute([$paying_account_id]);
                    $bankRow = $bankRowStmt->fetch(PDO::FETCH_ASSOC);
                    if ($bankRow) {
                        $bankNative = yamanBaseToCurrency($db, $total_paid_from_account, (string)($bankRow['currency'] ?: 'YER'));
                        $bankBefore = (float)$bankRow['current_balance'];
                        $bankAfter = round($bankBefore - $bankNative, 3);
                        $db->prepare("UPDATE bank_accounts SET current_balance = ?, updated_at = NOW() WHERE id = ?")->execute([$bankAfter, (int)$bankRow['id']]);
                        $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)")
                            ->execute([(int)$bankRow['id'], $bankNative, $bankBefore, $bankAfter, 'شراء بطاقة مشتريات ' . $card_number, (int)$_SESSION['user_id']]);
                    }
                }
            }

            $lines = yamanBuildPurchaseCardCreateJournalLines(
                $asset_id,
                $paying_account_id,
                $fee_account_id,
                $deferred_account_id,
                $initial_balance_value,
                $card_purchase_amount_value,
                $purchase_fee_value
            );
            create_journal_entry($db, date('Y-m-d'), 'شراء بطاقة مشتريات ' . $card_number, $lines, 'purchase_card', $card_id, (int)$_SESSION['user_id']);
            $db->commit();

            $success_message = 'تم إضافة البطاقة بنجاح';

            // Refresh balances in picker and reset form fields after success
            $paying_accounts = yamanGetCashAndBankAccountsForSelect($db);
            $card_number = '';
            $card_name = '';
            $card_purchase_amount = '';
            $purchase_fee = '0';
            $initial_balance = '';
            $paying_account_id = 0;
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Purchase card creation failed: ' . $e->getMessage());
            $error_message = 'تعذر إنشاء البطاقة وتسجيل القيد المحاسبي.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Purchase card creation failed: ' . $e->getMessage());
            $error_message = $e instanceof Exception ? $e->getMessage() : 'تعذر إنشاء البطاقة.';
        }
    }
}

include '../../includes/header.php';
?>

<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8" dir="rtl">
    <div class="bg-white rounded-xl shadow-lg p-8">
        <h1 class="text-2xl font-bold text-gray-900 mb-6">إضافة بطاقات الشراء</h1>

        <?php if ($success_message): ?>
        <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
            <?php echo $success_message; ?>
        </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
        <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
            <?php echo $error_message; ?>
        </div>
        <?php endif; ?>

        <form method="POST" class="space-y-6">
            <?php echo yaman_csrf_field(); ?>
            <!-- Card Number -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">رقم البطاقة <span class="text-red-500">*</span></label>
                <input type="text" name="card_number" value="<?php echo htmlspecialchars($card_number); ?>" 
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" 
                       placeholder="مثال: PC-0001" required>
            </div>

            <!-- Card Name -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">اسم البطاقة <span class="text-red-500">*</span></label>
                <input type="text" name="card_name" value="<?php echo htmlspecialchars($card_name); ?>" 
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" 
                       placeholder="مثال: بطاقة مشتريات المورد فلان" required>
            </div>

            <!-- Card Purchase Amount (مبلغ شراء البطاقة) -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">مبلغ شراء البطاقة (ما يخرج من حساب الدفع) (ر.ي) <span class="text-red-500">*</span></label>
                <input type="number" step="0.01" min="0" id="card_purchase_amount" name="card_purchase_amount"
                       value="<?php echo htmlspecialchars($card_purchase_amount); ?>" 
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" 
                       placeholder="0.00" required>
                <p class="text-xs text-gray-500 mt-1">المبلغ المدفوع للمورد لشراء البطاقة.</p>
            </div>

            <!-- Initial Balance (الرصيد المتاح للشراء) -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">الرصيد المتاح (القيمة الاسمية للبطاقة) (ر.ي) <span class="text-red-500">*</span></label>
                <input type="number" step="0.01" min="0" id="initial_balance" name="initial_balance"
                       value="<?php echo htmlspecialchars($initial_balance); ?>" 
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" 
                       placeholder="0.00" required>
                <p class="text-xs text-gray-500 mt-1">القيمة الاسمية للبطاقة التي يمكن استخدامها في الشراء.</p>
            </div>

            <!-- Paying Account (حساب الدفع) -->
            <div>
                <label for="paying_account_id" class="block text-sm font-medium text-gray-700 mb-2">حساب الدفع <span class="text-red-500">*</span></label>
                <select id="paying_account_id" name="paying_account_id" required
                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 bg-white">
                    <option value="">-- اختر حساب الدفع --</option>
                    <?php foreach ($paying_accounts as $pa): ?>
                        <option value="<?php echo (int)$pa['id']; ?>" <?php echo ((int)$pa['id'] === $paying_account_id) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($pa['code'] . ' - ' . $pa['name'] . ' (الرصيد: ' . number_format((float)$pa['current_balance'], 2) . ' ' . ($pa['currency'] ?: 'YER') . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="text-xs text-gray-500 mt-1">الحساب النقدي أو البنكي الذي سيتم خصم مبلغ شراء البطاقة والرسوم منه.</p>
            </div>

            <!-- Card Purchase Fee (رسوم شراء البطاقة) -->
            <div>
                <label for="purchase_fee" class="block text-sm font-medium text-gray-700 mb-2">رسوم شراء البطاقة (ر.ي)</label>
                <input type="number" step="0.01" min="0" id="purchase_fee" name="purchase_fee"
                       value="<?php echo htmlspecialchars($purchase_fee); ?>"
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                       placeholder="0.00">
                <p class="text-xs text-gray-500 mt-1">مبلغ إضافي فوق سعر البطاقة، والافتراضي صفر.</p>
            </div>

            <div id="cardPurchaseSummary" class="sm:col-span-2 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900" aria-live="polite"></div>

            <div class="flex gap-4">
                <button type="submit" class="flex-1 bg-blue-600 text-white px-6 py-3 rounded-lg hover:bg-blue-700 font-semibold">
                    <i class="fas fa-save ml-2"></i>
                    حفظ
                </button>
                <a href="index.php" class="flex-1 text-center bg-gray-200 text-gray-700 px-6 py-3 rounded-lg hover:bg-gray-300 font-semibold">
                    <i class="fas fa-times ml-2"></i>
                    إلغاء
                </a>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
  const price = document.getElementById('card_purchase_amount');
  const face = document.getElementById('initial_balance');
  const fee = document.getElementById('purchase_fee');
  const summary = document.getElementById('cardPurchaseSummary');
  if (!price || !face || !fee || !summary) return;
  const money = value => Number(value || 0).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
  const refresh = () => {
    const p = Math.max(0, Number(price.value) || 0);
    const f = Math.max(0, Number(face.value) || 0);
    const x = Math.max(0, Number(fee.value) || 0);
    const supplier = Math.max(0, f - p);
    const loss = Math.max(0, p - f);
    summary.textContent = `إجمالي ما سيخرج من الحساب: ${money(p + x)} ر.ي | قيمة البطاقة: ${money(f)} ر.ي | خصم المورد المؤجل: ${money(supplier)} ر.ي | رسوم: ${money(x)} ر.ي${loss > 0 ? ` | خسارة شراء البطاقة: ${money(loss)} ر.ي` : ''}`;
  };
  [price, face, fee].forEach(input => input.addEventListener('input', refresh));
  refresh();
})();
</script>

<?php include '../../includes/footer.php'; ?>
