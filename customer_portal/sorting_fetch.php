<?php
// Retired: legacy delegate sorting. Delegates use customer_portal/delegate_sorting/.
http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit('غير مصرح');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/shein_cart_session.php';
require_once __DIR__ . '/delegate_sort_helpers.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$body = json_decode(file_get_contents('php://input'), true) ?: [];
$delegate = yaman_delegate_auth($db, true, (string)($body['token'] ?? ''));
$linkId = (int)($body['link_id'] ?? 0);
$linkStmt = $db->prepare(
    'SELECT l.id, l.delegate_customer_id
     FROM delegate_customer_links l
     JOIN delegate_customers c ON c.id = l.delegate_customer_id
     WHERE l.id = ? AND c.delegate_customer_id = ? LIMIT 1'
);
$linkStmt->execute([$linkId, (int)$delegate['id']]);
$link = $linkStmt->fetch(PDO::FETCH_ASSOC);
if (!$link) {
    yaman_delegate_json(['success' => false, 'message' => 'رابط السلة غير موجود'], 404);
}

if (!empty($body['fetch_error'])) {
    $message = mb_substr(trim((string)$body['fetch_error']), 0, 1000);
    $fetchedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $stmt = $db->prepare(
        "UPDATE delegate_customer_links
         SET last_fetched_at = ?, fetch_status = 'error', fetch_message = ? WHERE id = ?"
    );
    $stmt->execute([$fetchedAt, $message, $linkId]);
    yaman_delegate_json(['success' => true, 'message' => $message]);
}

$entry = yaman_shein_get_import(
    trim((string)($body['import_token'] ?? '')),
    'portal',
    (int)$delegate['id']
);
if (!$entry) {
    yaman_delegate_json(['success' => false, 'message' => 'انتهت صلاحية بيانات الجلب؛ أعد جلب السلة'], 422);
}

$cart = $entry['cart'];
$products = $cart['items'] ?? [];
if (!is_array($products)) {
    yaman_delegate_json(['success' => false, 'message' => 'بيانات السلة غير صالحة'], 422);
}

