<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/ledger_reports.php';

$report_type = $_GET['type'] ?? '';
$format = strtolower(trim((string)($_GET['format'] ?? 'pdf')));

if (empty($report_type)) {
    die('نوع التقرير غير محدد');
}
if (!in_array($format, ['pdf', 'excel'], true)) {
    http_response_code(400);
    exit('صيغة التصدير غير مدعومة.');
}
if ($format === 'excel') $format = 'xlsx';

$report_permissions = [
    'orders' => ['orders', 'view'], 'purchase_groups' => ['purchase_groups', 'view'],
    'detail_payments_reports' => ['payments', 'view'], 'financial_report_purchase_baskets' => ['baskets', 'view'],
    'balance_sheet' => ['financial', 'view'], 'profit_loss' => ['financial', 'view'],
    'expenses_category' => ['expenses', 'view'], 'revenue_income' => ['financial', 'view'],
    'expenses' => ['expenses', 'view'], 'coupons' => ['coupons', 'view'],
    'baskets' => ['baskets', 'view'], 'customer_accounts' => ['customer_accounts', 'view'],
    'purchase_cards' => ['purchase_cards', 'view'], 'bank_accounts' => ['bank_accounts', 'view'],
    'customer_cards' => ['customer_cards', 'view'],
];
if (!isset($report_permissions[$report_type]) || !hasPermission($_SESSION['user_id'], ...$report_permissions[$report_type])) {
    http_response_code(403);
    exit('ليس لديك صلاحية لتصدير هذا التقرير.');
}

// Get report data based on type
$report_data = [];
$report_title = '';

// Default to empty dates to fetch all data if no filter is applied
// This ensures that if the user doesn't select dates, the report covers all time
$start_date = $_GET['date_from'] ?? '';
$end_date = $_GET['date_to'] ?? '';

