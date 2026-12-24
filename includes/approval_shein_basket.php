<?php
declare(strict_types=1);

// Helpers for the admin approval page: the SHEIN basket is fetched there and the
// fetched products are stored on the approval's own item rows, so approve turns
// them into order lines through the existing stored-SHEIN path.

const YAMAN_SHEIN_BASKET_HOSTS = ['onelink.shein.com', 'm.shein.com', 'ar.shein.com'];

function yaman_shein_basket_url_allowed(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && in_array(strtolower((string)($parts['host'] ?? '')), YAMAN_SHEIN_BASKET_HOSTS, true);
}

/**
 * True only when the link really is a shared SHEIN cart.
 *
 * A plain SHEIN product/store link (ar.shein.com/...-p-123.html,
 * m.shein.com/...) is not a cart: portal orders carry a free-text link, and
 * treating every SHEIN host as a basket made normal portal orders
 * un-approvable without a fetch that could never succeed. Shared carts come
 * as onelink.shein.com links (or a /cart/share landing URL).
 */
function yaman_shein_is_cart_url(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host === 'onelink.shein.com') {
        return true;
    }
    if (!in_array($host, YAMAN_SHEIN_BASKET_HOSTS, true)) {
        return false;
    }
    $path = strtolower((string)($parts['path'] ?? ''));
    if (str_contains($path, '/cart/share') || str_contains($path, '/share/cart')) {
        return true;
    }
    parse_str((string)($parts['query'] ?? ''), $query);
    return isset($query['shc']) && (string)$query['shc'] !== '';
}

/** First real SHEIN cart link on an approval, or '' when it has none. */
function yaman_approval_basket_link(array $rows): string
{
    foreach ($rows as $row) {
        foreach (['product_link', 'additional_link'] as $col) {
            $link = trim((string)($row[$col] ?? ''));
            if ($link !== '' && yaman_shein_is_cart_url($link)) {
                return $link;
            }
        }
    }
    return '';
}

function yaman_approval_has_shein_rows(array $rows): bool
{
    foreach ($rows as $row) {
        if (!empty($row['shein_sku'])) {
            return true;
        }
    }
    return false;
}

/**
 * Replaces the fetched SHEIN product rows of a pending approval.
 *
 * Portal manual lines (is_manual_line = 1) are kept as they are. The approved
 * total of the replaced rows is split across the fetched products by YER value
 * (quantity x unit price), so the approval total does not change. If the
 * approval has no approved total yet, the fetched YER values are used.
 * Every fetched product is stored, even when its quantity differs from the
 * customer's declared piece count.
 *
 * @return int number of product rows stored
 */
