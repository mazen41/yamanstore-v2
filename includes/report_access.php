<?php
/** Apply a deny-by-default view permission to every standalone report route. */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    exit('يرجى تسجيل الدخول.');
}

require_once __DIR__ . '/../config/database.php';
// This file can be re-entered from yaman_enforce_module_route_permission()
// (inside check_permissions.php) in function scope, where $db from
// database.php is not visible. Always read the global connection, and
// mark the check done so the re-entry does not run it twice.
$db = $GLOBALS['db'] ?? null;
if (!defined('YAMAN_REPORT_ACCESS_CHECKED')) {
    define('YAMAN_REPORT_ACCESS_CHECKED', true);
}
require_once __DIR__ . '/check_permissions.php';
$db = $GLOBALS['db'] ?? $db;

$report_file = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
$report_permission_map = [
    'accounts_report.php' => ['financial', 'view'],
    'balance_sheet.php' => ['financial', 'view'],
    'balance_sheet_daily.php' => ['financial', 'view'],
    'bank_accounts_report.php' => ['bank_accounts', 'view'],
    'bank_transactions_report.php' => ['bank_accounts', 'view'],
    'basket_details_report.php' => ['baskets', 'view'],
    'baskets_by_group.php' => ['baskets', 'view'],
    'baskets_by_status.php' => ['baskets', 'view'],
    'baskets_daily.php' => ['baskets', 'view'],
    'baskets_monthly.php' => ['baskets', 'view'],
    'baskets_report.php' => ['baskets', 'view'],
    'coupons_report.php' => ['coupons', 'view'],
    'customer_accounts.php' => ['customer_accounts', 'view'],
    'customer_cards_report.php' => ['customer_cards', 'view'],
    'customer_summary.php' => ['customer_summary', 'view'],
    'customer_summary_pdf.php' => ['customer_summary', 'view'],
    'customers-report.php' => ['customers', 'view'],
    'detail_payments_reports.php' => ['payments', 'view'],
    'fetch_payments_details.php' => ['payments', 'view'],
    'expenses_by_category.php' => ['expenses', 'view'],
    'expenses_report.php' => ['expenses', 'view'],
    'groups_active.php' => ['purchase_groups', 'view'],
    'groups_summary.php' => ['purchase_groups', 'view'],
    'inventory-report.php' => ['inventory', 'view'],
    'journal_entry_view.php' => ['financial', 'view'],
    'low-stock.php' => ['inventory', 'view'],
    'orders_by_customer.php' => ['orders', 'view'],
    'orders_by_status.php' => ['orders', 'view'],
    'orders_daily.php' => ['orders', 'view'],
    'orders_monthly.php' => ['orders', 'view'],
    'orders_reports.php' => ['orders', 'view'],
    'pending-orders.php' => ['orders', 'view'],
    'profit_loss.php' => ['financial', 'view'],
    'purchase_cards_report.php' => ['purchase_cards', 'view'],
    'purchase_groups_report.php' => ['purchase_groups', 'view'],
    'purchases-by-supplier.php' => ['baskets', 'view'],
    'purchases-monthly.php' => ['baskets', 'view'],
    'purchases-report.php' => ['baskets', 'view'],
    'revenue_income.php' => ['financial', 'view'],
    'sales-by-customer.php' => ['orders', 'view'],
    'sales-by-product.php' => ['orders', 'view'],
    'sales-monthly.php' => ['orders', 'view'],
    'sales-report.php' => ['orders', 'view'],
    'shop_orders_overview.php' => ['shop_orders', 'view'],
    'shop_reports.php' => ['shop_orders', 'view'],
    // F10: sorting reports belong to the sorting module (same permission as
    // modules/sorting/). A delegate is a customer type, not a system role,
    // and the delegate report aggregates every delegate, so it is never
    // delegate-accessible; admin (مدير النظام) bypasses via is_admin below.
    'sorting_report.php' => ['sorting', 'view'],
    'delegate_sorting_report.php' => ['sorting', 'view'],
    'universal_transfer_report.php' => ['financial', 'view'],
    'universal_transfers_report.php' => ['financial', 'view'],
    'index.php' => ['reports', 'view'],
    'filter_component.php' => ['reports', 'view'],
];

// Admin (مدير النظام, users.is_admin=1) opens every report. Without this,
// a report missing from the map was denied even to admin because the isset()
// check short-circuited before hasPermission()'s admin bypass could run (F10).
$has_report_access = isUserAdmin($_SESSION['user_id'], $db)
    || (isset($report_permission_map[$report_file])
        && hasPermission($_SESSION['user_id'], ...$report_permission_map[$report_file]));
if ($report_file === 'journal_entry_view.php') {
    $has_report_access = $has_report_access
        || hasPermission($_SESSION['user_id'], 'journal', 'view');
}
if (in_array($report_file, ['index.php', 'filter_component.php'], true)) {
    foreach (['reports', 'orders', 'customers', 'customer_summary', 'customer_accounts', 'baskets', 'purchase_groups', 'payments', 'expenses', 'financial', 'bank_accounts', 'inventory', 'coupons', 'sorting'] as $module) {
        if (hasPermission($_SESSION['user_id'], $module, 'view')) {
            $has_report_access = true;
            break;
        }
    }
}
if (!$has_report_access) {
    http_response_code(403);
    exit('ليس لديك صلاحية لعرض هذا التقرير.');
}
