<?php
// Static regression checks: view_approval product rows match the create.php
// fetched-basket card while every posted field and the summary stay intact.
$view = file_get_contents(__DIR__ . '/../modules/orders/view_approval.php');
$basket = file_get_contents(__DIR__ . '/../includes/approval_shein_basket.php');
$approve = file_get_contents(__DIR__ . '/../modules/orders/api/approve_order.php');
function card_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }

// Create.php card structure/classes.
foreach (['shein-cart-card','shein-cart-image','shein-cart-content','shein-cart-title','shein-cart-variant',
          'shein-cart-price-line','shein-cart-edit-price','shein-cart-original-price','shein-discount-badge',
          'shein-cart-yer-line','shein-cart-quantity-selector','shein-quantity-step','shein-remove-row',
          'الإجمالي (SAR):','تفاصيل:','الكمية غير متاحة من الرابط، عدلها يدوي','dir="ltr">SKU:'] as $needle) {
    card_assert(str_contains($view, $needle), "Missing card element: {$needle}");
}
// Preserved posted fields.
foreach (['[product_link]','[additional_link]','[item_count]','[total]','[notes]','[unit_price_sar]'] as $field) {
    card_assert(str_contains($view, 'items[<?php echo $i; ?>]' . $field), "Missing posted field {$field}");
}
card_assert(str_contains($view, 'class="item-total-input approval-yer-total"'), 'YER total must stay the posted total input.');
card_assert(str_contains($view, 'readonly'), 'YER line total is read-only.');
// Customer data + approval chrome kept.
foreach (['المنتج / الرابط الأول','الرابط الإضافي','ملاحظات','جلب التفاصيل','إخفاء المنتجات','عرض المنتجات',
          'بيانات العميل','عدد القطع المطلوب','اعتماد وموافقة','رفض الطلب'] as $needle) {
    card_assert(str_contains($view, $needle), "Missing kept element: {$needle}");
}
// Summary-on-load fix must not regress.
card_assert(str_contains($view, '$summarySubtotal'), 'Server-side summary missing.');
card_assert(str_contains($view, 'id="subtotalDisplay"><?php echo number_format($summarySubtotal'), 'Subtotal not rendered server-side.');
// Delete must not renumber input names (approve maps key -> stored row).
card_assert(!str_contains($view, "input.name = input.name.replace"), 'Input names must not be renumbered after delete.');
card_assert(str_contains($view, 'declaredTotalPieces'), 'Delete must keep declared pieces in step.');
// Quantity-missing flag persists through fetch + reload.
card_assert(str_contains($basket, 'shein_quantity_available'), 'quantity_available not persisted.');
card_assert(str_contains($view, "shein_quantity_available']) && (int)\$item['shein_quantity_available'] === 0"), 'Hint must show only when quantity was missing.');
// Edited SAR price reaches the approved order line.
card_assert(str_contains($approve, "item_data['unit_price_sar']"), 'Approve must honour edited SAR price.');
// Exchange rate: configured rate only, same as create.php. No allocated
// pool, no per-row effective rate derived from the stored total.
card_assert(str_contains($view, "setting_key = 'exchange_rate_sar_yer'"), 'Approval must read configured rate.');
card_assert(str_contains($view, '$approvalRowRate = $configured_exchange_rate;'), 'Row rate must be configured rate.');
card_assert(!str_contains($view, '$approvalItemTotal / ($approvalUnitSar'), 'Effective-rate derivation must be gone.');
card_assert(!str_contains($basket, '$pool'), 'Entered-total allocation pool must be gone.');
card_assert(str_contains($basket, "round(\$unitSar * \$exchangeRate, 2)"), 'Fetch must price YER at configured rate.');
echo "view_approval SHEIN card checks passed.\n";
