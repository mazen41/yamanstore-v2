<?php
// Phone layout: sidebar starts closed off-canvas below md, toggle opens it,
// no page-level sideways scroll, payment form one column.
$header = file_get_contents(__DIR__ . '/../includes/header.php');
$footer = file_get_contents(__DIR__ . '/../includes/footer.php');
$add    = file_get_contents(__DIR__ . '/../modules/payments/add.php');
$fail = 0;
$check = function ($cond, $msg) use (&$fail) { if (!$cond) { echo "FAIL $msg\n"; $fail++; } };

// One breakpoint (md) everywhere: sidebar, main, footer, JS, close button.
$check(str_contains($header, 'translate-x-full md:translate-x-0'), 'sidebar md breakpoint');
$check(str_contains($header, 'md:mr-64'), 'main md margin');
$check(str_contains($footer, 'md:mr-64'), 'footer md margin');
$check(!str_contains($header, 'sm:translate-x-0') && !str_contains($header, 'sm:mr-64'), 'no sm sidebar rules left');
$check(!str_contains($header, 'innerWidth >= 640'), 'JS uses md width');
$check(substr_count($header, 'innerWidth >= 768') >= 2, 'JS init+resize at 768');

// Closed by default below md, without relying on Tailwind CDN classes.
$check(str_contains($header, '@media (max-width: 767.98px)'), 'mobile media query');
$check(str_contains($header, '#sidebar {') && str_contains($header, 'transform: translateX(100%)'), 'sidebar off-canvas closed');
$check(str_contains($header, 'visibility: hidden'), 'closed sidebar hidden');
$check(str_contains($header, '#sidebar.sidebar-is-open'), 'open state rule');
$check(str_contains($header, "classList.add('sidebar-is-open')"), 'toggle opens');
$check(str_contains($header, "classList.remove('sidebar-is-open')"), 'close/resize closes');
$check(str_contains($header, 'overflow-x: clip'), 'page overflow guard');

// Payment form: stacked head, 16px inputs, no sideways scroll on phone.
foreach (['payment-add-page', 'payment-add-head', 'payment-add-form', 'font-size: 16px', 'max-width: 100vw'] as $n) {
    $check(str_contains($add, $n), "add.php has $n");
}
echo $fail ? "$fail failures\n" : "payment_add_responsive_test PASS\n";
exit($fail ? 1 : 0);
