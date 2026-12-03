<?php
require_once __DIR__ . '/../includes/sorting_status_helpers.php';

function sorting_line_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$items = [];
for ($i=0; $i<9; $i++) $items[] = ['quantity'=>$i===0?3:1,'status'=>'pending'];
$summary = getOrderSortingSummaryFromItems($items);
sorting_line_assert($summary['total']===9 && $summary['sorted']===0 && $summary['pending']===9,'Nine SKU lines count as nine to sort even with a quantity-three line.');
$items[0]['status']='scanned';
$summary = getOrderSortingSummaryFromItems($items);
sorting_line_assert($summary['sorted']===1 && $summary['pending']===8,'Scanning the quantity-three line advances sorted count by one.');
foreach ($items as &$item) $item['status']='scanned';
unset($item);
$summary = getOrderSortingSummaryFromItems($items);
sorting_line_assert($summary['total']===9 && $summary['sorted']===9 && $summary['is_fully_sorted'],'Nine fully scanned SKU lines report 9/9.');
$items[0] = ['quantity'=>4,'status'=>'scanned'];
$single = getOrderSortingSummaryFromItems([$items[0]]);
sorting_line_assert($single['sorted']===1 && $single['total']===1,'A quantity-four line advances by one SKU.');
$noRepeat = getOrderSortingSummaryFromItems(array_fill(0,9,['quantity'=>1,'status'=>'pending']));
sorting_line_assert($noRepeat['total']===9 && $noRepeat['pending']===9,'An order with no repeated pieces remains nine lines and nine to sort.');

echo "Sorting line-count regression checks passed.\n";