try {
    // Use the same canonical quantity and price normalization as the admin SHEIN import.
    $exchangeRate = (float)($cart['exchange_rate_sar_yer'] ?? 0);
    if (!is_finite($exchangeRate) || $exchangeRate <= 0) {
        $rateStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
        $rateStmt->execute();
        $exchangeRate = (float)$rateStmt->fetchColumn();
    }
    $normalized = yaman_shein_recalculate_items($products, $exchangeRate)['items'];
    $customerId = (int)$link['delegate_customer_id'];
    $fetchedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    $db->beginTransaction();
    $existingStmt = $db->prepare(
        'SELECT id, sku, is_sorted FROM delegate_sort_items
         WHERE delegate_customer_id = ? AND link_id = ? ORDER BY id FOR UPDATE'
    );
    $existingStmt->execute([$customerId, $linkId]);
    $existing = $existingStmt->fetchAll(PDO::FETCH_ASSOC);

    $sortedSkus = [];
    $unsortedBySku = [];
    $unsortedWithoutSku = [];
    foreach ($existing as $item) {
        $sku = trim((string)($item['sku'] ?? ''));
        $key = $sku === '' ? '' : mb_strtolower($sku, 'UTF-8');
        if ((int)$item['is_sorted'] === 1) {
            if ($key !== '') $sortedSkus[$key] = true;
            continue;
        }
        if ($key === '') {
            $unsortedWithoutSku[] = (int)$item['id'];
        } else {
            $unsortedBySku[$key][] = (int)$item['id'];
        }
    }

    $update = $db->prepare(
        'UPDATE delegate_sort_items
         SET sku = ?, name = ?, image_url = ?, unit_price = ?, qty = ?
         WHERE id = ? AND delegate_customer_id = ? AND link_id = ? AND is_sorted = 0'
    );
    $insert = $db->prepare(
        'INSERT INTO delegate_sort_items
         (delegate_customer_id, link_id, sku, name, image_url, unit_price, qty)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $usedIds = [];
    $seenIncoming = [];
    foreach ($normalized as $product) {
        if (!is_array($product)) continue;
        $sku = trim((string)($product['goods_sn'] ?? $product['sku'] ?? ''));
        $key = $sku === '' ? '' : mb_strtolower($sku, 'UTF-8');

        // Sorted rows are immutable during refetch; their SKU must not be re-added as unsorted.
        if ($key !== '' && isset($sortedSkus[$key])) continue;
        if ($key !== '' && isset($seenIncoming[$key])) continue;
        if ($key !== '') $seenIncoming[$key] = true;

        $name = trim((string)($product['title'] ?? $product['name'] ?? ''));
        if ($name === '') continue;
        $quantity = filter_var(
            $product['quantity'] ?? $product['qty'] ?? $product['item_count'] ?? 1,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 10000]]
        );
        $price = $product['unit_price_sar'] ?? null;
        if ($quantity === false || ($price !== null && (!is_numeric($price) || (float)$price < 0))) {
            throw new RuntimeException('بيانات كمية أو سعر المنتج غير صالحة');
        }
        $price = $price === null ? null : round((float)$price, 2);
        $image = trim((string)($product['image_url'] ?? '')) ?: null;

        if ($key !== '' && !empty($unsortedBySku[$key])) {
            $itemId = array_shift($unsortedBySku[$key]);
            $update->execute([$sku, $name, $image, $price, (int)$quantity, $itemId, $customerId, $linkId]);
            $usedIds[$itemId] = true;
        } elseif ($key === '' && $unsortedWithoutSku) {
            $itemId = array_shift($unsortedWithoutSku);
            $update->execute([$sku ?: null, $name, $image, $price, (int)$quantity, $itemId, $customerId, $linkId]);
            $usedIds[$itemId] = true;
        } else {
            $insert->execute([$customerId, $linkId, $sku ?: null, $name, $image, $price, (int)$quantity]);
            $usedIds[(int)$db->lastInsertId()] = true;
        }
    }

    // Remove only stale unsorted rows that were not present in the refreshed basket.
    $delete = $db->prepare(
        'DELETE FROM delegate_sort_items
         WHERE id = ? AND delegate_customer_id = ? AND link_id = ? AND is_sorted = 0'
    );
    foreach ($existing as $item) {
        $itemId = (int)$item['id'];
        if ((int)$item['is_sorted'] === 0 && !isset($usedIds[$itemId])) {
            $delete->execute([$itemId, $customerId, $linkId]);
        }
    }

    $totalQuantity = array_sum(array_map(static fn($item) => (int)$item['quantity'], $normalized));
    $updateLink = $db->prepare(
        "UPDATE delegate_customer_links
         SET last_fetched_at = ?, fetch_status = 'success', fetch_message = ? WHERE id = ?"
    );
    $updateLink->execute([$fetchedAt, 'تم جلب البيانات بنجاح', $linkId]);
    $db->commit();

    yaman_delegate_json([
        'success' => true,
        'message' => 'تم جلب البيانات بنجاح',
        'item_count' => $totalQuantity,
        'counts' => yaman_delegate_counts($db, $customerId),
        'last_fetched_at' => yaman_delegate_cairo_datetime($fetchedAt),
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $fetchedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $stmt = $db->prepare(
        "UPDATE delegate_customer_links
         SET last_fetched_at = ?, fetch_status = 'error', fetch_message = ? WHERE id = ?"
    );
    $stmt->execute([$fetchedAt, 'فشل حفظ بيانات السلة؛ لم يتم استبدال المنتجات', $linkId]);
    error_log('Delegate SHEIN fetch persistence error: ' . $e->getMessage());
    yaman_delegate_json(['success' => false, 'message' => 'فشل حفظ بيانات السلة؛ لم يتم استبدال المنتجات'], 500);
}