try {
    switch ($report_type) {
        case 'orders':
            $report_title = 'تقرير طلبات العملاء';

            $status_filter = $_GET['status'] ?? '';
            $creator_filter = $_GET['creator_id'] ?? '';
            $search = $_GET['search'] ?? '';
            $group_filter = $_GET['group_id'] ?? '';
            $remaining_filter = $_GET['remaining'] ?? '';

            $from_joins = "
                FROM customer_orders o
                LEFT JOIN customers c ON o.customer_id = c.id
                LEFT JOIN users u ON o.created_by = u.id
                LEFT JOIN purchase_baskets pb ON o.basket_id = pb.id
                LEFT JOIN purchase_groups pg ON pg.id = COALESCE(o.purchase_group_id, pb.purchase_group_id)
                LEFT JOIN customer_order_statuses cos ON o.status = cos.status_key
            ";

            $query = "SELECT
                        o.order_number AS 'رقم الطلب',
                        DATE(o.order_date) AS 'تاريخ الطلب',
                        c.name AS 'اسم العميل',
                        COALESCE(o.flat_item_count, (SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id), 0) AS 'عدد القطع',
                        cos.status_name_ar AS 'الحالة',
                        o.currency AS 'العملة',
                        o.subtotal_amount AS 'المبلغ الأصلي',
                        o.discount_amount AS 'الخصم',
                        o.final_amount AS 'المبلغ النهائي',
                        o.paid_amount AS 'المدفوع',
                        (o.final_amount - o.paid_amount) AS 'المتبقي',
                        pg.group_name AS 'المجموعة',
                        u.username AS 'الموظف'
                    " . $from_joins . " WHERE 1=1";

            $params = [];

            if ($status_filter) {
                if ($status_filter === 'new') {
                    $query .= " AND o.status IN (?, ?)";
                    $params[] = 'new';
                    $params[] = 'processing';
                } else {
                    $query .= " AND o.status = ?";
                    $params[] = $status_filter;
                }
            }
            if ($creator_filter) {
                $query .= " AND o.created_by = ?";
                $params[] = $creator_filter;
            }
            
            if (!empty($start_date)) {
                $query .= " AND DATE(o.created_at) >= ?";
                $params[] = $start_date;
            }
            if (!empty($end_date)) {
                $query .= " AND DATE(o.created_at) <= ?";
                $params[] = $end_date;
            }
            
            if ($group_filter) {
                if ($group_filter === 'not_in_group') {
                    $query .= " AND COALESCE(o.purchase_group_id, pb.purchase_group_id) IS NULL";
                } else {
                    $query .= " AND COALESCE(o.purchase_group_id, pb.purchase_group_id) = ?";
                    $params[] = $group_filter;
                }
            }
            if ($search) {
                $search_param = "%$search%";
                $query .= " AND (o.order_number LIKE ? OR c.name LIKE ? OR c.mobile_number LIKE ?)";
                $params = array_merge($params, [$search_param, $search_param, $search_param]);
            }
            if ($remaining_filter === 'has_remaining') {
                $query .= " AND (o.final_amount - o.paid_amount) > 0.01";
            } elseif ($remaining_filter === 'fully_paid') {
                $query .= " AND (o.final_amount - o.paid_amount) <= 0.01";
            }

            $query .= " ORDER BY o.created_at DESC";

            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'purchase_groups':
            $report_title = 'تقرير مجموعات الشراء';
            
            $filter_status = $_GET['status'] ?? '';
            $filter_search = $_GET['search'] ?? '';

            $where_clauses = [];
            $params = [];

            if (!empty($filter_status)) {
                $where_clauses[] = "pg.status = ?";
                $params[] = $filter_status;
            }
            if (!empty($filter_search)) {
                $where_clauses[] = "(pg.group_number LIKE ? OR pg.group_name LIKE ?)";
                $search_term = '%' . $filter_search . '%';
                $params[] = $search_term;
                $params[] = $search_term;
            }
            $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

            $query = "
                SELECT 
                    pg.group_number AS 'رقم المجموعة', 
                    pg.group_name AS 'اسم المجموعة', 
                    pgs.status_name_ar AS 'الحالة',
                    (SELECT COUNT(DISTINCT pb.id) FROM purchase_baskets pb WHERE pb.purchase_group_id = pg.id) AS 'عدد السلال',
                    (SELECT COUNT(DISTINCT co.id) FROM customer_orders co WHERE co.purchase_group_id = pg.id) AS 'عدد الطلبات',
                    (SELECT SUM(COALESCE(co.final_amount, 0)) FROM customer_orders co WHERE co.purchase_group_id = pg.id) AS 'القيمة الإجمالية',
                    DATE(pg.created_at) AS 'تاريخ الإنشاء'
                FROM purchase_groups pg
                LEFT JOIN purchase_group_statuses pgs ON pg.status = pgs.status_key
                $where_sql
                ORDER BY pg.created_at DESC
            ";

            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'detail_payments_reports':
            $report_title = 'تقرير الدفعات المفصل';
            $query = "
                SELECT
                    cp.payment_number AS 'رقم الدفعة',
                    c.name AS 'اسم العميل',
                    cp.payment_date AS 'تاريخ الدفعة',
                    cp.amount AS 'المبلغ',
                    CASE
                        WHEN cp.payment_method = 'cash' THEN 'كاش'
                        WHEN cp.payment_method = 'transfer' AND ba.bank_name IS NOT NULL
                            THEN CONCAT('تحويل : ', ba.bank_name)
                        WHEN cp.payment_method = 'cheque' AND ba.bank_name IS NOT NULL
                            THEN CONCAT('شيك : ', ba.bank_name)
                        ELSE COALESCE(cp.payment_method, 'غير محدد')
                    END AS 'طريقة الدفع',
                    cp.reference_number AS 'الرقم المرجعي',
                    u.username AS 'تمت بواسطة',
                    cp.notes AS 'ملاحظات'
                FROM customer_payments cp
                LEFT JOIN customers c ON cp.customer_id = c.id
                LEFT JOIN users u ON cp.created_by = u.id
                LEFT JOIN bank_accounts ba ON cp.bank_account_id = ba.id
                WHERE 1=1
            ";
            
            $params = [];
            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND cp.payment_date BETWEEN ? AND ?";
                $params = [$start_date, $end_date];
            }
            
            $query .= " ORDER BY cp.payment_date DESC, cp.id DESC;";
            
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'financial_report_purchase_baskets':
            $report_title = 'التقرير المالي لسلات الشراء';
            $query = "
                SELECT 
                    pb.basket_code AS 'كود السلة', pb.basket_name AS 'اسم السلة', pb.purchase_date AS 'تاريخ الشراء',
                    CASE pb.status
                        WHEN 'under_review' THEN 'قيد المراجعة' WHEN 'purchased' THEN 'تم الشراء' WHEN 'shipped' THEN 'قيد الشحن'
                        WHEN 'under_sorting' THEN 'قيد الفرز' WHEN 'ready' THEN 'جاهزة' WHEN 'active' THEN 'نشطة'
                        WHEN 'ordered' THEN 'تم الطلب' WHEN 'cancelled' THEN 'ملغاة' ELSE pb.status
                    END AS 'الحالة',
                    pb.subtotal_amount AS 'المجموع الفرعي', pb.shipping_cost AS 'تكلفة الشحن',
                    CONCAT(pb.tax_rate, IF(pb.tax_included, ' (شامل)', '')) AS 'الضريبة (%)', pb.tax_amount AS 'مبلغ الضريبة',
                    pb.discount_amount AS 'إجمالي الخصم', pb.final_amount AS 'الصافي النهائي', pb.final_price_override AS 'المبلغ المدفوع',
                    u.username AS 'أنشئت بواسطة'
                FROM purchase_baskets pb
                LEFT JOIN users u ON pb.created_by = u.id
                WHERE 1=1
            ";
            
            $params = [];
            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND pb.purchase_date BETWEEN ? AND ?";
                $params = [$start_date, $end_date];
            }
            
            $query .= " ORDER BY pb.purchase_date DESC, pb.id DESC";
            
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'balance_sheet':
            $report_title = 'الميزانية العمومية';
            $asOf = $end_date ?: date('Y-m-d');
            $statement = yaman_ledger_balance_sheet($db, $asOf);
            $toReportItems = static function (array $rows): array { return array_map(static fn($row) => ['description'=>trim(($row['code'] ?? '') . ' ' . $row['name']), 'value'=>(float)$row['value']], $rows); };
            $report_data = ['assets_items'=>$toReportItems($statement['assets']), 'liabilities_items'=>$toReportItems($statement['liabilities']),
                'equity_items'=>$toReportItems($statement['equity']), 'difference'=>$statement['difference'],
                'unbalanced_entries'=>$statement['unbalanced_entries'], 'as_of'=>$asOf];
            break;

        case 'profit_loss':
            $report_title = 'تقرير الأرباح والخسائر';
            
            $from = $start_date ?: '2000-01-01'; $to = $end_date ?: date('Y-m-d');
            $pl = yaman_ledger_profit_loss($db, $from, $to);
            $cat = $db->prepare("SELECT a.name AS category_name, SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END) category_total
                FROM accounts a JOIN journal_entry_items jei ON jei.account_id=a.id JOIN journal_entries je ON je.id=jei.entry_id
                WHERE a.type='expense' AND je.entry_date BETWEEN ? AND ? GROUP BY a.id,a.name ORDER BY category_total DESC");
            $cat->execute([$from,$to]);
            $expenses_by_category = $cat->fetchAll(PDO::FETCH_ASSOC);
            
            $report_data = [
                'total_revenue' => $pl['revenue'],
                'total_expenses' => $pl['expenses'],
                'net_profit' => $pl['net_profit'],
                'expenses_by_category' => $expenses_by_category
            ];
            break;

        case 'expenses_category':
            $report_title = 'تقرير المصروفات حسب الفئات';
            $selected_currency = $_GET['currency'] ?? 'YER';
            
            $query = "
                SELECT 
                    COALESCE(ec.category_name, 'غير مصنف') as 'الفئة',
                    COUNT(e.id) as 'عدد المصروفات',
                    SUM(e.amount) as 'المبلغ الإجمالي',
                    AVG(e.amount) as 'متوسط المبلغ'
                FROM expenses e
                LEFT JOIN expense_categories ec ON e.category_id = ec.id
                WHERE e.currency = ?
            ";
            
            $params = [$selected_currency];
            
            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND e.expense_date BETWEEN ? AND ?";
                $params[] = $start_date;
                $params[] = $end_date;
            }
            
            $query .= " GROUP BY e.category_id, ec.category_name ORDER BY SUM(e.amount) DESC";
            
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'revenue_income':
            $report_title = 'تقرير الإيرادات والخدمات';
            $report_data = [];

            $orders_sql = "
                SELECT 
                    'طلبات العملاء' AS 'المصدر',
                    COUNT(id) AS 'عدد المعاملات',
                    COALESCE(SUM(final_amount), 0) AS 'إجمالي المبلغ',
                    COALESCE(SUM(paid_amount), 0) AS 'المدفوع'
                FROM customer_orders
                WHERE 1=1
            ";
            $orders_params = [];
            if (!empty($start_date) && !empty($end_date)) {
                $orders_sql .= " AND order_date BETWEEN ? AND ?";
                $orders_params = [$start_date, $end_date];
            }
            $stmt_orders = $db->prepare($orders_sql);
            $stmt_orders->execute($orders_params);
            $orders_row = $stmt_orders->fetch(PDO::FETCH_ASSOC);

            $cards_sql = "
                SELECT 
                    'بطاقات العملاء' AS 'المصدر',
                    COUNT(id) AS 'عدد المعاملات',
                    COALESCE(SUM(purchase_amount), 0) AS 'إجمالي المبلغ',
                    COALESCE(SUM(purchase_amount), 0) AS 'المدفوع'
                FROM customer_cards
                WHERE 1=1
            ";
            $cards_params = [];
            if (!empty($start_date) && !empty($end_date)) {
                $cards_sql .= " AND issue_date BETWEEN ? AND ?";
                $cards_params = [$start_date, $end_date];
            }
            $stmt_cards = $db->prepare($cards_sql);
            $stmt_cards->execute($cards_params);
            $cards_row = $stmt_cards->fetch(PDO::FETCH_ASSOC);

            foreach ([$orders_row, $cards_row] as $row) {
                if ($row['عدد المعاملات'] > 0) {
                    $total = (float)$row['إجمالي المبلغ'];
                    $paid = (float)$row['المدفوع'];
                    $remaining = $total - $paid;
                    $percentage = ($total > 0) ? ($paid / $total * 100) : 0;

                    $report_data[] = [
                        'المصدر' => $row['المصدر'],
                        'عدد المعاملات' => $row['عدد المعاملات'],
                        'إجمالي المبلغ' => $total,
                        'المدفوع' => $paid,
                        'المتبقي' => $remaining,
                        'نسبة التحصيل' => number_format($percentage, 2) . '%'
                    ];
                }
            }
            break;

        case 'expenses':
            $report_title = 'تقرير المصروفات';
            $category_id = $_GET['category'] ?? '';
            $selected_currency = $_GET['currency'] ?? 'YER';
            
            $where_clauses = [];
            $params = [];
            
            if (!empty($start_date) && !empty($end_date)) {
                $where_clauses[] = "e.expense_date BETWEEN ? AND ?";
                $params[] = $start_date;
                $params[] = $end_date;
            }
            
            if (!empty($category_id)) {
                $where_clauses[] = "e.category_id = ?";
                $params[] = $category_id;
            }
            
            $check_column = $db->query("SHOW COLUMNS FROM expenses LIKE 'currency'");
            if ($check_column->rowCount() > 0) {
                $where_clauses[] = "(e.currency = ? OR e.currency IS NULL)";
                $params[] = $selected_currency;
            }
            
            $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
            
            $expenses_query = "
                SELECT e.*, ec.category_name, u.full_name as created_by_name
                FROM expenses e
                LEFT JOIN expense_categories ec ON e.category_id = ec.id
                LEFT JOIN users u ON e.created_by = u.id
                $where_sql
                ORDER BY e.expense_date DESC, e.created_at DESC
            ";
            $expenses_stmt = $db->prepare($expenses_query);
            $expenses_stmt->execute($params);
            $report_data = $expenses_stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'coupons':
            $report_title = 'تقرير الكوبونات والخصومات';
            $coupon_code_filter = $_GET['coupon_code'] ?? '';
            $customer_id_filter = $_GET['customer_id'] ?? '';

            $query = "
                SELECT 
                    co.order_number AS 'رقم الطلب',
                    co.coupon_code AS 'كود الكوبون',
                    DATE(co.created_at) AS 'التاريخ',
                    c.name AS 'اسم العميل',
                    COALESCE(co.subtotal_amount, 0) AS 'المبلغ الأصلي',
                    (
                        COALESCE(co.discount_amount, 0) + 
                        COALESCE(co.additional_discount, 0) + 
                        COALESCE(co.automatic_discount_amount, 0)
                    ) AS 'إجمالي الخصم',
                    CASE
                        WHEN co.coupon_id IS NOT NULL AND coup.discount_type = 'percentage' THEN coup.discount_value
                        WHEN co.coupon_id IS NOT NULL AND coup.discount_type = 'fixed' AND COALESCE(co.subtotal_amount, 0) > 0.01 THEN (
                            (COALESCE(co.discount_amount, 0) + COALESCE(co.additional_discount, 0)) / COALESCE(co.subtotal_amount, 1)
                        ) * 100
                        ELSE COALESCE(co.automatic_discount_percentage, 0)
                    END as 'نسبة الخصم %',
                    co.final_amount AS 'المبلغ النهائي'
                FROM customer_orders co
                LEFT JOIN customers c ON co.customer_id = c.id
                LEFT JOIN coupons coup ON co.coupon_id = coup.id
                WHERE co.status <> 'cancelled'
                AND (
                        COALESCE(co.discount_amount, 0) + 
                        COALESCE(co.additional_discount, 0) + 
                        COALESCE(co.automatic_discount_amount, 0)
                    ) > 0
            ";

            $params = [];

            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND DATE(co.created_at) BETWEEN ? AND ?";
                $params[] = $start_date;
                $params[] = $end_date;
            }

            if (!empty($coupon_code_filter)) {
                $query .= " AND co.coupon_code = ?";
                $params[] = $coupon_code_filter;
            }

            if (!empty($customer_id_filter)) {
                $query .= " AND co.customer_id = ?";
                $params[] = $customer_id_filter;
            }

            $query .= " ORDER BY co.created_at DESC";

            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'baskets':
            $report_title = 'تقرير سلال الشراء';
            $status_filter = $_GET['status'] ?? 'all';
            $group_filter = $_GET['group'] ?? 'all';

            $query = "
                SELECT
                    pb.basket_name AS 'اسم السلة',
                    pb.basket_code AS 'الكود',
                    pb.account_number AS 'رقم الحساب',
                    (SELECT GROUP_CONCAT(tracking_number SEPARATOR ', ') FROM basket_tracking WHERE basket_id = pb.id) AS 'أرقام التتبع',
                    pb.total_items AS 'عدد المنتجات',
                    pb.subtotal_amount AS 'المبلغ قبل الخصم',
                    pb.final_amount AS 'المبلغ النهائي',
                    CASE
                        WHEN pb.payment_source_type = 'bank_account' THEN CONCAT('حساب بنكي: ', COALESCE(ba.bank_name, ''))
                        WHEN pb.payment_source_type = 'purchase_card' THEN CONCAT('بطاقة شراء: ', COALESCE(pc.card_name, pc.card_number, ''))
                        ELSE 'غير محدد'
                    END AS 'مصدر الدفع',
                    COALESCE(pbs.status_name_ar, pb.status) AS 'الحالة',
                    COALESCE(pg.group_name, 'بدون مجموعة') AS 'المجموعة',
                    DATE(pb.created_at) AS 'تاريخ الإنشاء',
                    u.username AS 'بواسطة'
                FROM purchase_baskets pb
                LEFT JOIN purchase_basket_statuses pbs ON pb.status = pbs.status_key
                LEFT JOIN purchase_groups pg ON pb.purchase_group_id = pg.id
                LEFT JOIN users u ON pb.created_by = u.id
                LEFT JOIN bank_accounts ba ON pb.payment_source_type = 'bank_account' AND pb.payment_source_id = ba.id
                LEFT JOIN purchase_cards pc ON pb.payment_source_type = 'purchase_card' AND pb.payment_source_id = pc.id
                WHERE 1=1
            ";

            $params = [];

            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND DATE(pb.created_at) BETWEEN ? AND ?";
                $params[] = $start_date;
                $params[] = $end_date;
            }

            if ($status_filter !== 'all') {
                $query .= " AND pb.status = ?";
                $params[] = $status_filter;
            }

            if ($group_filter !== 'all') {
                $query .= " AND pb.purchase_group_id = ?";
                $params[] = $group_filter;
            }

            $query .= " ORDER BY pb.created_at DESC";

            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'customer_accounts':
            $report_title = 'تقرير حسابات العملاء';
            $query = "
                SELECT 
                    c.customer_code AS 'كود العميل', c.name AS 'اسم العميل', c.phone AS 'الهاتف', c.mobile_number AS 'رقم الجوال',
                    c.address AS 'العنوان', c.current_balance AS 'الرصيد الحالي', COUNT(o.id) AS 'إجمالي الطلبات',
                    COALESCE(SUM(o.final_amount), 0) AS 'إجمالي المبيعات', COALESCE(SUM(o.paid_amount), 0) AS 'المبلغ المدفوع',
                    (COALESCE(SUM(o.final_amount), 0) - COALESCE(SUM(o.paid_amount), 0)) AS 'الرصيد المتبقي',
                    CASE WHEN c.is_active = 1 THEN 'نشط' ELSE 'غير نشط' END AS 'الحالة'
                FROM customers c LEFT JOIN customer_orders o ON c.id = o.customer_id
                GROUP BY c.id, c.customer_code, c.name, c.phone, c.mobile_number, c.address, c.current_balance, c.is_active
                ORDER BY SUM(o.final_amount) DESC
            ";
            $report_data = $db->query($query)->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'purchase_cards':
            $report_title = 'تقرير بطاقات الشراء';
            $card_name_filter = trim($_GET['card_name'] ?? '');
            
            $query = "
                SELECT 
                    pc.card_number AS 'رقم البطاقة', 
                    pc.card_name AS 'اسم البطاقة', 
                    pc.balance AS 'الرصيد الحالي',
                    pc.card_purchase_amount AS 'مبلغ الشراء', 
                    pc.initial_balance AS 'المبلغ المضاف',
                    COALESCE(SUM(pb.final_amount), 0) AS 'المبلغ المستخدم', 
                    COUNT(DISTINCT pb.id) AS 'عدد المعاملات',
                    DATE(pc.created_at) AS 'تاريخ الإنشاء'
                FROM purchase_cards pc
                LEFT JOIN purchase_baskets pb ON pc.id = pb.payment_source_id 
                    AND pb.payment_source_type = 'purchase_card'
                WHERE 1=1
            ";
            
            $params = [];
            
            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND pc.created_at BETWEEN ? AND ?";
                $params[] = $start_date . ' 00:00:00';
                $params[] = $end_date . ' 23:59:59';
            }
            
            if ($card_name_filter !== '') {
                $query .= " AND pc.card_name LIKE ?";
                $params[] = '%' . $card_name_filter . '%';
            }
            
            $query .= " GROUP BY pc.id ORDER BY pc.created_at DESC";
            
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'bank_accounts':
            $report_title = 'تقرير الحسابات البنكية';
            $account_name_filter = trim($_GET['account_name'] ?? '');
            $query = "
                SELECT 
                    ba.account_name as 'اسم الحساب',
                    ba.account_number as 'رقم الحساب',
                    ba.bank_name as 'اسم البنك',
                    ba.current_balance as 'الرصيد الحالي',
                    0 as 'إجمالي الإيداعات',
                    0 as 'إجمالي السحوبات',
                    0 as 'عدد المعاملات',
                    ba.created_at as 'تاريخ الإنشاء'
                FROM bank_accounts ba
                WHERE 1=1
            ";
            $params = [];
            
            if (!empty($start_date) && !empty($end_date)) {
                $query .= " AND ba.created_at BETWEEN ? AND ?";
                $params[] = $start_date . ' 00:00:00';
                $params[] = $end_date . ' 23:59:59';
            }
            
            if ($account_name_filter !== '') {
                $query .= " AND (ba.name LIKE ? OR ba.account_name LIKE ?)";
                $like = '%' . $account_name_filter . '%';
                $params[] = $like;
                $params[] = $like;
            }
            $query .= " ORDER BY ba.created_at DESC";
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'customer_cards':
            $report_title = 'تقرير بطاقات العملاء';
            $search = trim($_GET['search'] ?? '');
            
            $where_clauses = [];
            $params = [];

            if (!empty($start_date) && !empty($end_date)) {
                $where_clauses[] = "cc.issue_date BETWEEN ? AND ?";
                $params[] = $start_date;
                $params[] = $end_date;
            }

            if (!empty($search)) {
                $where_clauses[] = "(cc.card_number LIKE ? OR c.name LIKE ?)";
                $params[] = "%$search%";
                $params[] = "%$search%";
            }
            
            $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

            $query = "
                SELECT 
                    cc.issue_date AS 'تاريخ الإصدار',
                    cc.card_number AS 'رقم البطاقة',
                    c.name AS 'اسم العميل',
                    cc.initial_amount AS 'الرصيد الأولي',
                    cc.current_balance AS 'الرصيد الحالي',
                    cc.purchase_amount AS 'مبلغ الشراء',
                    cc.expiry_date AS 'تاريخ الانتهاء',
                    u.username AS 'بواسطة',
                    cc.notes AS 'ملاحظات'
                FROM customer_cards cc
                LEFT JOIN customers c ON cc.customer_id = c.id
                LEFT JOIN users u ON cc.created_by = u.id
                $where_sql
                ORDER BY cc.issue_date DESC, cc.id DESC
            ";
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $report_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        default:
            die('نوع تقرير غير معروف');
    }
} catch (PDOException $e) {
    error_log('Report export query failed (' . $report_type . '): ' . $e->getMessage());
    http_response_code(500);
    exit('تعذر إنشاء التقرير حالياً.');
}

