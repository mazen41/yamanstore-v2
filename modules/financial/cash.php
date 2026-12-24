<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/formatting.php';
require_once '../../includes/csrf.php';
require_once '../../includes/customer_refund_helpers.php';
require_once '../../includes/customer_refund_save.php';
require_once '../../includes/reporting_movements.php';
yaman_csrf_require_post();

$userId = (int)$_SESSION['user_id'];
if (!hasPermission($userId, 'financial', 'edit')) {
    header('Location: ../../no-permissions.php');
    exit();
}
$canEdit = true;
$page_title = 'حركة الصندوق النقدي';
$errorMessage = '';
$successMessage = '';
$csrfToken = yaman_csrf_token();
$cashFromDate = $_GET['from_date'] ?? '';
$cashToDate = $_GET['to_date'] ?? '';
foreach (['cashFromDate','cashToDate'] as $k) {
    if ($$k !== '') { $d = DateTime::createFromFormat('!Y-m-d', $$k); if (!$d || $d->format('Y-m-d') !== $$k) $$k = ''; }
}
$cashAccountId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
$cashAccount = null;
$cashBalance = 0.0;
$counterAccounts = [];
$cashCustomersOwed = [];

try {
    if ($cashAccountId <= 0) throw new RuntimeException('حساب الصندوق 1000 غير مربوط في إعدادات المحاسبة.');
    $cashStmt = $db->prepare("SELECT id, code, name, type, currency, is_active FROM accounts WHERE id = ?");
    $cashStmt->execute([$cashAccountId]);
    $cashAccount = $cashStmt->fetch(PDO::FETCH_ASSOC);
    if (!$cashAccount || !(int)$cashAccount['is_active'] || $cashAccount['type'] !== 'asset' || normalizeArabicDigits($cashAccount['code']) !== '1000') {
        throw new RuntimeException('لم يتم العثور على حساب الصندوق النشط 1000.');
    }
    $cashCurrency = strtoupper(trim((string)($cashAccount['currency'] ?? '')));
    if ($cashCurrency === '') $cashCurrency = 'YER';
    if ($cashCurrency !== 'YER') throw new RuntimeException('عملة حساب الصندوق يجب أن تكون YER (ريال يمني).');
    $cashBalance = round(getChartAccountBalance($db, $cashAccountId, 'asset'), 2);
} catch (Throwable $e) {
    $errorMessage = $e->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errorMessage === '') {
    if (!$canEdit) {
        http_response_code(403);
        exit('ليس لديك صلاحية لإيداع أو سحب النقد من الصندوق.');
    }
    try {
        yaman_setup_gate_response($db);
        $postedToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
        if (!hash_equals($csrfToken, $postedToken)) throw new RuntimeException('انتهت صلاحية الصفحة. حدّث الصفحة وحاول مرة أخرى.');
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'delete_cash_deposit') {
            $entryId=filter_var($_POST['entry_id']??null,FILTER_VALIDATE_INT);
            if(!$entryId || $entryId<1)throw new InvalidArgumentException('حركة الصندوق غير صالحة.');
            $db->beginTransaction();
            $lock=$db->prepare("SELECT id,source_module,source_id FROM journal_entries WHERE id=? FOR UPDATE");
            $lock->execute([(int)$entryId]);$entry=$lock->fetch(PDO::FETCH_ASSOC);
            if(!$entry || $entry['source_module']!=='cash_deposit' || (int)$entry['source_id']<1)throw new DomainException('لا يمكن حذف هذه الحركة؛ لم يتم العثور على إيداع نقدي مطابق.');
            $linesStmt=$db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id FOR UPDATE');
            $linesStmt->execute([(int)$entryId]);$lines=$linesStmt->fetchAll(PDO::FETCH_ASSOC);
            $deposit=0.0;$debits=0.0;$credits=0.0;
            foreach($lines as $line){if($line['type']==='debit')$debits+=(float)$line['amount'];else $credits+=(float)$line['amount'];if((int)$line['account_id']===$cashAccountId && $line['type']==='debit')$deposit+=(float)$line['amount'];}
            if($deposit<=0 || count($lines)<2 || abs($debits-$credits)>0.009 || abs($deposit-$debits)>0.009)throw new DomainException('قيد الإيداع غير مكتمل أو غير متوازن؛ لم يتم حذف أي بيانات.');
            $tx=$db->prepare("SELECT id,amount,type FROM cash_transactions WHERE id=? FOR UPDATE");$tx->execute([(int)$entry['source_id']]);$cashTx=$tx->fetch(PDO::FETCH_ASSOC);
            if(!$cashTx || $cashTx['type']!=='in' || abs((float)$cashTx['amount']-$deposit)>0.009)throw new DomainException('لا يوجد سجل حركة صندوق مطابق لهذا الإيداع.');
            $refs=$db->prepare('SELECT id,source_module FROM journal_entries WHERE source_id IN (?,?) AND id<>? LIMIT 1 FOR UPDATE');$refs->execute([(int)$entryId,(int)$cashTx['id'],(int)$entryId]);
            if($refs->fetch(PDO::FETCH_ASSOC))throw new DomainException('لا يمكن حذف الإيداع لوجود قيد لاحق يعتمد عليه.');
            $spent=$db->prepare("SELECT COUNT(*) FROM journal_entry_items WHERE account_id=? AND type='credit' AND entry_id>?");
            $spent->execute([$cashAccountId,(int)$entryId]);
            if((int)$spent->fetchColumn()>0)throw new DomainException('لا يمكن حذف الإيداع لأن رصيد الصندوق استُخدم في حركة لاحقة.');
            $currentBalance=round(getChartAccountBalance($db,$cashAccountId,'asset'),2);
            if($currentBalance+0.009<$deposit || $currentBalance-$deposit < -0.009)throw new DomainException('لا يمكن حذف الإيداع لأن المبلغ لم يعد متاحاً في الصندوق.');
            $db->prepare('DELETE FROM journal_entry_items WHERE entry_id=?')->execute([(int)$entryId]);
            $delete=$db->prepare("DELETE FROM journal_entries WHERE id=? AND source_module='cash_deposit' AND source_id=?");$delete->execute([(int)$entryId,(int)$entry['source_id']]);
            if($delete->rowCount()!==1)throw new RuntimeException('تغير قيد الإيداع أثناء الحذف.');
            $deleteTx=$db->prepare('DELETE FROM cash_transactions WHERE id=?');$deleteTx->execute([(int)$cashTx['id']]);
            if($deleteTx->rowCount()!==1)throw new RuntimeException('تغير سجل حركة الصندوق أثناء الحذف.');
            $unbalanced=$db->query("SELECT je.id FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id GROUP BY je.id HAVING ABS(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0)-COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0))>0.01 LIMIT 1")->fetchColumn();
            if($unbalanced)throw new RuntimeException('القيد المتبقي رقم '.(int)$unbalanced.' غير متوازن.');
            $db->commit();
            $_SESSION['cash_movement_success']='تم حذف إيداع الصندوق وسجل حركته معاً.';
            header('Location: cash.php');exit();
        }
        if ($action === 'cash_customer_refund') {
            $formToken = is_string($_POST['form_token'] ?? null) ? $_POST['form_token'] : '';
            if (!crConsumeFormToken($_SESSION, $formToken, 'cash_customer_refund_token')) {
                throw new RuntimeException('هذا الطلب مكرر أو انتهت صلاحيته. لم يتم تسجيل دفعة جديدة.');
            }
            $rawAmount = $_POST['amount'] ?? null;
            if (!is_scalar($rawAmount) || !is_numeric((string)$rawAmount)) throw new InvalidArgumentException('أدخل مبلغاً رقمياً صحيحاً.');
            $customerRaw = $_POST['customer_id'] ?? null;
            $customerId = is_scalar($customerRaw) ? filter_var((string)$customerRaw, FILTER_VALIDATE_INT) : false;
            if ($customerId === false || (int)$customerId <= 0) throw new InvalidArgumentException('اختر العميل المستحق.');
            $refundId = crSaveCashPayout($db, $cashAccountId, (int)$customerId, (float)$rawAmount,
                is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '', $userId);
            $_SESSION['cash_movement_success'] = 'تم دفع مستحقات العميل نقداً بنجاح. رقم الدفعة #' . $refundId . '.';
            header('Location: cash.php');
            exit();
        }
        if (!in_array($action, ['cash_deposit', 'cash_withdraw'], true)) throw new InvalidArgumentException('اختر إيداعاً نقدياً أو سحباً نقدياً.');
        $rawAmount = $_POST['amount'] ?? null;
        // Accept amounts typed as 100,000 or with Arabic-Indic digits; a
        // type=number field silently drops those and the submit looks dead.
        $amountText = is_scalar($rawAmount)
            ? str_replace([',', '٬', ' ', "\u{00A0}"], '', normalizeArabicDigits(trim((string)$rawAmount)))
            : '';
        $amount = $amountText !== '' ? filter_var($amountText, FILTER_VALIDATE_FLOAT) : false;
        if ($amount === false || !is_finite((float)$amount) || (float)$amount <= 0) throw new InvalidArgumentException('أدخل مبلغاً رقمياً أكبر من صفر.');
        $counterRaw = $_POST['counter_account_id'] ?? null;
        $counterId = is_scalar($counterRaw) ? filter_var((string)$counterRaw, FILTER_VALIDATE_INT) : false;
        if ($counterId === false || (int)$counterId <= 0) throw new InvalidArgumentException('اختر الحساب المقابل للحركة.');
        $note = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
        $db->beginTransaction();
        $result = yamanPostCashBoxAdjustment($db, (float)$amount, $action, (int)$counterId, $note, $userId);
        $db->commit();
        $_SESSION['cash_movement_success'] = ($action === 'cash_deposit' ? 'تم تسجيل الإيداع النقدي' : 'تم تسجيل السحب النقدي')
            . ' بنجاح. رقم القيد: #' . $result['entry_id'] . '، الرصيد بعد الحركة: ' . number_format($result['balance_after'], 2, '.', ',') . ' ريال يمني.';
        header('Location: cash.php');
        exit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (($_POST['action'] ?? '') === 'delete_cash_deposit') {
            $_SESSION['cash_movement_error'] = $e instanceof DomainException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'تعذر حذف حركة الصندوق. لم يتم تغيير أي بيانات.';
            if (!$e instanceof DomainException && !$e instanceof InvalidArgumentException) error_log('Cash deposit deletion failed: ' . $e->getMessage());
            header('Location: cash.php'); exit();
        }
        error_log('Cash movement failed: ' . $e->getMessage());
        $_SESSION['cash_movement_error'] = $e->getMessage();
        header('Location: cash.php');
        exit();
    }
}

