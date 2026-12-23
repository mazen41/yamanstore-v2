<?php
require_once __DIR__ . '/../includes/order_totals.php';

function manual_total_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Entered YER total is saved exactly -- never multiplied by the rate.
manual_total_assert(yaman_resolve_manual_order_total_yer(550000.0, 0.0) === 550000.0, 'Manual 550,000 YER must stay 550,000.');
// An SKU-only manual card (card total 0) must not zero the entered total.
manual_total_assert(yaman_resolve_manual_order_total_yer(550000.0, 0.0) !== 0.0, 'SKU-only line must not zero the order total.');
// Priced manual cards fill the total only when the field was left at zero.
manual_total_assert(yaman_resolve_manual_order_total_yer(0.0, 500000.0) === 500000.0, 'Priced cards must supply the total when the field is zero.');
// An explicit entered total wins over the card sum.
manual_total_assert(yaman_resolve_manual_order_total_yer(550000.0, 500000.0) === 550000.0, 'Entered total must win over card sum.');

$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');
manual_total_assert(!str_contains($create, '$rawTotalSar * $default_exchange_rate'), 'PHP save must not multiply the entered total by the exchange rate.');
manual_total_assert(!str_contains($create, 'rawInputTotal * DEFAULT_EXCHANGE_RATE'), 'JS preview must not multiply the entered total by the exchange rate.');
manual_total_assert(!str_contains($create, 'manualTotal * sheinRate'), 'Manual-to-cart transition must not multiply the YER total by the rate.');
manual_total_assert(str_contains($create, 'yaman_resolve_manual_order_total_yer'), 'Create must resolve the manual total through the shared helper.');

echo "Admin manual order total (YER, no rate multiplication) checks passed.\n";
