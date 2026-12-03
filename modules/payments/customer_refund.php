<?php
// modules/payments/customer_refund.php (P8): pay customers we owe money to.
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}
require_once '../../config/database.php';
require_once '../../includes/formatting.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/customer_refund_helpers.php';
require_once '../../includes/customer_refund_save.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];
$user_id = (int)$_SESSION['user_id'];
if (!hasPermission($user_id, 'payments', 'add')) { http_response_code(403); exit('ليس لديك صلاحية تسجيل رد المبالغ.'); }
$error = '';

// ---------- SAVE (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_csrf = $_POST['csrf_token'] ?? '';
    if ($post_csrf === '' || !hash_equals($csrf_token, $post_csrf)) {
        $error = 'انتهت الجلسة أو الطلب غير صالح. أعد المحاولة.';
    } else {
        // One-time form token: a double submit finds it already used.
        $form_token = is_string($_POST['form_token'] ?? null) ? $_POST['form_token'] : '';
        if (!crConsumeFormToken($_SESSION, $form_token)) {
            $_SESSION['success_message'] = 'هذا الطلب مكرر أو انتهت صلاحيته. لم يتم تسجيل دفعة جديدة.';
            header('Location: bank_accounts.php');
            exit();
        }
        try {
            $refund_id = crSavePayout(
                $db,
                (int)($_POST['bank_id'] ?? 0),
                (int)($_POST['customer_id'] ?? 0),
                (float)str_replace(',', '', $_POST['amount'] ?? '0'),
                trim($_POST['note'] ?? ''),
                $user_id
            );
            $_SESSION['success_message'] = "✓ تم دفع المستحقات للعميل. رقم الدفعة #{$refund_id}.";
            header('Location: bank_accounts.php');
            exit();
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

// ---------- which step ----------
$bank_id = (int)($_GET['bank_id'] ?? 0);
$customer_id = (int)($_GET['customer_id'] ?? 0);
$amount_raw = str_replace(',', '', trim($_GET['amount'] ?? ''));
$has_amount = $amount_raw !== '';

$banks = $db->query("SELECT id, account_name, bank_name, current_balance FROM bank_accounts WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$bank = null;
foreach ($banks as $b) { if ((int)$b['id'] === $bank_id) $bank = $b; }

$customer = null;
$owed_orders = [];
$total_owed = 0.0;
if ($bank && $customer_id) {
    $st = $db->prepare("SELECT id, name FROM customers WHERE id = ?");
    $st->execute([$customer_id]);
    $customer = $st->fetch(PDO::FETCH_ASSOC);
    $owed_orders = crOwedOrders($db, $customer_id);
    foreach ($owed_orders as $o) $total_owed += (float)$o['owed'];
    $total_owed = round($total_owed, 3);
}

$customers_owed = ($bank && !$customer_id) ? crCustomersOwed($db) : [];

$amount = null;
if ($customer && $has_amount) {
    if (!is_numeric($amount_raw)) {
        $error = 'أدخل مبلغاً صحيحاً.';
    } else {
        $amount = round((float)$amount_raw, 3);
        if ($amount <= 0) {
            $error = 'المبلغ يجب أن يكون أكبر من صفر.';
        } elseif ($amount > $total_owed + 0.0005) {
            $error = 'المبلغ أكبر من المستحق للعميل (' . yaman_format_amount($total_owed, 2) . ').';
        } elseif ($amount > (float)$bank['current_balance'] + 0.0005) {
            $error = 'المبلغ أكبر من رصيد البنك (' . yaman_format_amount((float)$bank['current_balance'], 2) . ').';
        }
    }
}

// Form token for the confirm screen (one use).
$form_token = '';
if ($customer && $amount !== null && $error === '') {
    $form_token = bin2hex(random_bytes(16));
    $_SESSION['cr_form_token'] = $form_token;
}

// Current step for the stepper (1 bank, 2 customer, 3 amount, 4 confirm).
if (!$bank) {
    $current_step = 1;
} elseif (!$customer) {
    $current_step = 2;
} elseif ($amount === null || $error !== '') {
    $current_step = 3;
} else {
    $current_step = 4;
}
$bank_name = $bank ? ($bank['account_name'] ?: $bank['bank_name']) : '';
$steps = [1 => 'الحساب البنكي', 2 => 'العميل', 3 => 'المبلغ', 4 => 'التأكيد'];

include '../../includes/header.php';
?>
<style>
    .cr-page { max-width: 1000px; margin: 0 auto; padding: 20px 16px 40px; direction: rtl; }
    .cr-hero { background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%); color: #fff; border-radius: 18px; padding: 22px 26px; box-shadow: 0 10px 25px -8px rgba(37, 99, 235, .45); display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; }
    .cr-hero h1 { margin: 0; font-size: 1.5rem; font-weight: 800; display: flex; align-items: center; gap: 10px; }
    .cr-hero p { margin: 6px 0 0; opacity: .9; font-size: .95rem; }
    .cr-back { background: rgba(255,255,255,.18); color: #fff; border: 1px solid rgba(255,255,255,.35); padding: 9px 16px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: .9rem; }
    .cr-back:hover { background: rgba(255,255,255,.28); }

    .cr-steps { display: flex; gap: 8px; margin: 22px 0; flex-wrap: wrap; }
    .cr-step { flex: 1 1 150px; display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 12px; background: #fff; border: 1px solid #e5e7eb; color: #6b7280; font-weight: 700; font-size: .9rem; }
    .cr-step .num { width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: #e5e7eb; color: #374151; font-weight: 800; flex-shrink: 0; }
    .cr-step.done { color: #166534; border-color: #bbf7d0; background: #f0fdf4; }
    .cr-step.done .num { background: #16a34a; color: #fff; }
    .cr-step.active { color: #1d4ed8; border-color: #93c5fd; background: #eff6ff; box-shadow: 0 4px 12px -4px rgba(37,99,235,.35); }
    .cr-step.active .num { background: #2563eb; color: #fff; }

    .cr-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; padding: 22px; box-shadow: 0 4px 12px -6px rgba(0,0,0,.08); margin-bottom: 18px; }
    .cr-card h3 { margin: 0 0 14px; font-size: 1.1rem; color: #111827; font-weight: 800; }
    .cr-info { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
    .cr-info > div { flex: 1 1 200px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 14px; }
    .cr-info .lbl { font-size: .78rem; color: #6b7280; font-weight: 700; margin-bottom: 4px; }
    .cr-info .val { font-size: 1.1rem; font-weight: 800; color: #111827; }
    .cr-info .val.owed { color: #b91c1c; }
    .cr-info .val.ok { color: #166534; }

    .cr-table { width: 100%; border-collapse: separate; border-spacing: 0; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
    .cr-table th { background: #f3f4f6; color: #374151; font-size: .85rem; font-weight: 800; padding: 11px 12px; text-align: right; }
    .cr-table td { padding: 11px 12px; border-top: 1px solid #f1f5f9; font-size: .92rem; color: #1f2937; }
    .cr-table tr:hover td { background: #f8fafc; }
    .cr-table .num { direction: ltr; text-align: left; font-variant-numeric: tabular-nums; }
    .cr-table .owed-col { color: #b91c1c; font-weight: 800; }
    .cr-table-wrap { overflow-x: auto; }

    .cr-label { display: block; font-weight: 700; color: #374151; margin-bottom: 6px; font-size: .92rem; }
    .cr-input, .cr-select, .cr-textarea { width: 100%; border: 2px solid #e5e7eb; border-radius: 10px; padding: 11px 13px; font-size: 1rem; background: #fff; box-sizing: border-box; font-family: inherit; }
    .cr-input:focus, .cr-select:focus, .cr-textarea:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 4px rgba(59,130,246,.15); }
    .cr-hint { font-size: .85rem; color: #6b7280; margin-top: 6px; }
    .cr-hint strong { color: #111827; }
    .cr-row { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }
    .cr-row > div { flex: 1 1 260px; }

    .cr-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 11px 20px; border-radius: 10px; font-weight: 800; font-size: .95rem; border: none; cursor: pointer; text-decoration: none; transition: all .18s; font-family: inherit; }
    .cr-btn-primary { background: #2563eb; color: #fff; box-shadow: 0 6px 14px -6px rgba(37,99,235,.6); }
    .cr-btn-primary:hover { background: #1d4ed8; }
    .cr-btn-success { background: #16a34a; color: #fff; box-shadow: 0 6px 14px -6px rgba(22,163,74,.6); }
    .cr-btn-success:hover { background: #15803d; }
    .cr-btn-ghost { background: #f3f4f6; color: #374151; }
    .cr-btn-ghost:hover { background: #e5e7eb; }
    .cr-btn-sm { padding: 7px 13px; font-size: .85rem; }
    .cr-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 18px; }

    .cr-alert { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 12px; margin-bottom: 16px; font-weight: 700; display: flex; gap: 10px; align-items: center; }
    .cr-empty { text-align: center; padding: 30px 10px; color: #6b7280; }
    .cr-empty i { font-size: 2rem; color: #9ca3af; margin-bottom: 8px; display: block; }

    .cr-review { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 18px; }
    .cr-review > div { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px; }
    .cr-review .lbl { font-size: .78rem; color: #6b7280; font-weight: 700; }
    .cr-review .val { font-size: 1.15rem; font-weight: 800; color: #111827; direction: ltr; text-align: right; margin-top: 4px; }
    .cr-review .big { background: #ecfdf5; border-color: #a7f3d0; }
    .cr-review .big .val { color: #166534; font-size: 1.35rem; }
    .cr-review .warn { background: #fef2f2; border-color: #fecaca; }
    .cr-review .warn .val { color: #b91c1c; }

    @media (max-width: 640px) {
        .cr-hero h1 { font-size: 1.2rem; }
        .cr-step { flex: 1 1 100%; }
        .cr-card { padding: 16px; }
        .cr-actions .cr-btn { flex: 1 1 100%; }
    }
</style>

<div class="cr-page">
    <div class="cr-hero">
        <div>
            <h1><i class="fas fa-hand-holding-usd"></i> دفع مستحقات عميل</h1>
            <p>ادفع للعملاء المبالغ التي لنا عليهم، بدءاً من الطلب الأقدم.</p>
        </div>
        <a class="cr-back" href="bank_accounts.php"><i class="fas fa-arrow-right"></i> الحسابات البنكية</a>
    </div>

    <div class="cr-steps">
        <?php foreach ($steps as $n => $label):
            $cls = $n < $current_step ? 'done' : ($n === $current_step ? 'active' : '');
        ?>
            <div class="cr-step <?php echo $cls; ?>">
                <span class="num"><?php echo $n < $current_step ? '<i class="fas fa-check"></i>' : $n; ?></span>
                <?php echo htmlspecialchars($label); ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($error): ?>
        <div class="cr-alert"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if (!$bank): ?>
        <!-- STEP 1: choose bank -->
        <div class="cr-card">
            <h3><i class="fas fa-university" style="color:#2563eb;"></i> الخطوة 1: اختر الحساب البنكي الذي ستدفع منه</h3>
            <form method="get">
                <label class="cr-label" for="bank_id">الحساب البنكي</label>
                <select id="bank_id" name="bank_id" class="cr-select" required>
                    <option value="">-- اختر الحساب --</option>
                    <?php foreach ($banks as $b): ?>
                        <option value="<?php echo (int)$b['id']; ?>">
                            <?php echo htmlspecialchars($b['account_name'] ?: $b['bank_name']); ?>
                            — رصيد: <?php echo yaman_format_amount((float)$b['current_balance'], 2); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="cr-actions">
                    <button class="cr-btn cr-btn-primary" type="submit">التالي <i class="fas fa-arrow-left"></i></button>
                </div>
            </form>
        </div>

    <?php elseif (!$customer): ?>
        <!-- STEP 2: choose customer (only customers we owe) -->
        <div class="cr-card">
            <div class="cr-info">
                <div>
                    <div class="lbl">الحساب البنكي</div>
                    <div class="val"><?php echo htmlspecialchars($bank_name); ?></div>
                </div>
                <div>
                    <div class="lbl">رصيد الحساب</div>
                    <div class="val ok" dir="ltr"><?php echo yaman_format_amount((float)$bank['current_balance'], 2); ?></div>
                </div>
            </div>
            <h3><i class="fas fa-users" style="color:#2563eb;"></i> الخطوة 2: اختر العميل (المستحق له مبالغ فقط)</h3>
            <?php if (!$customers_owed): ?>
                <div class="cr-empty"><i class="fas fa-check-circle"></i>لا يوجد عملاء لهم مبالغ مستحقة.</div>
            <?php else: ?>
                <div class="cr-table-wrap">
                <table class="cr-table">
                    <thead><tr>
                        <th>العميل</th>
                        <th>عدد الطلبات</th>
                        <th>المستحق للعميل</th>
                        <th></th></tr></thead>
                    <tbody>
                    <?php foreach ($customers_owed as $c): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($c['name'] ?? ('#' . $c['customer_id'])); ?></strong></td>
                            <td><?php echo (int)$c['orders']; ?></td>
                            <td class="num owed-col"><?php echo yaman_format_amount($c['total_owed'], 2); ?></td>
                            <td>
                                <a class="cr-btn cr-btn-primary cr-btn-sm" href="?bank_id=<?php echo $bank_id; ?>&customer_id=<?php echo (int)$c['customer_id']; ?>">اختيار</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
            <div class="cr-actions">
                <a class="cr-btn cr-btn-ghost" href="customer_refund.php"><i class="fas fa-arrow-right"></i> تغيير الحساب</a>
            </div>
        </div>

    <?php elseif ($amount === null || $error !== ''): ?>
        <!-- STEP 3: amount -->
        <div class="cr-card">
            <div class="cr-info">
                <div>
                    <div class="lbl">العميل</div>
                    <div class="val"><?php echo htmlspecialchars($customer['name']); ?></div>
                </div>
                <div>
                    <div class="lbl">إجمالي المستحق للعميل</div>
                    <div class="val owed" dir="ltr"><?php echo yaman_format_amount($total_owed, 2); ?></div>
                </div>
                <div>
                    <div class="lbl">الحساب البنكي</div>
                    <div class="val"><?php echo htmlspecialchars($bank_name); ?> <span style="font-size:.85rem;color:#6b7280;" dir="ltr">(<?php echo yaman_format_amount((float)$bank['current_balance'], 2); ?>)</span></div>
                </div>
            </div>

            <h3><i class="fas fa-list" style="color:#2563eb;"></i> الطلبات المستحقة</h3>
            <div class="cr-table-wrap" style="margin-bottom:18px;">
            <table class="cr-table">
                <thead><tr>
                    <th>رقم الطلب</th>
                    <th>التاريخ</th>
                    <th>النهائي</th>
                    <th>المدفوع</th>
                    <th>المستحق للعميل</th></tr></thead>
                <tbody>
                <?php foreach ($owed_orders as $o): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($o['order_number']); ?></strong></td>
                        <td class="num"><?php echo htmlspecialchars($o['order_date']); ?></td>
                        <td class="num"><?php echo yaman_format_amount((float)$o['final_amount'], 2); ?></td>
                        <td class="num"><?php echo yaman_format_amount((float)$o['paid_amount'], 2); ?></td>
                        <td class="num owed-col"><?php echo yaman_format_amount((float)$o['owed'], 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <form method="get">
                <input type="hidden" name="bank_id" value="<?php echo $bank_id; ?>">
                <input type="hidden" name="customer_id" value="<?php echo $customer_id; ?>">
                <div class="cr-row">
                    <div>
                        <label class="cr-label" for="amount">المبلغ المراد دفعه</label>
                        <input id="amount" type="number" name="amount" step="0.001" min="0.001" class="cr-input" dir="ltr" required value="<?php echo htmlspecialchars($amount_raw); ?>" placeholder="0.00">
                        <div class="cr-hint">أقصى حد: <strong dir="ltr"><?php echo yaman_format_amount(min($total_owed, (float)$bank['current_balance']), 2); ?></strong> — يمكن أن يكون الدفع جزئياً.</div>
                    </div>
                    <div>
                        <button class="cr-btn cr-btn-primary" type="submit" style="width:100%;">مراجعة الدفع <i class="fas fa-arrow-left"></i></button>
                    </div>
                </div>
            </form>
            <div class="cr-actions">
                <a class="cr-btn cr-btn-ghost" href="?bank_id=<?php echo $bank_id; ?>"><i class="fas fa-arrow-right"></i> تغيير العميل</a>
            </div>
        </div>

    <?php else: ?>
        <!-- STEP 4: confirm and save -->
        <?php
            $owed_after = round($total_owed - $amount, 3);
            $bank_after = round((float)$bank['current_balance'] - $amount, 3);
        ?>
        <div class="cr-card">
            <h3><i class="fas fa-clipboard-check" style="color:#16a34a;"></i> الخطوة 4: مراجعة وتأكيد الدفع</h3>
            <div class="cr-review">
                <div>
                    <div class="lbl">العميل</div>
                    <div class="val" style="direction:rtl;text-align:right;"><?php echo htmlspecialchars($customer['name']); ?></div>
                </div>
                <div>
                    <div class="lbl">الحساب البنكي</div>
                    <div class="val" style="direction:rtl;text-align:right;"><?php echo htmlspecialchars($bank_name); ?></div>
                </div>
                <div class="big">
                    <div class="lbl">المبلغ المدفوع</div>
                    <div class="val"><?php echo yaman_format_amount($amount, 2); ?></div>
                </div>
                <div>
                    <div class="lbl">المستحق قبل الدفع</div>
                    <div class="val"><?php echo yaman_format_amount($total_owed, 2); ?></div>
                </div>
                <div>
                    <div class="lbl">المستحق بعد الدفع</div>
                    <div class="val"><?php echo yaman_format_amount($owed_after, 2); ?></div>
                </div>
                <div>
                    <div class="lbl">رصيد البنك بعد الدفع</div>
                    <div class="val"><?php echo yaman_format_amount($bank_after, 2); ?></div>
                </div>
            </div>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="form_token" value="<?php echo htmlspecialchars($form_token); ?>">
                <input type="hidden" name="bank_id" value="<?php echo $bank_id; ?>">
                <input type="hidden" name="customer_id" value="<?php echo $customer_id; ?>">
                <input type="hidden" name="amount" value="<?php echo htmlspecialchars(number_format($amount, 3, '.', '')); ?>">
                <label class="cr-label" for="note">ملاحظة (اختياري)</label>
                <input id="note" type="text" name="note" class="cr-input" maxlength="255" placeholder="مثال: دفعة من مبلغ الطلب رقم ...">
                <div class="cr-actions">
                    <button class="cr-btn cr-btn-success" type="submit"><i class="fas fa-check"></i> حفظ الدفع</button>
                    <a class="cr-btn cr-btn-ghost" href="?bank_id=<?php echo $bank_id; ?>&customer_id=<?php echo $customer_id; ?>"><i class="fas fa-arrow-right"></i> تعديل المبلغ</a>
                    <a class="cr-btn cr-btn-ghost" href="bank_accounts.php">إلغاء</a>
                </div>
            </form>
        </div>
    <?php endif; ?>
</div>
<?php include '../../includes/footer.php'; ?>