if ($format === 'xlsx') {
    exportToXlsx($report_data, $report_title, $report_type);
} elseif ($format === 'pdf') {
    exportToPDF($report_data, $report_title, $report_type);
} else {
    http_response_code(400);
    exit('صيغة التصدير غير مدعومة.');
}

// ─────────────────────────────────────────────
//  EXCEL EXPORT
// ─────────────────────────────────────────────
function exportToXlsx($data, $title, $type) {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('مكتبة ZIP المطلوبة لإنشاء ملف Excel غير متاحة.');
    }
    if (is_array($data) && array_is_list($data) && count($data) > 200000) {
        http_response_code(413);
        exit('عدد الصفوف أكبر من الحد المسموح لملف Excel. قلّص الفترة أو أضف مرشحاً.');
    }
    if ($type === 'expenses' && $data) {
        // Do not expose internal IDs, account IDs, approval metadata or other
        // schema-only fields that are not part of the expense report.
        $allowed = ['expense_date' => 'التاريخ', 'amount' => 'المبلغ', 'currency' => 'العملة',
            'category_name' => 'الفئة', 'description' => 'الوصف', 'payment_method' => 'طريقة الدفع',
            'created_by_name' => 'الموظف'];
        $data = array_map(static function (array $row) use ($allowed): array {
            $safe = [];
            foreach ($allowed as $key => $label) if (array_key_exists($key, $row)) $safe[$label] = $row[$key];
            return $safe;
        }, $data);
    }
    $rows = [];
    if ($type === 'balance_sheet') {
        foreach ([['المقبوضات والأصول', $data['assets_items'] ?? []], ['الالتزامات والمتبقي', $data['liabilities_items'] ?? []], ['صافي المركز (حقوق الملكية)', $data['equity_items'] ?? []]] as [$section, $items]) {
            $rows[] = [$section];
            $rows[] = ['البيان', 'المبلغ (ر.ي)'];
            $total = 0.0;
            foreach ($items as $item) { $amount = (float)($item['value'] ?? 0); $total += $amount; $rows[] = [$item['description'] ?? '', $amount]; }
            $rows[] = ['الإجمالي', $total];
            $rows[] = [];
        }
    } elseif ($type === 'profit_loss') {
        $rows = [['ملخص الأرباح والخسائر'], ['البيان', 'المبلغ (ر.ي)'],
            ['إجمالي الإيرادات', (float)($data['total_revenue'] ?? 0)],
            ['إجمالي المصروفات', (float)($data['total_expenses'] ?? 0)],
            ['صافي الربح / الخسارة', (float)($data['net_profit'] ?? 0)], [],
            ['المصروفات حسب الفئة'], ['الفئة', 'الإجمالي (ر.ي)']];
        foreach (($data['expenses_by_category'] ?? []) as $item) $rows[] = [$item['category_name'] ?? 'غير مصنف', (float)($item['category_total'] ?? 0)];
    } elseif (is_array($data) && $data) {
        $rows[] = array_keys($data[0]);
        foreach ($data as $row) $rows[] = array_values($row);
    } else {
        $rows[] = ['لا توجد بيانات متاحة لهذا التقرير.'];
    }
    array_unshift($rows, ['تاريخ التصدير', date('Y-m-d H:i:s')], [$title]);

    $columnName = static function (int $index): string {
        $name = '';
        while ($index > 0) { $remainder = ($index - 1) % 26; $name = chr(65 + $remainder) . $name; $index = intdiv($index - 1, 26); }
        return $name;
    };
    $xmlCell = static function ($value, string $ref, bool $forceText = false): string {
        if ($value === null) return '<c r="' . $ref . '" t="inlineStr"><is><t></t></is></c>';
        if (!$forceText && (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && is_numeric($value) && !preg_match('/^0\d+$/', $value)))) {
            return '<c r="' . $ref . '"><v>' . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</v></c>';
        }
        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
    };
    $sheetRows = '';
    foreach ($rows as $rowIndex => $row) {
        $cells = '';
        foreach (array_values($row) as $colIndex => $value) {
            $heading = (string)($rows[2][$colIndex] ?? '');
            $forceText = preg_match('/(?:رقم|كود|\bID\b|code|phone|هاتف|جوال|التاريخ)/iu', $heading) === 1;
            $cells .= $xmlCell($value, $columnName($colIndex + 1) . ($rowIndex + 1), $forceText);
        }
        $sheetRows .= '<row r="' . ($rowIndex + 1) . '">' . $cells . '</row>';
    }
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews><sheetData>' . $sheetRows . '</sheetData></worksheet>';
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => $workbook,
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ];
    $temp = tempnam(sys_get_temp_dir(), 'yaman-xlsx-');
    $zip = new ZipArchive();
    if ($temp === false || $zip->open($temp, ZipArchive::OVERWRITE) !== true) { http_response_code(500); exit('تعذر إنشاء ملف Excel.'); }
    foreach ($files as $path => $contents) $zip->addFromString($path, $contents);
    $zip->close();
    $safeTitle = preg_replace('/[^\pL\pN_-]+/u', '_', $title) ?: 'report';
    $filename = $safeTitle . '_' . date('Y-m-d') . '.xlsx';
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temp));
    readfile($temp);
    @unlink($temp);
    exit;
}

