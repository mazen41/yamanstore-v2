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
$delegate = file_get_contents(__DIR__ . '/../assets/css/delegate_sorting.css');
pr_assert(str_contains($delegate, 'Phone hardening'), 'Delegate CSS phone rules.');
echo "Portal responsive checks passed.\n";
