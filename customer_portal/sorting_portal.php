<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sorting_activity.php';
require_once __DIR__ . '/../includes/delegate_clients_helpers.php';
require_once __DIR__ . '/portal_helpers.php';

if (!defined('YAMAN_SKIP_ROUTE_PERMISSION')) {
    define('YAMAN_SKIP_ROUTE_PERMISSION', true);
}
require_once __DIR__ . '/../includes/check_permissions.php';
require_once __DIR__ . '/../includes/accounting_functions.php';

function yaman_sorting_portal_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$rawBody = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? file_get_contents('php://input') : '';
$jsonBody = ($rawBody !== '' && $rawBody !== false) ? json_decode($rawBody, true) : null;
$isJsonPost = is_array($jsonBody);

$token = trim((string)(($isJsonPost ? ($jsonBody['token'] ?? $jsonBody['portal_token'] ?? null) : null) ?? $_POST['portal_token'] ?? $_GET['token'] ?? ''));

$delegate = false;
if ($token !== '') {
    $delegateStmt = $db->prepare('SELECT id, name, portal_token, is_sorting_delegate, is_active FROM customers WHERE portal_token = ? LIMIT 1');
    $delegateStmt->execute([$token]);
    $delegate = $delegateStmt->fetch(PDO::FETCH_ASSOC);
}

