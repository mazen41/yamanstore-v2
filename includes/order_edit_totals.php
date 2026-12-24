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

function yaman_order_edit_financial_figures_changed(array $before, array $after): bool
{
    foreach (['subtotal_amount', 'automatic_discount_percentage', 'automatic_discount_amount', 'discount_amount', 'total_amount', 'tax_amount', 'final_amount', 'shipping_cost', 'additional_discount'] as $field) {
        if (abs((float)($before[$field] ?? 0) - (float)($after[$field] ?? 0)) > 0.009) return true;
    }
    return false;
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
function yaman_order_edit_subtotal_after_line_changes(float $storedSubtotal, array $originalItems, array $postedItems, array $damagedItems, bool $manualOverride = false, float $manualSubtotal = 0.0, bool $manualOrderLinesAuthoritative = false): float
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
        // A manual line created by raising عدد القطع lives inside the typed
        // order total (F4): its price is stored on the line but must not
        // move the subtotal on the save that creates it.
        elseif (empty($item['_manual_new'])) $delta += $lineTotal;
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
    // Manual order whose total lives at order level, not in its lines
    // (stored subtotal != sum of original line totals, e.g. a SKU-only line
    // with total 0 under a 100,000 order total): once the lines carry prices,
    // the line totals ARE the order total. Adding the delta on top of the
    // stale order-level total would double-count it (100,000 + 300,000).
    $originalLineSum = 0.0;
    foreach ($originalById as $item) $originalLineSum += round((float)($item['total_price'] ?? 0), 2);
    $postedLineSum = $delta + $originalLineSum;
    if ($manualOrderLinesAuthoritative && $originalItems && abs($storedSubtotal - $originalLineSum) > 0.01 && $postedLineSum > 0.009) {
        return round($postedLineSum, 2);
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
        if (is_numeric($rawPrice) && is_finite((float)$rawPrice) && (float)$rawPrice <= 0) {
            continue;
        }
        if ($name === '' || !is_numeric($rawPrice) || !is_finite((float)$rawPrice) || (float)$rawPrice <= 0
            || !in_array($reason, ['damaged', 'expired', 'defective'], true)) {
            throw new InvalidArgumentException('أدخل اسم المنتج التالف وقيمة أكبر من صفر وسبباً صحيحاً.');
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

function yaman_preserve_unposted_order_edit_damaged_items(array $postedItems, array $existingRows): array
{
    $postedIds = [];
    foreach ($postedItems as $item) {
        $id = (int)($item['id'] ?? 0);
        if ($id > 0) $postedIds[$id] = true;
    }
    foreach ($existingRows as $row) {
        $id = (int)($row['id'] ?? 0);
        if ($id < 1 || isset($postedIds[$id])) continue;
        $postedItems[] = [
            'id' => $id, 'name' => (string)($row['product_name'] ?? ''), 'link' => (string)($row['product_link'] ?? ''),
            'price' => (float)($row['price'] ?? 0), 'reason' => (string)($row['reason'] ?? 'damaged'),
            'notes' => (string)($row['notes'] ?? ''), 'source_item_id' => (int)($row['source_item_id'] ?? 0),
            'source_line_total' => (float)($row['source_line_total'] ?? 0),
            'source_original_total' => (float)($row['source_line_total'] ?? 0),
        ];
    }
    return $postedItems;
}

function yaman_replace_order_edit_damaged_items(PDO $db, int $orderId, array $items): void
{
    if ($orderId < 1) throw new InvalidArgumentException('رقم الطلب غير صالح.');
    $items = yaman_normalize_order_edit_damaged_items($items);
    $existingStmt = $db->prepare('SELECT id, product_name, product_link, price, reason, notes, source_item_id, source_line_total FROM order_damaged_items WHERE order_id = ? FOR UPDATE');
    $existingStmt->execute([$orderId]);
    $existingRows = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
    $existingById = [];
    foreach ($existingRows as $existing) $existingById[(int)$existing['id']] = $existing;
    foreach ($items as $item) {
        $id = (int)$item['id'];
        if ($id > 0 && !isset($existingById[$id])) throw new InvalidArgumentException('سطر التالف لا يتبع هذا الطلب. أعد تحميل الصفحة.');
    }
    if (!$items) return;
    $update = $db->prepare('UPDATE order_damaged_items SET product_name = ?, product_link = ?, price = ?, reason = ?, notes = ?, source_item_id = ?, source_line_total = ? WHERE id = ? AND order_id = ?');
    $insert = $db->prepare('INSERT INTO order_damaged_items (order_id, product_name, product_link, price, reason, notes, source_item_id, source_line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($items as $item) {
        if ((int)$item['id'] > 0) {
            $update->execute([$item['name'], $item['link'], $item['price'], $item['reason'], $item['notes'], $item['source_item_id'], $item['source_line_total'], $item['id'], $orderId]);
        } else {
            $insert->execute([$orderId, $item['name'], $item['link'], $item['price'], $item['reason'], $item['notes'], $item['source_item_id'], $item['source_line_total']]);
        }
    }
}

/** A pieces-raised row the admin never filled in: the template name
 *  "منتج يدوي" (or a still-blank manual_line row) with no SKU and no
 *  price. Such rows are dropped on save, never persisted and never a
 *  blocking error — persisted ones from earlier saves are dropped too,
 *  which deletes them from the order. A row carrying a SKU is a real
 *  product and is never a placeholder, even at a zero price. */
function yaman_order_edit_row_is_empty_placeholder(array $item): bool
{
    $name = trim((string)($item['name'] ?? ''));
    $sku = trim((string)($item['sku'] ?? $item['shein_sku'] ?? ''));
    if ($sku !== '') return false;
    foreach (['unit_price_sar', 'unit_price', 'total'] as $priceKey) {
        $value = $item[$priceKey] ?? null;
        if (is_numeric($value) && is_finite((float)$value) && (float)$value > 0) return false;
    }
    if ($name === 'منتج يدوي') return true;
    return $name === '' && !empty($item['manual_line']);
}

/** عدد القطع after placeholder rows are dropped: the pieces of the rows
 *  that remain (plus any flat-order baseline with no stored lines). */
function yaman_order_edit_pieces_of_kept_rows(array $keptItems, int $flatBaselinePieces = 0): int
{
    $pieces = max(0, $flatBaselinePieces);
    foreach ($keptItems as $item) {
        $pieces += max(1, (int)($item['quantity'] ?? 1));
    }
    return $pieces;
}
