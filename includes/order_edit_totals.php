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

function yaman_order_edit_journal_discount_total(float $discount, float $additionalDiscount, float $damagedTotal): float
{
    return round($discount + $additionalDiscount + $damagedTotal, 2);
}

function yaman_normalize_order_edit_damaged_items(mixed $postedItems): array
{
    if (!is_array($postedItems)) throw new InvalidArgumentException('بيانات المنتجات التالفة غير صالحة.');
    $normalized = [];
    foreach ($postedItems as $item) {
        if (!is_array($item)) throw new InvalidArgumentException('بيانات المنتج التالف غير صالحة.');
        $name = trim(is_scalar($item['name'] ?? null) ? (string)$item['name'] : '');
        $rawPrice = $item['price'] ?? null;
        $reason = is_scalar($item['reason'] ?? null) ? trim((string)$item['reason']) : '';
        if ($name === '' || !is_numeric($rawPrice) || !is_finite((float)$rawPrice) || (float)$rawPrice < 0
            || !in_array($reason, ['damaged', 'expired', 'defective'], true)) {
            throw new InvalidArgumentException('أدخل اسم المنتج التالف وقيمته وسبباً صحيحاً.');
        }
        $link = $item['link'] ?? '';
        $notes = $item['notes'] ?? '';
        if (!is_scalar($link) || !is_scalar($notes)) throw new InvalidArgumentException('رابط المنتج أو ملاحظته غير صالحة.');
        $normalized[] = [
            'id' => max(0, (int)($item['id'] ?? 0)),
            'name' => $name,
            'link' => trim((string)$link),
            'price' => round((float)$rawPrice, 2),
            'reason' => $reason,
            'notes' => trim((string)$notes),
        ];
    }
    return $normalized;
}

function yaman_replace_order_edit_damaged_items(PDO $db, int $orderId, array $items): void
{
    if ($orderId < 1) throw new InvalidArgumentException('رقم الطلب غير صالح.');
    $items = yaman_normalize_order_edit_damaged_items($items);
    $db->prepare('DELETE FROM order_damaged_items WHERE order_id = ?')->execute([$orderId]);
    if (!$items) return;
    $insert = $db->prepare('INSERT INTO order_damaged_items (order_id, product_name, product_link, price, reason, notes) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($items as $item) {
        $insert->execute([$orderId, $item['name'], $item['link'], $item['price'], $item['reason'], $item['notes']]);
    }
}