function yaman_approval_store_shein_items(PDO $db, int $approvalId, array $cartItems, string $basketLink, float $exchangeRate): int
{
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $existingStmt = $db->prepare('SELECT id, item_count, total, is_manual_line FROM order_approval_items WHERE approval_id = ?');
        $existingStmt->execute([$approvalId]);
        $approvedTotal = 0.0;
        $enteredPieces = 0;
        $hasNonManualRows = false;
        foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (empty($row['is_manual_line'])) {
                $hasNonManualRows = true;
                $approvedTotal += (float)$row['total'];
                $enteredPieces += max(1, (int)($row['item_count'] ?? 1));
            }
        }
        $approvedTotal = round($approvedTotal, 2);

        $lines = [];
        $weightSum = 0.0;
        foreach (array_values($cartItems) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = max(1, (int)($item['quantity'] ?? 1));
            $unitSar = round(max(0.0, (float)($item['unit_price_sar'] ?? 0)), 2);
            $unitYer = round(max(0.0, (float)($item['unit_price_yer'] ?? 0)), 2);
            if ($unitYer <= 0 && $exchangeRate > 0) {
                $unitYer = round($unitSar * $exchangeRate, 2);
            }
            $weight = round($unitYer * $qty, 2);
            $weightSum += $weight;
            $lines[] = ['item' => $item, 'qty' => $qty, 'unit_sar' => $unitSar, 'unit_yer' => $unitYer, 'weight' => $weight];
        }
        if ($lines === []) {
            throw new RuntimeException('لا توجد منتجات في السلة المجلوبة.');
        }

        $pool = $approvedTotal > 0 ? $approvedTotal : round($weightSum, 2);
        $allocated = 0.0;
        $lastIndex = count($lines) - 1;
        foreach ($lines as $i => $line) {
            if ($i === $lastIndex) {
                $share = round($pool - $allocated, 2);
            } else {
                $share = $weightSum > 0 ? round($pool * $line['weight'] / $weightSum, 2) : 0.0;
                $allocated += $share;
            }
            $lines[$i]['share'] = $share;
        }

        $db->prepare('DELETE FROM order_approval_items WHERE approval_id = ? AND is_manual_line = 0')
            ->execute([$approvalId]);

        // The approval card shows the amber "quantity missing from link"
        // hint after the fetch reloads the page, so the flag must persist.
        $hasQtyAvailableColumn = false;
        try {
            $colStmt = $db->query("SHOW COLUMNS FROM order_approval_items LIKE 'shein_quantity_available'");
            $hasQtyAvailableColumn = (bool)$colStmt->fetch(PDO::FETCH_ASSOC);
            if (!$hasQtyAvailableColumn) {
                $db->exec('ALTER TABLE order_approval_items ADD COLUMN shein_quantity_available TINYINT(1) NOT NULL DEFAULT 1 AFTER shein_short_note');
                $hasQtyAvailableColumn = true;
            }
        } catch (Throwable $qtyColumnError) {
            error_log('Could not ensure shein_quantity_available column: ' . $qtyColumnError->getMessage());
        }
        $insert = $db->prepare('
            INSERT INTO order_approval_items
            (approval_id, product_link, additional_link, shein_sku, shein_product_name, shein_image_url,
             shein_color, shein_size, shein_details, shein_store_name, shein_short_note, is_manual_line,'
             . ($hasQtyAvailableColumn ? ' shein_quantity_available,' : '') . '
             unit_price_sar, shein_imported_unit_price_sar, shein_original_unit_price_sar, unit_price_yer,
             item_count, total, notes)
            VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, 0,'
             . ($hasQtyAvailableColumn ? ' ?,' : '') . ' ?, ?, ?, ?, ?, ?, \'\')
        ');
        foreach ($lines as $i => $line) {
            $item = $line['item'];
            $sku = trim((string)($item['goods_sn'] ?? '')) ?: ('SHEIN-' . ($i + 1));
            $importedSar = isset($item['imported_unit_price_sar']) ? (float)$item['imported_unit_price_sar'] : $line['unit_sar'];
            $originalSar = isset($item['original_unit_price_sar']) ? (float)$item['original_unit_price_sar'] : null;
            $insert->execute([
                $approvalId,
                $basketLink,
                $sku,
                mb_substr(trim((string)($item['title'] ?? '')), 0, 255, 'UTF-8') ?: ('SHEIN SKU ' . $sku),
                mb_substr(trim((string)($item['image_url'] ?? '')), 0, 500, 'UTF-8') ?: null,
                mb_substr(trim((string)($item['color'] ?? '')), 0, 255, 'UTF-8') ?: null,
                mb_substr(trim((string)($item['size'] ?? '')), 0, 255, 'UTF-8') ?: null,
                mb_substr(trim((string)($item['attributes'] ?? '')), 0, 500, 'UTF-8') ?: null,
                mb_substr(trim((string)($item['seller_name'] ?? '')), 0, 255, 'UTF-8') ?: null,
                mb_substr(trim((string)($item['short_note'] ?? '')), 0, 255, 'UTF-8') ?: null,
                ...($hasQtyAvailableColumn ? [(isset($item['quantity_available']) && $item['quantity_available'] === false) ? 0 : 1] : []),
                $line['unit_sar'],
                $importedSar,
                $originalSar,
                $line['unit_yer'],
                $line['qty'],
                round((float)$line['share'], 2),
            ]);
        }

        $fetchedPieces = array_sum(array_map(static fn(array $l): int => (int)$l['qty'], $lines));
        if ($hasNonManualRows && $enteredPieces > $fetchedPieces) {
            $extraPieces = $enteredPieces - $fetchedPieces;
            $extraStmt = $db->prepare('
                INSERT INTO order_approval_items (approval_id, product_link, additional_link, item_count, total, notes, is_manual_line)
                VALUES (?, ?, NULL, ?, 0.00, \'\', 0)
            ');
            $extraStmt->execute([$approvalId, $basketLink, $extraPieces]);
        }

        $db->prepare('UPDATE order_approvals SET shein_exchange_rate_sar_yer = ? WHERE id = ?')
            ->execute([$exchangeRate, $approvalId]);

        if ($own) {
            $db->commit();
        }
        return count($lines);
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
