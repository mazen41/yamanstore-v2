<?php
function yaman_resolve_order_edit_subtotal(
    float $itemSubtotal,
    float $storedSubtotal,
    bool $hasPricedItems,
    bool $manualOverride,
    float $manualSubtotal
): float {
    if ($manualOverride) return round($manualSubtotal, 2);
    if (!$hasPricedItems) return round($storedSubtotal, 2);
    return round($itemSubtotal, 2);
}