if (isset($_SESSION['cash_movement_success'])) {
    $successMessage = (string)$_SESSION['cash_movement_success'];
    unset($_SESSION['cash_movement_success']);
}
if (isset($_SESSION['cash_movement_error'])) {
    $errorMessage = (string)$_SESSION['cash_movement_error'];
    unset($_SESSION['cash_movement_error']);
}

if ($cashAccount && $errorMessage === '') {
    $counterAccounts = array_values(array_filter(getAccountsForSelect($db), static function (array $account) use ($cashAccountId): bool {
        return (int)$account['id'] !== $cashAccountId
            && strtoupper(trim((string)($account['currency'] ?? 'YER'))) === 'YER'
            && in_array($account['type'], ['asset','liability','equity','revenue'], true);
    }));
    $cashCustomersOwed = crCustomersOwed($db);
}
$_SESSION['cash_customer_refund_token'] = bin2hex(random_bytes(16));
$cashRefundFormToken = $_SESSION['cash_customer_refund_token'];

include '../../includes/header.php';
?>
<div class="min-h-screen bg-gray-50 py-8" dir="rtl">
  <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
      <div><h1 class="text-2xl font-bold text-gray-900"><i class="fas fa-cash-register ml-2 text-emerald-600"></i>حركة الصندوق النقدي</h1><p class="mt-1 text-gray-600">كل إيداع أو سحب يسجل قيداً يومياً متوازناً بعملة الريال اليمني.</p></div>
      <a href="index.php" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-gray-700 hover:bg-gray-50"><i class="fas fa-arrow-right ml-1"></i>العودة للمالية</a>
    </div>
    <?php if ($errorMessage !== ''): ?><div class="rounded-lg border border-red-200 bg-red-50 p-4 text-red-800" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($successMessage !== ''): ?><div class="rounded-lg border border-green-200 bg-green-50 p-4 text-green-800" role="status"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($cashAccount && $errorMessage === ''): ?>
      <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-4">
          <div><p class="text-sm text-gray-500">الحساب النقدي</p><h2 class="text-lg font-bold text-gray-900">[<?= htmlspecialchars(normalizeArabicDigits($cashAccount['code']), ENT_QUOTES, 'UTF-8') ?>] <?= htmlspecialchars($cashAccount['name'], ENT_QUOTES, 'UTF-8') ?></h2></div>
          <div class="text-left"><p class="text-sm text-gray-500">الرصيد الحالي</p><strong class="text-2xl text-emerald-700" dir="ltr"><?= number_format($cashBalance, 2, '.', ',') ?> ر.ي</strong></div>
        </div>
        <?php if ($canEdit): ?>
        <div class="mt-6 flex flex-wrap gap-3">
          <button type="button" onclick="openCashMovement('cash_deposit')" class="rounded-lg bg-emerald-600 px-5 py-3 font-bold text-white shadow hover:bg-emerald-700"><i class="fas fa-arrow-down ml-2"></i>إيداع نقدي</button>
          <button type="button" onclick="openCashMovement('cash_withdraw')" class="rounded-lg bg-rose-600 px-5 py-3 font-bold text-white shadow hover:bg-rose-700"><i class="fas fa-arrow-up ml-2"></i>سحب نقدي</button>
          <button type="button" onclick="openCashCustomerRefund()" class="rounded-lg bg-blue-600 px-5 py-3 font-bold text-white shadow hover:bg-blue-700"><i class="fas fa-hand-holding-usd ml-2"></i>دفع مستحقات عميل</button>
        </div>
        <?php endif; ?>
      </section>
      <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="border-b border-gray-200 bg-gray-50 px-5 py-4">
          <h2 class="font-bold text-gray-800">حركات الصندوق من دفتر اليومية</h2>
          <p class="mt-1 text-xs text-gray-500">كل سطر قيد يمس حساب الصندوق 1000 أياً كان القسم الذي سجّله، مع الرصيد بعد كل حركة.</p>
          <form method="GET" class="mt-3 flex flex-wrap items-end gap-3">
            <div><label class="mb-1 block text-xs font-bold text-gray-600">من تاريخ</label><input type="date" name="from_date" value="<?= htmlspecialchars($cashFromDate, ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-gray-300 px-3 py-2"></div>
            <div><label class="mb-1 block text-xs font-bold text-gray-600">إلى تاريخ</label><input type="date" name="to_date" value="<?= htmlspecialchars($cashToDate, ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-gray-300 px-3 py-2"></div>
            <button type="submit" class="rounded-lg bg-emerald-600 px-4 py-2 font-bold text-white hover:bg-emerald-700">تصفية</button>
            <a href="cash.php" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700">كل الحركات</a>
          </form>
        </div>
        <?php
        $cashLedger = yaman_cash_ledger_rows($db, $cashAccountId, $cashFromDate !== '' ? $cashFromDate : null, $cashToDate !== '' ? $cashToDate : null);
        $movementRows = $cashLedger['rows'];
        // Cash-transaction mirror ids for the deposit-delete action.
        $cashTxByEntry = [];
        try {
            foreach ($db->query("SELECT je.id entry_id, ct.id tx_id, ct.amount, ct.type FROM journal_entries je JOIN cash_transactions ct ON ct.id=je.source_id AND je.source_module='cash_deposit'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cashTxByEntry[(int)$r['entry_id']] = $r;
            }
        } catch (Throwable $e) { $cashTxByEntry = []; }
        ?>
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-100 text-sm">
          <thead class="bg-gray-50 text-xs font-bold text-gray-500"><tr>
            <th class="px-4 py-3 text-right">التاريخ</th><th class="px-4 py-3 text-right">البيان</th>
            <th class="px-4 py-3 text-right">الحساب المقابل</th><th class="px-4 py-3 text-left">المبلغ</th>
            <th class="px-4 py-3 text-left">الرصيد بعد الحركة</th><th class="px-4 py-3"></th>
          </tr></thead>
          <tbody class="divide-y divide-gray-100">
          <?php if ($cashFromDate !== ''): ?>
            <tr class="bg-gray-50"><td class="px-4 py-3" colspan="4">الرصيد الافتتاحي قبل <?= htmlspecialchars($cashFromDate, ENT_QUOTES, 'UTF-8') ?></td>
            <td class="px-4 py-3 text-left font-bold" dir="ltr"><?= number_format($cashLedger['opening_balance'], 2, '.', ',') ?> ر.ي</td><td></td></tr>
          <?php endif; ?>
          <?php if (!$movementRows): ?><tr><td colspan="6" class="p-6 text-center text-sm text-gray-500">لا توجد حركات في هذه الفترة.</td></tr><?php endif; ?>
          <?php foreach ($movementRows as $movement): $signed = (float)$movement['signed_amount']; $isDeposit = $movement['source_module'] === 'cash_deposit'; $tx = $cashTxByEntry[(int)$movement['entry_id']] ?? null; ?>
            <tr>
              <td class="px-4 py-3 whitespace-nowrap text-gray-600"><?= htmlspecialchars($movement['entry_date'], ENT_QUOTES, 'UTF-8') ?><div class="text-xs text-gray-400">قيد #<?= (int)$movement['entry_id'] ?></div></td>
              <td class="px-4 py-3 font-semibold text-gray-800"><?= htmlspecialchars($movement['description'], ENT_QUOTES, 'UTF-8') ?></td>
              <td class="px-4 py-3 text-xs text-gray-500"><?= htmlspecialchars($movement['counter_accounts'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td class="px-4 py-3 text-left font-bold <?= $signed >= 0 ? 'text-emerald-700' : 'text-rose-700' ?>" dir="ltr"><?= $signed >= 0 ? '+' : '−' ?><?= number_format(abs($signed), 2, '.', ',') ?> ر.ي</td>
              <td class="px-4 py-3 text-left font-bold text-gray-900" dir="ltr"><?= number_format((float)$movement['balance_after'], 2, '.', ',') ?> ر.ي</td>
              <td class="px-4 py-3">
                <?php if ($isDeposit && $canEdit && $tx && $tx['type'] === 'in' && abs((float)$tx['amount'] - $signed) < 0.009): ?>
                <form method="POST" onsubmit="return confirm('سيتم حذف سجل الإيداع وقيده معاً. لن يمكن ذلك إذا استُخدم المبلغ لاحقاً. هل تريد المتابعة؟');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="action" value="delete_cash_deposit"><input type="hidden" name="entry_id" value="<?= (int)$movement['entry_id'] ?>"><button type="submit" class="rounded border border-red-200 px-3 py-1 text-sm font-semibold text-red-700 hover:bg-red-50">حذف الإيداع</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr class="bg-emerald-50 font-bold">
            <td class="px-4 py-3" colspan="4">رصيد الصندوق (<?= (int)$cashLedger['row_count'] ?> حركة)</td>
            <td class="px-4 py-3 text-left text-emerald-800" dir="ltr"><?= number_format($cashLedger['closing_balance'], 2, '.', ',') ?> ر.ي</td><td></td>
          </tr></tfoot>
        </table>
        </div>
      </section>
    <?php endif; ?>
  </div>
</div>

<?php if ($cashAccount && $errorMessage === '' && $canEdit): ?>
<div id="cashMovementModal" class="fixed inset-0 z-[9999] hidden items-center justify-center bg-gray-900/60 p-4" role="dialog" aria-modal="true" aria-labelledby="cashModalTitle" onclick="if(event.target===this) closeCashMovement()">
  <div class="w-full max-w-lg overflow-hidden rounded-xl bg-white shadow-2xl">
    <form method="POST" id="cashMovementForm" onsubmit="return confirmCashMovement()">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" id="cashMovementAction" value="">
      <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4"><h2 id="cashModalTitle" class="text-lg font-bold text-gray-900">إيداع نقدي</h2><button type="button" class="rounded p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-800" onclick="closeCashMovement()" aria-label="إغلاق">&times;</button></div>
      <div class="space-y-4 p-6">
        <div class="rounded-lg bg-emerald-50 p-4 text-sm text-gray-700">الرصيد الحالي في الصندوق: <strong id="cashModalBalance" class="text-lg text-emerald-800" dir="ltr"><?= number_format($cashBalance, 2, '.', ',') ?> ريال يمني</strong></div>
        <div id="cashMovementError" class="hidden rounded-lg border border-red-200 bg-red-50 p-3 text-sm font-semibold text-red-800" role="alert"></div>
        <div><label for="cashAmount" class="mb-1 block text-sm font-bold text-gray-700">المبلغ (ريال يمني) <span class="text-red-600">*</span></label><input type="text" id="cashAmount" name="amount" required class="w-full rounded-lg border border-gray-300 px-4 py-3 text-left focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200" inputmode="decimal" autocomplete="off" placeholder="0.00"></div>
        <div><label for="cashCounterAccount" class="mb-1 block text-sm font-bold text-gray-700">الحساب المقابل <span class="text-red-600">*</span></label><select id="cashCounterAccount" name="counter_account_id" required class="w-full rounded-lg border border-gray-300 bg-white px-4 py-3"><option value="">اختر الحساب</option><?php foreach ($counterAccounts as $account): ?><option value="<?= (int)$account['id'] ?>" <?= normalizeArabicDigits($account['code']) === '3000' ? 'selected' : '' ?>>[<?= htmlspecialchars($account['code'], ENT_QUOTES, 'UTF-8') ?>] <?= htmlspecialchars($account['name'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($account['type'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select><p class="mt-1 text-xs text-gray-500">يُسجل الإيداع مديناً للصندوق ودائناً للحساب المختار، والسحب بالعكس.</p></div>
        <div><label for="cashNote" class="mb-1 block text-sm font-bold text-gray-700">ملاحظة (اختياري)</label><textarea id="cashNote" name="note" rows="2" maxlength="170" class="w-full rounded-lg border border-gray-300 px-4 py-3" placeholder="أضف بياناً مختصراً للحركة"></textarea></div>
      </div>
      <div class="flex justify-end gap-3 border-t border-gray-200 px-6 py-4"><button type="button" onclick="closeCashMovement()" class="rounded-lg border border-gray-300 px-4 py-2 font-semibold text-gray-700 hover:bg-gray-50">إلغاء</button><button type="submit" id="cashConfirmButton" class="rounded-lg bg-emerald-600 px-5 py-2 font-bold text-white hover:bg-emerald-700">تأكيد الإيداع</button></div>
    </form>
  </div>
</div>
<div id="cashCustomerRefundModal" class="fixed inset-0 z-[10000] hidden items-center justify-center bg-gray-900/60 p-4" role="dialog" aria-modal="true" aria-labelledby="cashRefundTitle" onclick="if(event.target===this) closeCashCustomerRefund()">
  <div class="w-full max-w-lg overflow-hidden rounded-xl bg-white shadow-2xl">
    <form method="POST" onsubmit="return confirmCashCustomerRefund()">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="form_token" value="<?= htmlspecialchars($cashRefundFormToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="cash_customer_refund">
      <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4"><h2 id="cashRefundTitle" class="text-lg font-bold text-gray-900">دفع مستحقات عميل نقداً</h2><button type="button" class="rounded p-2 text-gray-400 hover:bg-gray-100" onclick="closeCashCustomerRefund()" aria-label="إغلاق">&times;</button></div>
      <div class="space-y-4 p-6">
        <div class="rounded-lg bg-emerald-50 p-4 text-sm text-gray-700">الرصيد الحالي للصندوق [1000]: <strong class="text-lg text-emerald-800" dir="ltr"><?= number_format($cashBalance, 2, '.', ',') ?> ريال يمني</strong></div>
        <?php if (!$cashCustomersOwed): ?><p class="rounded-lg bg-gray-50 p-4 text-gray-600">لا يوجد عملاء لديهم مبالغ مستحقة.</p><?php else: ?>
        <div><label for="cashRefundCustomer" class="mb-1 block text-sm font-bold text-gray-700">العميل المستحق</label><select id="cashRefundCustomer" name="customer_id" required onchange="updateCashRefundDue()" class="w-full rounded-lg border border-gray-300 bg-white px-4 py-3"><option value="">اختر العميل</option><?php foreach ($cashCustomersOwed as $customer): ?><option value="<?= (int)$customer['customer_id'] ?>" data-due="<?= htmlspecialchars(number_format((float)$customer['total_owed'], 3, '.', ''), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($customer['name'] ?? ('#' . $customer['customer_id']), ENT_QUOTES, 'UTF-8') ?> — مستحق <?= number_format((float)$customer['total_owed'], 2, '.', ',') ?> ر.ي</option><?php endforeach; ?></select></div>
        <div class="grid grid-cols-2 gap-3 text-sm"><div class="rounded-lg bg-gray-50 p-3">مستحق العميل: <strong id="cashRefundDue" dir="ltr">—</strong></div><div class="rounded-lg bg-gray-50 p-3">الحد الأقصى: <strong id="cashRefundMax" dir="ltr">—</strong></div></div>
        <div><label for="cashRefundAmount" class="mb-1 block text-sm font-bold text-gray-700">المبلغ (ريال يمني)</label><input type="number" id="cashRefundAmount" name="amount" min="0.001" step="0.001" required class="w-full rounded-lg border border-gray-300 px-4 py-3 text-left" inputmode="decimal" placeholder="0.000"></div>
        <div><label for="cashRefundNote" class="mb-1 block text-sm font-bold text-gray-700">ملاحظة (اختياري)</label><input type="text" id="cashRefundNote" name="note" maxlength="255" class="w-full rounded-lg border border-gray-300 px-4 py-3"></div>
        <?php endif; ?>
      </div>
      <div class="flex justify-end gap-3 border-t border-gray-200 px-6 py-4"><button type="button" onclick="closeCashCustomerRefund()" class="rounded-lg border border-gray-300 px-4 py-2 font-semibold text-gray-700">إلغاء</button><button type="submit" <?= !$cashCustomersOwed ? 'disabled' : '' ?> class="rounded-lg bg-blue-600 px-5 py-2 font-bold text-white disabled:opacity-50">تأكيد الدفع</button></div>
    </form>
  </div>
</div>
<script>
const cashBalanceBefore = <?= json_encode($cashBalance) ?>;
const cashRefundAvailable = <?= json_encode($cashBalance) ?>;
function openCashMovement(action) {
  const modal = document.getElementById('cashMovementModal');
  const deposit = action === 'cash_deposit';
  document.getElementById('cashMovementAction').value = action;
  document.getElementById('cashModalTitle').textContent = deposit ? 'إيداع نقدي في الصندوق' : 'سحب نقدي من الصندوق';
  document.getElementById('cashConfirmButton').textContent = deposit ? 'تأكيد الإيداع' : 'تأكيد السحب';
  document.getElementById('cashConfirmButton').className = `rounded-lg px-5 py-2 font-bold text-white hover:opacity-90 ${deposit ? 'bg-emerald-600' : 'bg-rose-600'}`;
  document.getElementById('cashAmount').value = '';
  const errorBox=document.getElementById('cashMovementError');
  if (errorBox) { errorBox.textContent=''; errorBox.classList.add('hidden'); }
  const confirmButton=document.getElementById('cashConfirmButton');
  if (confirmButton) confirmButton.disabled=false;
  const counterEl = document.getElementById('cashCounterAccount');
  if (counterEl) {
    const capOpt = Array.from(counterEl.options).find(o => o.text.includes('[3000]'));
    if (capOpt) counterEl.value = capOpt.value;
  }
  document.getElementById('cashNote').value = '';
  modal.classList.remove('hidden'); modal.classList.add('flex');
  setTimeout(() => document.getElementById('cashAmount').focus(), 120);
}
function closeCashMovement() { const modal=document.getElementById('cashMovementModal'); modal.classList.add('hidden'); modal.classList.remove('flex'); }
function openCashCustomerRefund() { const modal=document.getElementById('cashCustomerRefundModal'); modal.classList.remove('hidden'); modal.classList.add('flex'); updateCashRefundDue(); }
function closeCashCustomerRefund() { const modal=document.getElementById('cashCustomerRefundModal'); modal.classList.add('hidden'); modal.classList.remove('flex'); }
function updateCashRefundDue() {
  const select=document.getElementById('cashRefundCustomer'); if (!select) return;
  const due=Number(select.selectedOptions[0]?.dataset.due || 0); const max=Math.min(due,cashRefundAvailable);
  document.getElementById('cashRefundDue').textContent=due ? `${due.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})} ر.ي` : '—';
  document.getElementById('cashRefundMax').textContent=due ? `${max.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})} ر.ي` : '—';
  const amount=document.getElementById('cashRefundAmount'); amount.max=max ? String(max) : ''; amount.value='';
}
function confirmCashCustomerRefund() {
  const select=document.getElementById('cashRefundCustomer'); const amount=Number(document.getElementById('cashRefundAmount').value);
  const due=Number(select?.selectedOptions[0]?.dataset.due || 0);
  if (!select?.value || due<=0) { alert('اختر عميلاً لديه مبلغ مستحق.'); return false; }
  if (!Number.isFinite(amount) || amount<=0 || amount>due+0.0005 || amount>cashRefundAvailable+0.0005) { alert('تحقق من المبلغ؛ يجب ألا يتجاوز مستحق العميل أو رصيد الصندوق.'); return false; }
  return window.confirm(`تأكيد دفع ${amount.toLocaleString('en-US',{minimumFractionDigits:3,maximumFractionDigits:3})} ريال يمني نقداً؟`);
}
function cashMovementFail(message) {
  const box=document.getElementById('cashMovementError');
  if (box) { box.textContent=message; box.classList.remove('hidden'); }
  return false;
}
function confirmCashMovement() {
  const action=document.getElementById('cashMovementAction').value;
  const amountInput=document.getElementById('cashAmount');
  const amountText=String(amountInput.value || '')
    .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
    .replace(/[,٬\s]/g, '');
  const amount=Number(amountText);
  const counterId=document.getElementById('cashCounterAccount')?.value || '';
  const errorBox=document.getElementById('cashMovementError');
  if (errorBox) { errorBox.textContent=''; errorBox.classList.add('hidden'); }
  if (!action) return cashMovementFail('اختر إيداعاً نقدياً أو سحباً نقدياً أولاً.');
  if (!Number.isFinite(amount) || amount <= 0) { amountInput.focus(); return cashMovementFail('أدخل مبلغاً رقمياً أكبر من صفر.'); }
  if (!counterId) return cashMovementFail('اختر الحساب المقابل للحركة.');
  if (action === 'cash_withdraw' && amount > cashBalanceBefore + 0.0001) return cashMovementFail(`الرصيد النقدي غير كافٍ. الرصيد الحالي ${cashBalanceBefore.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})} ريال يمني.`);
  amountInput.value=amount.toFixed(2);
  const button=document.getElementById('cashConfirmButton');
  if (button) { button.disabled=true; button.textContent='جاري التسجيل...'; }
  return true;
}
document.addEventListener('keydown', event => { if (event.key === 'Escape') { closeCashMovement(); closeCashCustomerRefund(); } });
</script>
<?php endif; ?>
<?php include '../../includes/footer.php'; ?>