if (!$delegate || (int)$delegate['is_active'] !== 1 || (int)$delegate['is_sorting_delegate'] !== 1) {
    $code = (!$delegate || (int)($delegate['is_active'] ?? 0) !== 1) ? 401 : 403;
    $errorTitle = (!$delegate || (int)($delegate['is_active'] ?? 0) !== 1)
        ? 'رابط الدخول غير صالح'
        : 'هذه الميزة غير مفعلة لهذا الحساب';
    if ($isJsonPost || (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')) {
        yaman_sorting_portal_json(['success' => false, 'message' => $errorTitle], $code);
    }
    http_response_code($code);
    $errorHint = 'اطلب من مرسل رابط البوابة إرسال رابط جديد أو تفعيل صلاحية الفرز.';
    require __DIR__ . '/sorting_error_card.php';
    exit;
}

$token = (string)$delegate['portal_token'];
$delegateId = (int)$delegate['id'];
$delegateName = (string)$delegate['name'];
$adminUserId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

function yaman_sorting_portal_order_counts(PDO $db, int $orderId): array
{
    $stmt = $db->prepare("
        SELECT
            COALESCE(SUM(oi.quantity), 0) AS total_lines,
            COALESCE(SUM(CASE WHEN oi.status = 'scanned' THEN oi.quantity ELSE 0 END), 0) AS sorted_lines
        FROM order_items oi
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $total = (int)($row['total_lines'] ?? 0);
    $sorted = (int)($row['sorted_lines'] ?? 0);
    return [
        'total_lines' => $total,
        'sorted_lines' => $sorted,
        'pending_lines' => max(0, $total - $sorted),
    ];
}

// =========================================================================
// AJAX / POST ACTIONS
// =========================================================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    yaman_csrf_require_post();
    $action = trim((string)(($isJsonPost ? ($jsonBody['action'] ?? '') : null) ?? $_POST['action'] ?? ''));

    try {
        if ($action === 'search_sku') {
            $query = trim((string)($jsonBody['sku'] ?? ''));
            if ($query === '' || strlen($query) > 190) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'أدخل رمز SKU صالحاً'], 422);
            }

            $likeAny = '%' . $query . '%';
            $likePrefix = $query . '%';
            $stmt = $db->prepare("
                SELECT
                    oi.id AS item_id,
                    oi.order_id,
                    oi.product_name,
                    oi.shein_sku,
                    oi.shein_image_url,
                    oi.quantity,
                    oi.status AS item_status,
                    co.order_number,
                    co.status AS order_status,
                    COALESCE(dc.name, 'طلب ذاتي') AS customer_name
                FROM order_items oi
                JOIN customer_orders co ON co.id = oi.order_id
                LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
                WHERE co.customer_id = ?
                  AND (co.delegate_customer_id IS NULL OR dc.delegate_customer_id = ?)
                  AND co.status != 'cancelled'
                  AND co.status != 'deleted'
                  AND LOWER(COALESCE(co.status, '')) NOT LIKE '%cancel%'
                  AND TRIM(COALESCE(oi.shein_sku, '')) != ''
                  AND LOWER(TRIM(oi.shein_sku)) LIKE LOWER(?)
                ORDER BY
                    CASE
                        WHEN LOWER(TRIM(oi.shein_sku)) = LOWER(?) THEN 0
                        WHEN LOWER(TRIM(oi.shein_sku)) LIKE LOWER(?) THEN 1
                        ELSE 2
                    END,
                    (oi.status = 'scanned') ASC,
                    oi.id DESC
                LIMIT 50
            ");
            $stmt->execute([$delegateId, $delegateId, $likeAny, $query, $likePrefix]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!$rows) {
                yaman_sorting_portal_json([
                    'success' => false,
                    'not_found' => true,
                    'message' => 'الرمز غير موجود في الطلبات غير الملغاة',
                    'matches' => [],
                ], 404);
            }

            $matches = array_map(static function (array $r): array {
                return [
                    'item_id' => (int)$r['item_id'],
                    'order_id' => (int)$r['order_id'],
                    'order_number' => (string)($r['order_number'] ?: ('#' . (int)$r['order_id'])),
                    'customer_name' => (string)($r['customer_name'] ?? ''),
                    'product_name' => (string)($r['product_name'] ?? ''),
                    'sku' => (string)($r['shein_sku'] ?? ''),
                    'image_url' => (string)($r['shein_image_url'] ?? ''),
                    'quantity' => max(1, (int)($r['quantity'] ?? 1)),
                    'is_sorted' => (($r['item_status'] ?? '') === 'scanned'),
                ];
            }, $rows);

            $unsortedCount = count(array_filter($matches, static fn(array $m): bool => !$m['is_sorted']));
            $message = 'تم العثور على ' . count($matches) . ' سطر مطابق';
            if (count($matches) === 1) {
                $message = $matches[0]['is_sorted']
                    ? 'تنبيه: هذا المنتج مفروز مسبقاً'
                    : 'تم العثور على المنتج وهو جاهز لتأكيد الفرز';
            } elseif ($unsortedCount === 0) {
                $message = 'تنبيه: جميع السطور المطابقة مفروزة مسبقاً';
            } else {
                $message = 'تم العثور على أكثر من سطر مطابق — اختر السطر المطلوب للفرز';
            }

            yaman_sorting_portal_json([
                'success' => true,
                'message' => $message,
                'matches' => $matches,
            ]);
        }

        if ($action === 'sort_item') {
            $itemId = (int)($jsonBody['item_id'] ?? 0);
            if ($itemId < 1) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'معرف المنتج غير صالح'], 422);
            }

            $db->beginTransaction();
            $stmt = $db->prepare("
                SELECT oi.id, oi.order_id, oi.product_name, oi.shein_sku, oi.status AS item_status,
                       co.status AS order_status, co.customer_id AS order_customer_id,
                       co.delegate_customer_id, dc.delegate_customer_id AS dc_owner_id
                FROM order_items oi
                JOIN customer_orders co ON co.id = oi.order_id
                LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
                WHERE oi.id = ?
                FOR UPDATE
            ");
            $stmt->execute([$itemId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$item) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'المنتج غير موجود'], 404);
            }
            if ((int)$item['order_customer_id'] !== $delegateId || ($item['delegate_customer_id'] !== null && (int)$item['dc_owner_id'] !== $delegateId)) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'غير مصرح'], 403);
            }
            if (in_array((string)$item['order_status'], ['cancelled', 'deleted'], true) || stripos((string)$item['order_status'], 'cancel') !== false) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'لا يمكن فرز طلب ملغي'], 400);
            }
            if (($item['item_status'] ?? '') === 'scanned') {
                $db->rollBack();
                $counts = yaman_sorting_portal_order_counts($db, (int)$item['order_id']);
                yaman_sorting_portal_json([
                    'success' => false,
                    'already_sorted' => true,
                    'message' => 'تنبيه: هذا المنتج مفروز مسبقاً',
                    'order_id' => (int)$item['order_id'],
                    'counts' => $counts,
                ], 409);
            }

            $db->prepare("UPDATE order_items SET status = 'scanned', sorted_by = NULL, sorted_at = NOW(), updated_at = NOW() WHERE id = ?")
               ->execute([$itemId]);

            // Delegate actions are attributed to the delegate, never to the admin session user.
            yaman_log_sorting_activity(
                $db,
                (int)$item['order_id'],
                null,
                'sorted',
                (string)($item['shein_sku'] ?? ''),
                'بواسطة المندوب: ' . $delegateName . ' #' . (int)$delegate['id'],
                (string)($item['product_name'] ?? '')
            );
            $db->commit();

            $counts = yaman_sorting_portal_order_counts($db, (int)$item['order_id']);
            yaman_sorting_portal_json([
                'success' => true,
                'message' => 'تم فرز المنتج بنجاح',
                'item_id' => $itemId,
                'order_id' => (int)$item['order_id'],
                'counts' => $counts,
            ]);
        }

        if ($action === 'unsort_item') {
            $itemId = (int)($jsonBody['item_id'] ?? 0);
            if ($itemId < 1) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'معرف المنتج غير صالح'], 422);
            }

            $db->beginTransaction();
            $stmt = $db->prepare("
                SELECT oi.id, oi.order_id, oi.product_name, oi.shein_sku, oi.status AS item_status,
                       co.customer_id AS order_customer_id, co.delegate_customer_id, dc.delegate_customer_id AS dc_owner_id
                FROM order_items oi
                JOIN customer_orders co ON co.id = oi.order_id
                LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
                WHERE oi.id = ?
                FOR UPDATE
            ");
            $stmt->execute([$itemId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$item) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'المنتج غير موجود'], 404);
            }
            if ((int)$item['order_customer_id'] !== $delegateId || ($item['delegate_customer_id'] !== null && (int)$item['dc_owner_id'] !== $delegateId)) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'غير مصرح'], 403);
            }

            $db->prepare("UPDATE order_items SET status = 'pending', sorted_by = NULL, sorted_at = NULL, updated_at = NOW() WHERE id = ?")
               ->execute([$itemId]);

            if (($item['item_status'] ?? '') === 'scanned') {
                yaman_log_sorting_activity(
                    $db,
                    (int)$item['order_id'],
                    null,
                    'unsorted',
                    (string)($item['shein_sku'] ?? ''),
                    'بواسطة المندوب: ' . $delegateName . ' #' . (int)$delegate['id'],
                    (string)($item['product_name'] ?? '')
                );
            }
            $db->commit();

            $counts = yaman_sorting_portal_order_counts($db, (int)$item['order_id']);
            yaman_sorting_portal_json([
                'success' => true,
                'message' => 'تم إلغاء فرز المنتج',
                'item_id' => $itemId,
                'order_id' => (int)$item['order_id'],
                'counts' => $counts,
            ]);
        }

        if ($action === 'order_items') {
            $orderId = (int)($jsonBody['order_id'] ?? 0);
            if ($orderId < 1) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'رقم الطلب غير صالح'], 422);
            }

            $scope = yaman_delegate_order_in_scope($db, $delegateId, $orderId);
            if (!$scope['ok']) {
                yaman_sorting_portal_json(['success' => false, 'message' => $scope['message']], (int)$scope['status']);
            }
            $ord = $scope['order'];
            if (in_array((string)$ord['status'], ['cancelled', 'deleted'], true)) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'الطلب غير موجود'], 404);
            }

            $itemsStmt = $db->prepare("
                SELECT id, product_name, shein_sku, shein_image_url, quantity, unit_price, total_price, status
                FROM order_items
                WHERE order_id = ?
                ORDER BY id ASC
            ");
            $itemsStmt->execute([$orderId]);
            $rows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
            $items = array_map(static function (array $r): array {
                return [
                    'id' => (int)$r['id'],
                    'product_name' => (string)($r['product_name'] ?? ''),
                    'sku' => (string)($r['shein_sku'] ?? ''),
                    'image_url' => (string)($r['shein_image_url'] ?? ''),
                    'quantity' => max(1, (int)($r['quantity'] ?? 1)),
                    'total_price' => (float)($r['total_price'] ?? 0),
                    'is_sorted' => (($r['status'] ?? '') === 'scanned'),
                ];
            }, $rows);

            yaman_sorting_portal_json([
                'success' => true,
                'order' => [
                    'id' => (int)$ord['id'],
                    'order_number' => (string)($ord['order_number'] ?: ('#' . (int)$ord['id'])),
                    'customer_name' => (string)($ord['delegate_client_name'] ?: 'طلب ذاتي'),
                ],
                'items' => $items,
                'counts' => yaman_sorting_portal_order_counts($db, $orderId),
            ]);
        }

        if ($action === 'delete_order') {
            $orderId = (int)($jsonBody['order_id'] ?? $_POST['order_id'] ?? 0);
            if ($orderId < 1) {
                yaman_sorting_portal_json(['success' => false, 'message' => 'رقم الطلب غير صالح'], 422);
            }

            $db->beginTransaction();
            $ordStmt = $db->prepare("
                SELECT co.id, co.customer_id, co.delegate_customer_id, dc.delegate_customer_id AS dc_owner_id,
                       co.status, co.order_number, co.paid_amount
                FROM customer_orders co
                LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
                WHERE co.id = ?
                FOR UPDATE
            ");
            $ordStmt->execute([$orderId]);
            $orderRow = $ordStmt->fetch(PDO::FETCH_ASSOC);
            if (!$orderRow) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'الطلب غير موجود'], 404);
            }
            if ((string)$orderRow['status'] === 'cancelled') {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => 'الطلب ملغي بالفعل'], 400);
            }

            $counts = yaman_sorting_portal_order_counts($db, $orderId);
            $canDeleteCheck = yaman_delegate_can_delete_order($orderRow, $delegateId, (int)$counts['sorted_lines']);
            if (!$canDeleteCheck['allowed']) {
                $db->rollBack();
                yaman_sorting_portal_json(['success' => false, 'message' => $canDeleteCheck['message']], (int)$canDeleteCheck['status']);
            }

            // Follow exact admin cancel rules from modules/orders/api/update_order_status.php
            $alreadyReversed = $db->prepare("SELECT id FROM journal_entries WHERE source_module = 'order_cancel_reversal' AND source_id = ? LIMIT 1 FOR UPDATE");
            $alreadyReversed->execute([$orderId]);
            $reversalExists = (bool)$alreadyReversed->fetchColumn();

            $originalLinesStmt = $db->prepare("
                SELECT jei.account_id, jei.type, jei.amount
                FROM journal_entries je
                JOIN journal_entry_items jei ON jei.entry_id = je.id
                WHERE je.id = (
                    SELECT active_entry.id
                    FROM journal_entries active_entry
                    WHERE active_entry.source_module = 'orders'
                      AND active_entry.source_id = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM journal_entries superseding
                          WHERE superseding.source_module = 'orders_reversal'
                            AND superseding.source_id = active_entry.id
                      )
                    ORDER BY active_entry.id DESC
                    LIMIT 1
                )
            ");
            $originalLinesStmt->execute([$orderId]);
            $reversalItems = [];
            foreach ($originalLinesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $reversalItems[] = [
                    'account_id' => (int)$line['account_id'],
                    'type' => $line['type'] === 'debit' ? 'credit' : 'debit',
                    'amount' => (float)$line['amount'],
                ];
            }

            $paidAmount = max(0.0, (float)($orderRow['paid_amount'] ?? 0));
            if ($paidAmount > 0.009 && !$reversalExists) {
                $arId = get_accounting_setting($db, 'default_accounts_receivable_id');
                $customerCreditId = get_accounting_setting($db, 'default_customer_deposit_liability_id');
                if (empty($arId) || empty($customerCreditId)) {
                    throw new RuntimeException('لا يمكن إلغاء طلب عليه دفعات قبل ربط حسابات العملاء المستحقة وحساب رصيد العميل.');
                }
                $reversalItems[] = ['account_id' => (int)$arId, 'type' => 'debit', 'amount' => $paidAmount];
                $reversalItems[] = ['account_id' => (int)$customerCreditId, 'type' => 'credit', 'amount' => $paidAmount];
            }

            if ($reversalItems && !$reversalExists) {
                create_journal_entry(
                    $db,
                    date('Y-m-d'),
                    'عكس إلغاء الطلب #' . $orderRow['order_number'],
                    $reversalItems,
                    'order_cancel_reversal',
                    $orderId,
                    $adminUserId
                );
            }

            $db->prepare("UPDATE customer_invoices SET status = 'cancelled', updated_at = NOW() WHERE order_id = ?")
               ->execute([$orderId]);
            $db->prepare("UPDATE customer_orders SET status = 'cancelled', updated_at = NOW() WHERE id = ?")
               ->execute([$orderId]);
            $db->prepare("INSERT INTO order_status_history (order_id, status, notes, created_by, created_at) VALUES (?, 'ملغي', 'تم إلغاء الطلب من بوابة الفرز', ?, NOW())")
               ->execute([$orderId, $adminUserId]);

            $db->commit();
            yaman_sorting_portal_json([
                'success' => true,
                'message' => 'تم إلغاء الطلب بنجاح',
                'order_id' => $orderId,
            ]);
        }

        yaman_sorting_portal_json(['success' => false, 'message' => 'إجراء غير معروف'], 400);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Sorting portal error: ' . $e->getMessage());
        yaman_sorting_portal_json([
            'success' => false,
            'message' => $e instanceof RuntimeException ? $e->getMessage() : 'حدث خطأ أثناء تنفيذ العملية',
        ], 500);
    }
}

