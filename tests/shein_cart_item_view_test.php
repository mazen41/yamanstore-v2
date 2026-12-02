<?php
require_once __DIR__ . '/../includes/shein_cart_item_view.php';

function shein_view_assert(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, 'Failed: ' . $label . PHP_EOL);
        exit(1);
    }
}

$row = yaman_shein_render_readonly_card([
    'shein_product_name' => 'Hat <limited>',
    'shein_sku' => 'SKU-PRIVATE',
    'shein_image_url' => 'https://img.ltwebstatic.com/item.jpg',
    'shein_store_name' => 'MAYBEESALE',
    'shein_details' => 'متعدد الألوان / 8-12Y / الأسود',
    'shein_short_note' => 'أقل من 85% مدفوع',
    'unit_price_sar' => 9.95,
    'shein_original_unit_price_sar' => 11.00,
    'unit_price' => 1393.00,
    'quantity' => 1,
    'total_price' => 1393.00,
]);
shein_view_assert(str_contains($row, 'shein-cart-image'), 'renders own item image');
shein_view_assert(str_contains($row, 'Hat &lt;limited&gt;'), 'escapes title');
shein_view_assert(str_contains($row, 'MAYBEESALE'), 'renders supplied store name');
shein_view_assert(str_contains($row, 'متعدد الألوان / 8-12Y / الأسود'), 'preserves exact variant text');
shein_view_assert(str_contains($row, 'أقل من 85% مدفوع'), 'renders supplied short note');
shein_view_assert(str_contains($row, '9.95') && str_contains($row, '11.00 SAR') && str_contains($row, '−10%'), 'renders current, original, and calculated discount');
shein_view_assert(str_contains($row, '1,393.00 YER'), 'renders line total in YER');
shein_view_assert(!str_contains($row, 'SKU-PRIVATE'), 'does not add SKU to cart card');

$emptyMetadata = yaman_shein_render_readonly_card([
    'product_name' => 'Plain product',
    'unit_price_sar' => 5.00,
    'quantity' => 1,
]);
shein_view_assert(!str_contains($emptyMetadata, 'shein-cart-image'), 'omits image when not supplied');
shein_view_assert(!str_contains($emptyMetadata, 'shein-cart-seller'), 'omits missing seller');
shein_view_assert(!str_contains($emptyMetadata, 'shein-cart-note'), 'omits missing note');

echo "SHEIN item card rendering checks passed.\n";
