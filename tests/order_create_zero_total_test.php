<?php
// Round5-1: zero total + typed SKU lines on create must show the banner,
// scroll to it and focus the total — never a silent no-op. Typed flat SKU
// cards render into #sheinSkuGroups; #sheinProductGroups is the fetched
// cart container, so counting only the latter made the guard unreachable.
function zero_total_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');

// Flat typed lines are counted from their real container, cart lines too.
zero_total_assert(str_contains($create, "document.querySelectorAll('#sheinSkuGroups [data-shein-index]')"), 'Zero-total guard must count typed flat SKU cards in #sheinSkuGroups.');
zero_total_assert(str_contains($create, "document.querySelectorAll('#sheinProductGroups [data-shein-index]')"), 'Zero-total guard must still count fetched cart lines.');
zero_total_assert(!str_contains($create, "const typedLines = document.querySelectorAll('#sheinProductGroups"), 'Guard must not count only the cart container (the silent path).');
zero_total_assert(str_contains($create, 'function countTypedOrderLines()'), 'Typed-line counting must be shared by submit + input handlers.');

// Submit routes through banner + inline error + delayed focus on total.
zero_total_assert(str_contains($create, "showCreateBanner('تعذر الحفظ: إجمالي الطلب صفر — أدخل الإجمالي قبل الحفظ.', totalInputEl)"), 'Zero-total submit must show the banner and focus the total.');
zero_total_assert(str_contains($create, "createBanner.scrollIntoView({ behavior: 'smooth', block: 'center' })"), 'Banner must scroll into view.');
zero_total_assert(str_contains($create, 'setTimeout(() => focusEl.focus({ preventScroll: true }), 350)'), 'Focus must not cancel the banner scroll.');

// Typing elsewhere must not hide the banner while total is still zero.
zero_total_assert(str_contains($create, 'const zeroTotalPersists = totalNow <= 0 && countTypedOrderLines() > 0;'), 'Input handler must keep the zero-total banner while the condition persists.');

// Server mirrors the guard (visible error, values preserved via old*/POST seed).
zero_total_assert(str_contains($create, "\$errors[] = 'إجمالي الطلب صفر — أدخل الإجمالي قبل الحفظ.';"), 'Server must refuse a zero-total typed-SKU order visibly.');
zero_total_assert(str_contains($create, 'id="serverErrorBanner"'), 'Server rejection must render a visible banner.');

echo "Create zero-total typed-SKU banner checks passed.\n";
