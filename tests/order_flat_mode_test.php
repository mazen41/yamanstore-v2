<?php
require_once __DIR__ . '/../includes/order_edit_totals.php';
require_once __DIR__ . '/../includes/shein_cart_item_view.php';

function flat_mode_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$flatSubtotal = yaman_resolve_order_edit_subtotal(0.0, 25000.0, false, false, 0.0);
flat_mode_assert($flatSubtotal === 25000.0, 'Flat order header total must survive edits without item rows.');
$emptyLineSubtotal = yaman_order_edit_subtotal_after_line_changes(25000.0, [], [], []);
flat_mode_assert($emptyLineSubtotal === 25000.0, 'A flat order with no product rows must keep its stored total.');

$localImage = yaman_shein_render_readonly_card([
    'product_name' => 'Manual line',
    'shein_image_url' => 'uploads/orders/images/order_1_item_abc.jpg',
    'quantity' => 1,
    'unit_price' => 10,
]);
flat_mode_assert(str_contains($localImage, 'uploads/orders/images/order_1_item_abc.jpg'), 'Safe local product image must render on the product card.');
$unsafeImage = yaman_shein_render_readonly_card([
    'product_name' => 'Manual line',
    'shein_image_url' => 'uploads/orders/images/../../config/db.local.php',
]);
flat_mode_assert(!str_contains($unsafeImage, 'db.local.php'), 'Unsafe relative paths must not render as images.');

$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');
flat_mode_assert(str_contains($create, 'flat_item_count') && str_contains($create, 'if (!empty($shein_items))'), 'Create must store flat piece count and insert order items only for product mode.');
flat_mode_assert(str_contains($create, 'name="order_images[]" multiple'), 'Flat form must offer one multi-file order upload input.');
$view = file_get_contents(__DIR__ . '/../modules/orders/view.php');
flat_mode_assert(str_contains($view, 'SELECT * FROM order_images WHERE order_id = ?') && str_contains($view, 'صور ومرفقات الطلب'), 'Order view must load and show order-level files.');

echo "Flat order mode and local line image regression checks passed.\n";
