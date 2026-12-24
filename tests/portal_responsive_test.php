<?php
function pr_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
$css = file_get_contents(__DIR__ . '/../assets/css/portal-responsive.css');
foreach (['overflow-x: hidden', '.portal-table-wrap', 'overflow-x: auto', 'min-width: 560px',
          'font-size: 16px', 'min-height: 44px', 'max-width: calc(100vw - 24px)',
          'grid-template-columns: 1fr', 'calc(50% - 8px)'] as $rule) {
    pr_assert(str_contains($css, $rule), "Responsive rule: $rule");
}
foreach (glob(__DIR__ . '/../customer_portal/*.php') as $file) {
    $src = file_get_contents($file);
    if (!str_contains($src, '</head>')) continue; // ajax/helper/redirect endpoints
    pr_assert(str_contains($src, 'portal-responsive.css'), basename($file) . ' loads responsive CSS.');
    pr_assert(str_contains($src, 'name="viewport"'), basename($file) . ' has viewport.');
    pr_assert(!str_contains($src, 'user-scalable=no'), basename($file) . ' allows zoom.');
    if (str_contains($src, '<table')) {
        pr_assert(str_contains($src, 'portal-table-wrap'), basename($file) . ' wraps tables.');
    }
}
// طلباتي: actions column must scroll with the table, not stick.
$ordersPage = file_get_contents(__DIR__ . '/../customer_portal/orders.php');
pr_assert(str_contains($ordersPage, '.portal-table-wrap td:last-child, .portal-table-wrap th:last-child')
    && str_contains($ordersPage, 'position: static'),
    'orders.php un-sticks the actions column.');
pr_assert(strpos($ordersPage, 'position: static') > strpos($ordersPage, 'portal-responsive.css'),
    'orders.php override loads after portal-responsive.css.');
// portal.php: actions column normal, scrolls with table like live.
$portalPage = file_get_contents(__DIR__ . '/../customer_portal/portal.php');
pr_assert(str_contains($portalPage, '.portal-table-wrap td:last-child, .portal-table-wrap th:last-child')
    && str_contains($portalPage, 'position: static'),
    'portal.php un-sticks the actions column.');
pr_assert(strpos($portalPage, 'position: static') > strpos($portalPage, 'portal-responsive.css'),
    'portal.php override loads after portal-responsive.css.');
$delegate = file_get_contents(__DIR__ . '/../assets/css/delegate_sorting.css');
pr_assert(str_contains($delegate, 'Phone hardening'), 'Delegate CSS phone rules.');
echo "Portal responsive checks passed.\n";
