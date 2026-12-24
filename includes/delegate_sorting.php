<?php
declare(strict_types=1);

/**
 * Delegate Sorting subsystem: shared logic.
 *
 * Independent from Yaman accounting. Nothing here writes to customer_orders,
 * order_approvals, journals, balances, payments, coupons or shipping.
 * Tables: delegate_clients, delegate_orders, delegate_order_items, delegate_sorting_log.
 * Every delegate-side query is scoped to the logged-in delegate (customers.id).
 */

function ds_h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function ds_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Returns the active delegate customer for a portal token, or null. */
function ds_auth_delegate(PDO $db, string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $stmt = $db->prepare('SELECT id, name, portal_token, is_active, is_sorting_delegate FROM customers WHERE portal_token = ? LIMIT 1');
    $stmt->execute([$token]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer || (int)$customer['is_active'] !== 1 || (int)$customer['is_sorting_delegate'] !== 1) {
        return null;
    }
    return $customer;
}

function ds_normalize_phone(?string $phone): ?string
{
    $clean = preg_replace('/\s+/', '', trim((string)$phone));
    return ($clean === null || $clean === '') ? null : $clean;
}

/** Client row only if it belongs to this delegate. */
function ds_get_client(PDO $db, int $ownerId, int $clientId): ?array
{
    if ($ownerId < 1 || $clientId < 1) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM delegate_clients WHERE id = ? AND delegate_customer_id = ? LIMIT 1');
    $stmt->execute([$clientId, $ownerId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Clients of one delegate with order counters.
 * @return array<int, array<string, mixed>>
 */
function ds_list_clients(PDO $db, int $ownerId, string $search = ''): array
{
    $params = [$ownerId];
    $where = 'c.delegate_customer_id = ?';
    $needle = trim($search);
    if ($needle !== '') {
        $where .= ' AND (c.name LIKE ? OR COALESCE(c.phone, \'\') LIKE ?)';
        $like = '%' . $needle . '%';
        $params[] = $like;
        $params[] = $like;
    }
    $stmt = $db->prepare("
        SELECT c.id, c.name, c.phone, c.notes, c.is_active, c.created_at, c.updated_at,
               COUNT(o.id) AS orders_count,
               COALESCE(SUM(o.pieces), 0) AS pieces,
               COALESCE(SUM(s.sorted_count), 0) AS sorted_pieces,
               MAX(o.created_at) AS last_order_at
        FROM delegate_clients c
        LEFT JOIN delegate_orders o ON o.delegate_client_id = c.id
        LEFT JOIN (
            SELECT delegate_order_id, SUM(CASE WHEN is_sorted = 1 THEN qty ELSE 0 END) AS sorted_count
            FROM delegate_order_items GROUP BY delegate_order_id
        ) s ON s.delegate_order_id = o.id
        WHERE $where
        GROUP BY c.id
        ORDER BY c.is_active DESC, c.name ASC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Creates or updates a client. Returns ['ok' => true, 'id' => int] or ['ok' => false, 'message' => Arabic].
 */
function ds_save_client(PDO $db, int $ownerId, array $input, ?int $clientId = null): array
{
    $name = trim((string)($input['name'] ?? ''));
    $phone = ds_normalize_phone($input['phone'] ?? null);
    $notes = trim((string)($input['notes'] ?? ''));
    if ($name === '') {
        return ['ok' => false, 'message' => 'اسم العميل مطلوب.'];
    }
    if (mb_strlen($name, 'UTF-8') > 150) {
        return ['ok' => false, 'message' => 'اسم العميل طويل جدًا (150 حرفًا كحد أقصى).'];
    }
    if ($phone !== null && !preg_match('/^\+?[0-9]{6,20}$/', $phone)) {
        return ['ok' => false, 'message' => 'رقم الهاتف غير صحيح؛ استخدم أرقامًا فقط، ويمكن أن يبدأ بـ +.'];
    }
    if ($clientId !== null && ds_get_client($db, $ownerId, $clientId) === null) {
        return ['ok' => false, 'message' => 'غير مصرح: هذا العميل ليس ضمن عملائك.'];
    }

    if ($phone !== null) {
        $dupStmt = $db->prepare('SELECT id FROM delegate_clients WHERE delegate_customer_id = ? AND phone = ? AND id <> ? LIMIT 1');
        $dupStmt->execute([$ownerId, $phone, $clientId ?? 0]);
        if ($dupStmt->fetchColumn()) {
            return ['ok' => false, 'message' => 'يوجد عميل آخر بنفس رقم الهاتف في قائمتك.'];
        }
    }

    try {
        if ($clientId === null) {
            $stmt = $db->prepare('INSERT INTO delegate_clients (delegate_customer_id, name, phone, notes, is_active) VALUES (?, ?, ?, ?, 1)');
            $stmt->execute([$ownerId, $name, $phone, $notes !== '' ? $notes : null]);
            return ['ok' => true, 'id' => (int)$db->lastInsertId()];
        }
        $stmt = $db->prepare('UPDATE delegate_clients SET name = ?, phone = ?, notes = ? WHERE id = ? AND delegate_customer_id = ?');
        $stmt->execute([$name, $phone, $notes !== '' ? $notes : null, $clientId, $ownerId]);
        return ['ok' => true, 'id' => $clientId];
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            return ['ok' => false, 'message' => 'يوجد عميل آخر بنفس رقم الهاتف في قائمتك.'];
        }
        throw $e;
    }
}

/** Activate or deactivate a client. */
function ds_set_client_active(PDO $db, int $ownerId, int $clientId, bool $active): bool
{
    if (ds_get_client($db, $ownerId, $clientId) === null) {
        return false;
    }
    $stmt = $db->prepare('UPDATE delegate_clients SET is_active = ? WHERE id = ? AND delegate_customer_id = ?');
    $stmt->execute([$active ? 1 : 0, $clientId, $ownerId]);
    return true;
}

/**
 * Hard-deletes a delegate client and all of their orders, items, and sorting logs
 * in a single transaction so no orphan orders remain.
 */
function ds_delete_client(PDO $db, int $ownerId, int $clientId): array
{
    $client = ds_get_client($db, $ownerId, $clientId);
    if ($client === null) {
        return ['ok' => false, 'message' => 'غير مصرح: هذا العميل ليس ضمن عملائك.', 'status' => 403];
    }
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $orderIdsStmt = $db->prepare('SELECT id FROM delegate_orders WHERE delegate_customer_id = ? AND delegate_client_id = ?');
        $orderIdsStmt->execute([$ownerId, $clientId]);
        $orderIds = array_map('intval', $orderIdsStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($orderIds !== []) {
            $marks = implode(',', array_fill(0, count($orderIds), '?'));
            $db->prepare("DELETE FROM delegate_sorting_log WHERE delegate_customer_id = ? AND delegate_order_item_id IN (SELECT id FROM delegate_order_items WHERE delegate_order_id IN ($marks))")
                ->execute(array_merge([$ownerId], $orderIds));
            $db->prepare("DELETE FROM delegate_order_items WHERE delegate_order_id IN ($marks)")
                ->execute($orderIds);
            $db->prepare("DELETE FROM delegate_orders WHERE delegate_customer_id = ? AND id IN ($marks)")
                ->execute(array_merge([$ownerId], $orderIds));
        }
        $db->prepare('DELETE FROM delegate_clients WHERE id = ? AND delegate_customer_id = ?')
            ->execute([$clientId, $ownerId]);
        if ($own) {
            $db->commit();
        }
        return ['ok' => true, 'status' => 200, 'deleted_orders' => count($orderIds)];
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('delegate client delete failed: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'تعذر حذف العميل؛ حاول مرة أخرى.', 'status' => 500];
    }
}

/**
 * Paginates an in-memory array safely.
 * @return array{items: array<int, mixed>, page: int, per_page: int, total: int, total_pages: int}
 */
function ds_paginate(array $rows, int $page, int $perPage = 20): array
{
    $perPage = max(1, $perPage);
    $total = count($rows);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $totalPages));
    $offset = ($page - 1) * $perPage;
    return [
        'items' => array_slice($rows, $offset, $perPage),
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'total_pages' => $totalPages,
    ];
}

/**
 * Lists all orders for a delegate across all clients, with sorting progress (no prices).
 * @return array<int, array<string, mixed>>
 */
function ds_list_orders(PDO $db, int $ownerId, string $search = ''): array
{
    $params = [$ownerId];
    $where = 'o.delegate_customer_id = ?';
    $needle = trim($search);
    if ($needle !== '') {
        $where .= ' AND (o.order_number LIKE ? OR c.name LIKE ? OR COALESCE(c.phone, \'\') LIKE ?)';
        $like = '%' . $needle . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $stmt = $db->prepare("
        SELECT o.id, o.delegate_client_id, o.order_number, o.pieces, o.created_at, o.shein_link,
               c.name AS client_name, c.phone AS client_phone,
               COUNT(i.id) AS lines_count,
               COALESCE(SUM(CASE WHEN i.is_sorted = 1 THEN 1 ELSE 0 END), 0) AS sorted_lines,
               COALESCE(SUM(CASE WHEN i.is_sorted = 1 THEN i.qty ELSE 0 END), 0) AS sorted_pieces
        FROM delegate_orders o
        JOIN delegate_clients c ON c.id = o.delegate_client_id AND c.delegate_customer_id = o.delegate_customer_id
        LEFT JOIN delegate_order_items i ON i.delegate_order_id = o.id
        WHERE $where
        GROUP BY o.id
        ORDER BY o.id DESC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Order row only if it belongs to this delegate. */
function ds_get_order(PDO $db, int $ownerId, int $orderId): ?array
{
    if ($ownerId < 1 || $orderId < 1) {
        return null;
    }
    $stmt = $db->prepare('
        SELECT o.*, c.name AS client_name, c.phone AS client_phone
        FROM delegate_orders o
        JOIN delegate_clients c ON c.id = o.delegate_client_id
        WHERE o.id = ? AND o.delegate_customer_id = ?
        LIMIT 1
    ');
    $stmt->execute([$orderId, $ownerId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Sorting state of an order: none | partial | complete. */
function ds_order_state(int $totalLines, int $sortedLines): string
{
    if ($sortedLines <= 0) {
        return 'none';
    }
    return $sortedLines >= $totalLines ? 'complete' : 'partial';
}

/**
 * Creates a delegate order and all its lines in ONE transaction.
 * $cart is the SHEIN import entry's cart (already recalculated by the fetch endpoint).
 * Returns ['ok' => true, 'id' => int, 'order_number' => string] or ['ok' => false, 'message' => Arabic].
 */
function ds_create_order(PDO $db, int $ownerId, int $clientId, string $sheinLink, string $extraLink, array $cart): array
{
    $client = ds_get_client($db, $ownerId, $clientId);
    if ($client === null || (int)$client['is_active'] !== 1) {
        return ['ok' => false, 'message' => 'العميل غير صالح أو غير نشط.'];
    }
    $items = is_array($cart['items'] ?? null) ? array_values($cart['items']) : [];
    if ($items === []) {
        return ['ok' => false, 'message' => 'لا توجد منتجات في السلة؛ اجلب السلة أولًا.'];
    }
    $rate = (float)($cart['exchange_rate_sar_yer'] ?? 0);
    if (!is_finite($rate) || $rate <= 0) {
        return ['ok' => false, 'message' => 'سعر الصرف غير مضبوط في إعدادات النظام.'];
    }

    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $pieces = 0;
        $totalYer = 0.0;
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = max(1, (int)($item['quantity'] ?? 1));
            $sar = round(max(0.0, (float)($item['unit_price_sar'] ?? 0)), 2);
            $yer = round(max(0.0, (float)($item['unit_price_yer'] ?? 0)), 2);
            if ($yer <= 0 && $sar > 0) {
                $yer = round($sar * $rate, 2);
            }
            $pieces += $qty;
            $totalYer += $yer * $qty;
            $lines[] = [
                'name' => mb_substr(trim((string)($item['title'] ?? '')), 0, 255, 'UTF-8') ?: 'منتج بدون اسم',
                'sku' => mb_substr(trim((string)($item['goods_sn'] ?? '')), 0, 100, 'UTF-8'),
                'image' => mb_substr(trim((string)($item['image_url'] ?? '')), 0, 500, 'UTF-8') ?: null,
                'variant' => mb_substr(trim(implode(' / ', array_filter([(string)($item['color'] ?? ''), (string)($item['size'] ?? '')]))), 0, 255, 'UTF-8') ?: null,
                'qty' => $qty,
                'sar' => $sar,
                'yer' => $yer,
            ];
        }
        if ($lines === []) {
            throw new RuntimeException('no lines');
        }

        $tmpNumber = 'TMP-' . bin2hex(random_bytes(8));
        $db->prepare('INSERT INTO delegate_orders (delegate_customer_id, delegate_client_id, order_number, shein_link, extra_link, pieces, total_yer, exchange_rate) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ownerId, $clientId, $tmpNumber, $sheinLink, $extraLink !== '' ? $extraLink : null, $pieces, round($totalYer, 2), $rate]);
        $orderId = (int)$db->lastInsertId();
        $orderNumber = 'DO-' . $orderId;
        $db->prepare('UPDATE delegate_orders SET order_number = ? WHERE id = ?')->execute([$orderNumber, $orderId]);

        $itemStmt = $db->prepare('INSERT INTO delegate_order_items (delegate_order_id, product_name, sku, image_url, variant, qty, price_sar, price_yer) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($lines as $line) {
            $itemStmt->execute([$orderId, $line['name'], $line['sku'], $line['image'], $line['variant'], $line['qty'], $line['sar'], $line['yer']]);
        }

        if ($own) {
            $db->commit();
        }
        return ['ok' => true, 'id' => $orderId, 'order_number' => $orderNumber];
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('delegate order create failed: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'تعذر حفظ الطلب؛ لم يُحفظ أي منتج. حاول مرة أخرى.'];
    }
}

/** Hard delete: order row, its lines and sorting-log records, sorted or not.
 * Delegate orders carry no payments or journal entries (independent subsystem). */
function ds_delete_order(PDO $db, int $ownerId, int $orderId): array
{
    $order = ds_get_order($db, $ownerId, $orderId);
    if ($order === null) {
        return ['ok' => false, 'message' => 'غير مصرح: هذا الطلب ليس ضمن طلباتك.', 'status' => 403];
    }
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $db->prepare('DELETE FROM delegate_sorting_log WHERE delegate_customer_id = ? AND delegate_order_item_id IN (SELECT id FROM delegate_order_items WHERE delegate_order_id = ?)')
            ->execute([$ownerId, $orderId]);
        $db->prepare('DELETE FROM delegate_order_items WHERE delegate_order_id = ?')->execute([$orderId]);
        $db->prepare('DELETE FROM delegate_orders WHERE id = ? AND delegate_customer_id = ?')->execute([$orderId, $ownerId]);
        if ($own) {
            $db->commit();
        }
        return ['ok' => true, 'status' => 200];
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Admin sorting: marks lines as sorted (or unsorted). Atomic per line:
 * the UPDATE only matches a line whose state actually changes, and the log row
 * is written only when that UPDATE changed one row. Re-sorting is a no-op.
 *
 * @param int[] $itemIds
 * @return array{changed: int, skipped: int}
 */
/**
 * Delegate self-sort: marks the delegate's own order lines sorted or unsorted.
 * Each line is checked against $ownerId; lines of other delegates are skipped.
 * Every change is logged in delegate_sorting_log with actor_type 'delegate'.
 */
function ds_set_items_sorted(PDO $db, int $ownerId, array $itemIds, bool $sorted): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id) => $id > 0)));
    $changed = 0;
    $skipped = 0;
    if ($ids === []) {
        return ['changed' => 0, 'skipped' => 0];
    }
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $lookup = $db->prepare('SELECT i.id, i.sku, o.delegate_customer_id, o.delegate_client_id
                                FROM delegate_order_items i JOIN delegate_orders o ON o.id = i.delegate_order_id
                                WHERE i.id = ? AND o.delegate_customer_id = ?');
        foreach ($ids as $id) {
            $lookup->execute([$id, $ownerId]);
            $row = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $skipped++;
                continue;
            }
            if ($sorted) {
                $upd = $db->prepare('UPDATE delegate_order_items SET is_sorted = 1, sorted_at = NOW(), sorted_by = NULL, unsorted_at = NULL WHERE id = ? AND is_sorted = 0');
            } else {
                $upd = $db->prepare('UPDATE delegate_order_items SET is_sorted = 0, unsorted_at = NOW() WHERE id = ? AND is_sorted = 1');
            }
            $upd->execute([$id]);
            if ($upd->rowCount() !== 1) {
                $skipped++;
                continue;
            }
            $db->prepare("INSERT INTO delegate_sorting_log (delegate_order_item_id, action, actor_type, admin_user_id, delegate_customer_id, client_id, sku) VALUES (?, ?, 'delegate', NULL, ?, ?, ?)")
                ->execute([$id, $sorted ? 'sort' : 'unsort', (int)$row['delegate_customer_id'], (int)$row['delegate_client_id'], (string)$row['sku']]);
            $changed++;
        }
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return ['changed' => $changed, 'skipped' => $skipped];
}

/**
 * Delegate scan: every line of THIS delegate (across his clients and orders) whose SKU matches.
 * Scoped by delegate_customer_id on every join; never returns another delegate's or a system order.
 */
/**
 * Same normalization as the admin scanner: trim, strip all whitespace, uppercase.
 * Used for the scanned/typed value and compared with UPPER(TRIM(stored sku)), so the match
 * does not depend on the database collation.
 */
function ds_normalize_sku(string $sku): string
{
    return mb_strtoupper((string)preg_replace('/\s+/u', '', trim($sku)), 'UTF-8');
}

function ds_list_owned_skus(PDO $db, int $ownerId): array
{
    if ($ownerId < 1) {
        return [];
    }
    $stmt = $db->prepare("
        SELECT DISTINCT UPPER(TRIM(i.sku)) AS sku
        FROM delegate_order_items i
        JOIN delegate_orders o ON o.id = i.delegate_order_id AND o.delegate_customer_id = ?
        WHERE TRIM(COALESCE(i.sku, '')) <> ''
        ORDER BY sku ASC
    ");
    $stmt->execute([$ownerId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $norm = ds_normalize_sku((string)$raw);
        if ($norm !== '') {
            $out[$norm] = true;
        }
    }
    return array_keys($out);
}

function ds_find_owned_lines_by_sku(PDO $db, int $ownerId, string $sku): array
{
    $sku = ds_normalize_sku($sku);
    if ($sku === '') {
        return [];
    }
    $stmt = $db->prepare('
        SELECT i.id, i.sku, i.product_name, i.qty, i.is_sorted, i.sorted_at,
               o.id AS order_id, o.order_number, c.id AS client_id, c.name AS client_name
        FROM delegate_order_items i
        JOIN delegate_orders o ON o.id = i.delegate_order_id AND o.delegate_customer_id = ?
        JOIN delegate_clients c ON c.id = o.delegate_client_id AND c.delegate_customer_id = ?
        WHERE UPPER(TRIM(i.sku)) = ?
        ORDER BY i.is_sorted ASC, o.id ASC, i.id ASC
    ');
    $stmt->execute([$ownerId, $ownerId, $sku]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
/**
 * Every line of this delegate's orders for the sorting table (no money fields).
 * Filters: free search, sorted state (all|sorted|unsorted), order date range,
 * order sorting state (none|partial|complete).
 */
function ds_list_items(PDO $db, int $ownerId, array $filters = []): array
{
    $params = [$ownerId];
    $where = 'o.delegate_customer_id = ?';
    $search = trim((string)($filters['q'] ?? ''));
    if ($search !== '') {
        $where .= ' AND (i.product_name LIKE ? OR i.sku LIKE ? OR o.order_number LIKE ? OR c.name LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like);
    }
    $state = (string)($filters['state'] ?? 'all');
    if ($state === 'sorted') {
        $where .= ' AND i.is_sorted = 1';
    } elseif ($state === 'unsorted') {
        $where .= ' AND i.is_sorted = 0';
    }
    $from = trim((string)($filters['from'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where .= ' AND DATE(o.created_at) >= ?';
        $params[] = $from;
    }
    $to = trim((string)($filters['to'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where .= ' AND DATE(o.created_at) <= ?';
        $params[] = $to;
    }
    $stmt = $db->prepare("
        SELECT i.id, i.sku, i.product_name, i.image_url, i.variant, i.qty,
               i.is_sorted, i.sorted_at, i.created_at,
               o.id AS order_id, o.order_number, o.created_at AS order_created_at,
               c.name AS client_name
        FROM delegate_order_items i
        JOIN delegate_orders o ON o.id = i.delegate_order_id AND o.delegate_customer_id = ?
        JOIN delegate_clients c ON c.id = o.delegate_client_id AND c.delegate_customer_id = o.delegate_customer_id
        WHERE $where
        ORDER BY i.is_sorted ASC, o.id DESC, i.id ASC
    ");
    // First placeholder is the JOIN owner scope, the rest follow $where order.
    $stmt->execute(array_merge([$ownerId], $params));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $orderState = (string)($filters['order_state'] ?? '');
    if (in_array($orderState, ['none', 'partial', 'complete'], true)) {
        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int)$row['order_id']][] = $row;
        }
        $rows = array_values(array_filter($rows, static function ($row) use ($byOrder, $orderState) {
            $lines = $byOrder[(int)$row['order_id']];
            $sorted = count(array_filter($lines, static fn($l) => (int)$l['is_sorted'] === 1));
            return ds_order_state(count($lines), $sorted) === $orderState;
        }));
    }
    return $rows;
}

/** Type-ahead: this delegate's lines whose SKU starts with $prefix (no money). */
function ds_suggest_owned_lines(PDO $db, int $ownerId, string $prefix, int $limit = 10): array
{
    $prefix = ds_normalize_sku($prefix);
    if ($ownerId < 1 || mb_strlen($prefix) < 3) {
        return [];
    }
    $stmt = $db->prepare('
        SELECT i.id, i.sku, i.product_name, i.qty, i.is_sorted,
               o.id AS order_id, o.order_number, c.name AS client_name
        FROM delegate_order_items i
        JOIN delegate_orders o ON o.id = i.delegate_order_id AND o.delegate_customer_id = ?
        JOIN delegate_clients c ON c.id = o.delegate_client_id AND c.delegate_customer_id = ?
        WHERE UPPER(TRIM(i.sku)) LIKE ? ESCAPE \'!\'
        ORDER BY i.is_sorted ASC, i.sku ASC, o.id ASC, i.id ASC
        LIMIT ' . max(1, min(20, $limit)) . '
    ');
    $stmt->execute([$ownerId, $ownerId, str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%']);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
