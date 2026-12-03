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

function yaman_order_edit_calculate_line_total(mixed $unitPrice, int $quantity, string $currency = 'YER', float $sarYerRate = 1.0): float
{
    if (!is_numeric($unitPrice) || !is_finite((float)$unitPrice) || (float)$unitPrice < 0 || $quantity < 1) {
        throw new InvalidArgumentException('سعر المنتج أو كميته غير صالح.');
    }
    $currency = strtoupper($currency);
    if ($currency === 'SAR') {
        if (!is_finite($sarYerRate) || $sarYerRate <= 0) throw new InvalidArgumentException('سعر الصرف المحفوظ غير صالح.');
        $unitPrice = round((float)$unitPrice * $sarYerRate, 2);
    } elseif ($currency !== 'YER') {
        throw new InvalidArgumentException('عملة سعر المنتج غير مدعومة.');
    }
    return round((float)$unitPrice * $quantity, 2);
}

/** Apply only changed item-line values to the saved order subtotal. Manual orders
 * can have unpriced lines, so their stored subtotal remains the base value. */
function yaman_order_edit_subtotal_after_line_changes(float $storedSubtotal, array $originalItems, array $postedItems, array $damagedItems, bool $manualOverride = false, float $manualSubtotal = 0.0): float
{
    if ($manualOverride) return round($manualSubtotal, 2);
    $originalById = [];
    foreach ($originalItems as $item) $originalById[(int)($item['id'] ?? 0)] = $item;
    $postedById = [];
    $delta = 0.0;
    foreach ($postedItems as $item) {
        $id = (int)($item['id'] ?? 0);
        $lineTotal = round((float)($item['total'] ?? 0), 2);
        if ($id > 0) $postedById[$id] = $lineTotal;
        else $delta += $lineTotal;
    }
    $transferred = [];
    foreach ($damagedItems as $item) {
        $id = (int)($item['source_item_id'] ?? 0);
        if ($id > 0 && isset($originalById[$id])) {
            $transferred[$id] = true;
            $delta += round((float)($item['source_line_total'] ?? 0), 2) - round((float)($originalById[$id]['total_price'] ?? 0), 2);
        }
    }
    foreach ($originalById as $id => $item) {
        $originalTotal = round((float)($item['total_price'] ?? 0), 2);
        if (array_key_exists($id, $postedById)) $delta += $postedById[$id] - $originalTotal;
        elseif (!isset($transferred[$id])) $delta -= $originalTotal;
    }
    return round($storedSubtotal + $delta, 2);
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
            'source_item_id' => max(0, (int)($item['source_item_id'] ?? 0)),
            'source_line_total' => is_numeric($item['source_line_total'] ?? null) && is_finite((float)$item['source_line_total'])
                ? max(0.0, round((float)$item['source_line_total'], 2)) : 0.0,
            'source_original_total' => is_numeric($item['source_original_total'] ?? null) && is_finite((float)$item['source_original_total'])
                ? max(0.0, round((float)$item['source_original_total'], 2)) : 0.0,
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
    $insert = $db->prepare('INSERT INTO order_damaged_items (order_id, product_name, product_link, price, reason, notes, source_item_id, source_line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($items as $item) {
        $insert->execute([$orderId, $item['name'], $item['link'], $item['price'], $item['reason'], $item['notes'], $item['source_item_id'], $item['source_line_total']]);
    }
}
