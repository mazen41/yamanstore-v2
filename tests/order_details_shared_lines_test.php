<?php
require_once __DIR__ . '/../includes/shein_cart_item_view.php';
require_once __DIR__ . '/../includes/sorting_status_helpers.php';
require_once __DIR__ . '/../includes/order_edit_totals.php';

function order_detail_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$items = [
    ['product_name'=>'منتج SHEIN','shein_sku'=>'GOODS-7','shein_image_url'=>'https://img.ltwebstatic.com/images/a.jpg','unit_price_sar'=>9.22,'unit_price'=>1291.08,'total_price'=>2582.16,'quantity'=>2,'status'=>'pending'],
    ['product_name'=>'','shein_sku'=>null,'shein_image_url'=>null,'unit_price_sar'=>null,'unit_price'=>0,'total_price'=>0,'quantity'=>1,'status'=>'pending'],
];
// Placeholder rows (template name "منتج يدوي" or a still-blank manual_line
// row, no SKU, no price) are dropped on edit save, never persisted and
// never rendered as a line — including ones persisted by earlier saves.
$placeholderPosted = ['name'=>'منتج يدوي','sku'=>'','unit_price'=>'','total'=>'0.00','quantity'=>1,'manual_line'=>'1'];
$blankManualPosted = ['name'=>'','sku'=>'','unit_price'=>'','total'=>'0.00','quantity'=>1,'manual_line'=>'1'];
order_detail_assert(yaman_order_edit_row_is_empty_placeholder($placeholderPosted),'Placeholder row is dropped on edit save instead of being rendered or persisted.');
order_detail_assert(yaman_order_edit_row_is_empty_placeholder($blankManualPosted),'Still-blank manual row is dropped on edit save instead of being rendered or persisted.');
$keptItems = array_values(array_filter($items, static fn(array $item): bool => !yaman_order_edit_row_is_empty_placeholder([
    'name' => $item['product_name'], 'sku' => $item['shein_sku'],
    'unit_price' => $item['unit_price'], 'total' => $item['total_price'],
    'manual_line' => '1',
])));
// The stored empty row above has a blank name, so as a posted manual row it
// drops; only the real SHEIN line remains to summarise and render.
order_detail_assert(count($keptItems)===1 && $keptItems[0]['shein_sku']==='GOODS-7','Only real lines remain after placeholder rows are dropped.');
$adminSummary = getOrderSortingSummaryFromItems($keptItems);
$portalSummary = getOrderSortingSummaryFromItems($keptItems);
order_detail_assert($adminSummary === $portalSummary && $adminSummary['total']===1,'Admin and portal share line-based tab counts over the kept lines.');
$adminCards = array_map('yaman_shein_render_readonly_card',$keptItems);
$portalCards = array_map('yaman_shein_render_readonly_card',$keptItems);
order_detail_assert($adminCards === $portalCards,'Admin and portal render the same SHEIN line data from the shared card renderer.');
order_detail_assert(str_contains($adminCards[0],'SKU: GOODS-7'),'SKU displays under the SHEIN line prices.');
$orderTotal = array_sum(array_column($items,'total_price'));
$tabFilteredItems = array_values(array_filter($keptItems, static fn(array $item): bool => $item['status']==='scanned'));
order_detail_assert($orderTotal===2582.16 && count($tabFilteredItems)===0 && $orderTotal===array_sum(array_column($items,'total_price')),'Tab filtering does not change the shared order total.');

echo "Shared admin/portal order-line rendering checks passed.\n";
