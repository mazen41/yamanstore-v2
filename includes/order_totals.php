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

/**
 * Resolve a manual (non-imported) admin order total, in YER.
 *
 * The "الإجمالي" field on the admin create form is entered in YER, so a
 * positive entered amount is the order total exactly as typed -- it must
 * never be multiplied by the SAR/YER exchange rate. Priced manual SHEIN
 * cards only supply the total when the field itself was left at zero; a
 * card carrying only an SKU (no SAR price) must not zero an entered total.
 */
function yaman_resolve_manual_order_total_yer(float $enteredTotalYer, float $manualCardTotalYer): float
{
    $enteredTotalYer = round(max(0, $enteredTotalYer), 2);
    if ($enteredTotalYer > 0) {
        return $enteredTotalYer;
    }
    return round(max(0, $manualCardTotalYer), 2);
}
