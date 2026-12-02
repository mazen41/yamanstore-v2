<?php
session_start();
require_once '../../includes/PermissionManager.php';
if (empty($_SESSION['user_id'])) { header('Location: ' . yaman_app_path('/login.php')); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/opening_balance_helpers.php';
require_once '../../includes/accounting_setup.php';
if (!hasPermission($_SESSION['user_id'], 'journal', 'add')) { http_response_code(403); exit('ليس لديك صلاحية تسجيل الأرصدة الافتتاحية.'); }

$error = '';
$success = '';
$completeSuccess = false;
$equityId = (int)(get_accounting_setting($db, 'default_owner_equity_id') ?: 0);
$entryDate = date('Y-m-d');
$description = 'الأرصدة الافتتاحية';
$openingLines = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    yaman_csrf_require_post();
    try {
        $action = (string)($_POST['action'] ?? 'save_opening');
        if ($action === 'mark_complete') {
            $status = yaman_accounting_setup_status($db);
            if (!in_array('capital_entry', $status['missing'], true)) throw new RuntimeException('إعداد المحاسبة مكتمل بالفعل.');
            $otherMissing = array_values(array_diff($status['missing'], ['capital_entry']));
            if ($otherMissing) throw new RuntimeException('أكمل إعداد روابط الحسابات أولاً قبل اعتماد الأرصدة الافتتاحية.');
            $hasEntry = (int)$db->query("SELECT COUNT(*) FROM journal_entries je
                WHERE COALESCE(je.source_module,'') IN ('opening_balance','bank_opening','bank_opening_balance')
                AND EXISTS (SELECT 1 FROM journal_entry_items oi JOIN accounts oa ON oa.id=oi.account_id
                    WHERE oi.entry_id=je.id AND oi.amount>0 AND oa.type IN ('asset','liability','equity'))
                AND ABS((SELECT COALESCE(SUM(amount),0) FROM journal_entry_items WHERE entry_id=je.id AND type='debit')
                    -(SELECT COALESCE(SUM(amount),0) FROM journal_entry_items WHERE entry_id=je.id AND type='credit'))<=0.01")->fetchColumn() > 0;
            if (!$hasEntry) throw new RuntimeException('سجّل قيداً افتتاحياً واحداً على الأقل قبل إكمال الإعداد.');
            $db->beginTransaction();
            $saveComplete = $db->prepare("INSERT INTO accounting_settings (setting_key, setting_value) VALUES ('opening_balance_setup_complete', '1') ON DUPLICATE KEY UPDATE setting_value='1'");
            $saveComplete->execute();
            $db->commit();
            header('Location: ' . yaman_app_path('/modules/accounting/opening_balance.php?completed=1')); exit();
        }

        if (yaman_accounting_setup_status($db)['ready']) throw new RuntimeException('إعداد المحاسبة مكتمل بالفعل.');
        $entryDate = (string)($_POST['entry_date'] ?? '');
        $description = trim((string)($_POST['description'] ?? ''));
        $openingLines = is_array($_POST['opening_lines'] ?? null) ? $_POST['opening_lines'] : [];
        $parsed = DateTime::createFromFormat('!Y-m-d', $entryDate);
        if (!$parsed || $parsed->format('Y-m-d') !== $entryDate || $description === '' || strlen($description) > 255) {
            throw new RuntimeException('أدخل تاريخاً صحيحاً ووصفاً للقيد لا يتجاوز 255 حرفاً.');
        }

        $prepared = yaman_prepare_opening_balance_items($db, $openingLines, $equityId);
        $db->beginTransaction();
        $entryId = create_journal_entry($db, $entryDate, $description, $prepared['items'], 'opening_balance', null, (int)$_SESSION['user_id']);
        $db->prepare("UPDATE journal_entries SET source_id = ? WHERE id = ? AND source_module = 'opening_balance'")->execute([$entryId, $entryId]);
        // Every new opening entry keeps setup open until the user explicitly
        // marks all opening balances complete, even if an old completion flag survived a reset.
        $db->prepare("INSERT INTO accounting_settings (setting_key, setting_value) VALUES ('opening_balance_setup_complete', '0') ON DUPLICATE KEY UPDATE setting_value='0'")->execute();
        $bankLinkColumn = bankChartLinkColumn($db);
        if ($bankLinkColumn !== null) {
            $mappedBanks = $db->prepare("SELECT id, bank_name, current_balance, currency FROM bank_accounts WHERE `$bankLinkColumn` = ? AND is_active = 1 FOR UPDATE");
            foreach ($prepared['items'] as $line) {
                if ($line['type'] !== 'debit' || (float)$line['amount'] <= 0) continue;
                $mappedBanks->execute([(int)$line['account_id']]);
                $banks = $mappedBanks->fetchAll(PDO::FETCH_ASSOC);
                if (count($banks) > 1) throw new RuntimeException('اربط كل حساب بنكي بحساب أصل مستقل قبل تسجيل رصيده الافتتاحي.');
                if (!$banks) continue;
                $bank = $banks[0];
                $nativeAmount = yamanBaseToCurrency($db, (float)$line['amount'], (string)($bank['currency'] ?: 'YER'));
                $before = (float)$bank['current_balance'];
                $after = $before + $nativeAmount;
                $db->prepare('UPDATE bank_accounts SET current_balance = ?, updated_at = NOW() WHERE id = ?')->execute([$after, (int)$bank['id']]);
                $movementDescription = 'رصيد افتتاحي ' . $description . ' (قيد #' . $entryId . ')';
                $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'deposit', ?, ?, ?, ?, ?)")
                    ->execute([(int)$bank['id'], $nativeAmount, $before, $after, $movementDescription, (int)$_SESSION['user_id']]);
                if ($bank['bank_name'] === 'الصندوق') {
                    $db->prepare("INSERT INTO cash_transactions (amount, type, description, created_by) VALUES (?, 'in', ?, ?)")
                        ->execute([$nativeAmount, $movementDescription, (int)$_SESSION['user_id']]);
                }
            }
        }
        $db->commit();
        header('Location: ' . yaman_app_path('/modules/accounting/opening_balance.php?saved=1')); exit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر حفظ الرصيد الافتتاحي. راجع سجل الأخطاء.';
        if (!($e instanceof RuntimeException)) error_log('Opening balance failed: ' . $e->getMessage());
    }
}

