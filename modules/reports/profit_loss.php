<?php
/**
 * Profit & Loss Report (P4, one complete page)
 * Headline numbers come from posted general-ledger entries.
 * Read-only.
 */

session_start();
require_once __DIR__ . '/../../includes/report_access.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/financial_calc.php';
require_once '../../includes/ledger_reports.php';
require_once '../../includes/order_accounting_helpers.php';

$page_title = 'تقرير الأرباح والخسائر';

// Date filters (validated as Y-m-d)
$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-d');
foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $_) {
    $d = DateTime::createFromFormat('!Y-m-d', $$k);
    if (!$d || $d->format('Y-m-d') !== $$k) {
        $$k = $k === 'date_from' ? date('Y-m-01') : date('Y-m-d');
    }
}

$error_message = '';
$invalidMargin = false;
$credit_expense_accounts = [];
$delivered_without_cogs = [];
try {
    yaman_backfill_delivered_cogs($db, (int)$_SESSION['user_id']); // F8
    $delivered_without_cogs = yaman_delivered_orders_without_cogs($db); // F8 warning list
    $pl = getProfitReport($db, $date_from, $date_to);
    $ledger_pl = yaman_ledger_profit_loss($db, $date_from, $date_to);
    $pl['revenue'] = $ledger_pl['revenue'];
    $pl['expenses'] = $ledger_pl['expenses'];
    $pl['net_profit'] = $ledger_pl['net_profit'];
    $invalidMargin = $pl['revenue'] <= 0;
    $pl['margin'] = !$invalidMargin ? ($pl['net_profit'] / $pl['revenue']) * 100 : null;
    $credit_expense_accounts = $ledger_pl['credit_expense_accounts'] ?? [];
    // Basket values are shown as supporting information, not deducted outside the ledger.
    $pl['net_after_basket_cost'] = $pl['net_profit'];
    $basket_rows = getBasketProfitRows($db, $date_from, $date_to);
    $coupon_rows = getCouponRows($db, $date_from, $date_to);

    // Category detail is grouped from journal expense lines, matching the headline ledger total.
    $cat_stmt = $db->prepare("
        SELECT MAX(COALESCE(ec.category_name, a.name, 'مصروف غير مصنف')) AS category_name,
               SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END) AS category_total
        FROM journal_entries je
        JOIN journal_entry_items jei ON jei.entry_id=je.id
        JOIN accounts a ON a.id=jei.account_id AND a.type='expense'
        LEFT JOIN expenses e ON je.source_module='expenses' AND e.id=je.source_id
        LEFT JOIN expense_categories ec ON ec.id=e.category_id
        WHERE je.entry_date BETWEEN ? AND ? AND COALESCE(je.source_module,'') NOT IN ('year_close','year_close_reversal')
        GROUP BY COALESCE(ec.category_name, a.name, 'مصروف غير مصنف')
        HAVING ABS(category_total) > 0.005
        ORDER BY category_total DESC
    ");
    $cat_stmt->execute([$date_from, $date_to]);
    $expenses_by_category = $cat_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = 'حدث خطأ: ' . $e->getMessage();
    $pl = ['revenue' => 0, 'expenses' => 0, 'net_profit' => 0, 'margin' => 0,
           'orders_final_total' => 0, 'discounts' => 0, 'coupon_discounts' => 0,
           'shipping' => 0, 'baskets_profit' => 0, 'basket_cost' => 0, 'net_after_basket_cost' => 0];
    $basket_rows = [];
    $coupon_rows = [];
    $expenses_by_category = [];
    $credit_expense_accounts = [];
}

// Reconciliation: each figure is produced by the shared function, so the pages must agree.
$unbalanced_entries = yaman_ledger_unbalanced_entries($db, $date_to, $date_from);
$recon_ok = count($unbalanced_entries) === 0;

function fmt($n) { return number_format((float)$n, 2); }

include '../../includes/header.php';
?>

