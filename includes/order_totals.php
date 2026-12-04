<?php

/** Shared pre-tax, shipping, tax and payable calculation used by order flows. */
function yaman_calculate_order_totals(float $subtotal, float $discount, float $shipping, float $taxRate, float $addonsPrice = 0.0): array
{
    $subtotal = round(max(0, $subtotal), 2);
    $discount = round(max(0, $discount), 2);
    $net = round(max(0, $subtotal - $discount), 2);
    $shipping = round(max(0, $shipping), 2);
    $addonsPrice = round(max(0, $addonsPrice), 2);
    $taxable = round(max(0, $net + $shipping), 2);
    $tax = round($taxable * max(0, $taxRate) / 100, 2);
    return [
        'subtotal' => $subtotal,
        'discount' => $discount,
        'net' => $net,
        'shipping' => $shipping,
        'addons_price' => $addonsPrice,
        'taxable' => $taxable,
        'tax' => $tax,
        'total' => round($taxable + $tax + $addonsPrice, 2),
    ];
}