function exportToPDF($data, $title, $type) {
    $autoload = __DIR__ . '/../../vendor/autoload.php';
    if (!is_file($autoload)) {
        http_response_code(500);
        exit('مكتبة إنشاء PDF غير مثبتة. شغّل composer install في مجلد المشروع.');
    }
    require_once $autoload;
    if (!class_exists('\\Mpdf\\Mpdf')) {
        http_response_code(500);
        exit('مكتبة إنشاء PDF غير متاحة.');
    }
    ob_start();
    echo '<!DOCTYPE html><html dir="rtl"><head>';
    echo '<meta charset="UTF-8"><title>' . htmlspecialchars($title) . '</title>';
    echo '<style>
        body { font-family: "DejaVu Sans", "Segoe UI", "Tahoma", sans-serif; direction: rtl; padding: 20px; }
        h1, h2 { text-align: center; color: #1f2937; }
        h2 { margin-top: 30px; border-bottom: 2px solid #e5e7eb; padding-bottom: 5px; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; font-size: 14px; }
        th, td { border: 1px solid #d1d5db; padding: 10px; text-align: right; }
        th { background: #f3f4f6; font-weight: bold; }
        tr:nth-child(even) { background: #f9fafb; }
        .total-row { font-weight: bold; background: #e5e7eb !important; }
        .print-button { position: fixed; top: 10px; left: 10px; padding: 10px 20px; background: #3b82f6; color: white; border: none; border-radius: 8px; cursor: pointer; z-index: 100; }
        .expense-card { border: 1px solid #d1d5db; border-radius: 8px; padding: 15px; margin-bottom: 15px; page-break-inside: avoid; background: #f9fafb; }
        .expense-card-header { font-size: 1.1em; font-weight: bold; color: #1f2937; margin-bottom: 10px; }
        .expense-card-item { display: flex; justify-content: space-between; padding: 5px 0; border-bottom: 1px solid #e5e7eb; }
        .expense-card-item:last-child { border-bottom: none; }
        .expense-card-label { font-weight: bold; color: #4b5563; }
        .expense-card-value { color: #111827; }
        @media print {
            @page { size: A4; margin: 0.5in; }
            body { padding: 0; margin: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .print-button { display: none; }
            table { font-size: 9pt; }
        }
    </style></head><body>';
    echo '<button onclick="window.print()" class="print-button">طباعة / حفظ PDF</button>';
    echo '<h1>' . htmlspecialchars($title) . '</h1>';
    echo '<p style="text-align: center; color: #6b7280;">تاريخ التقرير: ' . date('Y-m-d H:i:s') . '</p>';

    if ($type === 'balance_sheet') {
        echo '<h2>المقبوضات والأصول</h2>';
        echo '<table><tr><th>البيان</th><th>المبلغ (ر.ي)</th></tr>';
        $total_assets = 0;
        foreach ($data['assets_items'] as $row) {
            echo '<tr><td>' . htmlspecialchars($row['description']) . '</td><td>' . number_format($row['value'], 2) . '</td></tr>';
            $total_assets += $row['value'];
        }
        echo '<tr class="total-row"><td colspan="1">إجمالي المقبوضات/الأصول</td><td>' . number_format($total_assets, 2) . ' ر.ي</td></tr></table>';
        echo '<h2>الالتزامات والمتبقي</h2>';
        echo '<table><tr><th>البيان</th><th>المبلغ (ر.ي)</th></tr>';
        $total_liabilities = 0;
        foreach ($data['liabilities_items'] as $row) {
            echo '<tr><td>' . htmlspecialchars($row['description']) . '</td><td>' . number_format($row['value'], 2) . '</td></tr>';
            $total_liabilities += $row['value'];
        }
        echo '<tr class="total-row"><td colspan="1">إجمالي الالتزامات</td><td>' . number_format($total_liabilities, 2) . ' ر.ي</td></tr></table>';
        echo '<h2>صافي المركز (Equity)</h2>';
        echo '<table><tr><th>البيان</th><th>المبلغ (ر.ي)</th></tr>';
        $total_equity = 0;
        foreach ($data['equity_items'] as $row) {
            echo '<tr><td>' . htmlspecialchars($row['description']) . '</td><td>' . number_format($row['value'], 2) . '</td></tr>';
            $total_equity += $row['value'];
        }
        echo '</table>';
        $total_liabilities_and_equity = $total_liabilities + $total_equity;
        echo '<table><tr class="total-row" style="font-size: 1.2em;"><td>الإجمالي العام</td><td>' . number_format($total_liabilities_and_equity, 2) . ' ر.ي</td></tr></table>';
    
    } elseif ($type === 'profit_loss') {
        echo '<h2>ملخص الأرباح والخسائر</h2>';
        echo '<table>';
        echo '<tr><td>إجمالي الإيرادات</td><td>' . number_format($data['total_revenue'], 2) . ' ر.ي</td></tr>';
        echo '<tr><td>إجمالي المصروفات</td><td>' . number_format($data['total_expenses'], 2) . ' ر.ي</td></tr>';
        echo '<tr class="total-row ' . ($data['net_profit'] >= 0 ? 'profit' : 'loss') . '"><td>صافي الربح/الخسارة</td><td>' . number_format($data['net_profit'], 2) . ' ر.ي</td></tr>';
        echo '</table>';
        if (!empty($data['expenses_by_category'])) {
            echo '<h2>المصروفات حسب الفئة</h2>';
            echo '<table><tr><th>الفئة</th><th>المجموع</th></tr>';
            foreach ($data['expenses_by_category'] as $row) {
                echo '<tr><td>' . htmlspecialchars($row['category_name'] ?: 'غير مصنف') . '</td><td>' . number_format($row['category_total'], 2) . ' ر.ي</td></tr>';
            }
            echo '</table>';
        }
    } elseif ($type === 'expenses') {
        if (!empty($data)) {
            $total_expenses = array_sum(array_column($data, 'amount'));
            echo '<h2>إجمالي المصروفات: ' . number_format($total_expenses, 2) . ' ر.ي</h2>';
            foreach ($data as $index => $expense) {
                echo '<div class="expense-card">';
                echo '<div class="expense-card-header">المصروف #' . ($index + 1) . '</div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">التاريخ:</span> <span class="expense-card-value">' . htmlspecialchars($expense['expense_date']) . '</span></div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">المبلغ:</span> <span class="expense-card-value" style="font-weight:bold; color: #dc2626;">' . number_format($expense['amount'], 2) . ' ' . htmlspecialchars($expense['currency'] ?? 'YER') . '</span></div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">الفئة:</span> <span class="expense-card-value">' . htmlspecialchars($expense['category_name'] ?: 'غير مصنف') . '</span></div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">الوصف:</span> <span class="expense-card-value">' . htmlspecialchars($expense['description']) . '</span></div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">طريقة الدفع:</span> <span class="expense-card-value">' . htmlspecialchars($expense['payment_method']) . '</span></div>';
                echo '<div class="expense-card-item"><span class="expense-card-label">المستخدم:</span> <span class="expense-card-value">' . htmlspecialchars($expense['created_by_name']) . '</span></div>';
                echo '</div>';
            }
        } else {
            echo '<p style="text-align: center;">لا توجد مصروفات لعرضها</p>';
        }
    } else {
        if (!empty($data)) {
            echo '<table>';
            $first_row = reset($data);
            echo '<tr>';
            foreach (array_keys($first_row) as $header) {
                echo '<th>' . htmlspecialchars($header) . '</th>';
            }
            echo '</tr>';
            foreach ($data as $row) {
                echo '<tr>';
                foreach ($row as $key => $cell) {
                    $is_numeric = is_numeric($cell) && !preg_match('/(code|id|رقم|كود|%|الهاتف|الجوال)/i', (string)$key) && !is_string($cell);
                    echo '<td>' . ($is_numeric ? number_format((float)$cell, 2) : htmlspecialchars($cell ?? '-')) . '</td>';
                }
                echo '</tr>';
            }
            echo '</table>';
        } else {
            echo '<p style="text-align: center;">لا توجد بيانات لعرضها</p>';
        }
    }
    echo '</body></html>';
    $html = ob_get_clean();
    $temp_dir = __DIR__ . '/../../temp/mpdf';
    if (!is_dir($temp_dir) && !mkdir($temp_dir, 0755, true) && !is_dir($temp_dir)) {
        http_response_code(500);
        exit('تعذر تجهيز مجلد إنشاء ملف PDF.');
    }
    $pdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp_dir]);
    $pdf->SetDirectionality('rtl');
    $pdf->WriteHTML($html);
    $pdf->Output(str_replace(' ', '_', $title) . '_' . date('Y-m-d') . '.pdf', \Mpdf\Output\Destination::DOWNLOAD);
    exit;
}
?>