// =========================================================================
// PAGE LOAD: SCOPED NON-CANCELLED ORDERS FOR THIS DELEGATE ONLY
// =========================================================================
$ordersStmt = $db->prepare("
    SELECT
        co.id,
        co.order_number,
        co.status,
        co.paid_amount,
        co.delegate_customer_id,
        dc.name AS delegate_client_name,
        c.name AS customer_name,
        COALESCE(cos.status_name_ar, co.status) AS status_label,
        COALESCE(co.flat_item_count, (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = co.id), 0) AS pieces_count,
        COALESCE(co.flat_item_count, (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = co.id), 0) AS total_lines,
        (SELECT COALESCE(SUM(CASE WHEN oi.status = 'scanned' THEN oi.quantity ELSE 0 END), 0) FROM order_items oi WHERE oi.order_id = co.id) AS sorted_lines
    FROM customer_orders co
    LEFT JOIN customers c ON c.id = co.customer_id
    LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
    LEFT JOIN customer_order_statuses cos ON cos.status_key = co.status
    WHERE co.customer_id = ?
      AND (co.delegate_customer_id IS NULL OR dc.delegate_customer_id = ?)
      AND co.status != 'cancelled'
      AND co.status != 'deleted'
      AND LOWER(COALESCE(co.status, '')) NOT LIKE '%cancel%'
    ORDER BY co.id DESC
    LIMIT 300
");
$ordersStmt->execute([$delegateId, $delegateId]);
$orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);
$delegateClientsForFilter = yaman_delegate_list_clients($db, $delegateId, '', false);
$csrfToken = yaman_csrf_token();
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>بوابة الفرز</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        * { box-sizing: border-box; }
        html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
        .scan-guide { position:absolute; inset-inline:7%; top:35%; height:30%; border:2px solid #fbbf24; border-radius:12px; box-shadow:0 0 0 9999px rgba(15,23,42,.28); pointer-events:none; }
    </style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<main class="mx-auto w-full max-w-6xl min-w-0 px-3 py-4 sm:px-6 sm:py-7 space-y-6">

    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <a href="portal.php?token=<?= rawurlencode($token) ?>" class="rounded-full bg-white px-4 py-2 text-sm font-semibold shadow hover:bg-slate-100">← العودة للبوابة</a>
            <a href="delegate_clients.php?token=<?= rawurlencode($token) ?>" class="rounded-full bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow hover:bg-emerald-700">عملائي</a>
        </div>
        <h1 class="text-xl font-bold sm:text-2xl">فرز عملائي</h1>
        <span class="rounded-full bg-indigo-50 px-3 py-1 text-xs font-semibold text-indigo-700"><?= htmlspecialchars($delegateName, ENT_QUOTES, 'UTF-8') ?></span>
    </header>

    <!-- General Sorting Search + Phone Camera OCR -->
    <section class="rounded-2xl bg-white p-4 shadow sm:p-5 space-y-3" aria-label="الفرز العام">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-bold text-slate-900">الفرز بالباركود أو SKU</h2>
            <span class="text-xs text-slate-500">يبحث في طلباتك وطلبات عملائك غير الملغاة</span>
        </div>

        <form id="scanForm" class="flex min-w-0 gap-2">
            <input id="skuInput" class="min-w-0 flex-1 rounded-lg border border-slate-300 p-3 text-left font-mono text-sm sm:text-base" dir="ltr" autocomplete="off" placeholder="امسح الباركود أو اكتب أول حروف SKU...">
            <button type="submit" class="shrink-0 rounded-lg bg-indigo-600 px-5 font-semibold text-white hover:bg-indigo-700">بحث / فرز</button>
        </form>
        <p id="scanMessage" class="min-h-5 break-words text-sm font-semibold" role="status" aria-live="polite"></p>

        <!-- Search Results (1 match ready to confirm, or multiple same-SKU matches) -->
        <div id="searchResults" class="hidden space-y-2"></div>

        <!-- Phone Camera OCR Controls -->
        <div class="flex min-w-0 flex-wrap gap-2 pt-1">
            <button id="cameraStart" type="button" class="rounded-lg border border-indigo-300 bg-white px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-50">تشغيل كاميرا قراءة SKU</button>
            <button id="captureOcr" type="button" class="hidden rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white">قراءة SKU</button>
            <button id="cameraStop" type="button" class="hidden rounded-lg border px-3 py-2 text-sm">إيقاف الكاميرا</button>
            <button id="barcodeStart" type="button" class="hidden rounded-lg border px-3 py-2 text-sm">قارئ الباركود (اختياري)</button>
            <label class="cursor-pointer rounded-lg border px-3 py-2 text-sm hover:bg-slate-50">اختيار صورة SKU
                <input id="skuImageInput" type="file" accept="image/*" capture="environment" class="sr-only">
            </label>
        </div>
        <p id="cameraSupportMessage" class="hidden break-words text-sm text-amber-700">قراءة الكاميرا المباشرة غير متاحة في هذا المتصفح. يمكنك اختيار صورة SKU أو إدخاله في الحقل أعلاه.</p>
        <div id="cameraPanel" class="relative mt-2 hidden w-full min-w-0 overflow-hidden rounded-xl bg-black">
            <video id="scannerVideo" class="block aspect-[4/3] w-full object-cover" autoplay playsinline muted></video>
            <div class="scan-guide"></div>
            <div id="scanState" class="pointer-events-none absolute inset-x-0 top-2 hidden text-center text-sm font-bold text-amber-300"></div>
        </div>
        <div id="recognizedPanel" class="hidden min-w-0 rounded-lg border border-indigo-200 bg-indigo-50 p-3">
            <label for="recognizedSku" class="block text-sm font-semibold">النص المقروء — راجعه أو عدّله قبل الفرز</label>
            <div class="mt-2 flex min-w-0 gap-2">
                <input id="recognizedSku" class="min-w-0 flex-1 rounded-lg border p-2 text-left font-mono" dir="ltr" autocomplete="off">
                <button id="confirmRecognized" type="button" class="shrink-0 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white">تأكيد وبحث</button>
            </div>
            <p id="ocrText" class="mt-2 break-all text-xs text-slate-600" dir="ltr"></p>
            <div class="mt-2"><canvas id="ocrPreview" class="max-w-full rounded border border-indigo-200 bg-white" aria-label="الصورة بعد المعالجة"></canvas></div>
        </div>
        <canvas id="ocrCanvas" class="hidden"></canvas>
    </section>

    <!-- Orders Table -->
    <section class="rounded-2xl bg-white p-4 shadow sm:p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-bold text-slate-900">الطلبات غير الملغاة (<span id="ordersTotalBadge"><?= count($orders) ?></span>)</h2>
            <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <select id="orderClientFilter" class="w-full sm:w-48 rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                    <option value="">جميع العملاء</option>
                    <option value="self">طلب ذاتي</option>
                    <?php foreach ($delegateClientsForFilter as $dcFilter): ?>
                        <option value="<?= (int)$dcFilter['id'] ?>"><?= htmlspecialchars((string)$dcFilter['name'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <input id="orderTableFilter" type="search" class="w-full sm:w-64 rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="تصفية برقم الطلب أو العميل...">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[680px] text-right text-sm">
                <thead class="border-b bg-slate-50 text-xs font-bold text-slate-600">
                    <tr>
                        <th class="px-3 py-3">رقم الطلب</th>
                        <th class="px-3 py-3">العميل</th>
                        <th class="px-3 py-3 text-center">القطع</th>
                        <th class="px-3 py-3 text-center">المفروز</th>
                        <th class="px-3 py-3 text-center">الحالة</th>
                        <th class="px-3 py-3 text-center">إجراءات</th>
                    </tr>
                </thead>
                <tbody id="ordersTableBody" class="divide-y divide-slate-100">
                    <?php if (!$orders): ?>
                        <tr><td colspan="6" class="py-8 text-center text-slate-500">لا توجد طلبات غير ملغاة حالياً.</td></tr>
                    <?php else: ?>
                        <?php foreach ($orders as $ord):
                            $ordId = (int)$ord['id'];
                            $ordNumber = (string)($ord['order_number'] ?: ('#' . $ordId));
                            $delegateClientId = !empty($ord['delegate_customer_id']) ? (int)$ord['delegate_customer_id'] : 0;
                            $clientDisplayName = $delegateClientId > 0
                                ? (string)($ord['delegate_client_name'] ?: ('عميل #' . $delegateClientId))
                                : 'طلب ذاتي';
                            $clientFilterKey = $delegateClientId > 0 ? (string)$delegateClientId : 'self';
                            $piecesCount = (int)$ord['pieces_count'];
                            $totalLines = (int)$ord['total_lines'];
                            $sortedLines = (int)$ord['sorted_lines'];
                            $canDeleteThisOrder = ((string)$ord['status'] === 'new')
                                && ($sortedLines === 0)
                                && ((float)($ord['paid_amount'] ?? 0) <= 0.009);
                            $statusLabel = (string)($ord['status_label'] ?: translateOrderStatus((string)$ord['status']));
                        ?>
                        <tr class="order-row hover:bg-slate-50"
                            data-order-id="<?= $ordId ?>"
                            data-client-key="<?= htmlspecialchars($clientFilterKey, ENT_QUOTES, 'UTF-8') ?>"
                            data-search="<?= htmlspecialchars(mb_strtolower($ordNumber . ' ' . $clientDisplayName, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>">
                            <td class="px-3 py-3 font-mono font-bold text-slate-900" dir="ltr"><?= htmlspecialchars($ordNumber, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="px-3 py-3 font-semibold text-slate-800">
                                <?php if ($delegateClientId > 0): ?>
                                    <span class="inline-block rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-800 border border-indigo-200"><?= htmlspecialchars($clientDisplayName, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php else: ?>
                                    <span class="inline-block rounded-full bg-purple-50 px-2.5 py-0.5 text-xs font-semibold text-purple-800 border border-purple-200">طلب ذاتي</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-3 text-center font-semibold"><?= $piecesCount ?></td>
                            <td class="px-3 py-3 text-center">
                                <span class="order-sort-ratio inline-block rounded-full px-2.5 py-0.5 text-xs font-bold <?= ($totalLines > 0 && $sortedLines >= $totalLines) ? 'bg-emerald-100 text-emerald-800' : ($sortedLines > 0 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700') ?>" dir="ltr">
                                    <?= $sortedLines ?>/<?= $totalLines ?>
                                </span>
                            </td>
                            <td class="px-3 py-3 text-center">
                                <span class="inline-block rounded-full bg-blue-50 px-2.5 py-0.5 text-xs font-semibold text-blue-700"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </td>
                            <td class="px-3 py-3 text-center">
                                <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                                    <button type="button" class="btn-preview rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100" data-order-id="<?= $ordId ?>">معاينة</button>
                                    <?php if ($canDeleteThisOrder): ?>
                                        <button type="button" class="btn-delete-order rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100" data-order-id="<?= $ordId ?>" data-order-number="<?= htmlspecialchars($ordNumber, ENT_QUOTES, 'UTF-8') ?>">حذف</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- Preview Modal -->
<div id="previewModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="previewModalTitle">
    <div class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-xl">
        <div class="flex items-center justify-between border-b px-4 py-3">
            <div>
                <h3 id="previewModalTitle" class="text-lg font-bold text-slate-900">معاينة منتجات الطلب</h3>
                <p id="previewModalSub" class="text-xs text-slate-500"></p>
            </div>
            <button id="closePreviewModal" type="button" class="rounded-lg border px-3 py-1.5 text-sm font-semibold hover:bg-slate-100">إغلاق</button>
        </div>
        <div class="flex flex-wrap gap-2 border-b bg-slate-50 px-4 py-2.5">
            <button type="button" class="preview-tab rounded-full bg-indigo-600 px-3 py-1 text-xs font-semibold text-white" data-tab="all">الكل (<span id="tabCountAll">0</span>)</button>
            <button type="button" class="preview-tab rounded-full bg-white border px-3 py-1 text-xs font-semibold text-slate-700" data-tab="sorted">مفروز (<span id="tabCountSorted">0</span>)</button>
            <button type="button" class="preview-tab rounded-full bg-white border px-3 py-1 text-xs font-semibold text-slate-700" data-tab="unsorted">غير مفروز (<span id="tabCountUnsorted">0</span>)</button>
        </div>
        <div id="previewModalBody" class="flex-1 overflow-y-auto p-4 space-y-2.5"></div>
    </div>
</div>

<script>
const portalToken = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const csrfToken = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ch]));
}

async function apiPost(payload) {
    const response = await fetch('sorting_portal.php?token=' + encodeURIComponent(portalToken), {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({ ...payload, token: portalToken }),
    });
    const data = await response.json();
    return { ok: response.ok, status: response.status, data };
}

function setScanMessage(text, tone = 'info') {
    const el = document.getElementById('scanMessage');
    el.textContent = text || '';
    const colors = {
        info: 'text-slate-700',
        success: 'text-emerald-700',
        warning: 'text-amber-700',
        error: 'text-red-700',
    };
    el.className = 'min-h-5 break-words text-sm font-semibold ' + (colors[tone] || colors.info);
}

function updateOrderRowCounts(orderId, counts) {
    const row = document.querySelector(`#ordersTableBody tr[data-order-id="${orderId}"]`);
    if (!row || !counts) return;
    const badge = row.querySelector('.order-sort-ratio');
    if (badge) {
        badge.textContent = `${counts.sorted_lines}/${counts.total_lines}`;
        badge.className = 'order-sort-ratio inline-block rounded-full px-2.5 py-0.5 text-xs font-bold ' +
            ((counts.total_lines > 0 && counts.sorted_lines >= counts.total_lines)
                ? 'bg-emerald-100 text-emerald-800'
                : (counts.sorted_lines > 0 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700'));
    }
    if (counts.sorted_lines > 0) {
        row.querySelector('.btn-edit-order')?.remove();
        row.querySelector('.btn-delete-order')?.remove();
    }
}

let lastMatches = [];
function renderSearchMatches(matches) {
    lastMatches = matches || [];
    const box = document.getElementById('searchResults');
    if (!lastMatches.length) {
        box.classList.add('hidden');
        box.replaceChildren();
        return;
    }
    box.classList.remove('hidden');
    box.innerHTML = lastMatches.map(m => {
        const statusBadge = m.is_sorted
            ? '<span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-bold text-emerald-800">مفروز</span>'
            : '<span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-bold text-amber-800">غير مفروز</span>';
        const actionBtn = m.is_sorted
            ? `<button type="button" class="btn-unsort-match rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100" data-item-id="${m.item_id}">إلغاء الفرز</button>`
            : `<button type="button" class="btn-confirm-sort rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" data-item-id="${m.item_id}">تأكيد الفرز</button>`;
        const img = m.image_url ? `<img src="${escapeHtml(m.image_url)}" alt="" class="h-14 w-14 shrink-0 rounded-lg border bg-white object-contain">` : '';
        return `<div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 ${m.is_sorted ? 'border-emerald-200 bg-emerald-50/40' : 'border-indigo-200 bg-indigo-50/40'}">
            <div class="flex min-w-0 flex-1 items-center gap-3">
                ${img}
                <div class="min-w-0">
                    <div class="truncate font-bold text-slate-900">${escapeHtml(m.product_name || m.sku)}</div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-slate-600">
                        <span class="font-mono font-semibold text-indigo-700" dir="ltr">${escapeHtml(m.sku)}</span>
                        <span>· طلب: <b dir="ltr">${escapeHtml(m.order_number)}</b></span>
                        <span>· العميل: <b>${escapeHtml(m.customer_name)}</b></span>
                        <span>· الكمية: <b>${m.quantity}</b></span>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-2">${statusBadge}${actionBtn}</div>
        </div>`;
    }).join('');
}

async function searchSku(rawSku) {
    const sku = String(rawSku || '').trim();
    if (!sku) {
        setScanMessage('أدخل رمز SKU أو امسح الباركود أولاً', 'warning');
        renderSearchMatches([]);
        return;
    }
    setScanMessage('جارٍ البحث...', 'info');
    try {
        const res = await apiPost({ action: 'search_sku', sku });
        if (!res.ok || !res.data.success) {
            setScanMessage(res.data.message || 'غير موجود في الطلبات غير الملغاة', 'error');
            renderSearchMatches([]);
            return;
        }
        const matches = res.data.matches || [];
        const hasUnsorted = matches.some(m => !m.is_sorted);
        setScanMessage(res.data.message, hasUnsorted ? 'info' : 'warning');
        renderSearchMatches(matches);
    } catch (_) {
        setScanMessage('تعذر الاتصال بالخادم أثناء البحث', 'error');
    }
}

document.getElementById('scanForm').addEventListener('submit', e => {
    e.preventDefault();
    searchSku(document.getElementById('skuInput').value);
});

let skuSearchTimer = null;
document.getElementById('skuInput').addEventListener('input', e => {
    clearTimeout(skuSearchTimer);
    const val = e.target.value.trim();
    if (val.length < 2) {
        if (!val) {
            setScanMessage('');
            renderSearchMatches([]);
        }
        return;
    }
    skuSearchTimer = setTimeout(() => searchSku(val), 300);
});

document.getElementById('searchResults').addEventListener('click', async e => {
    const sortBtn = e.target.closest('.btn-confirm-sort');
    const unsortBtn = e.target.closest('.btn-unsort-match');
    const btn = sortBtn || unsortBtn;
    if (!btn) return;
    const itemId = Number(btn.dataset.itemId);
    const action = sortBtn ? 'sort_item' : 'unsort_item';
    btn.disabled = true;
    try {
        const res = await apiPost({ action, item_id: itemId });
        if (!res.ok || !res.data.success) {
            setScanMessage(res.data.message || 'تعذر تحديث حالة الفرز', res.status === 409 ? 'warning' : 'error');
            return;
        }
        setScanMessage(res.data.message, 'success');
        updateOrderRowCounts(res.data.order_id, res.data.counts);
        const match = lastMatches.find(m => m.item_id === itemId);
        if (match) match.is_sorted = (action === 'sort_item');
        renderSearchMatches(lastMatches);
    } catch (_) {
        setScanMessage('حدث خطأ أثناء التحديث', 'error');
    } finally {
        btn.disabled = false;
    }
});

// Orders Table Filter
function applyOrderTableFilters() {
    const q = (document.getElementById('orderTableFilter')?.value || '').trim().toLowerCase();
    const clientKey = document.getElementById('orderClientFilter')?.value || '';
    document.querySelectorAll('#ordersTableBody tr.order-row').forEach(row => {
        const haystack = (row.dataset.search || '').toLowerCase();
        const rowClient = row.dataset.clientKey || '';
        const matchesText = (q === '' || haystack.includes(q));
        const matchesClient = (clientKey === '' || rowClient === clientKey);
        row.classList.toggle('hidden', !(matchesText && matchesClient));
    });
}
document.getElementById('orderTableFilter')?.addEventListener('input', applyOrderTableFilters);
document.getElementById('orderClientFilter')?.addEventListener('change', applyOrderTableFilters);

// Delete (Cancel) Order
document.getElementById('ordersTableBody').addEventListener('click', async e => {
    const delBtn = e.target.closest('.btn-delete-order');
    if (delBtn) {
        const orderId = Number(delBtn.dataset.orderId);
        const ordNum = delBtn.dataset.orderNumber || ('#' + orderId);
        if (!window.confirm(`هل أنت متأكد من إلغاء الطلب ${ordNum}؟ لا يمكن التراجع عن هذا الإجراء.`)) return;
        delBtn.disabled = true;
        try {
            const res = await apiPost({ action: 'delete_order', order_id: orderId });
            if (!res.ok || !res.data.success) {
                alert(res.data.message || 'تعذر إلغاء الطلب');
                delBtn.disabled = false;
                return;
            }
            delBtn.closest('tr')?.remove();
            const badge = document.getElementById('ordersTotalBadge');
            if (badge) badge.textContent = String(document.querySelectorAll('#ordersTableBody tr.order-row').length);
        } catch (_) {
            alert('تعذر الاتصال بالخادم');
            delBtn.disabled = false;
        }
        return;
    }

    const prevBtn = e.target.closest('.btn-preview');
    if (prevBtn) {
        openOrderPreview(Number(prevBtn.dataset.orderId));
    }
});

// Preview Modal
const previewModal = document.getElementById('previewModal');
let previewOrderId = 0;
let previewItems = [];
let previewTab = 'all';

function renderPreviewModalItems() {
    const sortedCount = previewItems.filter(i => i.is_sorted).length;
    const unsortedCount = previewItems.length - sortedCount;
    document.getElementById('tabCountAll').textContent = String(previewItems.length);
    document.getElementById('tabCountSorted').textContent = String(sortedCount);
    document.getElementById('tabCountUnsorted').textContent = String(unsortedCount);

    document.querySelectorAll('.preview-tab').forEach(tab => {
        const active = tab.dataset.tab === previewTab;
        tab.className = 'preview-tab rounded-full px-3 py-1 text-xs font-semibold ' +
            (active ? 'bg-indigo-600 text-white' : 'bg-white border text-slate-700');
    });

    const filtered = previewItems.filter(i => {
        if (previewTab === 'sorted') return i.is_sorted;
        if (previewTab === 'unsorted') return !i.is_sorted;
        return true;
    });

    const body = document.getElementById('previewModalBody');
    if (!filtered.length) {
        body.innerHTML = '<div class="py-8 text-center text-sm text-slate-500">لا توجد منتجات في هذا القسم.</div>';
        return;
    }
    body.innerHTML = filtered.map(item => {
        const img = item.image_url ? `<img src="${escapeHtml(item.image_url)}" alt="" class="h-12 w-12 shrink-0 rounded border bg-white object-contain">` : '';
        const badge = item.is_sorted
            ? '<span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-800">مفروز</span>'
            : '<span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">غير مفروز</span>';
        const btn = item.is_sorted
            ? `<button type="button" class="preview-toggle-sort rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-900" data-action="unsort_item" data-item-id="${item.id}">إلغاء الفرز</button>`
            : `<button type="button" class="preview-toggle-sort rounded-lg bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white" data-action="sort_item" data-item-id="${item.id}">فرز</button>`;
        return `<div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3">
            <div class="flex min-w-0 flex-1 items-center gap-3">
                ${img}
                <div class="min-w-0">
                    <div class="truncate text-sm font-bold text-slate-900">${escapeHtml(item.product_name || item.sku || 'منتج')}</div>
                    <div class="text-xs text-slate-500">
                        ${item.sku ? `<span class="font-mono" dir="ltr">SKU: ${escapeHtml(item.sku)}</span> · ` : ''}
                        الكمية: <b>${item.quantity}</b>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-2">${badge}${btn}</div>
        </div>`;
    }).join('');
}

async function openOrderPreview(orderId) {
    previewOrderId = orderId;
    previewTab = 'all';
    previewItems = [];
    document.getElementById('previewModalTitle').textContent = 'جاري التحميل...';
    document.getElementById('previewModalSub').textContent = '';
    document.getElementById('previewModalBody').innerHTML = '<div class="py-8 text-center text-sm text-slate-500">جاري تحميل المنتجات...</div>';
    previewModal.classList.remove('hidden');
    previewModal.classList.add('flex');

    const res = await apiPost({ action: 'order_items', order_id: orderId });
    if (!res.ok || !res.data.success) {
        document.getElementById('previewModalBody').innerHTML = `<div class="py-8 text-center text-sm text-red-600">${escapeHtml(res.data.message || 'تعذر تحميل المنتجات')}</div>`;
        return;
    }
    document.getElementById('previewModalTitle').textContent = `معاينة الطلب ${res.data.order.order_number}`;
    document.getElementById('previewModalSub').textContent = `العميل: ${res.data.order.customer_name}`;
    previewItems = res.data.items || [];
    renderPreviewModalItems();
}

document.getElementById('closePreviewModal').addEventListener('click', () => {
    previewModal.classList.add('hidden');
    previewModal.classList.remove('flex');
});
previewModal.addEventListener('click', e => {
    if (e.target === previewModal) {
        previewModal.classList.add('hidden');
        previewModal.classList.remove('flex');
    }
});
document.querySelectorAll('.preview-tab').forEach(tab => {
    tab.addEventListener('click', () => {
        previewTab = tab.dataset.tab;
        renderPreviewModalItems();
    });
});
document.getElementById('previewModalBody').addEventListener('click', async e => {
    const btn = e.target.closest('.preview-toggle-sort');
    if (!btn) return;
    const itemId = Number(btn.dataset.itemId);
    const action = btn.dataset.action;
    btn.disabled = true;
    const res = await apiPost({ action, item_id: itemId });
    if (res.ok && res.data.success) {
        const item = previewItems.find(i => i.id === itemId);
        if (item) item.is_sorted = (action === 'sort_item');
        updateOrderRowCounts(previewOrderId, res.data.counts);
        renderPreviewModalItems();
    } else {
        alert(res.data.message || 'تعذر تحديث الحالة');
        btn.disabled = false;
    }
});

// =========================================================================
// PHONE CAMERA OCR & BARCODE SCANNER (preserved from sorting_sort.php)
// =========================================================================
let mediaStream = null;
let ocrWorker = null;

function ensureTesseract() {
    if (window.Tesseract) return Promise.resolve(window.Tesseract);
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
        script.onload = () => resolve(window.Tesseract);
        script.onerror = () => reject(new Error('تعذر تحميل مكتبة قراءة النص'));
        document.head.appendChild(script);
    });
}

async function getOcrWorker() {
    const tesseract = await ensureTesseract();
    if (!ocrWorker) {
        ocrWorker = await tesseract.createWorker('eng');
        await ocrWorker.setParameters({ tessedit_char_whitelist: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' });
    }
    return ocrWorker;
}

function guideCropFromVideo(videoEl, guideEl) {
    const vr = videoEl.getBoundingClientRect();
    const gr = guideEl.getBoundingClientRect();
    const vw = videoEl.videoWidth;
    const vh = videoEl.videoHeight;
    const scale = Math.max(vr.width / vw, vr.height / vh);
    const offX = (vw * scale - vr.width) / 2;
    const offY = (vh * scale - vr.height) / 2;
    let x = (gr.left - vr.left + offX) / scale;
    let y = (gr.top - vr.top + offY) / scale;
    let w = gr.width / scale;
    let h = gr.height / scale;
    const padX = w * 0.05;
    const padY = h * 0.05;
    x -= padX; y -= padY; w += padX * 2; h += padY * 2;
    x = Math.max(0, x); y = Math.max(0, y);
    w = Math.min(vw - x, w); h = Math.min(vh - y, h);
    return { x: Math.round(x), y: Math.round(y), w: Math.round(w), h: Math.round(h) };
}

function otsuThreshold(hist, total) {
    let sum = 0;
    for (let i = 0; i < 256; i++) sum += i * hist[i];
    let sumB = 0, wB = 0, best = -1, threshold = 127;
    for (let t = 0; t < 256; t++) {
        wB += hist[t];
        if (wB === 0) continue;
        const wF = total - wB;
        if (wF === 0) break;
        sumB += t * hist[t];
        const mB = sumB / wB;
        const mF = (sum - sumB) / wF;
        const between = wB * wF * (mB - mF) * (mB - mF);
        if (between > best) { best = between; threshold = t; }
    }
    return threshold;
}

function prepareOcrCanvas(source, crop, mode) {
    const scale = Math.min(4, 160 / crop.h);
    const canvas = document.getElementById('ocrCanvas');
    canvas.width = Math.max(1, Math.round(crop.w * scale));
    canvas.height = Math.max(1, Math.round(crop.h * scale));
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.drawImage(source, crop.x, crop.y, crop.w, crop.h, 0, 0, canvas.width, canvas.height);
    const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
    const data = pixels.data;
    const count = canvas.width * canvas.height;
    const gray = new Uint8Array(count);
    const hist = new Array(256).fill(0);
    for (let i = 0, p = 0; i < data.length; i += 4, p++) {
        const g = Math.round(data[i] * 0.299 + data[i + 1] * 0.587 + data[i + 2] * 0.114);
        gray[p] = g;
        hist[g]++;
    }
    if (mode === 'otsu') {
        const t = otsuThreshold(hist, count);
        let white = 0;
        for (let p = 0; p < count; p++) { gray[p] = gray[p] > t ? 255 : 0; if (gray[p]) white++; }
        if (white < count / 2) for (let p = 0; p < count; p++) gray[p] = 255 - gray[p];
    }
    for (let i = 0, p = 0; i < data.length; i += 4, p++) {
        data[i] = data[i + 1] = data[i + 2] = gray[p];
        data[i + 3] = 255;
    }
    context.putImageData(pixels, 0, 0);
    return canvas;
}

function normalizeRecognizedSku(text) {
    const lines = String(text || '').split(/\r?\n/);
    for (const line of lines) {
        const compact = line.replace(/[^a-z0-9]/gi, '');
        const matches = compact.match(/[a-z]{2}[a-z0-9]{14,19}/gi) || [];
        for (const piece of matches) {
            const prefix = piece.slice(0, 2);
            const digits = piece.slice(2)
                .replace(/[oO]/g, '0')
                .replace(/[lI]/g, '1')
                .replace(/[sS]/g, '5')
                .replace(/[bB]/g, '8');
            if (/^\d{14,19}$/.test(digits)) return prefix.toLowerCase() + digits;
        }
    }
    return '';
}

const ocrAttempts = [['7', 'otsu'], ['7', 'gray'], ['6', 'otsu'], ['6', 'gray'], ['13', 'otsu'], ['13', 'gray']];
let ocrQueue = Promise.resolve();

function showOcrPreview(canvas) {
    const preview = document.getElementById('ocrPreview');
    preview.width = 240;
    preview.height = Math.max(1, Math.round(canvas.height * 240 / canvas.width));
    preview.getContext('2d').drawImage(canvas, 0, 0, preview.width, preview.height);
}

function recognizeCrop(source, crop) {
    const job = ocrQueue.then(async () => {
        const worker = await getOcrWorker();
        let lastText = '';
        for (const [psm, mode] of ocrAttempts) {
            await worker.setParameters({ tessedit_pageseg_mode: psm });
            const canvas = prepareOcrCanvas(source, crop, mode);
            showOcrPreview(canvas);
            const result = await worker.recognize(canvas);
            const text = String(result.data.text || '').trim();
            lastText = 'PSM ' + psm + ' / ' + mode + ': ' + (text || '(no text)');
            const sku = normalizeRecognizedSku(text);
            if (sku) return { sku, text: lastText };
        }
        return { sku: '', text: lastText };
    });
    ocrQueue = job.catch(() => {});
    return job;
}

async function readSkuImage(source, crop) {
    const panel = document.getElementById('recognizedPanel');
    const rawText = document.getElementById('ocrText');
    const target = document.getElementById('recognizedSku');
    panel.classList.remove('hidden');
    rawText.textContent = 'جارٍ قراءة النص…';
    try {
        const result = await recognizeCrop(source, crop);
        rawText.textContent = result.text;
        if (result.sku) { target.value = result.sku; target.select(); }
        else { target.focus(); }
    } catch (error) {
        rawText.textContent = error.message || 'تعذرت قراءة الصورة';
    }
}

const scanStateElement = document.getElementById('scanState');
let autoScanTimer = null;
let autoScanBusy = false;

function setScanState(text) {
    if (!text) { scanStateElement.classList.add('hidden'); return; }
    scanStateElement.textContent = text;
    scanStateElement.classList.remove('hidden');
}

function startAutoScan() {
    stopAutoScan();
    setScanState('جارٍ المسح');
    autoScanTimer = setInterval(runAutoScan, 800);
}

function stopAutoScan() {
    if (autoScanTimer) clearInterval(autoScanTimer);
    autoScanTimer = null;
    autoScanBusy = false;
    setScanState('');
}

async function runAutoScan() {
    if (autoScanBusy || !mediaStream || !video.videoWidth) return;
    autoScanBusy = true;
    try {
        const crop = guideCropFromVideo(video, cameraPanel.querySelector('.scan-guide'));
        const result = await recognizeCrop(video, crop);
        if (result.sku) {
            document.getElementById('recognizedSku').value = result.sku;
            document.getElementById('recognizedPanel').classList.remove('hidden');
            document.getElementById('ocrText').textContent = result.text;
            setScanState('تم التعرف على الرمز');
        }
    } catch (_) {
    } finally {
        autoScanBusy = false;
    }
}

const cameraStart = document.getElementById('cameraStart');
const cameraPanel = document.getElementById('cameraPanel');
const video = document.getElementById('scannerVideo');
if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    cameraStart.disabled = true;
    cameraStart.classList.add('cursor-not-allowed', 'opacity-50');
    document.getElementById('cameraSupportMessage').classList.remove('hidden');
} else {
    cameraStart.addEventListener('click', async () => {
        try {
            mediaStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } } });
            video.srcObject = mediaStream;
            cameraPanel.classList.remove('hidden');
            document.getElementById('captureOcr').classList.remove('hidden');
            document.getElementById('cameraStop').classList.remove('hidden');
            if ('BarcodeDetector' in window) document.getElementById('barcodeStart').classList.remove('hidden');
            startAutoScan();
        } catch (error) {
            setScanMessage('تعذر تشغيل الكاميرا: ' + (error.message || ''), 'error');
        }
    });
}

