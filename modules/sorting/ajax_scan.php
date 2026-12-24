<?php
/**
 * sorting/ajax_scan.php
 *
 * Pure-PHP AJAX endpoint for the sorting page.
 * Replaces the Node.js / .bat scraper entirely.
 *
 * POST params:
 *   action     = "scan" | "unscan" | "next_pending"
 *   scan_input = raw SKU / URL string  (for action=scan)
 *   item_id    = order_items.id        (for action=unscan)
 *   order_id   = customer_orders.id    (for action=next_pending)
 */

session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/shein_helpers.php';
require_once '../../includes/sorting_status_helpers.php';
require_once '../../includes/sorting_notifications_helpers.php';
require_once '../../includes/sorting_activity.php';
require_once '../../includes/serpapi_lookup.php';

header('Content-Type: application/json; charset=utf-8');

$user_id = $_SESSION['user_id'] ?? 0;
if (!hasPermission($user_id, 'sorting', 'view') && !hasPermission($user_id, 'sorting', 'edit')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
    exit();
}

sheinEnsureSchema($db);

$action = trim($_POST['action'] ?? $_GET['action'] ?? '');

try {
    switch ($action) {
        case 'scan':
            handle_scan($db);
            break;
        case 'sort_item':
            handle_sort_item($db);
            break;
        case 'unscan':
            handle_unscan($db);
            break;
        case 'next_pending':
            handle_next_pending($db);
            break;
        case 'sort_purchase_group':
            handle_sort_purchase_group($db);
            break;
        case 'list_products':
            handle_list_products($db);
            break;
        default:
            throw new InvalidArgumentException("إجراء غير معروف: $action");
    }
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
exit();

function handle_list_products(PDO $db): void
{
    $filter = trim((string)($_GET['filter'] ?? $_POST['filter'] ?? 'all'));
    if (!in_array($filter, ['all', 'sorted', 'unsorted'], true)) {
        $filter = 'all';
    }
    $q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
    $purchaseGroupId = (int)($_GET['purchase_group_id'] ?? $_POST['purchase_group_id'] ?? 0);
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo = trim((string)($_GET['date_to'] ?? ''));
    $orderStatus = trim((string)($_GET['order_status'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
    $limit = 50;
    $offset = ($page - 1) * $limit;

    $whereParts = ["co.status != 'cancelled'"];
    $params = [];
    if ($purchaseGroupId > 0) {
        $whereParts[] = "COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?";
        $params[] = $purchaseGroupId;
    }
    foreach ([[$dateFrom, '>='], [$dateTo, '<=']] as [$date, $operator]) {
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $whereParts[] = "co.order_date {$operator} ?";
            $params[] = $date;
        }
    }
    if ($orderStatus !== '') {
        $whereParts[] = 'co.status = ?';
        $params[] = $orderStatus;
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $whereParts[] = "(oi.product_name LIKE ? OR COALESCE(oi.shein_sku, '') LIKE ? OR CAST(co.order_number AS CHAR) LIKE ? OR COALESCE(c.name, '') LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }

    $baseFrom = "
        FROM order_items oi
        INNER JOIN customer_orders co ON oi.order_id = co.id
        LEFT JOIN customers c ON co.customer_id = c.id
        LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
        LEFT JOIN shein_products sp ON oi.shein_product_id = sp.id
    ";
    $baseWhere = ' WHERE ' . implode(' AND ', $whereParts);

    $countStmt = $db->prepare("
        SELECT
            COUNT(*) AS total_all,
            COALESCE(SUM(CASE WHEN oi.status = 'scanned' THEN 1 ELSE 0 END), 0) AS total_sorted,
            COALESCE(SUM(CASE WHEN COALESCE(oi.status, '') <> 'scanned' THEN 1 ELSE 0 END), 0) AS total_unsorted
        {$baseFrom}
        {$baseWhere}
    ");
    $countStmt->execute($params);
    $countsRow = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $counts = [
        'all' => (int)($countsRow['total_all'] ?? 0),
        'sorted' => (int)($countsRow['total_sorted'] ?? 0),
        'unsorted' => (int)($countsRow['total_unsorted'] ?? 0),
    ];

    $filterWhereParts = $whereParts;
    if ($filter === 'sorted') {
        $filterWhereParts[] = "oi.status = 'scanned'";
    } elseif ($filter === 'unsorted') {
        $filterWhereParts[] = "COALESCE(oi.status, '') <> 'scanned'";
    }
    $filterWhere = ' WHERE ' . implode(' AND ', $filterWhereParts);

    $totalFiltered = $filter === 'all' ? $counts['all'] : ($filter === 'sorted' ? $counts['sorted'] : $counts['unsorted']);
    $totalPages = max(1, (int)ceil($totalFiltered / $limit));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $limit;
    }

    $rowsStmt = $db->prepare("
        SELECT
            oi.id,
            oi.order_id,
            oi.product_name,
            oi.shein_sku,
            COALESCE(NULLIF(oi.shein_image_url, ''), sp.image) AS image_url,
            oi.quantity,
            oi.status,
            oi.sorted_at,
            oi.created_at,
            co.order_number,
            c.name AS customer_name
        {$baseFrom}
        {$filterWhere}
        ORDER BY oi.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $rowsStmt->execute($params);
    $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'filter' => $filter,
        'page' => $page,
        'total_pages' => $totalPages,
        'total_rows' => $totalFiltered,
        'counts' => $counts,
        'rows' => $rows,
    ], JSON_UNESCAPED_UNICODE);
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: SCAN
// ═══════════════════════════════════════════════════════════════════════════
function handle_scan(PDO $db): void
{
    $rawInput = trim($_POST['scan_input'] ?? '');
    if ($rawInput === '') throw new InvalidArgumentException('يرجى إدخال SKU أو رابط صالح');

    // ── Resolve SKU ─────────────────────────────────────────────────────────
    $sku = '';
    if (strpos($rawInput, 'shein.com') !== false || filter_var($rawInput, FILTER_VALIDATE_URL)) {
        $parsed = parse_url($rawInput);
        parse_str($parsed['query'] ?? '', $qs);
        if (!empty($qs['shein_sku'])) {
            $sku = sheinNormalizeSku($qs['shein_sku']);
        }
        if ($sku === '' && preg_match('/[?&]shein_sku=([A-Za-z0-9_-]+)/i', $rawInput, $m)) {
            $sku = sheinNormalizeSku($m[1]);
        }
        if ($sku === '') {
            $sku = sheinNormalizeSku($rawInput);
        }
    } else {
        $sku = sheinNormalizeSku($rawInput);
    }

    if ($sku === '') throw new InvalidArgumentException('تعذر استخراج SKU من: ' . htmlspecialchars($rawInput));

    // ── Lookup or create product in DB ───────────────────────────────────────
    sheinEnsureSchema($db);
    $productStmt = $db->prepare("SELECT * FROM shein_products WHERE shein_sku COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci LIMIT 1");
    $productStmt->execute([$sku]);
    $product = $productStmt->fetch(PDO::FETCH_ASSOC);

    if (!$product || empty($product['name'])) {
        // Hit SerpAPI (pure PHP — no Node.js)
        $apiData = serpapi_find_product($sku);
        if ($apiData) {
            sheinFindOrCreateProduct($db, [
                'shein_sku' => $apiData['sku']   ?? $sku,
                'name'      => $apiData['title'] ?? '',
                'image'     => $apiData['image'] ?? '',
                'link'      => $apiData['url']   ?? '',
                'price'     => $apiData['price'] ?? '',
            ]);
            $productStmt->execute([$sku]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);
        }
    }

    // ── Find order item ──────────────────────────────────────────────────────
    $selectedItemId = (int) ($_POST['selected_item_id'] ?? 0);
    $purchaseGroupId = (int) ($_POST['purchase_group_id'] ?? $_GET['purchase_group_id'] ?? 0);
    $matches = find_order_items_by_sku($db, $sku, $purchaseGroupId);
    if (count($matches) > 1 && $selectedItemId <= 0) {
        $selectionList = array_map(static function ($it) {
            return [
                'item_id' => (int) $it['id'],
                'order_id' => (int) $it['order_id'],
                'order_number' => $it['order_number'] ?? ('#' . (int) $it['order_id']),
                'customer_name' => $it['customer_name'] ?? '',
                'customer_mobile' => $it['customer_mobile'] ?? '',
                'status' => $it['status'] ?? '',
                'order_status' => $it['order_status'] ?? '',
            ];
        }, $matches);
        echo json_encode([
            'success' => true,
            'requires_selection' => true,
            'sku' => $sku,
            'message' => 'تم العثور على SKU في أكثر من طلب. اختر الطلب المطلوب للفرز.',
            'matches' => $selectionList,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return;
    }
    $item = find_order_item($db, $sku, $selectedItemId, $purchaseGroupId);

    if (!$item) {
        $msg = $product
            ? 'المنتج موجود لكن لا يوجد طلب مرتبط بهذا SKU'
            : 'لم يتم العثور على طلب بـ SKU: ' . $sku;
        throw new RuntimeException($msg);
    }

    // ── Update item status ───────────────────────────────────────────────────
    $alreadyScanned = isProductSorted($item);
    if (!$alreadyScanned) {
        $db->prepare("UPDATE order_items SET status = 'scanned', sorted_by = ?, sorted_at = NOW(), updated_at = NOW() WHERE id = ?")
           ->execute([(int)($_SESSION['user_id'] ?? 0), $item['id']]);
        $item['status'] = 'scanned';
        yaman_log_sorting_activity($db, (int)$item['order_id'], (int)($_SESSION['user_id'] ?? 0), 'sorted', (string)($item['shein_sku'] ?? $rawInput));
        $item['sorted_by'] = (int)($_SESSION['user_id'] ?? 0);
        $item['sorted_at'] = date('Y-m-d H:i:s');
        createSortingItemNotification($db, $item, (int)($_SESSION['user_id'] ?? 0));
    }

    // ── Auto-complete order if all items scanned ─────────────────────────────
    $counts     = get_order_counts($db, $item['order_id']);
    $allDone    = ($counts['total_items'] > 0 && $counts['scanned_items'] >= $counts['total_items']);
    if (!$alreadyScanned && $allDone) {
        createSortingOrderCompleteNotification($db, $item, (int)($_SESSION['user_id'] ?? 0));
    }
    $groupInfo  = get_group_info($db, $item['order_id']);
    $allItems   = get_all_items($db, $item['order_id']);

    // Enrich product name from shein_products if item name is generic
    if ($product && !empty($product['name']) && (
        empty($item['product_name']) || stripos($item['product_name'], 'SHEIN SKU') === 0
    )) {
        $item['product_name'] = $product['name'];
    }

    // ── Next pending item ────────────────────────────────────────────────────
    $nextItem = get_next_pending($db, $item['order_id'], $item['id']);

    echo json_encode([
        'success'         => true,
        'already_scanned' => $alreadyScanned,
        'all_done'        => $allDone,
        'message'         => $alreadyScanned
            ? 'تنبيه: هذا المنتج مفروز مسبقاً'
            : 'تم العثور على المنتج وتحديث حالته إلى مفروز ✅',
        'product'         => $product ?: ['shein_sku' => $sku, 'name' => '', 'image' => '', 'link' => ''],
        'item'            => $item,
        'all_items'       => $allItems,
        'counts'          => $counts,
        'group_info'      => $groupInfo,
        'next_item'       => $nextItem,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: SORT_ITEM — sort one line by id (manual قطع يدوية lines have no SKU)
function handle_sort_item(PDO $db): void
{
    $itemId = (int) ($_POST['item_id'] ?? 0);
    if ($itemId <= 0) throw new InvalidArgumentException('item_id غير صالح');
    $stmt = $db->prepare("SELECT * FROM order_items WHERE id = ? LIMIT 1");
    $stmt->execute([$itemId]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) throw new RuntimeException('العنصر غير موجود');
    if (!isProductSorted($item)) {
        $db->prepare("UPDATE order_items SET status = 'scanned', sorted_by = ?, sorted_at = NOW(), updated_at = NOW() WHERE id = ?")
           ->execute([(int)($_SESSION['user_id'] ?? 0), $itemId]);
        yaman_log_sorting_activity($db, (int)$item['order_id'], (int)($_SESSION['user_id'] ?? 0), 'sorted', (string)($item['shein_sku'] ?? $item['product_name'] ?? ''));
        $item['status'] = 'scanned'; $item['sorted_at'] = date('Y-m-d H:i:s');
        createSortingItemNotification($db, $item, (int)($_SESSION['user_id'] ?? 0));
        $counts = get_order_counts($db, $item['order_id']);
        if ($counts['total_items'] > 0 && $counts['scanned_items'] >= $counts['total_items']) {
            createSortingOrderCompleteNotification($db, $item, (int)($_SESSION['user_id'] ?? 0));
        }
    }
    echo json_encode(['success' => true, 'message' => 'تم فرز المنتج ✅', 'item' => $item, 'counts' => get_order_counts($db, $item['order_id'])], JSON_UNESCAPED_UNICODE);
}

// ACTION: UNSCAN (revert scanned → pending)
// ═══════════════════════════════════════════════════════════════════════════
function handle_unscan(PDO $db): void
{
    $itemId = (int) ($_POST['item_id'] ?? 0);
    if ($itemId <= 0) throw new InvalidArgumentException('item_id غير صالح');

    $stmt = $db->prepare("SELECT id, order_id, shein_sku FROM order_items WHERE id = ? LIMIT 1");
    $stmt->execute([$itemId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('العنصر غير موجود');

    $db->prepare("UPDATE order_items SET status = 'pending', sorted_by = NULL, sorted_at = NULL, updated_at = NOW() WHERE id = ?")->execute([$itemId]);
    yaman_log_sorting_activity($db, (int)$row['order_id'], (int)($_SESSION['user_id'] ?? 0), 'unsorted', (string)($row['shein_sku'] ?? ''));

    $counts = get_order_counts($db, $row['order_id']);
    echo json_encode(['success' => true, 'message' => 'تم إرجاع الحالة إلى قيد الانتظار', 'counts' => $counts], JSON_UNESCAPED_UNICODE);
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: NEXT PENDING — get next unsorted item in same order
// ═══════════════════════════════════════════════════════════════════════════
function handle_next_pending(PDO $db): void
{
    $orderId = (int) ($_POST['order_id'] ?? $_GET['order_id'] ?? 0);
    if ($orderId <= 0) throw new InvalidArgumentException('order_id غير صالح');

    $next = get_next_pending($db, $orderId, 0);
    echo json_encode(['success' => true, 'next_item' => $next], JSON_UNESCAPED_UNICODE);
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: SORT PURCHASE GROUP — bulk sort all pending items in selected group
// ═══════════════════════════════════════════════════════════════════════════
function handle_sort_purchase_group(PDO $db): void
{
    $purchaseGroupId = (int) ($_POST['purchase_group_id'] ?? $_GET['purchase_group_id'] ?? 0);
    if ($purchaseGroupId <= 0) {
        throw new InvalidArgumentException('purchase_group_id غير صالح');
    }

    $pendingStmt = $db->prepare("
        SELECT oi.id, oi.order_id, oi.shein_sku, oi.product_name, co.order_number
        FROM order_items oi
        JOIN customer_orders co ON co.id = oi.order_id
        LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
        WHERE oi.status != 'scanned'
          AND COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?
        ORDER BY oi.order_id ASC, oi.id ASC
    ");
    $pendingStmt->execute([$purchaseGroupId]);
    $pendingItems = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);
    $before = count($pendingItems);

    $updateStmt = $db->prepare("
        UPDATE order_items oi
        JOIN customer_orders co ON co.id = oi.order_id
        LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
        SET oi.status = 'scanned', oi.sorted_by = ?, oi.sorted_at = NOW(), oi.updated_at = NOW()
        WHERE oi.status != 'scanned'
          AND COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?
    ");
    $updateStmt->execute([(int)($_SESSION['user_id'] ?? 0), $purchaseGroupId]);
    $sortedItems = (int) $updateStmt->rowCount();

    $notifiedOrders = [];
    foreach ($pendingItems as $pendingItem) {
        createSortingItemNotification($db, $pendingItem, (int)($_SESSION['user_id'] ?? 0));
        $notifiedOrders[(int)$pendingItem['order_id']] = $pendingItem;
    }
    foreach ($notifiedOrders as $orderId => $pendingItem) {
        $counts = get_order_counts($db, (int)$orderId);
        if ($counts['total_items'] > 0 && $counts['scanned_items'] >= $counts['total_items']) {
            createSortingOrderCompleteNotification($db, $pendingItem, (int)($_SESSION['user_id'] ?? 0));
        }
    }

    $groupCountsStmt = $db->prepare("SELECT COUNT(*) AS total_items, COALESCE(SUM(oi.status = 'scanned'), 0) AS scanned_items FROM order_items oi JOIN customer_orders co ON co.id = oi.order_id LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id WHERE COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?");
    $groupCountsStmt->execute([$purchaseGroupId]);
    $groupCounts = $groupCountsStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_items' => 0, 'scanned_items' => 0];

    echo json_encode([
        'success' => true,
        'sorted_items' => $sortedItems,
        'pending_before' => $before,
        'counts' => ['total_items' => (int)$groupCounts['total_items'], 'scanned_items' => (int)$groupCounts['scanned_items']],
        'message' => 'تم فرز جميع منتجات مجموعة الشراء المحددة بنجاح',
    ], JSON_UNESCAPED_UNICODE);
}

// ═══════════════════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════════════════

function find_order_item(PDO $db, string $sku, int $selectedItemId = 0, int $purchaseGroupId = 0): ?array
{
    if ($selectedItemId > 0) {
        $stmt = $db->prepare("
            SELECT
                oi.*,
                co.order_number, co.id AS order_id,
                co.customer_id, co.subtotal_amount, co.discount_amount,
                co.total_amount, co.final_amount, co.shipping_cost,
                co.status AS order_status, co.notes AS order_notes,
                co.created_at AS order_date, co.currency, co.order_link,
                co.purchase_group_id,
                c.name AS customer_name,
                c.mobile_number AS customer_mobile,
                c.whatsapp_number AS customer_whatsapp
            FROM order_items oi
            JOIN customer_orders co ON co.id = oi.order_id
            LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
            LEFT JOIN customers c ON c.id = co.customer_id
            WHERE oi.id = ? AND oi.shein_sku COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
              AND LOWER(co.status) NOT IN ('cancelled', 'canceled')
              AND (? <= 0 OR COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?)
            LIMIT 1
        ");
        $stmt->execute([$selectedItemId, $sku, $purchaseGroupId, $purchaseGroupId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $stmt = $db->prepare("
        SELECT
            oi.*,
            co.order_number, co.id AS order_id,
            co.customer_id, co.subtotal_amount, co.discount_amount,
            co.total_amount, co.final_amount, co.shipping_cost,
            co.status AS order_status, co.notes AS order_notes,
            co.created_at AS order_date, co.currency, co.order_link,
            co.purchase_group_id,
            c.name AS customer_name,
            c.mobile_number AS customer_mobile,
            c.whatsapp_number AS customer_whatsapp
        FROM order_items oi
        JOIN customer_orders co ON co.id = oi.order_id
        LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
        LEFT JOIN customers c ON c.id = co.customer_id
        WHERE oi.shein_sku COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
          AND LOWER(co.status) NOT IN ('cancelled', 'canceled')
          AND (? <= 0 OR COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?)
        ORDER BY
            CASE WHEN oi.status = 'pending' THEN 0 ELSE 1 END,
            oi.id ASC
        LIMIT 1
    ");
    $stmt->execute([$sku, $purchaseGroupId, $purchaseGroupId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function find_order_items_by_sku(PDO $db, string $sku, int $purchaseGroupId = 0): array
{
    $stmt = $db->prepare("
        SELECT
            oi.id, oi.order_id, oi.status, co.order_number, co.status AS order_status,
            c.name AS customer_name, c.mobile_number AS customer_mobile
        FROM order_items oi
        JOIN customer_orders co ON co.id = oi.order_id
        LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
        LEFT JOIN customers c ON c.id = co.customer_id
        WHERE oi.shein_sku COLLATE utf8mb4_unicode_ci = ? COLLATE utf8mb4_unicode_ci
          AND LOWER(co.status) NOT IN ('cancelled', 'canceled')
          AND (? <= 0 OR COALESCE(co.purchase_group_id, pb.purchase_group_id) = ?)
        ORDER BY CASE WHEN oi.status = 'pending' THEN 0 ELSE 1 END, oi.id ASC
    ");
    $stmt->execute([$sku, $purchaseGroupId, $purchaseGroupId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function get_order_counts(PDO $db, int $orderId): array
{
    // Sorting is per product line/SKU: scanning any quantity marks one line sorted.
    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS total_items,
            COALESCE(SUM(CASE WHEN status = 'scanned' THEN 1 ELSE 0 END), 0) AS scanned_items
        FROM order_items
        WHERE order_id = ?
    ");
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'total_items'   => (int) ($row['total_items']   ?? 0),
        'scanned_items' => (int) ($row['scanned_items'] ?? 0),
    ];
}

function get_group_info(PDO $db, int $orderId): ?array
{
    try {
        $stmt = $db->prepare("
            SELECT pg.id, pg.group_name, pg.group_number
            FROM customer_orders co
            LEFT JOIN purchase_baskets pb ON pb.id = co.basket_id
            LEFT JOIN purchase_groups pg ON pg.id = COALESCE(co.purchase_group_id, pb.purchase_group_id)
            WHERE co.id = ?
            LIMIT 1
        ");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['id'])) return $row;
    } catch (PDOException $e) { /* table may not exist */ }
    return null;
}

function get_all_items(PDO $db, int $orderId): array
{
    $stmt = $db->prepare("
        SELECT oi.id, oi.product_name, oi.shein_sku, oi.quantity,
               oi.unit_price, oi.total_price, oi.status, oi.product_link,
               sp.name AS sp_name, sp.image AS sp_image
        FROM order_items oi
        LEFT JOIN shein_products sp ON sp.shein_sku COLLATE utf8mb4_unicode_ci = oi.shein_sku COLLATE utf8mb4_unicode_ci
        WHERE oi.order_id = ?
        ORDER BY oi.id ASC
    ");
    $stmt->execute([$orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function get_next_pending(PDO $db, int $orderId, int $skipItemId): ?array
{
    $stmt = $db->prepare("
        SELECT oi.id, oi.shein_sku, oi.product_name, oi.status,
               sp.name AS sp_name, sp.image AS sp_image
        FROM order_items oi
        LEFT JOIN shein_products sp ON sp.shein_sku COLLATE utf8mb4_unicode_ci = oi.shein_sku COLLATE utf8mb4_unicode_ci
        WHERE oi.order_id = ?
          AND oi.status != 'scanned'
          AND oi.shein_sku IS NOT NULL
          AND oi.shein_sku <> ''
          AND oi.id != ?
        ORDER BY oi.id ASC
        LIMIT 1
    ");
    $stmt->execute([$orderId, $skipItemId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
