<?php
declare(strict_types=1);

/**
 * F10 regression: sorting_report.php and delegate_sorting_report.php denied
 * Admin (مدير النظام) because they were missing from the deny-by-default
 * report permission map, so hasPermission()'s admin bypass never ran.
 * Both reports belong to the sorting module; a delegate is a customer type,
 * not a system role, so neither report is delegate-accessible.
 */

function report_access_assert(bool $cond, string $msg): void
{
    if (!$cond) throw new RuntimeException($msg);
}

$src = file_get_contents(__DIR__ . '/../includes/report_access.php');
report_access_assert($src !== false, 'Cannot read includes/report_access.php');

report_access_assert(
    str_contains($src, "'sorting_report.php' => ['sorting', 'view']"),
    'sorting_report.php must map to sorting/view'
);
report_access_assert(
    str_contains($src, "'delegate_sorting_report.php' => ['sorting', 'view']"),
    'delegate_sorting_report.php must map to sorting/view (admin/sorting staff, never delegates)'
);
report_access_assert(
    !str_contains($src, "['delegate'"),
    'No report may be gated on a delegate permission module'
);
// Admin bypass must be evaluated before/independent of the map lookup.
$adminPos = strpos($src, "isUserAdmin(\$_SESSION['user_id'], \$db)");
$denyPos = strpos($src, 'if (!$has_report_access)');
report_access_assert($adminPos !== false, 'report_access must bypass for admin (is_admin)');
report_access_assert($denyPos !== false && $adminPos < $denyPos, 'Admin bypass must run before the 403 deny');
// Sorting-only staff can reach the reports index that links both reports.
report_access_assert(str_contains($src, "'coupons', 'sorting'"), 'Reports index must admit sorting/view staff');

// Both report pages actually go through this gate.
foreach (['sorting_report.php', 'delegate_sorting_report.php'] as $file) {
    $page = file_get_contents(__DIR__ . '/../modules/reports/' . $file);
    report_access_assert(
        $page !== false && str_contains($page, 'includes/report_access.php'),
        "$file must include report_access.php"
    );
}

echo "Report access sorting checks passed.\n";

// Hotfix regression: report_access is re-entered from
// yaman_enforce_module_route_permission() in function scope, where $db is
// not visible; isUserAdmin(..., $db) fatals on null and every report 500s.
report_access_assert(
    str_contains($src, "\$db = \$GLOBALS['db']"),
    'report_access must read $db from $GLOBALS (function-scope re-entry)'
);
$cp = file_get_contents(__DIR__ . '/../includes/check_permissions.php');
report_access_assert(
    str_contains($cp, 'if (!$db instanceof PDO)'),
    'isUserAdmin must be null-safe'
);
