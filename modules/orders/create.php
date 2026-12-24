<?php
ini_set('display_errors', '0');
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/order_accounting_helpers.php';
require_once '../../includes/order_totals.php';
require_once '../../includes/shein_cart_session.php';
require_once '../../includes/order_upload_helpers.php';
require_once '../../includes/csrf.php';
yaman_csrf_require_post();

// Check add permission
if (!hasPermission($_SESSION['user_id'], 'orders', 'add')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لإنشاء طلب جديد';
    header('Location: index.php');
    exit();
}

// Get user role and admin status for permission checks
$user_role = $_SESSION['role'] ?? 'employee';
$is_super_admin = isset($_SESSION['is_admin']) && $_SESSION['is_admin'] == 1;

require_once '../../includes/auto_generate_helpers.php'; // Ensure this file is included for createInvoiceForOrder and generateOrderNumber
require_once 'discount_functions.php';
require_once '../../includes/shein_helpers.php';
require_once '../../includes/sorting_notifications_helpers.php';

sheinEnsureSchema($db);

$page_title = 'إنشاء طلب جديد';
$configured_tax_rate = 0.0;
try {
    $tax_rate_stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'tax_rate' LIMIT 1");
    $tax_rate_stmt->execute();
    $configured_tax_rate = max(0.0, min(100.0, (float)$tax_rate_stmt->fetchColumn()));
} catch (PDOException $e) {
    error_log('Could not load configured tax rate: ' . $e->getMessage());
}
$default_exchange_rate = 140.0;
try {
    $rate_stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $rate_stmt->execute();
    $loaded_rate = (float)$rate_stmt->fetchColumn();
    if ($loaded_rate > 0) $default_exchange_rate = $loaded_rate;
} catch (PDOException $e) {
    error_log('Could not load exchange rate: ' . $e->getMessage());
}
$error_message = '';
$success_message = '';
$uploadedFilesToCleanup = [];
$creator_name = $_SESSION['username'] ?? 'المستخدم الحالي';

function sheinSaveCartImage(PDO $db, int $orderId, array $product, int $displayOrder, int $userId): bool
{
    $url = (string)($product['image_url'] ?? '');
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($host, ['img.ltwebstatic.com', 'img.shein.com'], true)) return false;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE => 8 * 1024 * 1024,
        CURLOPT_USERAGENT => 'YamanOrderCartImporter/1.0',
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $mime = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
    curl_close($ch);
    if (!is_string($body) || $status !== 200 || strlen($body) > 8 * 1024 * 1024 || !str_starts_with($mime, 'image/')) return false;

    $imageInfo = @getimagesizefromstring($body);
    $extension = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$imageInfo[2] ?? 0] ?? null;
    if ($extension === null) return false;

    $directory = dirname(__DIR__, 2) . '/uploads/orders/images/';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) return false;
    $fileName = 'order_' . $orderId . '_shein_' . bin2hex(random_bytes(8)) . '.' . $extension;
    if (file_put_contents($directory . $fileName, $body, LOCK_EX) === false) return false;
    $GLOBALS['uploadedFilesToCleanup'][] = $directory . $fileName;
    $label = trim((string)($product['goods_sn'] ?? 'SHEIN product'));
    $db->prepare("INSERT INTO order_images (order_id, image_path, image_name, image_type, image_size, display_order, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$orderId, 'uploads/orders/images/' . $fileName, $label, 'image/' . ($extension === 'jpg' ? 'jpeg' : $extension), strlen($body), $displayOrder, $userId]);
    return true;
}

// Get discount rules
$discount_rules = getAllDiscountRules($db);