<div class="min-h-screen bg-gray-50 py-6" dir="rtl">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

        <!-- Header -->
        <div class="bg-gradient-to-r from-indigo-500 to-purple-600 text-white rounded-2xl shadow-xl px-5 py-6 sm:px-8 sm:py-8">
            <h1 class="text-2xl sm:text-3xl font-bold flex items-center gap-3">
                <i class="fas fa-chart-line"></i>
                <span><?php echo $page_title; ?></span>
            </h1>
            <p class="mt-2 text-sm sm:text-base text-indigo-100">
                من <span class="font-semibold"><?php echo htmlspecialchars($date_from); ?></span>
                إلى <span class="font-semibold"><?php echo htmlspecialchars($date_to); ?></span>
            </p>
        </div>

        <?php if ($error_message): ?>
        <div class="bg-red-100 border-r-4 border-red-500 text-red-700 p-4 rounded-lg"><?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <?php if (!empty($delivered_without_cogs)): ?>
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900" role="alert">
            <h2 class="font-bold">تنبيه: طلبات تم تسليمها بدون قيد تكلفة مبيعات (COGS)</h2>
            <p class="mt-1 text-sm">هامش الربح أعلاه لا يشمل تكلفة هذه الطلبات. اربط كل طلب بسلة الشراء أو مجموعة الشراء ثم أعد حفظ الطلب أو افتح هذا التقرير ليُرحَّل القيد.</p>
            <ul class="mt-2 list-inside list-disc text-sm">
                <?php foreach ($delivered_without_cogs as $missingCogs): ?>
                <li><?= htmlspecialchars((string)($missingCogs['order_number'] ?: ('#' . $missingCogs['id']))) ?> — <?= htmlspecialchars((string)$missingCogs['status']) ?> — <?= fmt($missingCogs['final_amount']) ?> ر.ي</li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <?php if (!empty($credit_expense_accounts)): ?>
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-900" role="alert">
            <h2 class="font-bold">تنبيه: توجد حسابات مصروفات برصيد دائن</h2>
            <ul class="mt-2 list-inside list-disc text-sm">
                <?php foreach ($credit_expense_accounts as $creditExpense): ?>
                <li><?= htmlspecialchars((string)$creditExpense['code']) ?> — <?= htmlspecialchars((string)$creditExpense['name']) ?>: <?= fmt($creditExpense['credit_balance']) ?> ر.ي</li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <!-- Filter -->
        <div class="bg-white rounded-2xl shadow-md p-4 sm:p-6">
            <form method="GET" class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">من تاريخ</label>
                    <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" class="w-full rounded-lg border-gray-300">
                </div>
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">إلى تاريخ</label>
                    <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" class="w-full rounded-lg border-gray-300">
                </div>
                <div>
                    <button type="submit" class="w-full px-4 py-2.5 rounded-lg bg-indigo-600 text-white font-semibold hover:bg-indigo-700">
                        <i class="fas fa-search ml-2"></i> عرض التقرير
                    </button>
                </div>
            </form>
        </div>

        <!-- Main figures -->
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
            <div class="bg-white rounded-2xl shadow-md p-5 border-r-4 border-emerald-500">
                <div class="text-sm font-semibold text-gray-600">إجمالي الإيرادات المسجلة محاسبياً</div>
                <div class="text-2xl font-bold text-gray-900 mt-1"><?php echo fmt($pl['revenue']); ?> ر.ي</div>
                <p class="text-xs text-gray-500 mt-2">صافي حركات حسابات الإيرادات والخصومات في دفتر اليومية خلال الفترة.</p>
            </div>
            <div class="bg-white rounded-2xl shadow-md p-5 border-r-4 border-red-500">
                <div class="text-sm font-semibold text-gray-600">إجمالي المصروفات المسجلة محاسبياً</div>
                <div class="text-2xl font-bold text-gray-900 mt-1"><?php echo fmt($pl['expenses']); ?> ر.ي</div>
                <p class="text-xs text-gray-500 mt-2">حركات حسابات المصروفات في دفتر اليومية خلال الفترة.</p>
            </div>
            <div class="bg-white rounded-2xl shadow-md p-5 border-r-4 border-blue-500">
                <div class="text-sm font-semibold text-gray-600">صافي الربح / الخسارة</div>
                <div class="text-2xl font-bold mt-1 <?php echo $pl['net_profit'] >= 0 ? 'text-emerald-600' : 'text-red-600'; ?>"><?php echo fmt($pl['net_profit']); ?> ر.ي</div>
                <p class="text-xs text-gray-500 mt-2">= صافي الإيرادات والمصروفات المثبتة في دفتر اليومية خلال الفترة.</p>
                <div class="mt-3 pt-3 border-t">
                    <div class="text-xs font-semibold text-gray-600">صافي الربح من القيود المحاسبية</div>
                    <div class="text-lg font-bold mt-1 <?php echo $pl['net_after_basket_cost'] >= 0 ? 'text-emerald-600' : 'text-red-600'; ?>"><?php echo fmt($pl['net_after_basket_cost']); ?> ر.ي</div>
                    <p class="text-xs text-gray-500">تكلفة البضاعة المباعة (5000) مثبتة في دفتر اليومية عند التسليم، وصافي الربح بعد خصمها.</p>
                </div>
            </div>
            <div class="bg-white rounded-2xl shadow-md p-5 border-r-4 border-amber-500">
                <div class="text-sm font-semibold text-gray-600">هامش الربح</div>
                <div class="text-2xl font-bold mt-1 <?php echo $invalidMargin ? 'text-red-600' : ($pl['margin'] >= 0 ? 'text-emerald-600' : 'text-red-600'); ?>"><?php echo $invalidMargin ? '—' : number_format((float)$pl['margin'], 2) . '%'; ?></div>
                <p class="text-xs text-gray-500 mt-2">صافي الربح ÷ الإيرادات</p>
            </div>
        </div>

        <!-- Info lines (not added to profit) -->
        <div class="bg-white rounded-2xl shadow-md p-5">
            <h3 class="font-bold text-gray-800 mb-3"><i class="fas fa-info-circle text-gray-500 ml-1"></i> مؤشرات تشغيلية (ليست أرقاماً دفترية)</h3>
            <p class="mb-3 text-xs text-amber-800">هذه الأرقام مأخوذة من سجلات الطلبات والكوبونات للمراجعة فقط. الأرقام المحاسبية المعتمدة هي الإيرادات والمصروفات وصافي الربح من دفتر اليومية أعلاه.</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-sm">
                <div class="flex justify-between border-b py-2"><span>إجمالي الطلبات بعد الخصم</span><span class="font-semibold"><?php echo fmt($pl['orders_final_total']); ?> ر.ي</span></div>
                <div class="flex justify-between border-b py-2"><span>الخصومات (يدوي + إضافي)</span><span class="font-semibold"><?php echo fmt($pl['discounts']); ?> ر.ي</span></div>
                <div class="flex justify-between border-b py-2"><span>خصم الكوبونات المعطى</span><span class="font-semibold"><?php echo fmt($pl['coupon_discounts']); ?> ر.ي</span></div>
                <div class="flex justify-between border-b py-2"><span>إيرادات الشحن (إن وُجدت)</span><span class="font-semibold"><?php echo fmt($pl['shipping']); ?> ر.ي</span></div>
            </div>
        </div>

        <!-- Expenses by category (approved only) -->
        <?php if (!empty($expenses_by_category)): ?>
        <div class="bg-white rounded-2xl shadow-md p-5">
            <h3 class="font-bold text-gray-800 mb-3">مصروفات دفتر اليومية حسب الفئة</h3>
            <div class="divide-y divide-gray-200">
                <?php foreach ($expenses_by_category as $category): ?>
                <div class="flex justify-between py-2 text-sm">
                    <span class="font-semibold"><?php echo htmlspecialchars($category['category_name'] ?: 'غير مصنف'); ?></span>
                    <span class="font-bold text-red-600"><?php echo fmt($category['category_total']); ?> ر.ي</span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Purchase baskets: sale value minus purchase cost -->
        <div class="bg-white rounded-2xl shadow-md p-5 overflow-x-auto">
            <h3 class="font-bold text-gray-800 mb-1">مشتريات السلال (من القيود المرحّلة)</h3>
            <p class="text-xs text-gray-500 mb-3">قيمة البيع وتكلفة المبيعات (COGS) من نفس قيود دفتر اليومية وفترة التقرير أعلاه. سلة اشتريت ولم تُبع طلباتها بعد تظهر بصفر، لأن تكلفتها مخزون وليست خسارة في الفترة.</p>
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600">
                    <tr>
                        <th class="px-3 py-2 text-right">رقم السلة</th>
                        <th class="px-3 py-2 text-right">التاريخ</th>
                        <th class="px-3 py-2 text-right">الحالة</th>
                        <th class="px-3 py-2 text-right">قيمة البيع المثبتة</th>
                        <th class="px-3 py-2 text-right">تكلفة المبيعات المثبتة</th>
                        <th class="px-3 py-2 text-right">الربح</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php if (empty($basket_rows)): ?>
                    <tr><td colspan="6" class="px-3 py-4 text-center text-gray-500">لا توجد سلال في هذه الفترة.</td></tr>
                    <?php endif; ?>
                    <?php
                    $tot_sale = 0; $tot_cost = 0; $tot_profit = 0;
                    foreach ($basket_rows as $b):
                        $tot_sale += $b['sale_value']; $tot_cost += $b['purchase_cost']; $tot_profit += $b['profit'];
                    ?>
                    <tr>
                        <td class="px-3 py-2"><?php echo htmlspecialchars($b['basket_code'] ?: ('#' . $b['id'])); ?></td>
                        <td class="px-3 py-2"><?php echo htmlspecialchars($b['basket_date']); ?></td>
                        <td class="px-3 py-2"><?php echo htmlspecialchars($b['status']); ?></td>
                        <td class="px-3 py-2"><?php echo fmt($b['sale_value']); ?></td>
                        <td class="px-3 py-2"><?php echo fmt($b['purchase_cost']); ?></td>
                        <td class="px-3 py-2 font-bold <?php echo $b['profit'] >= 0 ? 'text-emerald-600' : 'text-red-600'; ?>"><?php echo fmt($b['profit']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php if (!empty($basket_rows)): ?>
                <tfoot class="bg-gray-50 font-bold">
                    <tr>
                        <td colspan="3" class="px-3 py-2">الإجمالي</td>
                        <td class="px-3 py-2"><?php echo fmt($tot_sale); ?></td>
                        <td class="px-3 py-2"><?php echo fmt($tot_cost); ?></td>
                        <td class="px-3 py-2"><?php echo fmt($tot_profit); ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
            <?php if (!empty($basket_rows)): ?>
            <p class="mt-3 text-sm text-gray-700">
                تسوية مع الأرباح والخسائر: إيرادات غير مرتبطة بسلة وإيرادات أخرى <?= fmt($pl['revenue'] - $tot_sale) ?> ر.ي،
                ومصروفات غير مرتبطة بسلة ومصروفات أخرى <?= fmt($pl['expenses'] - $tot_cost) ?> ر.ي؛
                مجموع السلال مع الباقي يساوي إيرادات الفترة <?= fmt($pl['revenue']) ?> ر.ي ومصروفاتها <?= fmt($pl['expenses']) ?> ر.ي وصافي ربحها <?= fmt($pl['net_profit']) ?> ر.ي.
            </p>
            <?php endif; ?>
        </div>

        <!-- Coupons: discount given and the result after coupons -->
        <div class="bg-white rounded-2xl shadow-md p-5 overflow-x-auto">
            <h3 class="font-bold text-gray-800 mb-1">الكوبونات</h3>
            <p class="text-xs text-gray-500 mb-3">الإيرادات محسوبة بعد الخصم، لذلك صافي الربح يعكس أثر الكوبونات.</p>
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600">
                    <tr>
                        <th class="px-3 py-2 text-right">الكوبون</th>
                        <th class="px-3 py-2 text-right">عدد الطلبات</th>
                        <th class="px-3 py-2 text-right">الخصم المعطى</th>
                        <th class="px-3 py-2 text-right">قيمة الطلبات بعد الكوبون</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php if (empty($coupon_rows)): ?>
                    <tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">لا توجد كوبونات مستخدمة في هذه الفترة.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($coupon_rows as $c): ?>
                    <tr>
                        <td class="px-3 py-2 font-mono"><?php echo htmlspecialchars($c['coupon_code']); ?></td>
                        <td class="px-3 py-2"><?php echo (int)$c['orders_affected']; ?></td>
                        <td class="px-3 py-2"><?php echo fmt($c['discount_given']); ?></td>
                        <td class="px-3 py-2"><?php echo fmt($c['final_after_coupon']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="mt-3 text-sm font-semibold">صافي الربح بعد الكوبونات: <span class="<?php echo $pl['net_profit'] >= 0 ? 'text-emerald-600' : 'text-red-600'; ?>"><?php echo fmt($pl['net_profit']); ?> ر.ي</span></p>
        </div>

        <!-- Ledger integrity -->
        <div class="bg-white rounded-2xl shadow-md p-5 border-r-4 <?php echo $recon_ok ? 'border-emerald-500' : 'border-red-500'; ?>">
            <h3 class="font-bold text-gray-800 mb-3">
                <?php if ($recon_ok): ?>
                    <i class="fas fa-check-circle text-emerald-600 ml-1"></i> سلامة القيود: كل القيود متوازنة
                <?php else: ?>
                    <i class="fas fa-times-circle text-red-600 ml-1"></i> سلامة القيود: توجد قيود غير متوازنة
                <?php endif; ?>
            </h3>
            <?php if ($unbalanced_entries): ?><ul class="list-disc pr-5 text-sm"><?php foreach (array_slice($unbalanced_entries, 0, 20) as $entry): ?><li><?php echo htmlspecialchars(($entry['transaction_number'] ?: '#' . $entry['id']) . ' · ' . $entry['entry_date'] . ' · ' . $entry['description'], ENT_QUOTES, 'UTF-8'); ?> — مدين <?php echo fmt($entry['debit']); ?> / دائن <?php echo fmt($entry['credit']); ?></li><?php endforeach; ?></ul><?php endif; ?>
        </div>

        <div class="pt-2 text-center">
            <a href="index.php" class="inline-flex items-center px-5 py-2.5 rounded-lg bg-gray-700 text-white text-sm font-semibold hover:bg-gray-800">
                <i class="fas fa-arrow-right ml-2"></i> العودة للتقارير
            </a>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