if (isset($_GET['saved'])) $success = 'تم حفظ القيد الافتتاحي المتوازن. يمكنك إضافة أرصدة أخرى أو اعتماد الإعداد عند الانتهاء.';
if (isset($_GET['completed'])) { $success = 'تم اعتماد إعداد الأرصدة الافتتاحية.'; $completeSuccess = true; }
$status = yaman_accounting_setup_status($db);
$equityStmt = $db->prepare("SELECT id,name FROM accounts WHERE id=? AND type='equity' AND is_active=1");
$equityStmt->execute([$equityId]);
$equityAccount = $equityStmt->fetch(PDO::FETCH_ASSOC) ?: null;
$accounts = $db->query("SELECT id,code,name,type FROM accounts WHERE is_active=1 AND type IN ('asset','liability','equity') ORDER BY code,id")->fetchAll(PDO::FETCH_ASSOC);
$existing = $db->prepare("SELECT je.entry_date,je.description,a.code,a.name,a.type,ji.type AS side,ji.amount
    FROM journal_entries je JOIN journal_entry_items ji ON ji.entry_id=je.id JOIN accounts a ON a.id=ji.account_id
    WHERE COALESCE(je.source_module,'') IN ('opening_balance','bank_opening','bank_opening_balance') AND ji.account_id<>?
    ORDER BY je.entry_date,je.id,ji.id");
$existing->execute([$equityId]);
$existingLines = $existing->fetchAll(PDO::FETCH_ASSOC);
$accountOptions = [];
foreach ($accounts as $account) {
    if ((int)$account['id'] === $equityId) continue;
    $accountOptions[] = [
        'id' => (int)$account['id'],
        'label' => $account['code'] . ' · ' . $account['name'],
        'type' => $account['type'],
        'side' => $account['type'] === 'asset' ? 'debit' : 'credit',
    ];
}
$bankSetupRows = [];
$bankLinkColumn = bankChartLinkColumn($db);
if ($bankLinkColumn !== null) {
    $bankSetupRows = $db->query("SELECT b.id,b.bank_name,b.currency,b.`$bankLinkColumn` AS chart_account_id,a.code,a.name,a.type,a.is_active AS chart_account_active,
        (SELECT COUNT(*) FROM bank_accounts bx WHERE bx.is_active=1 AND bx.`$bankLinkColumn`=b.`$bankLinkColumn`) AS linked_bank_count
        FROM bank_accounts b LEFT JOIN accounts a ON a.id=b.`$bankLinkColumn`
        WHERE b.is_active=1 ORDER BY b.bank_name,b.id")->fetchAll(PDO::FETCH_ASSOC);
}
$page_title = 'الأرصدة الافتتاحية';
include '../../includes/header.php';
?>
<main class="mx-auto max-w-5xl p-6" dir="rtl">
    <section class="rounded-xl bg-white p-6 shadow">
        <h1 class="text-2xl font-bold">إدخال الأرصدة الافتتاحية</h1>
        <p class="mt-2 leading-7 text-gray-600">أدخل الرصيد الحقيقي لكل حساب من سجلات الشركة. الأصول تُسجل مدينة، والالتزامات وحقوق الملكية دائنة. يحسب النظام الفرق تلقائياً على حساب حقوق الملكية المحدد.</p>
        <?php if ($bankLinkColumn !== null && $bankSetupRows): ?>
            <?php $bankLinksNeedSetup = false; foreach ($bankSetupRows as $bankRow) if (empty($bankRow['chart_account_id']) || (int)$bankRow['linked_bank_count'] > 1 || ($bankRow['type'] ?? 'asset') !== 'asset' || !(int)($bankRow['chart_account_active'] ?? 0)) $bankLinksNeedSetup = true; ?>
            <?php if ($bankLinksNeedSetup): ?>
            <div class="mt-5 rounded border border-amber-300 bg-amber-50 p-4 text-amber-950">
                <p class="font-bold">جهّز ربط الحسابات البنكية قبل إدخال أرصدتها.</p>
                <p class="mt-1 text-sm">كل بنك يحتاج حساب أصل مستقل في الدليل حتى يُسجل رصيده الافتتاحي في حسابه الصحيح. يمكنك تجهيز دليل الحسابات ثم ربط كل بنك هنا:</p>
                <p class="mt-2"><a class="font-bold underline" href="<?php echo htmlspecialchars(yaman_app_path('/modules/financial/accounts.php'), ENT_QUOTES, 'UTF-8'); ?>">فتح دليل الحسابات</a></p>
                <ul class="mt-2 space-y-1 text-sm">
                    <?php foreach ($bankSetupRows as $bankRow): ?>
                    <li><?php echo htmlspecialchars($bankRow['bank_name'] . ' (' . ($bankRow['currency'] ?: 'YER') . ')', ENT_QUOTES, 'UTF-8'); ?> — <?php echo !empty($bankRow['chart_account_id']) ? htmlspecialchars(($bankRow['code'] ?? '') . ' · ' . ($bankRow['name'] ?? ''), ENT_QUOTES, 'UTF-8') : 'غير مربوط'; ?><?php if ((int)$bankRow['linked_bank_count'] > 1): ?> — هذا الحساب مرتبط بأكثر من بنك<?php endif; ?> · <a class="underline" href="<?php echo htmlspecialchars(yaman_app_path('/modules/bank_accounts/edit.php?id=' . (int)$bankRow['id']), ENT_QUOTES, 'UTF-8'); ?>">تعديل الربط</a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($success): ?><div class="mt-4 rounded bg-green-100 p-3 text-green-800"><?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="mt-4 rounded bg-red-100 p-3 text-red-800"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <?php if ($completeSuccess || $status['ready']): ?>
            <p class="mt-5 rounded bg-green-50 p-4 text-green-800">تم اعتماد الإعداد. لا تُضف أرصدة افتتاحية أخرى بعد بدء تسجيل العمليات.</p>
        <?php else: ?>
            <?php if ($existingLines): ?>
                <div class="mt-6 overflow-x-auto">
                    <h2 class="mb-2 font-bold">الأرصدة المسجلة سابقاً — لا تكرر هذه الأسطر</h2>
                    <table class="min-w-full border text-sm">
                        <thead class="bg-gray-100"><tr><th class="p-2 text-right">التاريخ</th><th class="p-2 text-right">الحساب</th><th class="p-2 text-right">الجانب</th><th class="p-2 text-right">المبلغ</th></tr></thead>
                        <tbody>
                        <?php foreach ($existingLines as $line): ?>
                            <tr class="border-t"><td class="p-2"><?php echo htmlspecialchars($line['entry_date'], ENT_QUOTES, 'UTF-8'); ?></td><td class="p-2"><?php echo htmlspecialchars($line['code'] . ' · ' . $line['name'], ENT_QUOTES, 'UTF-8'); ?></td><td class="p-2"><?php echo $line['side'] === 'debit' ? 'مدين' : 'دائن'; ?></td><td class="p-2"><?php echo number_format((float)$line['amount'], 2); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (!$equityAccount): ?>
                <div class="mt-5 rounded bg-amber-50 p-4 text-amber-900">حدد حساب حقوق الملكية المستخدم لموازنة الأرصدة أولاً من <a class="underline" href="<?php echo htmlspecialchars(yaman_app_path('/modules/accounting/settings.php'), ENT_QUOTES, 'UTF-8'); ?>">إعدادات الربط المحاسبي</a>.</div>
            <?php else: ?>
                <form method="post" action="<?php echo htmlspecialchars(yaman_app_path('/modules/accounting/opening_balance.php'), ENT_QUOTES, 'UTF-8'); ?>" id="openingBalanceForm" class="mt-6 space-y-4">
                    <?php echo yaman_csrf_field(); ?>
                    <input type="hidden" name="action" value="save_opening">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <label class="block">تاريخ الأرصدة<input type="date" name="entry_date" required value="<?php echo htmlspecialchars($entryDate, ENT_QUOTES, 'UTF-8'); ?>" class="mt-1 w-full rounded border p-2"></label>
                        <label class="block">وصف القيد<input name="description" maxlength="255" required value="<?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?>" class="mt-1 w-full rounded border p-2"></label>
                    </div>
                    <div class="overflow-x-auto rounded border">
                        <table class="min-w-full">
                            <thead class="bg-gray-100"><tr><th class="p-2 text-right">الحساب</th><th class="p-2 text-right">المبلغ من السجلات</th><th class="p-2 text-right">الجانب</th><th class="p-2"></th></tr></thead>
                            <tbody id="openingLinesBody"></tbody>
                        </table>
                    </div>
                    <button type="button" id="addOpeningLine" class="rounded border border-indigo-600 px-4 py-2 font-semibold text-indigo-700">إضافة حساب</button>

                    <div class="rounded-lg bg-gray-50 p-4">
                        <h2 class="font-bold">معاينة القيد قبل الحفظ</h2>
                        <div class="mt-2 overflow-x-auto">
                            <table class="min-w-full border text-sm"><thead class="bg-white"><tr><th class="p-2 text-right">الحساب</th><th class="p-2 text-right">مدين</th><th class="p-2 text-right">دائن</th></tr></thead><tbody id="openingPreviewBody"></tbody>
                                <tfoot class="bg-white font-bold"><tr><td class="p-2">الإجمالي</td><td class="p-2" id="openingDebitTotal">0.00</td><td class="p-2" id="openingCreditTotal">0.00</td></tr></tfoot>
                            </table>
                        </div>
                        <p id="openingBalanceDifference" class="mt-2 text-sm text-gray-600"></p>
                    </div>
                    <button type="submit" class="rounded bg-indigo-700 px-5 py-2 font-bold text-white">حفظ هذا القيد الافتتاحي</button>
                </form>

                <form method="post" action="<?php echo htmlspecialchars(yaman_app_path('/modules/accounting/opening_balance.php'), ENT_QUOTES, 'UTF-8'); ?>" class="mt-6 border-t pt-5">
                    <?php echo yaman_csrf_field(); ?>
                    <input type="hidden" name="action" value="mark_complete">
                    <p class="mb-3 text-sm text-gray-600">راجع الأرصدة المسجلة وقارنها بسجلات الشركة. لن تتاح العمليات حتى تعتمد الإعداد بعد إدخال كل الأرصدة المطلوبة.</p>
                    <button type="submit" class="rounded bg-emerald-700 px-5 py-2 font-bold text-white">اعتماد الإعداد وإكماله</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <p class="mt-5"><a class="text-indigo-700 underline" href="<?php echo htmlspecialchars(yaman_app_path('/modules/accounting/settings.php'), ENT_QUOTES, 'UTF-8'); ?>">مراجعة إعدادات الربط المحاسبي</a></p>
    </section>
</main>
<script>
(function () {
    const options = <?php echo json_encode($accountOptions, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const equityName = <?php echo json_encode($equityAccount['name'] ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const body = document.getElementById('openingLinesBody');
    if (!body) return;
    const previewBody = document.getElementById('openingPreviewBody');
    let nextRowIndex = 0;

    function addLine() {
        const row = document.createElement('tr');
        const rowIndex = nextRowIndex++;
        row.className = 'border-t';
        const accountCell = document.createElement('td');
        accountCell.className = 'p-2';
        const select = document.createElement('select');
        select.className = 'opening-account w-full rounded border p-2';
        select.name = 'opening_lines[' + rowIndex + '][account_id]';
        const empty = document.createElement('option');
        empty.value = '';
        empty.textContent = 'اختر الحساب';
        select.appendChild(empty);
        options.forEach(function (account) {
            const option = document.createElement('option');
            option.value = String(account.id);
            option.textContent = account.label;
            option.dataset.side = account.side;
            select.appendChild(option);
        });
        accountCell.appendChild(select);

        const amountCell = document.createElement('td');
        amountCell.className = 'p-2';
        const amount = document.createElement('input');
        amount.type = 'number';
        amount.name = 'opening_lines[' + rowIndex + '][amount]';
        amount.min = '0';
        amount.step = '0.01';
        amount.placeholder = 'اتركه فارغاً إذا كان الرصيد صفراً';
        amount.className = 'opening-amount w-full rounded border p-2';
        amountCell.appendChild(amount);

        const sideCell = document.createElement('td');
        sideCell.className = 'opening-side p-2 text-gray-600';
        const removeCell = document.createElement('td');
        removeCell.className = 'p-2 text-center';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = 'حذف';
        remove.className = 'text-red-700 underline';
        remove.addEventListener('click', function () { row.remove(); refresh(); });
        removeCell.appendChild(remove);
        row.append(accountCell, amountCell, sideCell, removeCell);
        body.appendChild(row);
        select.addEventListener('change', function () { refresh(); });
        amount.addEventListener('input', refresh);
        refresh();
    }

    function refresh() {
        let debit = 0;
        let credit = 0;
        const lines = [];
        body.querySelectorAll('tr').forEach(function (row) {
            const select = row.querySelector('.opening-account');
            const amountInput = row.querySelector('.opening-amount');
            const option = select.options[select.selectedIndex];
            const amount = Math.round((Number(amountInput.value) || 0) * 100) / 100;
            const side = option && option.value ? option.dataset.side : '';
            row.querySelector('.opening-side').textContent = side === 'debit' ? 'مدين' : (side === 'credit' ? 'دائن' : '—');
            if (!option || !option.value || amount <= 0) return;
            if (side === 'debit') debit += amount; else credit += amount;
            lines.push({ label: option.textContent, side: side, amount: amount });
        });
        const difference = Math.round((debit - credit) * 100) / 100;
        if (difference > 0) { lines.push({ label: equityName + ' (فرق الموازنة)', side: 'credit', amount: difference }); credit += difference; }
        else if (difference < 0) { lines.push({ label: equityName + ' (فرق الموازنة)', side: 'debit', amount: Math.abs(difference) }); debit += Math.abs(difference); }
        previewBody.replaceChildren();
        lines.forEach(function (line) {
            const tr = document.createElement('tr');
            tr.className = 'border-t';
            const label = document.createElement('td'); label.className = 'p-2'; label.textContent = line.label;
            const dr = document.createElement('td'); dr.className = 'p-2'; dr.textContent = line.side === 'debit' ? line.amount.toFixed(2) : '—';
            const cr = document.createElement('td'); cr.className = 'p-2'; cr.textContent = line.side === 'credit' ? line.amount.toFixed(2) : '—';
            tr.append(label, dr, cr); previewBody.appendChild(tr);
        });
        document.getElementById('openingDebitTotal').textContent = debit.toFixed(2);
        document.getElementById('openingCreditTotal').textContent = credit.toFixed(2);
        document.getElementById('openingBalanceDifference').textContent = lines.length
            ? 'سيُوازن الفرق تلقائياً على حساب ' + equityName + '.'
            : 'أضف حساباً ومبلغاً لمعاينة القيد.';
    }

    document.getElementById('addOpeningLine').addEventListener('click', addLine);
    document.getElementById('openingBalanceForm').addEventListener('submit', function (event) {
        const hasBalance = Array.from(body.querySelectorAll('tr')).some(function (row) {
            return row.querySelector('.opening-account').value && Number(row.querySelector('.opening-amount').value) > 0;
        });
        if (!hasBalance) {
            event.preventDefault();
            window.alert('أدخل حساباً واحداً على الأقل ومبلغه من سجلات الشركة.');
        }
    });
    for (let index = 0; index < 3; index++) addLine();
})();
</script>
<?php include '../../includes/footer.php'; ?>