// Get customers for dropdown with customer type information
$customers_stmt = $db->prepare("
    SELECT c.id, c.name, c.customer_code, c.mobile_number, c.whatsapp_number, c.email, c.city_id, c.city_name, c.currency,
           ct.id as type_id, ct.name as type_name, ct.discount_percentage as type_discount
    FROM customers c
    LEFT JOIN customer_types ct ON c.customer_type_id = ct.id
    WHERE c.is_active = 1
    ORDER BY c.name
");
$customers_stmt->execute();
$customers = $customers_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get products for dropdown
try {
    $products_stmt = $db->prepare("SELECT id, name, price FROM products WHERE is_active = 1 ORDER BY name");
    $products_stmt->execute();
    $products = $products_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // If products table doesn't exist yet
    $products = [];
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    yaman_setup_gate_response($db);
    $customer_id = intval($_POST['customer_id'] ?? 0);
    $items = $_POST['items'] ?? [];
    $notes = trim($_POST['notes'] ?? '');
    $shipping_cost = floatval($_POST['shipping_cost'] ?? 0);
    $expected_delivery_date = $_POST['expected_delivery_date'] ?? null;
    $order_link = trim($_POST['order_link'] ?? '');
    $additional_link = trim($_POST['additional_link'] ?? '');
    $notification_method = $_POST['notification_method'] ?? [];
    $coupon_code = trim($_POST['coupon_code'] ?? '');
    $shein_items = $_POST['shein_items'] ?? [];
    $cart_import_token = trim((string)($_POST['shein_cart_import_token'] ?? ''));
    $cart_import_entry = $cart_import_token !== '' ? yaman_shein_get_import($cart_import_token, 'admin', (int)$_SESSION['user_id']) : null;
    $cart_import = is_array($cart_import_entry['cart'] ?? null) ? $cart_import_entry['cart'] : null;
    $errors = [];
    $submittedCartItems = is_array($items) && isset($items[0]) && is_array($items[0]) ? $items[0] : [];
    $submittedSheinItems = is_array($shein_items) ? $shein_items : [];
    $sheinAppTotalSar = null;
    $sheinAppTotalYer = null;
    $sheinAccountDiscountSar = null;
    $sheinAccountDiscountYer = null;
    
    // START: New field for editable discount
    $automatic_discount_percentage = floatval($_POST['automatic_discount_percentage'] ?? 0);
    // END: New field

    // Flat orders: pieces + total on the header, plus one order_items row per piece.
    $flatItemCount = max(1, (int)($submittedCartItems['item_count'] ?? 1));
    $flatOrderTotal = $submittedCartItems['total'] ?? '0';
    $maxOrderTotal = 99999999.99;
    $maxOrderQuantity = 10000;
    $addons_price = 0.0;
    if (!$cart_import) {
        $skuCardRows = [];
        $skuCardTotalYer = 0.0;
        $skuCardPieces = 0;
        if (!empty($submittedSheinItems)) {
            $skuCardRate = $default_exchange_rate;
            foreach ($submittedSheinItems as $idx => $sRow) {
                if (!is_array($sRow) || !empty($sRow['removed'])) continue;
                $mName = trim((string)($sRow['name'] ?? ''));
                $mSku = trim((string)($sRow['sku'] ?? $sRow['goods_sn'] ?? ''));
                $mSar = is_numeric($sRow['unit_price_sar'] ?? null) ? round(max(0.0, (float)$sRow['unit_price_sar']), 4) : 0.0;
                $mYer = is_numeric($sRow['unit_price'] ?? null) ? round(max(0.0, (float)$sRow['unit_price']), 2) : null;
                $mQty = max(1, (int)($sRow['quantity'] ?? 1));
                // Flat-order product cards save as normal order_items rows,
                // one per piece, carrying the typed SKU (empty SKU rows
                // still exist and sort by hand). Only the add-product
                // button/handler stays removed.
                if ($mName === '' && $mSku === '' && $mSar <= 0) $mName = 'منتج يدوي';
                if ($mName === '') $mName = $mSku !== '' ? ('SHEIN SKU ' . $mSku) : 'منتج يدوي';
                $mYerUnit = $mYer ?? round($mSar * $skuCardRate, 2);
                $skuCardPieces += $mQty;
                $skuCardTotalYer = round($skuCardTotalYer + ($mYerUnit * $mQty), 2);
                $skuCardRows[] = [
                    'upload_index' => (int)$idx,
                    'sku' => $mSku,
                    'goods_sn' => $mSku,
                    'name' => $mName,
                    'quantity' => $mQty,
                    'price' => $mYerUnit,
                    'price_sar' => $mSar > 0 ? $mSar : (($mYerUnit > 0 && $skuCardRate > 0) ? round($mYerUnit / $skuCardRate, 4) : null),
                    'link' => '',
                    'manual_line' => true,
                ];
            }
        }
        if ($skuCardRows) {
            $typedPieces = is_numeric($submittedCartItems['item_count'] ?? null) ? (int)$submittedCartItems['item_count'] : $skuCardPieces;
            if ($typedPieces < $skuCardPieces) {
                $errors[] = 'عدد القطع لا يمكن أن يكون أقل من عدد القطع المجلوبة من SHEIN (' . $skuCardPieces . ').';
            }
            if ($typedPieces > $maxOrderQuantity) {
                $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
                $typedPieces = $skuCardPieces;
            }
            // Raising عدد القطع past the typed cards creates qty=1 manual
            // lines (editable SKU/name/price in the form; empty ones still
            // save as sortable order_items). Typed total money never moves.
            for ($extra = $skuCardPieces; $extra < $typedPieces; $extra++) {
                $skuCardRows[] = [
                    'upload_index' => 100000 + $extra, 'sku' => '', 'goods_sn' => '',
                    'name' => 'منتج يدوي', 'quantity' => 1, 'price' => 0.0,
                    'price_sar' => null, 'link' => '', 'manual_line' => true,
                ];
            }
            $flatItemCount = min($maxOrderQuantity, max(1, $typedPieces, $skuCardPieces));
        }
        $shein_items = $skuCardRows;
        // items[0][total] is entered in YER ("الإجمالي (ريال يمني)"): save it
        // exactly, with no exchange-rate multiplication. Priced SKU cards
        // only fill the total when the field is zero, so an SKU-only card
        // cannot zero an entered total (F4: typed total is standalone).
        $enteredTotalYer = is_numeric($flatOrderTotal) && is_finite((float)$flatOrderTotal)
            ? (float)$flatOrderTotal
            : -1.0;
        $flatOrderTotal = yaman_resolve_manual_order_total_yer(max(0.0, $enteredTotalYer), $skuCardTotalYer);
        // Zero total with typed SKU lines must never save silently (the JS
        // banner blocks it first; this mirrors it if JS is bypassed). Priced
        // cards filling the total above are exempt: that total is not zero.
        $hasTypedSkuLine = false;
        foreach ($skuCardRows as $typedRow) {
            if (trim((string)($typedRow['sku'] ?? '')) !== '' || trim((string)($typedRow['name'] ?? '')) !== 'منتج يدوي') { $hasTypedSkuLine = true; break; }
        }
        if ($hasTypedSkuLine && $enteredTotalYer <= 0 && $skuCardTotalYer <= 0) {
            $errors[] = 'إجمالي الطلب صفر — أدخل الإجمالي قبل الحفظ.';
        }
        if ($enteredTotalYer < 0 || $flatOrderTotal > $maxOrderTotal) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
            $flatOrderTotal = 0;
        }
        if (!$skuCardRows && (!is_numeric($submittedCartItems['item_count'] ?? null) || (int)$submittedCartItems['item_count'] < 1 || (int)$submittedCartItems['item_count'] > $maxOrderQuantity || (float)$submittedCartItems['item_count'] !== (float)(int)$submittedCartItems['item_count'])) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
            $flatItemCount = 1;
        }
        if (!$skuCardRows) {
            // Flat order with no product cards: one row per piece so the
            // order shows in sorting and can be sorted by hand. Typed SKU
            // (items[0][sku]) is carried on every row; empty stays empty.
            $flatSku = trim((string)($submittedCartItems['sku'] ?? ''));
            $flatName = trim((string)($submittedCartItems['notes'] ?? '')) ?: 'منتج يدوي';
            $flatUnitYer = $flatItemCount > 0 ? round((float)$flatOrderTotal / $flatItemCount, 4) : 0.0;
            $shein_items = [[
                'upload_index' => 0,
                'sku' => $flatSku,
                'goods_sn' => $flatSku,
                'name' => $flatName,
                'quantity' => $flatItemCount,
                'price' => $flatUnitYer,
                'price_sar' => ($flatUnitYer > 0 && $default_exchange_rate > 0) ? round($flatUnitYer / $default_exchange_rate, 4) : null,
                'link' => trim((string)($submittedCartItems['product_link'] ?? '')),
            ]];
        }
        $notes = trim((string)($submittedCartItems['notes'] ?? $notes));
        $order_link = trim((string)($submittedCartItems['product_link'] ?? $order_link));
        $additional_link = trim((string)($submittedCartItems['additional_link'] ?? $additional_link));
    }

    // 1. CLEAN UP ITEMS: Remove empty items to prevent "Product #1" ghost values
    if ($cart_import_token !== '' && !$cart_import) {
        $errors[] = 'بيانات استيراد سلة SHEIN انتهت؛ أعد جلب السلة قبل حفظ الطلب';
        $cart_import = null;
    }
    if ($cart_import) {
        try {
            // Only the fetched cart lines save. Submitted rows past the saved
            // basket (former manual rows) are ignored, never appended.
            $savedTotals = yaman_shein_recalculate_items(
                is_array($cart_import['items'] ?? null) ? $cart_import['items'] : [],
                (float)($cart_import['exchange_rate_sar_yer'] ?? 0),
                $submittedSheinItems
            );
        } catch (InvalidArgumentException $e) {
            $errors[] = 'تعذر التحقق من كميات أو أسعار سلة SHEIN؛ أعد مراجعة السطور.';
            $savedTotals = ['items' => [], 'item_count' => 0, 'cart_total_sar' => 0, 'cart_total_yer' => 0];
        }
        $cart_import['items'] = $savedTotals['items'];
        $cart_import['item_count'] = $savedTotals['item_count'];
        $cart_import['cart_total_sar'] = $savedTotals['cart_total_sar'];
        $cart_import['cart_total_yer'] = $savedTotals['cart_total_yer'];
        if ((int)$savedTotals['item_count'] > $maxOrderQuantity || (float)$savedTotals['cart_total_yer'] > $maxOrderTotal) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
        }
        $editedAppCurrency = ($_POST['shein_app_checkout_total_edited_currency'] ?? 'sar') === 'yer' ? 'yer' : 'sar';
        $rawAppTotal = trim((string)($_POST[$editedAppCurrency === 'yer' ? 'shein_app_checkout_total_yer' : 'shein_app_checkout_total_sar'] ?? ''));
        $manualAppTotal = (($_POST['shein_app_checkout_total_mode'] ?? 'auto') === 'manual' && $rawAppTotal !== '');
        if ($rawAppTotal !== '') {
            if (!is_numeric($rawAppTotal) || !is_finite((float)$rawAppTotal) || (float)$rawAppTotal < 0) {
                $errors[] = 'إجمالي تطبيق SHEIN يجب أن يكون مبلغًا صحيحًا غير سالب.';
            }
        }
        $appAdjustment = yaman_shein_checkout_total_pair(
            (float)$savedTotals['cart_total_sar'],
            (float)$savedTotals['cart_total_yer'],
            $manualAppTotal ? (float)$rawAppTotal : null,
            $editedAppCurrency === 'yer' ? 'YER' : 'SAR',
            (float)$cart_import['exchange_rate_sar_yer'],
            !$manualAppTotal
        );
        $sheinAppTotalSar = $appAdjustment['app_total_sar'];
        $sheinAppTotalYer = $appAdjustment['app_total_yer'];
        $sheinAccountDiscountSar = $appAdjustment['account_discount_sar'];
        $sheinAccountDiscountYer = $appAdjustment['account_discount_yer'];
        $effectiveSheinTotalYer = $appAdjustment['effective_total_yer'];

        // Manual lines exist only because عدد القطع was raised past the
        // fetched pieces (no add-product button). They post as manual_items,
        // qty=1 each, editable SKU/name/price (YER); the typed total stays
        // the order total (F4) whatever price a manual line carries.
        $manualRows = [];
        $postedManualRows = is_array($_POST['manual_items'] ?? null) ? $_POST['manual_items'] : [];
        foreach ($postedManualRows as $manualIdx => $manualRow) {
            if (!is_array($manualRow)) continue;
            $manualSku = trim((string)($manualRow['sku'] ?? ''));
            $manualName = trim((string)($manualRow['name'] ?? ''));
            $manualPriceRaw = $manualRow['unit_price'] ?? $manualRow['price'] ?? '';
            if ($manualPriceRaw !== '' && (!is_numeric($manualPriceRaw) || !is_finite((float)$manualPriceRaw) || (float)$manualPriceRaw < 0 || (float)$manualPriceRaw > $maxOrderTotal)) {
                $errors[] = 'سعر السطر اليدوي يجب أن يكون مبلغًا صحيحًا غير سالب.';
                continue;
            }
            $manualPriceYer = $manualPriceRaw === '' ? 0.0 : round((float)$manualPriceRaw, 2);
            if ($manualName === '') $manualName = $manualSku !== '' ? ('SHEIN SKU ' . $manualSku) : 'منتج يدوي';
            $cartRate = (float)($cart_import['exchange_rate_sar_yer'] ?? 0);
            $manualRows[] = [
                'upload_index' => 100000 + (int)$manualIdx,
                'sku' => $manualSku, 'goods_sn' => $manualSku, 'sku_code' => '',
                'name' => $manualName, 'image' => '', 'link' => '', 'quantity' => 1,
                'price' => $manualPriceYer,
                'price_sar' => ($manualPriceYer > 0 && $cartRate > 0) ? round($manualPriceYer / $cartRate, 4) : null,
                'imported_price_sar' => null, 'original_price_sar' => null,
                'color' => '', 'size' => '', 'details' => '', 'seller_name' => '', 'short_note' => '',
                'manual_line' => true,
            ];
        }

        $fetchedCount = (int)$cart_import['item_count'];
        $submittedTotalCount = is_numeric($submittedCartItems['item_count'] ?? null)
            ? (int)$submittedCartItems['item_count']
            : $fetchedCount;
        $submittedTotalAmount = is_numeric($submittedCartItems['total'] ?? null)
            ? round((float)$submittedCartItems['total'], 2)
            : $effectiveSheinTotalYer;
        // Fewer pieces than the SHEIN lines is refused (the form warns and
        // asks, then normalises before submit, so this is a stale POST).
        // More pieces are manual lines: posted manual_items fill the excess,
        // any remainder becomes empty qty=1 manual lines.
        if ($fetchedCount === 0) {
            $errors[] = 'لا توجد سطور SHEIN في الطلب؛ اجلب سلة أو امسح رابط السلة.';
        } elseif ($submittedTotalCount < $fetchedCount) {
            $errors[] = 'عدد القطع لا يمكن أن يكون أقل من عدد القطع المجلوبة من SHEIN (' . $fetchedCount . ').';
        } elseif ($submittedTotalCount > $maxOrderQuantity) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
        }
        if (count($manualRows) > $maxOrderQuantity) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
            $manualRows = array_slice($manualRows, 0, $maxOrderQuantity);
        }
        $manualLineCount = max(count($manualRows), $submittedTotalCount - $fetchedCount, 0);
        for ($extra = count($manualRows); $extra < $manualLineCount; $extra++) {
            $manualRows[] = [
                'upload_index' => 200000 + $extra, 'sku' => '', 'goods_sn' => '', 'sku_code' => '',
                'name' => 'منتج يدوي', 'image' => '', 'link' => '', 'quantity' => 1,
                'price' => 0.0, 'price_sar' => null, 'imported_price_sar' => null,
                'original_price_sar' => null, 'color' => '', 'size' => '', 'details' => '',
                'seller_name' => '', 'short_note' => '', 'manual_line' => true,
            ];
        }
        if ($submittedTotalAmount + 0.01 < $effectiveSheinTotalYer) {
            $errors[] = 'إجمالي الطلب لا يمكن أن يقل عن إجمالي سلة SHEIN المستوردة.';
            $submittedTotalAmount = $effectiveSheinTotalYer;
        }
        // F4: typed total is standalone; manual-line prices never move it.
        // manual_extra_rows in the POST are still ignored.
        if ($fetchedCount > $maxOrderQuantity || $effectiveSheinTotalYer > $maxOrderTotal) {
            $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب أو عدد القطع.';
        }

        $combinedCount = $fetchedCount + count($manualRows);
        $combinedTotal = round($submittedTotalAmount, 2); // F4 typed total wins
        $items = [[
            'product_link' => trim((string)($submittedCartItems['product_link'] ?? '')),
            'item_count' => $combinedCount,
            'total' => $combinedTotal,
            'price' => $combinedTotal / max(1, $combinedCount),
            'notes' => trim((string)($submittedCartItems['notes'] ?? '')),
        ]];
        $shein_items = array_map(static function (array $item): array {
            return [
                'sku' => (string)$item['goods_sn'],
                'goods_sn' => (string)$item['goods_sn'],
                'sku_code' => (string)$item['sku_code'],
                'name' => (string)$item['title'],
                'image' => (string)($item['image_url'] ?? ''),
                'link' => (string)$item['product_url'],
                'quantity' => (int)$item['quantity'],
                'price' => (float)$item['unit_price_yer'],
                'price_sar' => (float)$item['unit_price_sar'],
                'imported_price_sar' => (float)$item['imported_unit_price_sar'],
                'original_price_sar' => (float)($item['original_unit_price_sar'] ?? $item['unit_price_sar']),
                'color' => (string)($item['color'] ?? ''),
                'size' => (string)($item['size'] ?? ''),
                'details' => (string)($item['attributes'] ?? ''),
                'seller_name' => (string)($item['seller_name'] ?? ''),
                'short_note' => (string)($item['short_note'] ?? ''),
            ];
        }, $cart_import['items']);
        $shein_items = array_merge($shein_items, $manualRows);
    }
    $clean_items = [];
    foreach ($items as $itm) {
        if (!is_array($itm)) {
            continue;
        }
        $p_link = trim($itm['product_link'] ?? $itm['link'] ?? '');
        $raw_total = $itm['total'] ?? 0;
        $raw_quantity = $itm['item_count'] ?? $itm['quantity'] ?? 1;
        if (!is_numeric($raw_total) || !is_numeric($raw_quantity)) {
            $errors[] = 'قيمة أو كمية المنتج غير صالحة';
            continue;
        }
        $p_total = round((float)$raw_total, 2);
        $p_quantity = (int)$raw_quantity;
        if (!is_finite($p_total) || $p_total < 0 || $p_quantity < 1 || abs((float)$raw_quantity - $p_quantity) > 0.000001) {
            $errors[] = 'يجب إدخال كمية صحيحة وإجمالي غير سالب لكل منتج';
            continue;
        }
        $itm['item_count'] = $p_quantity;
        $itm['quantity'] = $p_quantity;
        $itm['total'] = $p_total;
        $itm['price'] = $p_quantity > 0 ? round($p_total / $p_quantity, 4) : 0;
        $p_notes = trim($itm['notes'] ?? '');
        
        // Only add if there is a link OR a value OR notes. Skip completely empty rows.
        if (!empty($p_link) || $p_total > 0 || !empty($p_notes)) {
            $clean_items[] = $itm;
        }
    }
    if ($cart_import) {
        $items = $clean_items;
    } else {
        $items = [[
        'product_link' => trim((string)($submittedCartItems['product_link'] ?? '')),
        'additional_link' => trim((string)($submittedCartItems['additional_link'] ?? '')),
        'item_count' => $flatItemCount,
        'quantity' => $flatItemCount,
        'total' => round((float)$flatOrderTotal, 2),
        'price' => $flatItemCount > 0 ? round((float)$flatOrderTotal / $flatItemCount, 4) : 0,
        'notes' => trim((string)($submittedCartItems['notes'] ?? '')),
        ]];
    }
    $flat_item_count = $cart_import ? null : $flatItemCount;
    $submittedBasketHost = strtolower((string)parse_url((string)($submittedCartItems['product_link'] ?? ''), PHP_URL_HOST));
    if (!$cart_import && in_array($submittedBasketHost, ['onelink.shein.com', 'm.shein.com', 'ar.shein.com'], true)) {
        $errors[] = 'اجلب بيانات سلة SHEIN قبل حفظ الطلب.';
    }

    // Flat mode uses the standalone additional-link input; imported mode uses the row fields.
    if (!$cart_import) $additional_link = trim((string)($_POST['additional_link'] ?? ''));

    // Backward compatibility for order links
    if (empty($order_link) && !empty($items) && !empty($items[0]['product_link'])) {
        $order_link = trim($items[0]['product_link']);
    }
    if (empty($additional_link) && !empty($items) && !empty($items[0]['additional_link'])) {
        $additional_link = trim($items[0]['additional_link']);
    }

    // Validation

    if (empty($customer_id)) {
        $errors[] = 'يرجى اختيار العميل';
    }

    if (!is_finite($shipping_cost) || $shipping_cost < 0) {
        $errors[] = 'الشحن لا يمكن أن يكون سالباً';
    }

    if ($cart_import && (empty($items) || !is_array($items) || count($items) === 0)) {
        $errors[] = 'يرجى إضافة منتج واحد على الأقل';
    }

    $clean_shein_items = [];
    if (is_array($shein_items)) {
        foreach ($shein_items as $index => $shein_item) {
            $shein_sku   = $cart_import ? trim((string)($shein_item['goods_sn'] ?? '')) : sheinNormalizeSku($shein_item['sku'] ?? '');
            $shein_name  = trim($shein_item['name']  ?? '');
            $shein_image = trim($shein_item['image'] ?? '');

            $hasName = $shein_name !== '';
            $hasSku = $shein_sku !== '';
            $hasPrice = is_numeric($shein_item['price'] ?? null) && (float)$shein_item['price'] > 0;
            $isManualLine = !empty($shein_item['manual_line']);
            if (!$hasName && !$hasSku && !$hasPrice && !$isManualLine) continue;
            if ((!$hasName || (!$hasSku && !$hasPrice)) && !$isManualLine) {
                $errors[] = 'السطر ' . ((int)$index + 1) . ': أدخل اسم المنتج ورمز SKU أو سعراً أكبر من صفر.';
                continue;
            }
            if ($isManualLine && $shein_name === '') $shein_name = 'منتج يدوي';
            $clean_shein_items[] = [
                'upload_index' => (int)($shein_item['upload_index'] ?? $index),
                'notes' => trim((string)($shein_item['notes'] ?? '')),
                'sku'   => $shein_sku,
                'goods_sn' => $cart_import ? $shein_sku : null,
                'sku_code' => $cart_import ? trim((string)($shein_item['sku_code'] ?? '')) : null,
                'name'  => $shein_name,
                'image' => $shein_image,
                'link' => $cart_import ? trim((string)($shein_item['link'] ?? '')) : '',
                'quantity' => max(1, (int)($shein_item['quantity'] ?? 1)),
                'price' => max(0, (float)($shein_item['price'] ?? 0)),
                'price_sar' => isset($shein_item['price_sar']) ? max(0, (float)$shein_item['price_sar']) : null,
                'imported_price_sar' => ($cart_import && isset($shein_item['imported_price_sar'])) ? max(0, (float)$shein_item['imported_price_sar']) : null,
                'original_price_sar' => ($cart_import && isset($shein_item['original_price_sar'])) ? max(0, (float)$shein_item['original_price_sar']) : null,
                'color' => $cart_import ? trim((string)($shein_item['color'] ?? '')) : '',
                'size' => $cart_import ? trim((string)($shein_item['size'] ?? '')) : '',
                'details' => $cart_import ? trim((string)($shein_item['details'] ?? '')) : '',
                'manual_line' => $isManualLine,
            ];
        }
    }

    $shein_items = $clean_shein_items;

    if (!empty($errors)) {
        $error_message = implode(' • ', $errors);
    } else {
        try {
            $db->beginTransaction();

            // Calculate subtotal (before discount)
            $subtotal_amount = $cart_import
                ? 0.0
                : round((float)$flatOrderTotal, 2);
            if ($cart_import) foreach ($items as $item) {
                $quantity = (int)($item['item_count'] ?? $item['quantity'] ?? 1);
                $unit_price = (float)($item['price'] ?? 0);
                $subtotal_amount += round($quantity * $unit_price, 2);
            }
            $subtotal_amount = round($subtotal_amount, 2);
            if ($subtotal_amount > $maxOrderTotal) {
                $errors[] = 'تعذر حفظ الطلب بسبب تجاوز الحد المسموح لإجمالي الطلب.';
            }

            // Get customer type information
            $customer_stmt = $db->prepare("
                SELECT c.*, ct.name as type_name
                FROM customers c
                LEFT JOIN customer_types ct ON c.customer_type_id = ct.id
                WHERE c.id = ?
            ");
            $customer_stmt->execute([$customer_id]);
            $customer = $customer_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                $db->rollBack();
                $error_message = 'العميل المحدد غير صالح أو تم حذفه.';
                throw new Exception($error_message);
            }
            $customer_type_name = $customer['type_name'] ?? '';

            // Calculate automatic discount amount based on form input
            $automatic_discount_percentage = floatval($_POST['automatic_discount_percentage'] ?? 0);
            $automatic_discount_amount = round($subtotal_amount * ($automatic_discount_percentage / 100), 2);

            // Calculate discount using coupon
            $discount_info = [];
            $requires_approval = false;
            $coupon_id = null;

            if (!empty($coupon_code)) {
                try {
                    $tableCheck = $db->query("SHOW TABLES LIKE 'coupons'");
                    if ($tableCheck->rowCount() == 0) throw new Exception();
                } catch (PDOException $e) {
                    $errors[] = 'نظام الكوبونات غير متاح';
                    throw new Exception(implode(' • ', $errors));
                }

                $coupon_stmt = $db->prepare("
                    SELECT * FROM coupons
                    WHERE coupon_code = ?
                    AND is_active = 1
                    AND (start_date IS NULL OR start_date <= CURDATE())
                    AND (end_date IS NULL OR end_date >= CURDATE())
                    AND (usage_limit IS NULL OR used_count < usage_limit)
                ");
                $coupon_stmt->execute([$coupon_code]);
                $coupon = $coupon_stmt->fetch(PDO::FETCH_ASSOC);

                if ($coupon) {
                    // CHECK PER-CUSTOMER USAGE LIMIT
                    if (isset($coupon['user_usage_limit']) && $coupon['user_usage_limit'] !== null) {
                        $usage_check_stmt = $db->prepare("
                            SELECT COUNT(*) FROM coupon_usage
                            WHERE coupon_id = :coupon_id AND customer_id = :customer_id
                        ");
                        $usage_check_stmt->execute([
                            ':coupon_id' => $coupon['id'],
                            ':customer_id' => $customer_id
                        ]);
                        $customer_usage_count = $usage_check_stmt->fetchColumn();

                        if ($customer_usage_count >= $coupon['user_usage_limit']) {
                            $errors[] = 'لقد وصلت إلى الحد الأقصى لاستخدام هذا الكوبون';
                        }
                    }

                    if (empty($errors) && $subtotal_amount >= $coupon['min_order_amount']) {
                        $coupon_id = $coupon['id'];
                        $discount_info['discount_type'] = $coupon['discount_type'];
                        $discount_info['discount_value'] = $coupon['discount_value'];

                        if ($coupon['discount_type'] === 'percentage') {
                            $discount_amount = round($subtotal_amount * ($coupon['discount_value'] / 100), 2);
                            if ($coupon['max_discount_amount'] && $discount_amount > $coupon['max_discount_amount']) {
                                $discount_amount = $coupon['max_discount_amount'];
                            }
                            $discount_info['discount_amount'] = $discount_amount;
                        } else { // 'fixed'
                            $discount_info['discount_amount'] = min($coupon['discount_value'], $subtotal_amount);
                        }
                    } elseif (empty($errors)) {
                        $errors[] = 'الحد الأدنى للطلب لاستخدام هذا الكوبون هو ' . $coupon['min_order_amount'];
                    }
                } else {
                    $errors[] = 'الكوبون غير صحيح أو منتهي الصلاحية';
                }
            } else {
                $discount_info['discount_type'] = null;
                $discount_info['discount_value'] = 0;
                $discount_info['discount_amount'] = 0;
            }

            // CRITICAL FIX: CONFLICT RESOLUTION
            // If there is a coupon discount applied, forcefully disable automatic/category discount
            // This prevents "values from himself" adding up
            if (!empty($discount_info['discount_amount']) && $discount_info['discount_amount'] > 0) {
                $automatic_discount_percentage = 0;
                $automatic_discount_amount = 0;
            }

            if (!empty($errors)) {
                $error_message = implode(' • ', $errors);
                throw new Exception($error_message);
            }

            $financialTotals = yaman_calculate_order_totals(
                (float)$subtotal_amount,
                (float)$automatic_discount_amount + (float)$discount_info['discount_amount'],
                (float)$shipping_cost,
                (float)$configured_tax_rate,
                0.0
            );
            $total_amount = $financialTotals['net'];
            $taxable_amount = $financialTotals['taxable'];
            $tax_amount = $financialTotals['tax'];
            $final_amount = $financialTotals['total'];

            // CREDIT LIMIT CHECK
            $credit_check_stmt = $db->prepare("
                SELECT c.credit_limit,
                    COALESCE((
                        SELECT SUM(co.final_amount - co.paid_amount)
                        FROM customer_orders co
                        WHERE co.customer_id = c.id AND co.status NOT IN ('cancelled', 'returned')
                    ), 0) as outstanding_balance
                FROM customers c WHERE c.id = ?
            ");
            $credit_check_stmt->execute([$customer_id]);
            $credit_data = $credit_check_stmt->fetch(PDO::FETCH_ASSOC);

            if ($credit_data) {
                $credit_limit = (float) $credit_data['credit_limit'];
                $outstanding_balance = (float) $credit_data['outstanding_balance'];
                if ($credit_limit > 0 && ($outstanding_balance + $final_amount) > $credit_limit) {
                    $remaining_credit = $credit_limit - $outstanding_balance;
                    throw new Exception("فشل إنشاء الطلب بسبب تجاوز الحد الائتماني.");
                }
            }

            // Validate Links
            $maxLinkLength = 255;
            if (!empty($order_link)) $order_link = mb_substr($order_link, 0, $maxLinkLength);
            if (!empty($additional_link)) $additional_link = mb_substr($additional_link, 0, $maxLinkLength);

            // Calculate total discount for DB record
            $total_discount_amount = $automatic_discount_amount + ($discount_info['discount_amount'] ?? 0);

            // --- INSERT customer_orders with a truly unique temporary order_number ---
            // We use a placeholder that won't conflict, like a timestamp + random,
            // or we could initially set it to NULL if the column allowed it.
            // Since it's NOT NULL, a unique string is required.
            
            // STEP 1: Generate the final, numeric order number.
            yaman_assert_customer_order_status($db, 'new');
            $final_order_number = generateOrderNumber($db);

            // STEP 2: Create the invoice number based on your desired format.
            $final_invoice_number = "inv-" . date('Y') . "-" . $final_order_number;

            // The actual final plain numeric order_number will be set AFTER invoice generation.

             // --- INSERT customer_orders with the FINAL, CORRECT numbers from the start ---
            $stmt = $db->prepare("
                INSERT INTO customer_orders (
                    order_number, customer_id, subtotal_amount, total_amount, tax_amount, final_amount,
                    discount_type, discount_value, discount_amount, paid_amount, status,
                    shipping_cost, addons_price, expected_delivery_date, order_link, additional_link, notes,
                    requires_approval, created_by, customer_type_id, customer_type_name,
                    customer_type_discount, automatic_discount_percentage, automatic_discount_amount,
                    coupon_id, coupon_code, currency, invoice_number, shein_exchange_rate_sar_yer
                    , shein_app_checkout_total_sar, shein_app_checkout_total_yer, shein_account_discount_sar, shein_account_discount_yer,
                    flat_item_count
                ) VALUES (
                    " . implode(', ', array_fill(0, 10, '?')) . ", 'new',
                    " . implode(', ', array_fill(0, 23, '?')) . "
                )
            ");

            $stmt->execute([
                $final_order_number, // Use the final number, not a temporary one
                $customer_id,
                $subtotal_amount,
                $total_amount,
                $tax_amount,
                $final_amount,
                $discount_info['discount_type'] ?? null,
                $discount_info['discount_value'] ?? 0,
                $total_discount_amount,
                0, // paid_amount
                $shipping_cost,
                $addons_price,
                $expected_delivery_date ?: null,
                $order_link ?: null,
                $additional_link ?: null,
                $notes,
                $requires_approval ? 1 : 0,
                $_SESSION['user_id'],
                $customer['customer_type_id'] ?? null,
                $customer_type_name ?? null,
                0,
                $automatic_discount_percentage ?? 0,
                $automatic_discount_amount ?? 0,
                $coupon_id ?: null,
                $coupon_code ?: null,
                    $cart_import ? 'YER' : ($customer['currency'] ?? 'YER'),
                $final_invoice_number,
                $cart_import ? (float)$cart_import['exchange_rate_sar_yer'] : null,
                $cart_import ? $sheinAppTotalSar : null,
                $cart_import ? $sheinAppTotalYer : null,
                $cart_import ? $sheinAccountDiscountSar : null,
                $cart_import ? $sheinAccountDiscountYer : null,
                $flat_item_count
            ]);

            $order_id = $db->lastInsertId();
            
            // Coupon usage tracking
            if (!empty($coupon_id)) {
                $usage_stmt = $db->prepare("INSERT INTO coupon_usage (coupon_id, order_id, customer_id, discount_amount) VALUES (?, ?, ?, ?)");
                $usage_stmt->execute([$coupon_id, $order_id, $customer_id, $discount_info['discount_amount'] ?? 0]);
                $db->prepare("UPDATE coupons SET used_count = used_count + 1 WHERE id = ?")->execute([$coupon_id]);
            }

            // Insert Items. If individual SHEIN products were entered, each product
            // becomes a sortable order item linked by the extracted/manual SHEIN SKU.
            if (!empty($shein_items)) {
                $shein_item_stmt = $db->prepare("
                    INSERT INTO order_items (
                        order_id, product_name, shein_product_id, shein_sku, shein_image_url, shein_color, shein_size, shein_details, shein_store_name, shein_short_note, unit_price_sar, shein_imported_unit_price_sar, shein_original_unit_price_sar, status, quantity, unit_price, total_price, notes, product_link, product_status
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?)
                ");

                foreach ($shein_items as $index => $shein_item) {
                    $uploadIndex = (int)($shein_item['upload_index'] ?? $index);
                    $uploadBucket = $_FILES['item_images'] ?? [];
                    $sku = $cart_import
                        ? trim((string)($shein_item['goods_sn'] ?? ''))
                        : sheinNormalizeSku($shein_item['sku'] ?? '');
                    if ($sku === '') {
                        // Fetched SHEIN line without an SKU: keep it as a cart
                        // line (name + unit price), one row per piece.
                        $lineName = trim((string)($shein_item['name'] ?? ''));
                        $lineQuantity = max(1, (int)($shein_item['quantity'] ?? 1));
                        $lineUnitYer = max(0, (float)($shein_item['price'] ?? 0));
                        if ($lineName === '') $lineName = 'منتج يدوي';
                        $lineImage = yaman_upload_entry_at($uploadBucket, $uploadIndex);
                        $lineImagePath = $lineImage ? yaman_store_order_upload($lineImage, (int)$order_id, (int)$_SESSION['user_id'], $db, 0, true) : null;
                        if ($lineImagePath !== null) $uploadedFilesToCleanup[] = yaman_order_upload_absolute_path($lineImagePath);
                        $noSkuStmt = $db->prepare("INSERT INTO order_items (order_id, product_name, quantity, unit_price, total_price, notes, product_link, product_status, status, unit_price_sar, shein_image_url) VALUES (?, ?, 1, ?, ?, ?, ?, 'available', 'pending', ?, ?)");
                        for ($u = 1; $u <= $lineQuantity; $u++) {
                            $noSkuStmt->execute([$order_id, mb_substr($lineName, 0, 255, 'UTF-8'), $lineUnitYer, $lineUnitYer, $cart_import ? null : $notes, ($shein_item['link'] ?? '') !== '' ? $shein_item['link'] : null, $shein_item['price_sar'] ?? null, $cart_import && ($shein_item['image'] ?? '') !== '' ? $shein_item['image'] : $lineImagePath]);
                        }
                        continue;
                    }

                    $manualImage = yaman_upload_entry_at($uploadBucket, $uploadIndex);
                    $manualImagePath = $manualImage ? yaman_store_order_upload($manualImage, (int)$order_id, (int)$_SESSION['user_id'], $db, 0, true) : null;
                    if ($manualImagePath !== null) $uploadedFilesToCleanup[] = yaman_order_upload_absolute_path($manualImagePath);

                    $product_data = sheinExtractProductDataBySku($sku);
                    if ($cart_import) {
                        $product_data['shein_sku'] = $sku;
                        $product_data['price'] = (string)$shein_item['price'];
                        $product_data['link'] = (string)$shein_item['link'];
                    }

                    if (trim($shein_item['name'] ?? '') !== '') {
                        $product_data['name'] = trim($shein_item['name']);
                    }
                    if (trim($shein_item['image'] ?? '') !== '') {
                        $product_data['image'] = trim($shein_item['image']);
                    }

                    $shein_product_id = sheinFindOrCreateProduct($db, $product_data, (bool)$cart_import);
                    $product_name = $product_data['name'] !== '' ? $product_data['name'] : 'SHEIN SKU ' . $product_data['shein_sku'];
                    $product_name = mb_substr($product_name, 0, 255, 'UTF-8');
                    $itemQuantity = max(1, (int)($shein_item['quantity'] ?? 1));
                    $itemUnitPrice = round((float)($shein_item['price'] ?? 0), 2);

                    for ($unitIdx = 0; $unitIdx < $itemQuantity; $unitIdx++) {
                        $shein_item_stmt->execute([
                            $order_id,
                            $product_name,
                            $shein_product_id,
                            $product_data['shein_sku'],
                            $cart_import ? ($shein_item['image'] !== '' ? $shein_item['image'] : null) : $manualImagePath,
                            $cart_import ? ($shein_item['color'] !== '' ? $shein_item['color'] : null) : null,
                            $cart_import ? ($shein_item['size'] !== '' ? $shein_item['size'] : null) : null,
                            $cart_import ? ($shein_item['details'] !== '' ? $shein_item['details'] : null) : null,
                            $cart_import ? ($shein_item['seller_name'] !== '' ? mb_substr($shein_item['seller_name'], 0, 255, 'UTF-8') : null) : null,
                            $cart_import ? ($shein_item['short_note'] !== '' ? mb_substr($shein_item['short_note'], 0, 255, 'UTF-8') : null) : null,
                            $shein_item['price_sar'] ?? null,
                            $cart_import ? $shein_item['imported_price_sar'] : null,
                            $cart_import ? $shein_item['original_price_sar'] : null,
                            1,
                            $itemUnitPrice,
                            $itemUnitPrice,
                            $cart_import ? null : $notes,
                            $product_data['link'] ?: null,
                            'available',
                        ]);
                    }
                }
            }

            // Sold-out SHEIN items: notify the dashboard with the order details.
            // Uses the availability captured when the cart was fetched.
            if ($cart_import) {
                foreach ($cart_import['items'] as $soldItem) {
                    if (($soldItem['availability'] ?? '') !== 'sold_out') continue;
                    $soldSku = trim((string)($soldItem['goods_sn'] ?? ''));
                    $soldTitle = trim((string)($soldItem['title'] ?? ''));
                    $soldLabel = $soldTitle !== '' ? $soldTitle : ($soldSku !== '' ? $soldSku : 'منتج SHEIN');
                    $soldMessage = 'طلب رقم ' . $final_order_number . ' — العميل ' . $customer['name']
                        . ' — المنتج "' . $soldLabel . '"' . ($soldSku !== '' ? ' (' . $soldSku . ')' : '')
                        . ' نفد من SHEIN ⚠️';
                    createSortingNotification($db, (int)$order_id, null, 'item_sold_out', $soldMessage, (int)$_SESSION['user_id']);
                }
            }

            // Status History
            $status_stmt = $db->prepare("INSERT INTO order_status_history (order_id, status, notes, created_by) VALUES (?, 'new', 'تم إنشاء الطلب', ?)");
            $status_stmt->execute([$order_id, $_SESSION['user_id']]);

            // Notifications
            if (!empty($notification_method)) {
                $notification_stmt = $db->prepare("INSERT INTO order_notifications (order_id, notification_type, status, sent_to) VALUES (?, ?, 'pending', ?)");
                foreach ($notification_method as $method) {
                    if ($method === 'whatsapp' && !empty($customer['whatsapp_number'])) {
                        $notification_stmt->execute([$order_id, 'whatsapp', $customer['whatsapp_number']]);
                    } elseif ($method === 'email' && !empty($customer['email'])) {
                        $notification_stmt->execute([$order_id, 'email', $customer['email']]);
                    }
                }
            }

            // ===================================================================
            // Image Upload
            // ===================================================================
            $orderImageDisplayOrder = 0;
            if ($cart_import) {
                foreach ($cart_import['items'] as $cartImageItem) {
                    try {
                        if (sheinSaveCartImage($db, (int)$order_id, $cartImageItem, $orderImageDisplayOrder, (int)$_SESSION['user_id'])) {
                            $orderImageDisplayOrder++;
                        }
                    } catch (Throwable $imageError) {
                        error_log('Could not save SHEIN cart image for order ' . $order_id . ': ' . $imageError->getMessage());
                    }
                }
            }
            $orderFiles = $_FILES['order_images'] ?? [];
            $orderFileCount = is_array($orderFiles['name'] ?? null) ? count($orderFiles['name']) : 0;
            for ($fileIndex = 0; $fileIndex < $orderFileCount; $fileIndex++) {
                $orderFile = yaman_upload_entry_at($orderFiles, $fileIndex);
                if (!$orderFile || (int)$orderFile['error'] === UPLOAD_ERR_NO_FILE) continue;
                $savedOrderFile = yaman_store_order_upload($orderFile, (int)$order_id, (int)$_SESSION['user_id'], $db, $orderImageDisplayOrder, false);
                if ($savedOrderFile !== null) {
                    $uploadedFilesToCleanup[] = yaman_order_upload_absolute_path($savedOrderFile);
                    $orderImageDisplayOrder++;
                }
            }
            // ===================================================================
            // END OF Image Upload
            // ===================================================================
            
            $generated_invoice_number = null; 
            $final_order_number_for_accounting = (string)$final_order_number;

            // ===================================================================
            // Auto Invoice AND Derive Order Number (MODIFIED LOGIC)
            // ===================================================================
           try {
                // Call our new, simplified function. It just reads the order and creates the invoice.
                $generated_invoice_number = createInvoiceForOrder($db, $order_id, $_SESSION['user_id']);
                
                if (!$generated_invoice_number) {
                     error_log("Invoice was not created for order ID: $order_id for an unknown reason.");
                }

            } catch (Exception $e) {
                error_log("CRITICAL: Failed to auto-generate invoice for order ID $order_id: " . $e->getMessage());
                throw new Exception('تعذر إنشاء فاتورة الطلب؛ لم يتم حفظ الطلب.');
            }
            // ===================================================================
            // END: Auto Invoice AND Derive Order Number
            // ===================================================================

            // ===================================================================
            // START: NEW ACCOUNTING LOGIC (ADDED SAFELY)
            // ===================================================================
            try {
                // Get account IDs from settings
                $ar_account_id       = get_accounting_setting($db, 'default_accounts_receivable_id');
                $sales_account_id    = get_accounting_setting($db, 'default_sales_revenue_id');
                $shipping_account_id = get_accounting_setting($db, 'default_shipping_revenue_id');
                $discount_account_id = get_accounting_setting($db, 'default_sales_discount_id');
                $tax_payable_id = get_accounting_setting($db, 'default_vat_payable_id');

                // Use the actual persisted order number in the posted journal description.
                $description = "إيراد الطلب رقم " . $final_order_number_for_accounting . " للعميل " . $customer['name'];
                
                // This logic correctly balances the entry:
                // Debits (What we are owed + expenses) = Credits (What we earned)
                // (Amount Owed by Customer) + (Discount Given) = (Sales Revenue) + (Shipping Revenue)
                // ($final_amount) + ($total_discount_amount) = ($subtotal_amount) + ($shipping_cost)
                $entry_items = [
                    // --- DEBITS ---
                    // The customer now owes us the final amount.
                    ['account_id' => $ar_account_id, 'type' => 'debit', 'amount' => $final_amount],
                    // --- CREDITS ---
                    // We earned revenue from the products (subtotal_amount already includes addons_price).
                    ['account_id' => $sales_account_id, 'type' => 'credit', 'amount' => round($subtotal_amount, 2)],
                    // We earned revenue from the shipping charge.
                    ['account_id' => $shipping_account_id, 'type' => 'credit', 'amount' => $shipping_cost],
                ];
                if ($total_discount_amount > 0.009) {
                    array_splice($entry_items, 1, 0, [[
                        'account_id' => $discount_account_id, 'type' => 'debit', 'amount' => $total_discount_amount,
                    ]]);
                }
                if ($tax_amount > 0) {
                    if (empty($tax_payable_id) || get_account_type($db, (int)$tax_payable_id) !== 'liability') {
                        throw new Exception('اربط حساب ضريبة المبيعات قبل إنشاء طلب خاضع للضريبة.');
                    }
                    $entry_items[] = ['account_id' => (int)$tax_payable_id, 'type' => 'credit', 'amount' => $tax_amount];
                }

                create_journal_entry(
                    $db,
                    date('Y-m-d'), // Use today's date for the entry
                    $description,
                    $entry_items,
                    'orders',      // Source Module
                    $order_id,     // Source ID
                    $_SESSION['user_id']
                );
                $costOrderStmt = $db->prepare('SELECT * FROM customer_orders WHERE id = ? FOR UPDATE');
                $costOrderStmt->execute([(int)$order_id]);
                $costOrder = $costOrderStmt->fetch(PDO::FETCH_ASSOC);
                if (!$costOrder) throw new RuntimeException('تعذر تحميل الطلب لحساب تكلفة البضاعة.');
                yaman_post_order_cogs($db, $costOrder, (int)$_SESSION['user_id']);

            } catch (Exception $acc_e) {
                error_log("Accounting entry failed for Order ID $order_id: " . $acc_e->getMessage());
                if (str_contains($acc_e->getMessage(), 'تكلفة البضاعة')) throw new Exception($acc_e->getMessage(), 0, $acc_e);
                // An order must not be committed without its balanced receivable
                // entry. The surrounding transaction will roll back the order.
                throw new Exception('تعذر تسجيل القيد المحاسبي للطلب. راجع ربط الحسابات ثم أعد المحاولة.');
            }
            // ===================================================================
            // END: NEW ACCOUNTING LOGIC
            // ===================================================================

            $db->commit();
            $uploadedFilesToCleanup = [];
            if ($cart_import_token !== '') unset($_SESSION['shein_cart_imports'][$cart_import_token]);
            $success_message = 'تم إنشاء الطلب بنجاح';
            header("Location: " . yaman_app_path('/modules/orders/index.php'));
            exit();

        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            foreach ($uploadedFilesToCleanup as $uploadedPath) {
                $absolutePath = is_string($uploadedPath) ? $uploadedPath : null;
                if ($absolutePath !== null && is_file($absolutePath)) @unlink($absolutePath);
            }
            $uploadedFilesToCleanup = [];
            error_log('Order create DB error: ' . $e->getMessage());
            $error_message = 'تعذر حفظ الطلب حالياً. يرجى المحاولة مرة أخرى.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            foreach ($uploadedFilesToCleanup as $uploadedPath) {
                $absolutePath = is_string($uploadedPath) ? $uploadedPath : null;
                if ($absolutePath !== null && is_file($absolutePath)) @unlink($absolutePath);
            }
            $uploadedFilesToCleanup = [];
            error_log('Order create error: ' . $e->getMessage());
            $error_message = ($e instanceof Exception && trim($e->getMessage()) !== '')
                ? $e->getMessage()
                : 'تعذر حفظ الطلب حالياً. يرجى المحاولة مرة أخرى.';
        }
    }
}

include '../../includes/header.php';
?>

<style>
    /* Modern Card Design */
    .case-highlight {
        background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 1rem;
        position: relative;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
        transition: all 0.3s ease;
    }
    @media (min-width: 768px) { .case-highlight { padding: 1.5rem; } }
    .case-highlight:hover { border-color: #cbd5e1; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.08); transform: translateY(-2px); }
    .section-header { background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); color: white; padding: 1rem 1.5rem; border-radius: 12px; margin-bottom: 1.5rem; box-shadow: 0 4px 6px -1px rgba(59, 130, 246, 0.3); }
    .dir-ltr { direction: ltr; text-align: left; }
    .item-row { transition: all 0.2s ease; border-bottom: 1px solid #f1f5f9; }
    .item-row:hover { background-color: #f8fafc; }
    .notification-option { display: flex; align-items: center; padding: 0.75rem; border: 2px solid #e5e7eb; border-radius: 10px; margin-bottom: 0.75rem; cursor: pointer; transition: all 0.2s ease; background: white; }
    .notification-option:hover { background-color: #f0f9ff; border-color: #3b82f6; }
    .notification-option.selected { border-color: #3b82f6; background-color: #dbeafe; box-shadow: 0 4px 6px -1px rgba(59, 130, 246, 0.2); }
    #customerSearch { font-size: 1rem; padding: 0.75rem 2.5rem 0.75rem 1rem; transition: all 0.2s ease; border-radius: 12px; border: 2px solid #e2e8f0; }
    #customerSearch:focus { border-color: #3b82f6; box-shadow: 0 0 0 4px rgba(59, 130, 246, 0.1); }
    #customerSearch.has-selection { background-color: #f0fdf4; border-color: #10b981; font-weight: 600; }
    .btn-primary { background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); border-radius: 10px; padding: 0.75rem 1.5rem; font-weight: 600; transition: all 0.2s ease; box-shadow: 0 4px 6px -1px rgba(59, 130, 246, 0.3); }
    .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 15px -3px rgba(59, 130, 246, 0.4); }
    .form-input { width: 100%; border-radius: 8px; border: 2px solid #e2e8f0; transition: all 0.2s ease; padding: 0.5rem 0.75rem; }
    .form-input:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); }
    .customer-type-badge { display: inline-block; padding: 0.25rem 0.75rem; border-radius: 9999px; font-size: 0.75rem; font-weight: 600; margin-left: 0.5rem; }
    .search-results:not(.hidden) { display: block !important; }
    .case-highlight, .container, .row, .col-md-12 { overflow: visible !important; }
    @media (max-width: 768px) {
        .items-table thead { display: none; }
        .items-table tbody { display: block; }
        .items-table tbody tr { display: block; margin-bottom: 1rem; border: 2px solid #e5e7eb; border-radius: 12px; padding: 1rem; background: white; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05); }
        .items-table tbody td { display: block; width: 100% !important; padding: 0.5rem 0 !important; border: none; text-align: right !important; }
        .items-table tbody td:before { content: attr(data-label); font-weight: 600; color: #4b5563; display: block; margin-bottom: 0.25rem; font-size: 0.875rem; }
        .items-table tbody td:last-child:before { display: none; }
        .items-table tbody td:first-child { font-size: 1.25rem; font-weight: bold; color: #3b82f6; text-align: center !important; padding-bottom: 0.75rem !important; border-bottom: 1px solid #e5e7eb; margin-bottom: 0.5rem; }
        .items-table tbody td:first-child:before { content: 'السلة رقم '; font-size: 0.875rem; font-weight: 600; color: #6b7280; }
        .items-table tbody td input, .items-table tbody td select { width: 100% !important; }
        .items-table tbody td:last-child { text-align: center !important; padding-top: 1rem !important; border-top: 1px solid #e5e7eb; margin-top: 0.5rem; }
        .items-table tfoot tr { display: block; border-bottom: 1px solid #e5e7eb; padding: 0.75rem 0; }
        .items-table tfoot td { display: block; width: 100% !important; padding: 0.25rem 0 !important; text-align: right !important; }
        .items-table tfoot td[colspan] { display: flex; justify-content: space-between; align-items: center; }
    }
</style>

<div class="min-h-screen bg-gray-50 py-4 sm:py-6" dir="rtl">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

        <!-- Header -->
        <div class="bg-gradient-to-r from-blue-600 to-blue-700 shadow-xl rounded-2xl mb-6 sm:mb-8">
            <div class="px-4 py-4 sm:px-8 sm:py-6">
                <div class="flex flex-col sm:flex-row items-start sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-white flex items-center">
                            <i class="fas fa-shopping-cart ml-3 text-blue-200"></i>
                            إنشاء طلب جديد
                        </h1>
                        <p class="text-blue-100 mt-2 text-sm sm:text-lg flex items-center">
                            <i class="fas fa-user-edit ml-2"></i>
                            يتم الإنشاء بواسطة: <span class="font-semibold mr-1"><?php echo htmlspecialchars($creator_name); ?></span>
                        </p>
                    </div>
                    <div class="w-full sm:w-auto">
                        <a href="index.php" class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 sm:px-6 sm:py-3 bg-white text-blue-600 rounded-xl hover:bg-blue-50 transition-all duration-200 shadow-lg hover:shadow-xl transform hover:-translate-y-1 font-semibold">
                            <i class="fas fa-arrow-right ml-2"></i>
                            العودة للقائمة
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($error_message): ?>
            <div id="serverErrorBanner" role="alert" class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-6 text-sm font-bold">
                <i class="fas fa-exclamation-circle ml-2"></i>
                تعذر الحفظ: <?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <script>document.getElementById('serverErrorBanner')?.scrollIntoView({block:'center'});</script>
        <?php endif; ?>

<?php
$oldCustomerId = $_SERVER['REQUEST_METHOD'] === 'POST' ? (int)($_POST['customer_id'] ?? 0) : 0;
$oldCustomerSearch = '';
if ($oldCustomerId > 0) {
    foreach ($customers as $c) {
        if ((int)$c['id'] === $oldCustomerId) {
            $oldCustomerSearch = $c['name'] . ' (' . $c['customer_code'] . ')';
            break;
        }
    }
}
$oldBasketLink = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['product_link'] ?? $_POST['order_link'] ?? '') : '';
$oldAdditionalLink = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['additional_link'] ?? '') : '';
$oldItemCount = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['item_count'] ?? '1') : '1';
$oldItemTotal = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['total'] ?? '0') : '0';
$oldItemNotes = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['notes'] ?? '') : '';
$oldShippingCost = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['shipping_cost'] ?? '0') : '0';
$oldOrderNotes = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['notes'] ?? '') : '';
$oldCouponCode = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['coupon_code'] ?? '') : '';
?>
        <!-- Order Form -->
        <form method="POST" id="orderForm" enctype="multipart/form-data" class="bg-white shadow rounded-lg overflow-hidden" novalidate>
            <div id="createValidationBanner" class="hidden m-6 mb-0 p-4 rounded-lg border border-red-300 bg-red-50 text-red-800 font-bold text-sm" role="alert">تعذر الحفظ: تحقق من الحقول المظللة</div>
            <?php echo yaman_csrf_field(); ?>
            <div class="px-4 py-4 sm:px-6 border-b border-gray-200">
                <h2 class="text-lg font-medium text-gray-900">بيانات الطلب</h2>
            </div>

            <div class="p-4 sm:p-6 space-y-6">
                <!-- Customer Selection -->
                <div class="case-highlight">
                    <label for="customerSearch" class="block text-sm font-medium text-gray-700 mb-2">
                        <i class="fas fa-user ml-2"></i>البحث باسم العميل *
                    </label>
                    <div class="relative">
                        <div class="relative">
                            <input type="text" id="customerSearch" value="<?php echo htmlspecialchars($oldCustomerSearch, ENT_QUOTES, 'UTF-8'); ?>" class="form-input w-full pl-10" placeholder="ابحث بالاسم, الجوال, أو الكود..." autocomplete="off">
                            <i class="fas fa-search absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                        </div>
                        <div id="searchResults" class="absolute z-[9999] w-full bg-white border border-gray-300 rounded-lg shadow-lg mt-1 max-h-64 overflow-y-auto hidden"></div>
                    </div>

                    <select id="customer_id" name="customer_id" class="hidden" required>
                        <option value="">-- اختر العميل --</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?php echo htmlspecialchars($customer['id']); ?>" <?php echo ((int)$customer['id'] === $oldCustomerId) ? 'selected' : ''; ?>
                                data-mobile="<?php echo htmlspecialchars($customer['mobile_number'] ?? ''); ?>"
                                data-whatsapp="<?php echo htmlspecialchars($customer['whatsapp_number'] ?? ''); ?>"
                                data-email="<?php echo htmlspecialchars($customer['email'] ?? ''); ?>"
                                data-city="<?php echo htmlspecialchars($customer['city_name'] ?? ''); ?>"
                                data-name="<?php echo htmlspecialchars($customer['name']); ?>"
                                data-code="<?php echo htmlspecialchars($customer['customer_code']); ?>"
                                data-type-id="<?php echo htmlspecialchars($customer['type_id'] ?? ''); ?>"
                                data-type-name="<?php echo htmlspecialchars($customer['type_name'] ?? ''); ?>"
                                data-type-discount="<?php echo htmlspecialchars($customer['type_discount'] ?? 0); ?>"
                                data-currency="<?php echo htmlspecialchars($customer['currency'] ?? 'YER'); ?>">
                                <?php echo htmlspecialchars($customer['name']) . ' (' . htmlspecialchars($customer['customer_code']) . ')'; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <div id="customerDetails" class="mt-4 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3 text-sm hidden">
                        <div>
                            <span class="block font-medium text-gray-500">الجوال:</span>
                            <span id="customerMobile" class="text-gray-900"></span>
                        </div>
                        <div>
                            <span class="block font-medium text-gray-500">الواتساب:</span>
                            <span id="customerWhatsapp" class="text-gray-900"></span>
                        </div>
                        <div>
                            <span class="block font-medium text-gray-500">الإيميل:</span>
                            <span id="customerEmail" class="text-gray-900 break-words"></span>
                        </div>
                    </div>

                    <div id="customerTypeDetails" class="mt-3 hidden">
                        <div class="bg-blue-50 border border-blue-200 rounded-lg p-2">
                            <span class="text-sm font-medium text-blue-700">نوع العميل:</span>
                            <span id="customerTypeName" class="text-blue-900 font-semibold"></span>
                        </div>
                    </div>
                </div>

                <!-- Order Items -->
                <div class="case-highlight">
                    <div class="mb-4">
                        <h3 class="text-lg font-bold text-gray-900 flex items-center mb-4">
                            <i class="fas fa-box ml-2 text-blue-600"></i>
                            منتجات الطلب
                        </h3>

                        <div class="grid grid-cols-1 gap-4">
                            <?php $sheinImportEndpoint = 'ajax/fetch_shein_cart.php'; $sheinImportUrlName = 'items[0][product_link]'; $sheinFlatBasketLabel = 'رابط السلة'; $sheinHideSummary = true; $sheinCollapsibleProducts = true; include '../../includes/shein_cart_import_form.php'; ?>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">رابط إضافي</label>
                <input type="url" name="additional_link" value="<?php echo htmlspecialchars($oldAdditionalLink, ENT_QUOTES, 'UTF-8'); ?>" class="form-input" placeholder="https://example.com/additional">
                            </div>

                                    <div id="adminManualFields" class="space-y-4">
                                <div class="manual-order-item grid grid-cols-2 gap-4 rounded-lg border border-gray-200 p-3">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">عدد القطع</label>
                                        <div class="flex items-center gap-2">
                                            <button type="button" data-quantity-step="-1" class="rounded border px-3 py-2" aria-label="تقليل الكمية">−</button>
                                            <input type="number" id="create_total_pieces_input" name="items[0][item_count]" value="<?php echo htmlspecialchars($oldItemCount, ENT_QUOTES, 'UTF-8'); ?>" min="1" max="10000" class="form-input item-quantity text-center" oninput="updateTotals()">
                                            <button type="button" data-quantity-step="1" class="rounded border px-3 py-2" aria-label="زيادة الكمية">+</button>
                                        </div>
                                        <p id="piecesInlineError" class="hidden text-xs font-semibold text-red-600 mt-1" role="alert"></p>
                                    </div>
                                    <div>
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-2" for="orderTotalInput">الإجمالي (ريال يمني YER)</label>
                                            <input type="number" id="orderTotalInput" name="items[0][total]" value="<?php echo htmlspecialchars($oldItemTotal, ENT_QUOTES, 'UTF-8'); ?>" min="0" max="99999999.99" step="0.01" class="form-input item-total-input" oninput="this.dataset.userEdited='1';updateTotals()">
                                        </div>
                                    </div>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">ملاحظات</label>
                                <textarea name="items[0][notes]" class="form-input" rows="2" placeholder="أضف ملاحظات..."><?php echo htmlspecialchars($oldItemNotes, ENT_QUOTES, 'UTF-8'); ?></textarea>
                                </div>
                                <div id="sheinSkuGroups" class="space-y-3"></div>
                            </div>
                        </div>
                    </div>

                    <div class="border-t border-gray-200 pt-4 mt-4">
                        <div id="itemsContainer" class="hidden"></div>

                        <div class="bg-gray-50 rounded-lg p-4 space-y-3">
                            <div class="flex justify-between items-center">
                                <span class="font-semibold text-gray-700">إجمالي القطع:</span>
                                <span id="totalQuantity" class="bg-gray-200 px-3 py-1 rounded-md font-bold">0</span>
                            </div>

                            <div class="flex justify-between items-center">
                                <span class="font-semibold text-gray-700">المجموع قبل الخصم:</span>
                                <span class="font-bold text-gray-900">
                                    <span id="subtotalAmount" class="bg-blue-100 px-3 py-1 rounded-md">0</span> ريال
                                </span>
                            </div>

                            <div id="automaticDiscountRow" class="hidden flex justify-between items-center bg-purple-50 p-2 rounded">
                                <span class="font-semibold text-purple-700">خصم نوع العميل (%):</span>
                                <div class="flex items-center gap-2">
                                    <input type="number" name="automatic_discount_percentage" id="automaticDiscountPercentage" value="0" readonly class="form-input w-20 p-1 text-center dir-ltr font-semibold bg-gray-100 cursor-not-allowed">
                                    <span class="font-bold text-purple-700">
                                        -<span id="automaticDiscountAmount" class="bg-purple-200 px-3 py-1 rounded-md">0.00</span> ريال
                                    </span>
                                </div>
                            </div>

                            <div id="discountTierRow" class="hidden bg-indigo-50 p-2 rounded">
                                <div class="flex items-center justify-center gap-2 text-xs">
                                    <i class="fas fa-info-circle text-indigo-600"></i>
                                    <span class="font-medium text-indigo-700">منطق الخصم الجديد:</span>
                                    <span id="discountTierInfo" class="font-semibold text-indigo-900"></span>
                                </div>
                            </div>

                            <div id="discountConflictMessage" class="hidden bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-3 rounded-md text-sm">
                                <p><i class="fas fa-exclamation-triangle mr-2"></i>تم تطبيق الكوبون. سيتم إلغاء الخصم التلقائي.</p>
                                <p class="text-xs mt-1">يمكن تطبيق خصم واحد فقط (إما الكوبون أو الخصم التلقائي).</p>
                            </div>

                            <div id="discountRow" class="hidden flex justify-between items-center bg-green-50 p-2 rounded">
                                <span class="font-semibold text-green-700">خصم الكوبون:</span>
                                <span class="font-bold text-green-700">
                                    <span id="discountDisplay" class="bg-green-200 px-3 py-1 rounded-md">0</span> ريال
                                </span>
                            </div>

                            <div class="flex justify-between items-center bg-blue-50 p-2 rounded">
                                <span class="font-semibold text-blue-700">الإجمالي بعد الخصم:</span>
                                <span class="font-bold text-blue-700">
                                    <span id="totalAmount" class="bg-blue-200 px-3 py-1 rounded-md">0</span> ريال
                                </span>
                            </div>

                            <div class="flex justify-between items-center">
                                <span class="font-semibold text-gray-700">تكلفة الشحن:</span>
                                <input type="number" name="shipping_cost" id="shippingCost" value="<?php echo htmlspecialchars($oldShippingCost, ENT_QUOTES, 'UTF-8'); ?>" min="0" step="0.01" class="form-input w-32 p-2 text-right dir-ltr font-semibold">
                            </div>

                            <div class="flex justify-between items-center bg-amber-50 p-2 rounded">
                                <span class="font-semibold text-amber-700">ضريبة القيمة المضافة (<?php echo number_format($configured_tax_rate, 2); ?>%):</span>
                                <span class="font-bold text-amber-700"><span id="taxAmount">0.00</span> ريال</span>
                            </div>

                            <div class="flex justify-between items-center bg-green-50 p-3 rounded border-t-2 border-green-300">
                                <span class="font-bold text-green-700 text-lg">الإجمالي النهائي:</span>
                                <span class="font-bold text-green-700 text-lg">
                                    <span id="finalTotal" class="bg-green-200 px-3 py-1 rounded-md">0</span> ريال
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Order Details -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="case-highlight">
                        <h3 class="text-lg font-medium text-gray-900 mb-4">تفاصيل الشحن والدفع</h3>
                        <div class="space-y-4">
                            <div>
                                <label for="coupon_code" class="block text-sm font-medium text-gray-700 mb-1"><i class="fas fa-ticket-alt ml-1 text-green-600"></i> كود الكوبون</label>
                                <div class="flex gap-2">
                                    <input type="text" id="coupon_code" name="coupon_code" value="<?php echo htmlspecialchars($oldCouponCode, ENT_QUOTES, 'UTF-8'); ?>" class="form-input flex-1 uppercase" placeholder="أدخل الكود" style="text-transform: uppercase;">
                                    <button type="button" id="applyCouponBtn" class="px-4 py-2 bg-green-500 text-white rounded-lg hover:bg-green-600 transition font-semibold">تطبيق</button>
                                </div>
                                <div id="couponMessage" class="mt-2 text-sm hidden"></div>
                                <div id="couponDetails" class="mt-2 p-2 bg-green-50 border border-green-300 rounded-lg hidden">
                                    <div class="flex items-center justify-between text-sm">
                                        <div>
                                            <span class="font-semibold text-green-800">✅ تم تطبيق:</span>
                                            <span id="appliedCouponCode" class="font-bold text-green-900"></span>
                                        </div>
                                        <button type="button" id="removeCouponBtn" class="text-red-600 hover:text-red-800 font-semibold"><i class="fas fa-times ml-1"></i> إزالة</button>
                                    </div>
                                    <div id="couponInfo" class="text-xs text-green-700 mt-1"></div>
                                </div>
                            </div>
                            <!-- Notes -->
                            <div>
                                <label for="notes" class="block text-sm font-medium text-gray-700 mb-1">ملاحظات</label>
                                <textarea id="notes" name="notes" rows="3" class="form-input"><?php echo htmlspecialchars($oldOrderNotes, ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>

                        </div>
                    </div>
                </div> <!-- End of grid-cols-1 md:grid-cols-2 -->
            </div> <!-- End of p-4 sm:p-6 space-y-6 -->

            <div class="case-highlight mx-4 mb-4" id="orderFilesSection">
                <h3 class="text-lg font-medium text-gray-900 mb-4"><i class="fas fa-paperclip ml-2 text-purple-600"></i>ملفات الطلب</h3>
                <label id="orderFileDropZone" class="flex min-h-28 w-full items-center justify-center rounded-lg border-2 border-dashed border-gray-300 bg-white p-6 text-center cursor-pointer hover:border-purple-500 hover:bg-purple-50 transition">
                    <span><i class="fas fa-cloud-upload-alt mb-2 block text-3xl text-gray-400"></i><span class="font-semibold text-purple-700">اسحب الملفات هنا أو اضغط للاختيار</span></span>
                    <input type="file" id="order_images" name="order_images[]" multiple class="hidden" onchange="previewImages(this)">
                </label>
                <div id="imagePreviewContainer" class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4 hidden"></div>
            </div>
            
            <div class="px-4 py-3 sm:px-6 bg-gray-50 border-t border-gray-200 flex justify-between">
                <button type="button" onclick="window.location.href='index.php'" class="px-4 py-2 bg-gray-200 text-gray-800 rounded-lg hover:bg-gray-300 transition duration-200 font-semibold">
                    إلغاء
                </button>
                <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition duration-200 font-semibold">
                    <i class="fas fa-save ml-2"></i>
                    حفظ الطلب
                </button>
            </div>
        </form>
    </div>
</div>

<script src="../../assets/js/order_totals.js?v=<?php echo @filemtime('../../assets/js/order_totals.js') ?: '2'; ?>"></script>
<?php if ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
<script>
window.yamanInitialSheinImport = <?php echo json_encode(
    ($cart_import ?? null) ? [
        'token' => $cart_import_token ?? '',
        'url' => $oldBasketLink,
        'cart' => $cart_import,
    ] : null,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
); ?>;
document.addEventListener('DOMContentLoaded', () => {
    const basketUrlEl = document.getElementById('sheinBasketUrl');
    if (basketUrlEl && !basketUrlEl.value && <?php echo json_encode($oldBasketLink); ?>) {
        basketUrlEl.value = <?php echo json_encode($oldBasketLink); ?>;
    }
    const custSelect = document.getElementById('customer_id');
    if (custSelect && custSelect.value) {
        custSelect.dispatchEvent(new Event('change'));
    }
    if (typeof updateTotals === 'function') updateTotals();
});
</script>
<?php endif; ?>
<script src="../../assets/js/shein_cart_import.js?v=<?php echo @filemtime('../../assets/js/shein_cart_import.js') ?: '2'; ?>"></script>
<script>
    const customerSearch = document.getElementById('customerSearch');
    const customerSelect = document.getElementById('customer_id');
    const searchResults = document.getElementById('searchResults');
    const customerDetails = document.getElementById('customerDetails');
    const customerTypeDetails = document.getElementById('customerTypeDetails');
    const allCustomers = Array.from(customerSelect.options).slice(1);
    let customerSearchSequence = 0;

    function appendCustomerOption(customer) {
        let option = Array.from(customerSelect.options).find(item => item.value === String(customer.id));
        if (!option) {
            option = document.createElement('option');
            option.value = customer.id;
            option.textContent = `${customer.name} (${customer.customer_code})`;
            customerSelect.appendChild(option);
        }
        option.dataset.mobile = customer.mobile_number || '';
        option.dataset.whatsapp = customer.whatsapp_number || '';
        option.dataset.email = customer.email || '';
        option.dataset.city = customer.city_name || '';
        option.dataset.name = customer.name || '';
        option.dataset.code = customer.customer_code || '';
        option.dataset.typeId = customer.type_id || '';
        option.dataset.typeName = customer.type_name || '';
        option.dataset.typeDiscount = customer.type_discount || '0';
        option.dataset.currency = customer.currency || 'YER';
        return option;
    }

    let isDiscountInputFocused = false;
    let appliedCoupon = null;
    let selectedCustomerType = null;
    let selectedCustomerTypeId = null;

    customerSearch.addEventListener('input', function() {
        const searchTerm = this.value.trim().toLowerCase();
        if (searchTerm.length === 0) {
            searchResults.classList.add('hidden');
            searchResults.innerHTML = '';
            return;
        }
        const filtered = Array.from(customerSelect.options).slice(1).filter(option => {
            const name = (option.dataset.name || '').toLowerCase();
            const code = (option.dataset.code || '').toLowerCase();
            const mobile = (option.dataset.mobile || '').toLowerCase();
            const whatsapp = (option.dataset.whatsapp || '').toLowerCase();
            return name.includes(searchTerm) || code.includes(searchTerm) || mobile.includes(searchTerm) || whatsapp.includes(searchTerm);
        });
        const renderResults = (options) => {
          if (options.length > 0) {
            searchResults.innerHTML = options.map(option => {
                const typeBadge = option.dataset.typeName ? `<span class="customer-type-badge bg-gray-200 text-gray-700">${escapeHtml(option.dataset.typeName)}</span>` : '';
                const currencyBadge = option.dataset.currency ? `<span class="customer-type-badge bg-blue-100 text-blue-800 border border-blue-200 ml-1" style="font-size: 0.7rem;">${escapeHtml(option.dataset.currency)}</span>` : '';
                return `
                <div class="search-result-item p-3 hover:bg-blue-50 cursor-pointer border-b border-gray-100" data-customer-id="${option.value}">
                    <div class="font-semibold text-gray-900 text-sm flex items-center flex-wrap gap-1">
                        ${escapeHtml(option.dataset.name)} ${typeBadge} ${currencyBadge}
                    </div>
                    <div class="text-xs text-gray-600 mt-1">
                        <span class="inline-block ml-3">📱 ${escapeHtml(option.dataset.mobile || 'N/A')}</span>
                        <span class="inline-block">#${escapeHtml(option.dataset.code)}</span>
                    </div>
                </div>`;
            }).join('');
            searchResults.querySelectorAll('[data-customer-id]').forEach(row => row.addEventListener('click', () => selectCustomer(row.dataset.customerId)));
            searchResults.classList.remove('hidden');
          } else {
            searchResults.innerHTML = '<div class="p-3 text-center text-sm text-gray-500">❌ لا توجد نتائج</div>';
            searchResults.classList.remove('hidden');
          }
        };
        renderResults(filtered);
        const sequence = ++customerSearchSequence;
        if (searchTerm.length < 2) return;
        fetch('ajax/search_customers.php?q=' + encodeURIComponent(this.value.trim()), {headers: {'Accept': 'application/json'}})
            .then(response => response.ok ? response.json() : [])
            .then(customers => {
                if (sequence !== customerSearchSequence || !Array.isArray(customers)) return;
                const merged = new Map();
                filtered.forEach(option => merged.set(option.value, option));
                customers.forEach(customer => {
                    const option = appendCustomerOption(customer);
                    merged.set(option.value, option);
                });
                renderResults(Array.from(merged.values()));
            })
            .catch(() => {});
    });

    function selectCustomer(customerId) {
        customerSelect.value = customerId;
        customerSelect.dispatchEvent(new Event('change'));
        const selectedOption = customerSelect.options[customerSelect.selectedIndex];
        if (selectedOption && selectedOption.value) {
            customerSearch.value = selectedOption.dataset.name + ' (' + selectedOption.dataset.code + ')';
            customerSearch.classList.add('has-selection');
            searchResults.classList.add('hidden');
        }
    }

    document.getElementById('customer_id').addEventListener('change', function() {
        const selectedOption = this.options[this.selectedIndex];
        if (this.value) {
            document.getElementById('customerMobile').textContent = selectedOption.dataset.mobile || 'غير متوفر';
            document.getElementById('customerWhatsapp').textContent = selectedOption.dataset.whatsapp || 'غير متوفر';
            document.getElementById('customerEmail').textContent = selectedOption.dataset.email || 'غير متوفر';
            customerDetails.classList.remove('hidden');

            selectedCustomerTypeId = selectedOption.dataset.typeId || null;
            selectedCustomerType = selectedOption.dataset.typeName || null;

            if (selectedOption.dataset.typeName) {
                document.getElementById('customerTypeName').textContent = selectedOption.dataset.typeName;
                customerTypeDetails.classList.remove('hidden');
            } else {
                customerTypeDetails.classList.add('hidden');
            }
            updateTotals();
        } else {
            customerDetails.classList.add('hidden');
            customerTypeDetails.classList.add('hidden');
            selectedCustomerTypeId = null;
            selectedCustomerType = null;
        }
    });


    function removeItem(button) {
        button.closest('tr').remove();
        if (document.querySelectorAll('#itemsContainer tr').length === 0) {
            document.getElementById('itemsContainer').innerHTML = '<tr id="noItemsRow"><td colspan="7" class="p-4 text-center text-gray-500">لا توجد سلال.</td></tr>';
        }
        updateRowNumbers();
        updateTotals();
    }

    function updateRowNumbers() {
        document.querySelectorAll('#itemsContainer .item-row').forEach((row, index) => {
            row.querySelector('.item-number').textContent = index + 1;
        });
    }

    function debounce(fn, delay = 700) {
        let timer;
        return function(...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), delay);
        };
    }

    function renderSheinProductGroups() {
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');
        const container = document.getElementById('sheinSkuGroups');
        const badge = document.getElementById('sheinGroupsCount');
        if (!quantityInput || !container) return;
        if (sheinImportedQuantity !== null) {
            // Cart mode: flat cards go, pieces-raised manual lines stay.
            container.querySelectorAll('[data-shein-index]').forEach(card => card.remove());
            return;
        }

        let count = Math.max(0, parseInt(quantityInput.value, 10) || 0);

        // Lowering عدد القطع truncates flat cards from the end. Ask first
        // when a card being dropped carries typed SKU/name/price; empty
        // cards disappear silently. Cancelling restores the previous count.
        // Filled-line drop confirmation lives in guardPiecesDrop() below,
        // which runs on the pieces input before this render truncates.

        // Preserve existing values before re-render; seed from the rejected
        // POST so a typed SKU survives a server-side rejection.
        const existing = <?php echo json_encode(array_values(array_map(static fn($r) => ['sku'=>(string)($r['sku']??''),'name'=>(string)($r['name']??''),'image'=>(string)($r['image']??''),'price'=>(string)($r['unit_price']??'')], is_array($_POST['shein_items'] ?? null) ? $_POST['shein_items'] : [])), JSON_UNESCAPED_UNICODE); ?>;
        container.querySelectorAll('[data-shein-index]').forEach(group => {
            const idx = group.dataset.sheinIndex;
            existing[idx] = {
                sku:   group.querySelector('.shein-sku')?.value   || '',
                name:  group.querySelector('.shein-name')?.value  || '',
                image: group.querySelector('.shein-image')?.value || '',
                price: group.querySelector('.shein-price')?.value || '',
            };
        });

        container.innerHTML = '';
        for (let i = 0; i < count; i++) {
            const data = existing[i] || {};
            const fetched = !!data.name;

            const group = document.createElement('div');
            group.className = 'border border-gray-200 rounded-lg p-3 bg-gray-50';
            group.dataset.sheinIndex = i;
            group.innerHTML = `
                <div class="flex items-center justify-between mb-2">
                    <span class="font-semibold text-gray-700">${escapeHtml(data.name || ('منتج SHEIN #' + (i + 1)))}</span>
                    <span class="shein-status text-xs ${fetched ? 'text-green-600' : 'text-gray-400'}">${fetched ? '&#10003; تم الجلب' : 'بانتظار الجلب'}</span>
                </div>
                <div class="flex gap-2 items-end">
                    <div class="flex-1">
                        <label class="block text-xs font-medium text-gray-600 mb-1">SKU</label>
                        <input type="text" name="shein_items[${i}][sku]" value="${escapeHtml(data.sku || '')}"
                               class="form-input shein-sku dir-ltr" placeholder="مثال: SK2410290496477028">
                    </div>
                    <button type="button"
                            class="shein-fetch-btn flex-shrink-0 px-3 py-2 bg-purple-600 text-white text-xs font-bold rounded-lg hover:bg-purple-700 active:scale-95 transition-all"
                            title="جلب بيانات المنتج">
                        <i class="fas fa-search"></i> جلب
                    </button>
                </div>
                <div class="flex gap-2 mt-2">
                    <div class="flex-1">
                        <label class="block text-xs font-medium text-gray-600 mb-1">اسم المنتج</label>
                        <input type="text" name="shein_items[${i}][name]" value="${escapeHtml(data.name || '')}" class="form-input shein-name" placeholder="اسم المنتج (اختياري)">
                    </div>
                    <div class="w-32">
                        <label class="block text-xs font-medium text-gray-600 mb-1">السعر (YER)</label>
                        <input type="number" min="0" step="0.01" name="shein_items[${i}][unit_price]" value="${escapeHtml(data.price || '')}" class="form-input shein-price dir-ltr" placeholder="0.00">
                    </div>
                </div>
                <input type="hidden" name="shein_items[${i}][image]" value="${escapeHtml(data.image || '')}" class="shein-image">
                <div class="shein-message text-xs mt-2 rounded p-2 ${fetched ? 'bg-green-100 text-green-800 border border-green-200' : 'hidden'}">
                    ${fetched ? escapeHtml(data.name) : ''}
                </div>
            `;
            container.appendChild(group);
        }

        if (badge) badge.textContent = `${count} منتج`;
        bindSheinFetchButtons();
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    }

    function setSheinMessage(group, message, type) {
        const messageEl = group.querySelector('.shein-message');
        const statusEl  = group.querySelector('.shein-status');
        const colors = { success: 'bg-green-100 text-green-800 border border-green-200', loading: 'bg-blue-100 text-blue-800 border border-blue-200', error: 'bg-red-100 text-red-800 border border-red-200' }[type] || '';
        messageEl.textContent = message;
        messageEl.className = `shein-message text-xs mt-2 rounded p-2 ${message ? colors : 'hidden'}`;
        messageEl.hidden = !message;
        statusEl.textContent = type === 'success' ? '\u2705 تم الجلب' : (type === 'loading' ? '\u23F3 جاري...' : '\u274C خطأ');
        statusEl.className   = `shein-status text-xs ${type === 'success' ? 'text-green-600' : type === 'loading' ? 'text-blue-600' : 'text-red-600'}`;
    }

    async function doFetchSheinProduct(group) {
        const skuInput = group.querySelector('.shein-sku');
        const btn      = group.querySelector('.shein-fetch-btn');
        const sku      = (skuInput?.value || '').trim();

        if (!sku) {
            setSheinMessage(group, 'أدخل SKU أولاً ثم اضغط جلب', 'error');
            return;
        }

        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري...';
        setSheinMessage(group, 'جاري البحث عن المنتج...', 'loading');

        try {
            const response = await fetch('ajax/fetch_shein_product.php', {
                method:  'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:    `sku=${encodeURIComponent(sku)}`,
            });
            const data = await response.json();
            if (!data.success) throw new Error(data.message || 'تعذر جلب المنتج');

            const p = data.product;
            skuInput.value = p.sku || p.shein_sku || sku;
            group.querySelector('.shein-name').value  = p.name  || '';
            group.querySelector('.shein-image').value = p.image || '';
            setSheinMessage(group, (p.name || ('SKU: ' + skuInput.value)), 'success');
        } catch (err) {
            setSheinMessage(group, err.message, 'error');
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-search"></i> جلب';
        }
    }

    function bindSheinFetchButtons() {
        document.querySelectorAll('.shein-fetch-btn').forEach(btn => {
            if (btn.dataset.bound === '1') return;
            btn.dataset.bound = '1';
            btn.addEventListener('click', () => doFetchSheinProduct(btn.closest('[data-shein-index]')));
        });
        // Enter key in SKU field also triggers fetch
        document.querySelectorAll('.shein-sku').forEach(input => {
            if (input.dataset.bound === '1') return;
            input.dataset.bound = '1';
            input.addEventListener('keydown', e => {
                if (e.key === 'Enter') { e.preventDefault(); doFetchSheinProduct(input.closest('[data-shein-index]')); }
            });
        });
    }

    const DEFAULT_EXCHANGE_RATE = <?php echo json_encode($default_exchange_rate); ?>;
    let sheinImportedQuantity = null;
    let sheinImportedTotalYer = 0;
    // F4 typed total: in flat mode the whole typed total; in cart mode only
    // the typed excess over the cart total. It never creates a manual line.
    let flatTypedTotal = Math.max(0, parseFloat(document.querySelector('input[name="items[0][total]"]')?.value) || 0);
    let flatQuantity = Math.max(0, parseInt(document.querySelector('input[name="items[0][item_count]"]')?.value, 10) || 0);
    let typedTotalExcess = 0;

    // Manual lines are created only by raising عدد القطع past the fetched
    // SHEIN pieces (7 -> 10 creates 3 qty=1 lines). They render into the
    // flat SKU container with editable SKU/name/price and post as
    // manual_items; their prices never move the typed total (F4).
    function manualLineCards() {
        return Array.from(document.querySelectorAll('#sheinSkuGroups [data-manual-index]'));
    }
    function manualLineHasData(card) {
        return ['.manual-sku', '.manual-name', '.manual-price']
            .some(sel => (card.querySelector(sel)?.value || '').trim() !== '');
    }
    function reindexManualLines() {
        manualLineCards().forEach((card, i) => {
            card.dataset.manualIndex = String(i);
            card.querySelectorAll('[name^="manual_items["]').forEach(input => {
                input.name = input.name.replace(/manual_items\[\d+\]/, `manual_items[${i}]`);
            });
            const label = card.querySelector('.manual-line-label');
            if (label) label.textContent = 'منتج يدوي #' + (i + 1);
        });
    }
    function appendManualLine(data = {}) {
        const container = document.getElementById('sheinSkuGroups');
        if (!container) return;
        const i = manualLineCards().length;
        const group = document.createElement('div');
        group.className = 'border border-amber-200 rounded-lg p-3 bg-amber-50';
        group.dataset.manualIndex = String(i);
        group.innerHTML = `
            <div class="flex items-center justify-between mb-2">
                <span class="manual-line-label font-semibold text-gray-700">منتج يدوي #${i + 1}</span>
                <span class="text-xs text-amber-700">قطعة يدوية ×1</span>
            </div>
            <div class="flex gap-2">
                <div class="flex-1">
                    <label class="block text-xs font-medium text-gray-600 mb-1">SKU</label>
                    <input type="text" name="manual_items[${i}][sku]" value="${escapeHtml(data.sku || '')}" class="form-input manual-sku dir-ltr" placeholder="SKU (اختياري)">
                </div>
                <div class="flex-1">
                    <label class="block text-xs font-medium text-gray-600 mb-1">اسم المنتج</label>
                    <input type="text" name="manual_items[${i}][name]" value="${escapeHtml(data.name || '')}" class="form-input manual-name" placeholder="اسم المنتج (اختياري)">
                </div>
                <div class="w-32">
                    <label class="block text-xs font-medium text-gray-600 mb-1">السعر (YER)</label>
                    <input type="number" min="0" step="0.01" name="manual_items[${i}][unit_price]" value="${escapeHtml(data.price || '')}" class="form-input manual-price dir-ltr" placeholder="0.00">
                </div>
            </div>
            <input type="hidden" name="manual_items[${i}][quantity]" value="1">
            <input type="hidden" name="manual_items[${i}][manual_line]" value="1">
        `;
        container.appendChild(group);
    }
    // Sync manual lines to pieces - fetched. Lowering pieces removes manual
    // lines from the end, asking first when a removed line carries typed
    // data; cancelling restores the pieces value instead of losing data.
    function syncManualLinesToPieces() {
        if (sheinImportedQuantity === null) return true;
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');
        if (!quantityInput) return true;
        const pieces = parseInt(quantityInput.value, 10);
        const desired = Number.isInteger(pieces) ? Math.max(0, pieces - sheinImportedQuantity) : 0;
        const cards = manualLineCards();
        if (cards.length > desired) {
            const removing = cards.slice(desired);
            // Confirmation handled by guardPiecesDrop() before this sync.
            removing.forEach(card => card.remove());
            reindexManualLines();
        }
        while (manualLineCards().length < desired) appendManualLine();
        return true;
    }

    // Pieces validation lives on the field, not at submit time: typing a
    // count that disagrees with the SHEIN lines shows an inline message
    // immediately, and removing a line auto-adjusts the count (see the
    // cart-change handler) instead of trapping the form on a stale minimum.
    function validatePiecesInline() {
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');
        const errorEl = document.getElementById('piecesInlineError');
        if (!quantityInput || !errorEl) return true;
        let message = '';
        if (sheinImportedQuantity !== null) {
            const pieces = parseInt(quantityInput.value, 10);
            if (sheinImportedQuantity === 0) {
                message = 'لا توجد سطور SHEIN في الطلب؛ اجلب سلة أو امسح رابط السلة.';
            } else if (!Number.isInteger(pieces) || pieces < sheinImportedQuantity) {
                // Warn only: submit asks and normalises to the line count,
                // so lowering pieces can never trap the save.
                message = `عدد القطع (${Number.isInteger(pieces) ? pieces : 0}) أقل من قطع سطور SHEIN (${sheinImportedQuantity}). عند الحفظ سيتم اعتماد عدد قطع السطور.`;
            }
            // pieces > fetched is fine: the excess is manual lines.
        }
        errorEl.textContent = message;
        errorEl.classList.toggle('hidden', message === '');
        quantityInput.classList.toggle('border-red-500', message !== '');
        return true;
    }

    (function bindManualSheinSync() {
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');
        const totalInput = document.querySelector('input[name="items[0][total]"]');

        function applyArabicNumericValidity(input, label) {
            if (!input) return;
            const updateMsg = () => {
                input.setCustomValidity('');
                const v = input.validity;
                if (v.valueMissing || v.badInput) {
                    input.setCustomValidity(`يرجى إدخال قيمة رقمية صالحة لحقل ${label}.`);
                } else if (v.rangeOverflow) {
                    input.setCustomValidity(`قيمة ${label} يجب أن تكون أقل من أو تساوي ${input.max}.`);
                } else if (v.rangeUnderflow) {
                    input.setCustomValidity(`قيمة ${label} يجب أن تكون أكبر من أو تساوي ${input.min}.`);
                } else if (v.stepMismatch) {
                    input.setCustomValidity(`قيمة ${label} يجب أن تكون بحد أقصى منزلتين عشريتين.`);
                }
            };
            input.addEventListener('invalid', updateMsg);
            input.addEventListener('input', () => input.setCustomValidity(''));
            if (input.step === '0.01') {
                input.addEventListener('change', () => {
                    if (input.value.trim() !== '' && Number.isFinite(Number(input.value))) {
                        input.value = (Math.round((Number(input.value) + Number.EPSILON) * 100) / 100).toFixed(2);
                        input.setCustomValidity('');
                    }
                });
            }
        }

        applyArabicNumericValidity(quantityInput, 'عدد القطع');
        applyArabicNumericValidity(totalInput, 'الإجمالي');

        // Single guard for every pieces-lowering path (decrease control and
        // direct edit both fire 'input' here, before renderSheinProductGroups
        // truncates flat cards or syncManualLinesToPieces removes manual
        // lines). Counts filled lines that would be dropped across flat,
        // cart and manual lines; empty lines drop silently. Cancelling
        // restores the current line count and stops the truncation.
        function guardPiecesDrop(event) {
            const next = parseInt(quantityInput.value, 10);
            if (!Number.isInteger(next) || next < 0) return true;
            const flatCards = Array.from(document.querySelectorAll('#sheinSkuGroups [data-shein-index]'));
            const manualCards = manualLineCards();
            const flatFilled = card => ['.shein-sku', '.shein-name', '.shein-price']
                .some(sel => (card.querySelector(sel)?.value || '').trim() !== '');
            let atRisk = 0;
            let restoreTo = null;
            if (sheinImportedQuantity === null) {
                if (next >= flatCards.length) return true;
                atRisk = flatCards.slice(next).filter(flatFilled).length;
                restoreTo = flatCards.length;
            } else {
                const currentTotal = sheinImportedQuantity + manualCards.length;
                if (next >= currentTotal) return true;
                const desiredManual = Math.max(0, next - sheinImportedQuantity);
                atRisk = manualCards.slice(desiredManual).filter(manualLineHasData).length;
                if (next < sheinImportedQuantity) {
                    // Pieces below the fetched cart lines: those filled cart
                    // lines are the ones the lower count would drop.
                    atRisk += Math.min(sheinImportedQuantity - next, sheinImportedQuantity);
                }
                restoreTo = currentTotal;
            }
            if (atRisk <= 0) return true;
            if (window.confirm('تقليل عدد القطع سيحذف ' + atRisk + ' سطرًا فيه SKU أو اسم أو سعر مكتوب. هل تريد الحذف؟')) return true;
            quantityInput.value = String(restoreTo);
            event.stopImmediatePropagation();
            validatePiecesInline();
            return false;
        }

        if (quantityInput) {
            quantityInput.addEventListener('input', (event) => {
                if (!guardPiecesDrop(event)) return;
                if (sheinImportedQuantity === null) {
                    flatQuantity = Math.max(0, parseInt(quantityInput.value, 10) || 0);
                } else {
                    syncManualLinesToPieces();
                }
                validatePiecesInline();
            });
            quantityInput.addEventListener('change', () => {
                validatePiecesInline();
                updateTotals();
            });
        }
        if (totalInput) {
            totalInput.addEventListener('input', () => {
                const rawTotal = Math.max(0, parseFloat(totalInput.value) || 0);
                if (sheinImportedQuantity !== null) {
                    typedTotalExcess = Math.max(0, Math.round((rawTotal - sheinImportedTotalYer + Number.EPSILON) * 100) / 100);
                } else {
                    flatTypedTotal = rawTotal;
                }
            });
        }
    })();

    document.addEventListener('yaman:shein-cart-change', event => {
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');
        const totalInput = document.querySelector('input[name="items[0][total]"]');
        if (event.detail) {
            const wasFlat = sheinImportedQuantity === null;
            sheinImportedQuantity = Number(event.detail.item_count) || 0;
            sheinImportedTotalYer = Number(event.detail.cart_total_yer) || 0;
            if (wasFlat) {
                // A total typed before the fetch stays the order total when
                // it is higher than the cart total (typed excess, F4).
                typedTotalExcess = Math.max(0, Math.round((flatTypedTotal - sheinImportedTotalYer + Number.EPSILON) * 100) / 100);
            }
            if (quantityInput) {
                // No native minimum in cart mode: a stale min trapped the
                // form after removing a line. Pieces auto-adjust to the live
                // lines plus any manual lines raised past them, on every
                // change (fetch, quantity edit, removal — incl. last line).
                quantityInput.min = '0';
                quantityInput.dataset.preserveTotal = '1';
                quantityInput.value = String(sheinImportedQuantity + manualLineCards().length);
            }
            if (totalInput) {
                totalInput.min = sheinImportedTotalYer.toFixed(2);
                totalInput.value = (typedTotalExcess + sheinImportedTotalYer).toFixed(2);
            }
            // Drop flat SKU cards only; manual lines survive cart edits.
            document.querySelectorAll('#sheinSkuGroups [data-shein-index]').forEach(card => card.remove());
        } else {
            const orphanedManual = manualLineCards().map(card => ({
                sku: card.querySelector('.manual-sku')?.value || '',
                name: card.querySelector('.manual-name')?.value || '',
                price: card.querySelector('.manual-price')?.value || '',
            }));
            sheinImportedQuantity = null;
            sheinImportedTotalYer = 0;
            typedTotalExcess = 0;
            if (quantityInput) {
                quantityInput.min = '1';
                delete quantityInput.dataset.preserveTotal;
                flatQuantity = Math.max(flatQuantity, orphanedManual.length);
                quantityInput.value = flatQuantity > 0 ? String(flatQuantity) : '1';
            }
            if (totalInput) {
                totalInput.min = '0';
                totalInput.value = flatTypedTotal > 0 ? flatTypedTotal.toFixed(2) : '0';
            }
            renderSheinProductGroups();
            // Manual lines typed in cart mode seed the flat cards so clearing
            // the basket link never silently drops their SKU/name/price.
            document.querySelectorAll('#sheinSkuGroups [data-shein-index]').forEach((card, i) => {
                const data = orphanedManual[i];
                if (!data) return;
                if (data.sku) card.querySelector('.shein-sku').value = data.sku;
                if (data.name) card.querySelector('.shein-name').value = data.name;
                if (data.price) card.querySelector('.shein-price').value = data.price;
            });
        }
        validatePiecesInline();
        Promise.resolve(updateTotals()).then(() => {
            if (event.detail) {
                const couponEl = document.getElementById('coupon_code');
                if (couponEl && couponEl.value.trim() !== '' && !appliedCoupon) {
                    document.getElementById('applyCouponBtn')?.click();
                } else if (couponEl && couponEl.value.trim() === '' && !appliedCoupon) {
                    showCouponMessage('', 'success');
                }
            }
        });
    });

    async function updateTotals() {
        let baseSubtotal = 0;
        let totalQuantity = 0;
        const totalInput = document.querySelector('input[name="items[0][total]"]');
        const quantityInput = document.querySelector('input[name="items[0][item_count]"]');

        if (totalInput && quantityInput) {
            const rawInputTotal = parseFloat(totalInput.value) || 0;
            // The total field is YER: preview it exactly as entered, matching
            // the PHP save (no exchange-rate multiplication).
            baseSubtotal = rawInputTotal;
            totalQuantity = parseInt(quantityInput.value, 10) || 0;
        }
        const subtotal = Math.round((baseSubtotal + Number.EPSILON) * 100) / 100;

        const discountInput = document.getElementById('automaticDiscountPercentage');
        const automaticDiscountRow = document.getElementById('automaticDiscountRow');
        const discountTierRow = document.getElementById('discountTierRow');
        const discountTierInfo = document.getElementById('discountTierInfo');
        const conflictMessage = document.getElementById('discountConflictMessage');

        let currentDiscountPercentage = 0;
        let automaticDiscountAmount = 0;
        let couponDiscountAmount = 0;
        let tierInfo = '';

        // CONFLICT LOGIC: If coupon exists, it kills auto-discount completely
        if (appliedCoupon) {
            conflictMessage.classList.remove('hidden');
            automaticDiscountRow.classList.add('hidden');
            discountTierRow.classList.add('hidden');
            discountInput.value = '0.00'; 
            document.getElementById('automaticDiscountAmount').textContent = '0';
            currentDiscountPercentage = 0;
        } else {
            conflictMessage.classList.add('hidden');

            if (selectedCustomerTypeId && subtotal > 0) {
                try {
                    const response = await fetch(`get_customer_discount.php?customer_type_id=${selectedCustomerTypeId}&amount=${subtotal}`);
                    const data = await response.json();
                    if (data.success) {
                        currentDiscountPercentage = data.discount_percentage;
                        tierInfo = data.tier_info;
                    } else {
                        tierInfo = 'لا يوجد خصم';
                    }
                } catch (error) {
                    tierInfo = 'خطأ في تحميل الخصم';
                }
            } else {
                tierInfo = subtotal > 0 ? 'يرجى اختيار عميل' : '';
            }

            discountInput.value = currentDiscountPercentage.toFixed(2);
            if (subtotal > 0 && tierInfo) {
                discountTierInfo.textContent = tierInfo;
                discountTierRow.classList.remove('hidden');
            } else {
                discountTierRow.classList.add('hidden');
            }
        }

        const money = value => Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        automaticDiscountAmount = (subtotal * (currentDiscountPercentage / 100));

        if (automaticDiscountAmount > 0 && !appliedCoupon) {
            document.getElementById('automaticDiscountAmount').textContent = money(automaticDiscountAmount);
            automaticDiscountRow.classList.remove('hidden');
        } else {
            automaticDiscountRow.classList.add('hidden');
        }

        if (appliedCoupon && subtotal > 0) {
            if (appliedCoupon.type === 'percentage' || appliedCoupon.type === 'percent') {
                couponDiscountAmount = subtotal * (appliedCoupon.value / 100);
                if (appliedCoupon.max_discount && couponDiscountAmount > appliedCoupon.max_discount) {
                    couponDiscountAmount = appliedCoupon.max_discount;
                }
            } else { // 'fixed'
                couponDiscountAmount = Math.min(appliedCoupon.value, subtotal);
            }
            appliedCoupon.discount_amount = couponDiscountAmount;
            document.getElementById('discountDisplay').textContent = money(couponDiscountAmount);
            document.getElementById('discountRow').classList.remove('hidden');
        } else {
            couponDiscountAmount = 0;
            document.getElementById('discountRow').classList.add('hidden');
        }

        const totalAfterDiscount = subtotal - automaticDiscountAmount - couponDiscountAmount;
        const shippingCost = parseFloat(document.getElementById('shippingCost')?.value) || 0;
        const taxRate = <?php echo json_encode($configured_tax_rate); ?>;
        const totals = window.yamanCalculateOrderTotals(subtotal, automaticDiscountAmount + couponDiscountAmount, shippingCost, taxRate, 0);
        const taxAmount = totals.tax;
        const finalAmount = totals.total;

        document.getElementById('totalQuantity').textContent = totalQuantity;
        document.getElementById('subtotalAmount').textContent = money(subtotal);
        document.getElementById('totalAmount').textContent = money(totalAfterDiscount);
        document.getElementById('taxAmount').textContent = money(taxAmount);
        document.getElementById('finalTotal').textContent = money(finalAmount);
    }

    const shippingCostEl = document.getElementById('shippingCost');
    if (shippingCostEl) {
        shippingCostEl.addEventListener('input', updateTotals);
    }

    document.getElementById('applyCouponBtn').addEventListener('click', function() {
        const couponInput = document.getElementById('coupon_code');
        const couponCode = couponInput.value.trim().toUpperCase();
        const subtotal = parseFloat(document.getElementById('subtotalAmount').textContent.replace(/,/g, '')) || 0;
        const customerId = document.getElementById('customer_id').value;

        if (!couponCode) {
            if (appliedCoupon) {
                document.getElementById('removeCouponBtn')?.click();
                return;
            }
            return showCouponMessage('يرجى إدخال كود الكوبون', 'error');
        }
        if (!customerId) return showCouponMessage('يرجى اختيار العميل أولاً', 'error');
        if (subtotal === 0) return showCouponMessage('يرجى إضافة سلال أولاً', 'error');

        fetch('validate_coupon.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `coupon_code=${encodeURIComponent(couponCode)}&subtotal=${subtotal}&customer_id=${customerId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    appliedCoupon = data.coupon;
                    document.getElementById('coupon_code').value = data.coupon.code;
                    showCouponDetails(data.coupon);
                    showCouponMessage(data.message, 'success');
                    updateTotals();
                } else {
                    if (appliedCoupon) {
                        document.getElementById('coupon_code').value = appliedCoupon.code;
                        showCouponMessage('الكوبون الجديد غير صالح؛ تم الاحتفاظ بالكوبون السابق.', 'error');
                    } else {
                        showCouponMessage(data.message, 'error');
                    }
                }
            })
            .catch(() => showCouponMessage('حدث خطأ في التحقق من الكوبون', 'error'));
    });

    document.getElementById('removeCouponBtn').addEventListener('click', function() {
        appliedCoupon = null;
        const couponInput = document.getElementById('coupon_code');
        couponInput.value = '';
        couponInput.readOnly = false;
        couponInput.classList.remove('bg-gray-100', 'cursor-not-allowed');
        document.getElementById('couponDetails').classList.add('hidden');
        document.getElementById('couponMessage').classList.add('hidden');
        renderSheinProductGroups();
        updateTotals();
    });

    function showCouponMessage(message, type) {
        const messageDiv = document.getElementById('couponMessage');
        if (!message) { messageDiv.textContent = ''; messageDiv.classList.add('hidden'); return; }
        messageDiv.textContent = message;
        messageDiv.className = `mt-2 text-sm p-2 rounded-lg ${type === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}`;
        messageDiv.classList.remove('hidden');
    }

    function showCouponDetails(coupon) {
        const couponInput = document.getElementById('coupon_code');
        couponInput.readOnly = true;
        couponInput.classList.add('bg-gray-100', 'cursor-not-allowed');
        document.getElementById('appliedCouponCode').textContent = coupon.code;
        let infoText = (coupon.type === 'percentage' || coupon.type === 'percent') ?
            `خصم ${coupon.value}%` :
            `خصم ثابت بقيمة ${coupon.value} ريال`;
        document.getElementById('couponInfo').textContent = infoText;
        document.getElementById('couponDetails').classList.remove('hidden');
    }

    document.querySelectorAll('.notification-option').forEach(option => {
        option.addEventListener('click', function(e) {
            if (e.target.tagName !== 'INPUT') {
                const checkbox = this.querySelector('input[type="checkbox"]');
                if (!checkbox.disabled) {
                    checkbox.checked = !checkbox.checked;
                    this.classList.toggle('selected', checkbox.checked);
                }
            } else {
                this.classList.toggle('selected', e.target.checked);
            }
        });
    });

    document.addEventListener('DOMContentLoaded', function() {
        const discountInput = document.getElementById('automaticDiscountPercentage');
        const sheinQuantityInput = document.querySelector('input[name="items[0][item_count]"]');
        if (sheinQuantityInput) {
            sheinQuantityInput.addEventListener('input', renderSheinProductGroups);
        }
        if (discountInput) {
            discountInput.addEventListener('focus', () => { isDiscountInputFocused = true; });
            discountInput.addEventListener('blur', () => { isDiscountInputFocused = false; });
            discountInput.addEventListener('input', updateTotals);
        }
        renderSheinProductGroups();
        updateTotals();
    });

    function previewImages(input) {
        const container = document.getElementById('imagePreviewContainer');
        container.replaceChildren();
        if (!input.files || input.files.length === 0) return container.classList.add('hidden');
        container.classList.remove('hidden');
        for (const file of input.files) {
            const card = document.createElement('div');
            card.className = 'flex min-h-24 flex-col items-center justify-center overflow-hidden rounded-lg border bg-gray-50 p-2';
            if (file.type.startsWith('image/')) {
                const image = document.createElement('img');
                image.src = URL.createObjectURL(file);
                image.alt = file.name;
                image.className = 'h-24 w-full rounded object-contain';
                card.appendChild(image);
            } else {
                const icon = document.createElement('i');
                icon.className = 'fas fa-file-alt text-3xl text-gray-400';
                card.appendChild(icon);
            }
            const name = document.createElement('span');
            name.className = 'mt-1 break-all text-center text-xs text-gray-600';
            name.textContent = file.name;
            card.appendChild(name);
            container.appendChild(card);
        }
    }

    document.getElementById('orderFileDropZone')?.addEventListener('dragover', event => { event.preventDefault(); event.currentTarget.classList.add('border-purple-500', 'bg-purple-50'); });
    document.getElementById('orderFileDropZone')?.addEventListener('dragleave', event => { event.currentTarget.classList.remove('border-purple-500', 'bg-purple-50'); });
    document.getElementById('orderFileDropZone')?.addEventListener('drop', event => {
        event.preventDefault();
        event.currentTarget.classList.remove('border-purple-500', 'bg-purple-50');
        const input = document.getElementById('order_images');
        if (!input || !event.dataTransfer?.files?.length) return;
        input.files = event.dataTransfer.files;
        previewImages(input);
    });

    const createOrderForm = document.getElementById('orderForm');
    const createBanner = document.getElementById('createValidationBanner');
    function clearCreateInlineErrors() {
        createOrderForm?.querySelectorAll('[data-create-field-error]').forEach(el => el.remove());
        createOrderForm?.querySelectorAll('.border-red-500').forEach(el => el.classList.remove('border-red-500'));
    }
    function showCreateInlineError(el, msg) {
        if (!el || !msg) return;
        el.classList.add('border-red-500');
        const anchor = (el.parentElement && el.parentElement.classList.contains('flex')) ? el.parentElement : el;
        if (anchor.nextElementSibling?.matches?.('[data-create-field-error]')) {
            anchor.nextElementSibling.textContent = msg;
        } else {
            const p = document.createElement('p');
            p.setAttribute('data-create-field-error', '1');
            p.className = 'text-xs font-semibold text-red-600 mt-1';
            p.textContent = msg;
            anchor.insertAdjacentElement('afterend', p);
        }
    }
    // Typed flat SKU lines live in #sheinSkuGroups (renderSheinProductGroups);
    // fetched cart lines live in #sheinProductGroups. Counting only the cart
    // container made the zero-total guard unreachable in flat mode, so حفظ
    // fell through to the no-lines confirm / a silent zero save.
    function countTypedOrderLines() {
        const flatTyped = Array.from(document.querySelectorAll('#sheinSkuGroups [data-shein-index]'))
            .filter(group => (group.querySelector('.shein-sku')?.value || '').trim() !== ''
                || (group.querySelector('.shein-name')?.value || '').trim() !== '').length;
        const cartLines = document.querySelectorAll('#sheinProductGroups [data-shein-index]').length;
        const manualLines = document.querySelectorAll('#sheinSkuGroups [data-manual-index]').length;
        return flatTyped + cartLines + manualLines;
    }
    function showCreateBanner(message, focusEl) {
        if (createBanner) {
            createBanner.textContent = message;
            createBanner.classList.remove('hidden');
            createBanner.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (focusEl) {
            showCreateInlineError(focusEl, message.replace(/^تعذر الحفظ: /, ''));
            // Focus after the banner scroll starts; focusing immediately can
            // cancel the smooth scroll and leave the banner off-screen.
            setTimeout(() => focusEl.focus({ preventScroll: true }), 350);
        }
    }
    createOrderForm?.addEventListener('input', e => {
        const el = e.target;
        if (el && typeof el.setCustomValidity === 'function') el.setCustomValidity('');
        el?.classList?.remove('border-red-500');
        const anchor = (el?.parentElement && el.parentElement.classList.contains('flex')) ? el.parentElement : el;
        if (anchor?.nextElementSibling?.matches?.('[data-create-field-error]')) {
            anchor.nextElementSibling.remove();
        }
        const totalNow = parseFloat(document.querySelector('input[name="items[0][total]"]')?.value || '0') || 0;
        const zeroTotalPersists = totalNow <= 0 && countTypedOrderLines() > 0;
        if (createBanner && !createOrderForm.querySelector(':invalid') && !zeroTotalPersists) {
            createBanner.classList.add('hidden');
        }
    });
    createOrderForm?.addEventListener('invalid', e => {
        const el = e.target;
        if (!el || el.validationMessage === undefined) return;
        if (el.validity.stepMismatch) {
            el.setCustomValidity('القيمة يجب أن تكون بحد أقصى منزلتين عشريتين.');
        } else if (el.validity.valueMissing && !el.validationMessage) {
            el.setCustomValidity('هذا الحقل مطلوب.');
        }
    }, true);
    createOrderForm?.addEventListener('submit', event => {
        clearCreateInlineErrors();
        if (createBanner) createBanner.classList.add('hidden');
        if (!createOrderForm.checkValidity()) {
            event.preventDefault();
            const invalids = Array.from(createOrderForm.querySelectorAll(':invalid'));
            const reasons = invalids.map(el => el.id === 'customer_id'
                ? 'يرجى اختيار العميل'
                : (el.validationMessage || 'يرجى إدخال قيمة صالحة.'));
            if (createBanner) {
                createBanner.textContent = 'تعذر الحفظ: ' + [...new Set(reasons)].join(' • ');
                createBanner.classList.remove('hidden');
                createBanner.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            invalids.forEach(el => showCreateInlineError(el.id === 'customer_id' ? document.getElementById('customerSearch') : el,
                el.id === 'customer_id' ? 'يرجى اختيار العميل' : (el.validationMessage || 'يرجى إدخال قيمة صالحة.')));
            return;
        }
        validatePiecesInline();
        const piecesInputEl = document.getElementById('create_total_pieces_input');
        const piecesNow = parseInt(piecesInputEl?.value, 10);
        if (sheinImportedQuantity !== null) {
            syncManualLinesToPieces();
            if (sheinImportedQuantity === 0) {
                event.preventDefault();
                showCreateBanner('تعذر الحفظ: لا توجد سطور SHEIN في الطلب؛ اجلب سلة أو امسح رابط السلة.', piecesInputEl);
                return;
            }
            if (!Number.isInteger(piecesNow) || piecesNow < sheinImportedQuantity) {
                const linePieces = sheinImportedQuantity + manualLineCards().length;
                if (!window.confirm(`عدد القطع (${Number.isInteger(piecesNow) ? piecesNow : 0}) أقل من قطع سطور الطلب (${linePieces}). هل تريد الحفظ بعدد قطع السطور؟`)) {
                    event.preventDefault();
                    showCreateBanner('تعذر الحفظ: عدد القطع أقل من قطع سطور الطلب — ارفع العدد أو احذف سطرًا من السلة.', piecesInputEl);
                    return;
                }
                if (piecesInputEl) piecesInputEl.value = String(linePieces);
            }
        } else if (!Number.isInteger(piecesNow) || piecesNow < 1) {
            event.preventDefault();
            showCreateBanner('تعذر الحفظ: أدخل عدد قطع صحيحًا أكبر من صفر.', piecesInputEl);
            return;
        }
        const typedLines = countTypedOrderLines();
        const totalInputEl = document.getElementById('orderTotalInput');
        const typedTotal = parseFloat(totalInputEl?.value || '0') || 0;
        if (typedLines > 0 && typedTotal <= 0) {
            event.preventDefault();
            showCreateBanner('تعذر الحفظ: إجمالي الطلب صفر — أدخل الإجمالي قبل الحفظ.', totalInputEl);
            return;
        }
        const hasToken = !!(document.getElementById('sheinCartImportToken')?.value || '').trim();
        const liveSheinLines = typedLines;
        const manualTotalVal = parseFloat(document.querySelector('input[name="items[0][total]"]')?.value || '0') || 0;
        if (hasToken && liveSheinLines === 0) {
            if (!window.confirm('لا توجد سطور منتجات في هذا الطلب. هل تريد المتابعة وحفظ الطلب؟')) {
                event.preventDefault();
            }
        } else if (!hasToken && liveSheinLines === 0 && manualTotalVal <= 0) {
            if (!window.confirm('إجمالي المنتجات صفر ولا توجد سطور مجلوبة. هل تريد حفظ الطلب؟')) {
                event.preventDefault();
            }
        }
    });
</script>

<script>
    (function() {
        'use strict';
        document.addEventListener('DOMContentLoaded', function() {
            const customerSearch = document.getElementById('customerSearch');
            const searchResults = document.getElementById('searchResults');
            if (!customerSearch || !searchResults) return;

            document.body.appendChild(searchResults);

            function positionDropdown() {
                if (searchResults.classList.contains('hidden')) return;
                const rect = customerSearch.getBoundingClientRect();
                const isRTL = document.dir === 'rtl';

                searchResults.style.position = 'fixed';
                searchResults.style.top = (rect.bottom + 4) + 'px';
                searchResults.style.width = rect.width + 'px';

                if (isRTL) {
                    searchResults.style.right = (window.innerWidth - rect.right) + 'px';
                    searchResults.style.left = 'auto';
                } else {
                    searchResults.style.left = rect.left + 'px';
                    searchResults.style.right = 'auto';
                }
            }

            const observer = new MutationObserver(positionDropdown);
            observer.observe(searchResults, { childList: true, subtree: true });

            const show = () => { searchResults.classList.remove('hidden'); positionDropdown(); };
            const hide = () => searchResults.classList.add('hidden');

            customerSearch.addEventListener('focus', show);
            customerSearch.addEventListener('input', show);

            window.addEventListener('scroll', positionDropdown, true);
            window.addEventListener('resize', positionDropdown);

            document.addEventListener('click', e => {
                if (!customerSearch.contains(e.target) && !searchResults.contains(e.target)) hide();
            });

            customerSearch.addEventListener('keydown', e => {
                if (e.key === 'Escape') hide();
            });

            const originalSelectCustomer = window.selectCustomer;
            window.selectCustomer = function() {
                if (typeof originalSelectCustomer === 'function') {
                    originalSelectCustomer.apply(this, arguments);
                }
                setTimeout(hide, 100);
            };
        });
    })();
</script>

<?php include '../../includes/footer.php'; ?>
