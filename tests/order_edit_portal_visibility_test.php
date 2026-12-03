<?php
require_once __DIR__ . '/../includes/shein_cart_item_view.php';

function portal_visibility_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$card = yaman_shein_render_readonly_card([
    'product_name' => 'قميص RT',
    'shein_sku' => 'ABC123',
    'unit_price_sar' => 590.0,
    'shein_original_unit_price_sar' => 700.0,
    'total_price' => 678.50,
    'quantity' => 1,
], false);
portal_visibility_assert(str_contains($card, 'قميص RT') && str_contains($card, 'SKU: ABC123'), 'Portal SHEIN lines retain the product name and SKU.');
portal_visibility_assert(!str_contains($card, '590.00') && !str_contains($card, '678.50') && !str_contains($card, 'SAR') && !str_contains($card, 'YER'), 'Portal SHEIN lines do not render SAR or YER prices.');

$portalSource = file_get_contents(__DIR__ . '/../customer_portal/order_details.php');
portal_visibility_assert(str_contains($portalSource, 'href="portal.php?token=') && str_contains($portalSource, 'aria-label="عودة إلى قائمة الطلبات"'), 'Portal close/back arrow returns to the customer order list.');
portal_visibility_assert(str_contains($portalSource, 'yaman_shein_render_readonly_card($item, false)'), 'Portal SHEIN cards explicitly hide line prices.');
portal_visibility_assert(str_contains($portalSource, '<th class="p-2 text-center">الكمية</th>') && !str_contains($portalSource, '<th class="p-2 text-center">السعر'), 'Portal manual lines retain quantity and do not show a line-price column.');

echo "Customer portal line-price visibility and close/back-link regression checks passed.\n";
