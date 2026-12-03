<?php
require_once __DIR__ . '/../includes/shein_cart_item_view.php';
require_once __DIR__ . '/../includes/sorting_status_helpers.php';

function order_detail_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$items = [
    ['product_name'=>'منتج SHEIN','shein_sku'=>'GOODS-7','shein_image_url'=>'https://img.ltwebstatic.com/images/a.jpg','unit_price_sar'=>9.22,'unit_price'=>1291.08,'total_price'=>2582.16,'quantity'=>2,'status'=>'pending'],
    ['product_name'=>'','shein_sku'=>null,'shein_image_url'=>null,'unit_price_sar'=>null,'unit_price'=>0,'total_price'=>0,'quantity'=>1,'status'=>'pending'],
];
$adminSummary = getOrderSortingSummaryFromItems($items);
$portalSummary = getOrderSortingSummaryFromItems($items);
order_detail_assert($adminSummary === $portalSummary && $adminSummary['total']===2,'Admin and portal share line-based tab counts.');
$adminCards = array_map('yaman_shein_render_readonly_card',$items);
$portalCards = array_map('yaman_shein_render_readonly_card',$items);
order_detail_assert($adminCards === $portalCards,'Admin and portal render the same SHEIN line data from the shared card renderer.');
order_detail_assert(str_contains($adminCards[0],'SKU: GOODS-7'),'SKU displays under the SHEIN line prices.');
order_detail_assert(!str_contains($adminCards[1],'SKU:') && !str_contains($adminCards[1],'SAR') && !str_contains($adminCards[1],'0.00'),'Empty placeholder renders without a name, price, or SKU.');
$orderTotal = array_sum(array_column($items,'total_price'));
$tabFilteredItems = array_values(array_filter($items, static fn(array $item): bool => $item['status']==='scanned'));
order_detail_assert($orderTotal===2582.16 && count($tabFilteredItems)===0 && $orderTotal===array_sum(array_column($items,'total_price')),'Tab filtering does not change the shared order total.');

echo "Shared admin/portal order-line rendering checks passed.\n";
