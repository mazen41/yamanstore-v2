<?php
/**
 * Financial Year Closing
 * Shows the yearly summary and records the year as closed (with a snapshot of the totals).
 */
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/formatting.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/financial_calc.php';
require_once '../../includes/year_close_lib.php';

$user_id = $_SESSION['user_id'];

if (!hasPermission($user_id, 'financial', 'view')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية للوصول إلى هذه الصفحة';
    header('Location: ../../index.php');
    exit();
}

$page_title = 'تفاصيل السنة المالية';
$current_year = (int)date('Y');
$selected_year = (int)($_GET['year'] ?? $current_year);
if ($selected_year < 2000 || $selected_year > $current_year) {
    $selected_year = $current_year;
}
$message = null;
$yc_test_flag = yc_test_flag();
$currency_symbol = 'ر.ي';

// Exchange rates - keep in sync with modules/financial/index.php
$usd_to_yer_rate = 535;
$sar_to_yer_rate = 142;
$base_currency   = 'YER';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'close_year') {
    yaman_csrf_require_post();
    if (!hasPermission($user_id, 'financial', 'edit')) {
        http_response_code(403);
        exit('ليس لديك صلاحية إقفال السنة المالية.');
    }
    $post_year = (int)($_POST['year'] ?? 0);
    try {
        if ($post_year < 2000 || $post_year > $current_year || ($post_year === $current_year && !yc_test_flag())) {
            throw new RuntimeException('يمكن إقفال السنوات السابقة المكتملة فقط.');
        }
        $db->beginTransaction();
        $locked = $db->prepare('SELECT id FROM accounting_period_closures WHERE fiscal_year = ? FOR UPDATE');
        $locked->execute([$post_year]);
        if ($locked->fetchColumn()) {
            throw new RuntimeException('هذه السنة مقفلة بالفعل.');
        }
        $retainedId = (int)(get_accounting_setting($db, 'default_retained_earnings_id') ?: 0);
        if ($retainedId <= 0) {
            throw new RuntimeException('حدد حساب الأرباح المرحلة من إعدادات الربط المحاسبي أولاً.');
        }
        $accountCheck = $db->prepare("SELECT id FROM accounts WHERE id = ? AND is_active = 1 AND type = 'equity'");
        $accountCheck->execute([$retainedId]);
        if (!$accountCheck->fetchColumn()) {
            throw new RuntimeException('حساب الأرباح المرحلة المحدد غير صالح أو ليس حساب حقوق ملكية.');
        }
        $from = sprintf('%04d-01-01', $post_year);
        $to = sprintf('%04d-01-01', $post_year + 1);
        $unbalanced = $db->prepare("SELECT je.id FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id WHERE je.entry_date >= ? AND je.entry_date < ? GROUP BY je.id HAVING ABS(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0)-COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0))>0.01 LIMIT 1");
        $unbalanced->execute([$from, $to]);
        if ($unbalanced->fetchColumn()) throw new RuntimeException('لا يمكن إقفال السنة لوجود قيد غير متوازن. راجع ميزان المراجعة وأصلح الفروقات أولاً.');
        $preview = yc_preview($db, $post_year);
        $items = $preview['items'];
        if (!$items) throw new RuntimeException('لا توجد أرصدة إيرادات أو مصروفات لإقفالها في هذه السنة.');
        $entryId = create_journal_entry($db, $post_year . '-12-31', 'إقفال السنة المالية ' . $post_year, $items, 'year_close', $post_year, (int)$user_id);
        $lockInsert = $db->prepare('INSERT INTO accounting_period_closures (fiscal_year, close_date, closed_by, journal_entry_id) VALUES (?, ?, ?, ?)');
        $lockInsert->execute([$post_year, $post_year . '-12-31', $user_id, $entryId]);
        $summary = fy_summary($db, $post_year, $usd_to_yer_rate, $sar_to_yer_rate, $base_currency);
        $fy = $db->prepare("INSERT INTO fiscal_years (year,is_closed,closed_by,closed_at,total_orders,total_revenue,total_collected,total_expenses,net_profit,carry_customers,carry_amount)
            VALUES (?,1,?,NOW(),?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_closed=1,closed_by=VALUES(closed_by),closed_at=NOW(),total_orders=VALUES(total_orders),total_revenue=VALUES(total_revenue),total_collected=VALUES(total_collected),total_expenses=VALUES(total_expenses),net_profit=VALUES(net_profit),carry_customers=VALUES(carry_customers),carry_amount=VALUES(carry_amount)");
        $fy->execute([$post_year,$user_id,$summary['total_orders'],$summary['total_revenue'],$summary['collected'],$summary['expenses'],$summary['net_profit'],$summary['carry_customers'],$summary['carry_amount']]);
        $db->commit();
        header('Location: year_close.php?year=' . $post_year . '&closed=1');
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('year_close close action: ' . $e->getMessage());
        $message = ['type' => 'error', 'text' => $e instanceof RuntimeException ? $e->getMessage() : 'تعذر إقفال السنة. راجع سجل الأخطاء.'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reopen_year') {
    yaman_csrf_require_post();
    if (!yc_test_flag()) { http_response_code(403); exit('إعادة الفتح متاحة في وضع الاختبار (staging) فقط.'); }
    if (!hasPermission($user_id, 'financial', 'edit')) { http_response_code(403); exit('ليس لديك صلاحية.'); }
    try {
        $db->beginTransaction();
        $last = $db->query('SELECT id, fiscal_year, journal_entry_id FROM accounting_period_closures ORDER BY fiscal_year DESC, id DESC LIMIT 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$last) throw new RuntimeException('لا توجد سنة مقفلة لإعادة فتحها.');
        $closeDateStmt = $db->prepare('SELECT entry_date FROM journal_entries WHERE id = ?');
        $closeDateStmt->execute([(int)$last['journal_entry_id']]);
        $reversalDate = $closeDateStmt->fetchColumn() ?: ((int)$last['fiscal_year'] . '-12-31');
        $reversalId = reverse_latest_journal_entry_by_source($db, 'year_close', (int)$last['fiscal_year'], $reversalDate,
            'عكس قيد إقفال السنة المالية ' . $last['fiscal_year'] . ' (إعادة فتح للاختبار)', (int)$user_id);
        $db->prepare('DELETE FROM accounting_period_closures WHERE id = ?')->execute([(int)$last['id']]);
        $db->prepare('UPDATE fiscal_years SET is_closed = 0, closed_by = NULL, closed_at = NULL WHERE year = ?')->execute([(int)$last['fiscal_year']]);
        $db->commit();
        header('Location: year_close.php?year=' . (int)$last['fiscal_year'] . '&reopened=' . (int)$reversalId);
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('year_close reopen: ' . $e->getMessage());
        $message = ['type' => 'error', 'text' => $e instanceof RuntimeException ? $e->getMessage() : 'تعذر إعادة فتح السنة.'];
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'purge_year_close') {
    yaman_csrf_require_post();
    if (!yc_test_flag()) { http_response_code(403); exit('الحذف متاح في وضع الاختبار (staging) فقط.'); }
    if (!hasPermission($user_id, 'financial', 'edit')) { http_response_code(403); exit('ليس لديك صلاحية.'); }
    try {
        $db->beginTransaction();
        $purged = yc_purge_latest_close_pair($db);
        $db->commit();
        header('Location: year_close.php?year=' . $purged['fiscal_year'] . '&purged=' . implode(',', $purged['deleted_entry_ids']));
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('year_close purge: ' . $e->getMessage());
        $message = ['type' => 'error', 'text' => $e instanceof RuntimeException ? $e->getMessage() : 'تعذر حذف قيد الإقفال.'];
    }
}
if (isset($_GET['purged'])) $message = ['type' => 'success', 'text' => 'تم حذف قيد الإقفال وعكسه نهائياً (القيود #' . htmlspecialchars((string)$_GET['purged']) . ') ورفع قفل التاريخ.'];
if (isset($_GET['reopened'])) $message = ['type' => 'success', 'text' => 'تمت إعادة فتح السنة وعكس قيد الإقفال (قيد العكس #' . (int)$_GET['reopened'] . ') ورفع قفل التاريخ.'];
if (isset($_GET['closed'])) $message = ['type' => 'success', 'text' => 'تم إقفال السنة المالية وإنشاء قيد الإقفال.'];

// Check if user is admin (for permissions/info display)
$is_admin = false;
try {
    $admin_stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
    $admin_stmt->execute([$user_id]);
    $is_admin = ((int)$admin_stmt->fetchColumn() === 1);
} catch (PDOException $e) {
    error_log('year_close admin check: ' . $e->getMessage());
}

/**
 * Build the summary for one fiscal year.
 * - Orders/revenue/remaining: customer_orders created in the year (cancelled excluded)
 * - Collected: customer_payments received in the year (same basis as the financial page)
 * - Expenses: approved expenses in the year, converted to the base currency
 */
function fy_summary(PDO $db, int $year, float $usd_rate, float $sar_rate, string $base_currency): array
{
    $from = $year . '-01-01';
    $to   = ($year + 1) . '-01-01'; // exclusive upper bound

    $o = $db->prepare("
        SELECT COUNT(*) AS total_orders,
               COALESCE(SUM(final_amount), 0) AS total_revenue,
               COALESCE(SUM(final_amount - paid_amount), 0) AS total_remaining
        FROM customer_orders
        WHERE created_at >= ? AND created_at < ? AND status <> 'cancelled'
    ");
    $o->execute([$from, $to]);
    $orders = $o->fetch(PDO::FETCH_ASSOC);

    $p = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE payment_date >= ? AND payment_date < ?");
    $p->execute([$from, $to]);
    $collected = (float)$p->fetchColumn();

    $period_to = date('Y-m-d', strtotime($to . ' -1 day'));
    $ledger_revenue = calcOrdersRevenue($db, $from, $period_to);
    $ledger_expenses = calcApprovedExpenses($db, $from, $period_to);

    $b = $db->prepare("
        SELECT c.id, c.name, c.phone, SUM(co.final_amount - co.paid_amount) AS remaining
        FROM customers c
        JOIN customer_orders co ON co.customer_id = c.id
        WHERE co.created_at >= ? AND co.created_at < ? AND co.status <> 'cancelled'
        GROUP BY c.id, c.name, c.phone
        HAVING remaining > 0
        ORDER BY remaining DESC
    ");
    $b->execute([$from, $to]);
    $balances = $b->fetchAll(PDO::FETCH_ASSOC);

    return [
        'total_orders'    => (int)$orders['total_orders'],
        'total_revenue'   => $ledger_revenue,
        'total_remaining' => (float)$orders['total_remaining'],
        'collected'       => $collected,
        'expenses'        => $ledger_expenses,
        'net_profit'      => $ledger_revenue - $ledger_expenses,
        'balances'        => $balances,
        'carry_customers' => count($balances),
        'carry_amount'    => (float)array_sum(array_column($balances, 'remaining')),
    ];
}

// --- Data for the selected year ---
$closed_info = false;
$year_data = [
    'total_orders' => 0, 'total_revenue' => 0, 'total_remaining' => 0, 'collected' => 0,
    'expenses' => 0, 'net_profit' => 0, 'balances' => [], 'carry_customers' => 0, 'carry_amount' => 0,
];
try {
    $ci = $db->prepare("SELECT closed_at FROM fiscal_years WHERE year = ? AND is_closed = 1");
    $ci->execute([$selected_year]);
    $closed_info = $ci->fetch(PDO::FETCH_ASSOC);

    $year_data = fy_summary($db, $selected_year, $usd_to_yer_rate, $sar_to_yer_rate, $base_currency);
} catch (PDOException $e) {
    error_log('year_close summary: ' . $e->getMessage());
    $message = ['type' => 'error', 'text' => 'حدث خطأ أثناء تحميل بيانات السنة.'];
}
$already_closed = (bool)$closed_info;
$customers_with_balance = array_slice($year_data['balances'], 0, 20);

$close_preview = null;
if (!$already_closed) { try { $close_preview = yc_preview($db, $selected_year); } catch (Throwable $e) { error_log('year_close preview: '.$e->getMessage()); } }
$yc_pair = null;
if ($yc_test_flag) { try { $yc_pair = yc_latest_close_pair($db); } catch (Throwable $e) { error_log('year_close pair: '.$e->getMessage()); } }
include '../../includes/header.php';
?>

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
    <div class="bg-gradient-to-br from-purple-600 to-purple-700 text-white rounded-xl shadow-lg p-6 mb-6">
        <h1 class="text-2xl sm:text-3xl font-bold flex items-center gap-3 mb-2">
            <i class="fas fa-calendar-check"></i>
            <?php echo $page_title; ?>
        </h1>
    <p class="text-purple-100 text-sm sm:text-base opacity-90">مراجعة الملخص وإقفال سنة مالية مكتملة.</p>
    </div>

    <?php if ($message): ?>
        <div class="rounded-lg p-4 mb-6 font-bold <?php echo $message['type'] === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'; ?>">
            <?php echo htmlspecialchars($message['text']); ?>
        </div>
    <?php endif; ?>

    <?php if ($yc_test_flag): ?>
    <div class="rounded-lg p-4 mb-6 font-bold bg-amber-100 text-amber-900 border border-amber-300">
        وضع الاختبار مفعّل (staging): إقفال السنة الحالية مسموح به فقط لأن علم الاختبار مفعّل على هذا المضيف. على الإنتاج هذا غير ممكن.
    </div>
    <?php endif; ?>

    <!-- Year Selector & Status -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 mb-6 flex flex-wrap items-center justify-between gap-4">
        <form method="GET" class="flex items-center gap-3">
            <label class="text-sm font-medium text-gray-700">اختر السنة:</label>
            <select name="year" onchange="this.form.submit()" class="rounded-lg border-gray-300 focus:ring-purple-500 focus:border-purple-500 text-sm">
                <?php for ($y = $current_year; $y >= $current_year - 5; $y--): ?>
                    <option value="<?php echo $y; ?>" <?php echo $y === $selected_year ? 'selected' : ''; ?>><?php echo $y; ?></option>
                <?php endfor; ?>
            </select>
        </form>

        <div>
            <?php if ($already_closed): ?>
                <span class="inline-flex items-center gap-2 bg-yellow-100 text-yellow-800 text-xs sm:text-sm font-bold px-3 py-1.5 rounded-full border border-yellow-300">
                    <i class="fas fa-lock"></i>
                    السنة المالية <?php echo $selected_year; ?> مغلقة
                    <?php if (!empty($closed_info['closed_at'])): ?>
                        <span class="font-normal text-xs">(بتاريخ <?php echo htmlspecialchars($closed_info['closed_at']); ?>)</span>
                    <?php endif; ?>
                </span>
            <?php else: ?>
                <span class="inline-flex items-center gap-2 bg-blue-100 text-blue-800 text-xs sm:text-sm font-bold px-3 py-1.5 rounded-full border border-blue-300">
                    <i class="fas fa-calendar-alt"></i>
                    السنة المالية <?php echo $selected_year; ?> مفتوحة (نشطة)
                </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 border-r-blue-500 p-4">
            <div class="text-2xl font-bold text-blue-700"><?php echo number_format($year_data['total_orders']); ?></div>
            <div class="text-gray-500 text-sm">إجمالي الطلبات</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 border-r-green-500 p-4">
            <div class="text-2xl font-bold text-green-700" style="direction:ltr;text-align:right;"><?php echo yaman_format_amount($year_data['total_revenue'], 2); ?> <span class="text-sm text-gray-500"><?php echo $currency_symbol; ?></span></div>
            <div class="text-gray-500 text-sm">إجمالي المبيعات</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 border-r-teal-500 p-4">
            <div class="text-2xl font-bold text-teal-700" style="direction:ltr;text-align:right;"><?php echo yaman_format_amount($year_data['collected'], 2); ?> <span class="text-sm text-gray-500"><?php echo $currency_symbol; ?></span></div>
            <div class="text-gray-500 text-sm">المحصّل خلال السنة</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 border-r-yellow-500 p-4">
            <div class="text-2xl font-bold text-yellow-700" style="direction:ltr;text-align:right;"><?php echo yaman_format_amount($year_data['total_remaining'], 2); ?> <span class="text-sm text-gray-500"><?php echo $currency_symbol; ?></span></div>
            <div class="text-gray-500 text-sm">إجمالي المتبقي على الطلبات</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 border-r-purple-500 p-4">
            <div class="text-2xl font-bold text-purple-700" style="direction:ltr;text-align:right;"><?php echo yaman_format_amount($year_data['expenses'], 2); ?> <span class="text-sm text-gray-500"><?php echo $currency_symbol; ?></span></div>
            <div class="text-gray-500 text-sm">المصروفات المعتمدة</div>
        </div>
        <?php $profit_ok = $year_data['net_profit'] >= 0; ?>
        <div class="bg-white rounded-xl shadow-sm border border-gray-100 border-r-4 <?php echo $profit_ok ? 'border-r-green-500' : 'border-r-red-500'; ?> p-4">
            <div class="text-2xl font-bold <?php echo $profit_ok ? 'text-green-700' : 'text-red-700'; ?>" style="direction:ltr;text-align:right;"><?php echo yaman_format_amount($year_data['net_profit'], 2); ?> <span class="text-sm text-gray-500"><?php echo $currency_symbol; ?></span></div>
            <div class="text-gray-500 text-sm">صافي الربح / الخسارة (الإيرادات المسجلة في الدفتر − المصروفات)</div>
        </div>
    </div>

    <!-- Customers with remaining balances -->
    <?php if (!empty($customers_with_balance)): ?>
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden mb-6">
        <div class="bg-gray-50 px-5 py-3 border-b border-gray-200 font-bold text-gray-800">
            <i class="fas fa-exclamation-circle text-yellow-500"></i>
            عملاء لديهم أرصدة متبقية (<?php echo $year_data['carry_customers']; ?>)
            <span class="text-sm font-normal text-gray-500">— إجمالي: <?php echo yaman_format_amount($year_data['carry_amount'], 2); ?> <?php echo $currency_symbol; ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500">اسم العميل</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500">الهاتف</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500">المتبقي</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($customers_with_balance as $cb): ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 font-medium text-gray-900"><?php echo htmlspecialchars($cb['name']); ?></td>
                        <td class="px-6 py-3 text-gray-500"><?php echo htmlspecialchars($cb['phone'] ?? '-'); ?></td>
                        <td class="px-6 py-3 font-bold text-red-600"><?php echo yaman_format_amount((float)$cb['remaining'], 2); ?> <span class="text-xs font-normal text-gray-500"><?php echo $currency_symbol; ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($year_data['carry_customers'] > count($customers_with_balance)): ?>
            <div class="px-5 py-3 text-xs text-gray-500 border-t border-gray-100">
                يتم عرض أعلى <?php echo count($customers_with_balance); ?> عميل فقط من أصل <?php echo $year_data['carry_customers']; ?>.
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($close_preview): ?>
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden mb-6">
        <div class="bg-gray-50 px-5 py-3 border-b border-gray-200 font-bold text-gray-800">
            معاينة قيد الإقفال قبل التأكيد — تاريخ القيد: <?php echo $close_preview['entry_date']; ?>
            | صافي الربح المرحّل: <?php echo yaman_format_amount($close_preview['net_profit'], 2); ?> <?php echo $currency_symbol; ?>
            <?php if (!$close_preview['retained']): ?><span class="text-red-600">| تنبيه: حساب الأرباح المرحلة غير محدد في الإعدادات</span><?php endif; ?>
        </div>
        <div class="overflow-x-auto"><table class="min-w-full text-sm">
            <thead class="bg-gray-50"><tr>
                <th class="px-4 py-2 text-right">الكود</th><th class="px-4 py-2 text-right">الحساب</th>
                <th class="px-4 py-2 text-right">مدين</th><th class="px-4 py-2 text-right">دائن</th>
            </tr></thead><tbody>
            <?php foreach ($close_preview['lines'] as $ln): ?>
            <tr class="border-t <?php echo $ln['is_retained'] ? 'bg-purple-50 font-bold' : ''; ?>">
                <td class="px-4 py-2" dir="ltr"><?php echo htmlspecialchars((string)$ln['code']); ?></td>
                <td class="px-4 py-2"><?php echo htmlspecialchars($ln['name']); ?><?php echo $ln['is_retained'] ? ' (الأرباح المرحلة)' : ''; ?></td>
                <td class="px-4 py-2"><?php echo $ln['debit'] ? yaman_format_amount($ln['debit'],2) : '—'; ?></td>
                <td class="px-4 py-2"><?php echo $ln['credit'] ? yaman_format_amount($ln['credit'],2) : '—'; ?></td>
            </tr>
            <?php endforeach; if (!$close_preview['lines']): ?>
            <tr><td colspan="4" class="px-4 py-6 text-center text-gray-500">لا توجد أرصدة إيرادات أو مصروفات لإقفالها.</td></tr>
            <?php endif; ?>
            </tbody><tfoot class="bg-gray-50 font-bold"><tr>
                <td colspan="2" class="px-4 py-2">الإجمالي</td>
                <td class="px-4 py-2"><?php echo yaman_format_amount($close_preview['total_debit'],2); ?></td>
                <td class="px-4 py-2"><?php echo yaman_format_amount($close_preview['total_credit'],2); ?></td>
            </tr></tfoot>
        </table></div>
    </div>
    <?php endif; ?>

    <?php if (!$already_closed && ($selected_year < $current_year || $yc_test_flag) && hasPermission($user_id, 'financial', 'edit')): ?>
    <form method="POST" class="bg-red-50 border border-red-200 rounded-xl p-4 text-center" onsubmit="return confirm('سيتم إنشاء قيد إقفال وقفل جميع القيود حتى نهاية السنة. هل تريد المتابعة؟');">
        <?php echo yaman_csrf_field(); ?>
        <input type="hidden" name="action" value="close_year">
        <input type="hidden" name="year" value="<?php echo $selected_year; ?>">
        <button type="submit" class="bg-red-700 text-white rounded-lg px-5 py-2 font-bold"><i class="fas fa-lock ml-1"></i> إقفال السنة المالية <?php echo $selected_year; ?></button>
        <p class="text-xs text-red-800 mt-2">الإقفال نهائي ويمنع إضافة قيود بتاريخ 31 ديسمبر أو قبله.</p>
    </form>
    <?php else: ?>
    <div class="bg-gray-50 border border-gray-200 rounded-xl p-4 text-center text-sm text-gray-600"><i class="fas fa-info-circle ml-1"></i> لا يمكن إقفال السنة الحالية أو سنة سبق إقفالها.</div>
    <?php endif; ?>

    <?php if ($yc_test_flag && $already_closed && hasPermission($user_id, 'financial', 'edit')): ?>
    <form method="POST" class="bg-amber-50 border border-amber-300 rounded-xl p-4 text-center mt-4" onsubmit="return confirm('سيتم عكس قيد الإقفال ورفع قفل التاريخ عن أحدث سنة مقفلة. متابعة؟');">
        <?php echo yaman_csrf_field(); ?>
        <input type="hidden" name="action" value="reopen_year">
        <button type="submit" class="bg-amber-600 text-white rounded-lg px-5 py-2 font-bold"><i class="fas fa-lock-open ml-1"></i> إعادة فتح أحدث سنة مقفلة (اختبار staging فقط)</button>
        <p class="text-xs text-amber-900 mt-2">يعكس قيد الإقفال، يزيل حالة الإغلاق، ويرفع قفل التاريخ. لا يظهر أبداً على الإنتاج.</p>
    </form>
    <?php endif; ?>
    <?php if ($yc_test_flag && $yc_pair && hasPermission($user_id, 'financial', 'edit')): ?>
    <form method="POST" class="bg-red-50 border border-red-300 rounded-xl p-4 text-center mt-4" onsubmit="return confirm('سيتم حذف قيد الإقفال #<?php echo (int)$yc_pair['close']['id']; ?> وعكسه نهائياً من اليومية. متابعة؟');">
        <?php echo yaman_csrf_field(); ?>
        <input type="hidden" name="action" value="purge_year_close">
        <button type="submit" class="bg-red-700 text-white rounded-lg px-5 py-2 font-bold"><i class="fas fa-trash ml-1"></i> حذف قيد الإقفال #<?php echo (int)$yc_pair['close']['id']; ?><?php foreach ($yc_pair['reversals'] as $rv): ?> وعكسه #<?php echo (int)$rv['id']; ?><?php endforeach; ?> (اختبار staging فقط)</button>
        <p class="text-xs text-red-900 mt-2">يحذف القيدين نهائياً، يزيل حالة الإغلاق وقفل التاريخ، ولا يعيد حساب أي شيء آخر. لا يظهر أبداً على الإنتاج.</p>
    </form>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