document.getElementById('cameraStop').addEventListener('click', () => {
    stopAutoScan();
    mediaStream?.getTracks().forEach(t => t.stop());
    mediaStream = null;
    cameraPanel.classList.add('hidden');
    document.getElementById('captureOcr').classList.add('hidden');
    document.getElementById('cameraStop').classList.add('hidden');
    document.getElementById('barcodeStart').classList.add('hidden');
});

document.getElementById('captureOcr').addEventListener('click', () => {
    if (!video.videoWidth) return;
    readSkuImage(video, guideCropFromVideo(video, cameraPanel.querySelector('.scan-guide')));
});

document.getElementById('skuImageInput').addEventListener('change', e => {
    const file = e.target.files?.[0];
    if (!file) return;
    const img = new Image();
    img.onload = () => readSkuImage(img, { x: 0, y: 0, w: img.width, h: img.height });
    img.src = URL.createObjectURL(file);
});

document.getElementById('confirmRecognized').addEventListener('click', () => {
    const sku = document.getElementById('recognizedSku').value.trim();
    if (!sku) return;
    document.getElementById('skuInput').value = sku;
    searchSku(sku);
});

document.getElementById('barcodeStart').addEventListener('click', async () => {
    if (!('BarcodeDetector' in window) || !mediaStream) return;
    try {
        const detector = new window.BarcodeDetector();
        const codes = await detector.detect(video);
        if (codes.length && codes[0].rawValue) {
            document.getElementById('skuInput').value = codes[0].rawValue;
            searchSku(codes[0].rawValue);
        } else {
            setScanMessage('لم يتم اكتشاف باركود واضح في الإطار', 'warning');
        }
    } catch (_) {
        setScanMessage('تعذر تشغيل قارئ الباركود', 'error');
    }
});
</script>
</body>
</html>
