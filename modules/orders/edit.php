<?php
/**
 * Edit Customer Order
 * - CORRECTED: Preserves coupon discount logic (fixed or percentage) during recalculations.
 * - Dynamic Discount Calculation based on (Subtotal - Damaged)
 * - Automatic updates for Percentage Coupons
 * - Detailed change logging in order_status_history
 * - ENHANCED: Incredibly detailed logging for every field change.
 * - FINAL: Always includes the financial summary in the log notes for every update.
 * - CUSTOM LOG: Damaged item log now specifies the reason (damaged, expired, defective).
 * - NEW LOGIC: Only logs product/item changes if they actually occurred, otherwise logs only financial/admin changes.
 * - FIX: Compares products using unique ID instead of product name string to prevent false additions/deletions.
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/order_accounting_helpers.php';
require_once '../../includes/order_edit_totals.php';
require_once '../../includes/shein_cart_item_view.php';
require_once '../../includes/shein_cart_session.php';
require_once '../../includes/order_upload_helpers.php';
require_once '../../includes/csrf.php';
yaman_csrf_require_post();

$configured_tax_rate = 0.0;
try {
    $tax_rate_stmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tax_rate' LIMIT 1");
    $configured_tax_rate = max(0.0, min(100.0, (float)$tax_rate_stmt->fetchColumn()));
} catch (PDOException $e) {
    error_log('Could not load configured tax rate for order edit: ' . $e->getMessage());
}

header("Cache-Control: no-cache, must-revalidate");
header("Pragma: no-cache");

$page_title = 'تعديل الطلب';
$error_message = '';
$uploadedFilesToCleanup = [];

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header('Location: index.php');
    exit();
}
$order_id = intval($_GET['id']);

if (!hasPermission($_SESSION['user_id'], 'orders', 'edit')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لتعديل الطلب';
    header('Location: view.php?id=' . $order_id);
    exit();
}

try {
    $query = "
        SELECT
            o.*,
            c.name as customer_name,
            c.customer_type_id,
            coup.coupon_code,
            coup.discount_type as coupon_discount_type,
            coup.discount_value as coupon_discount_value,
            coup.max_discount_amount as coupon_max_discount_amount
        FROM customer_orders o
        LEFT JOIN customers c ON o.customer_id = c.id
        LEFT JOIN coupons coup ON (o.coupon_id = coup.id OR (o.coupon_id IS NULL AND o.coupon_code IS NOT NULL AND o.coupon_code <> '' AND o.coupon_code = coup.coupon_code))
        WHERE o.id = ?
    ";
    $stmt = $db->prepare($query);
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        die("Order not found in database.");
    }

    $statuses_stmt = $db->query("SELECT status_key, status_name_ar FROM customer_order_statuses ORDER BY is_default DESC, id ASC");
    $all_statuses = $statuses_stmt->fetchAll(PDO::FETCH_ASSOC);
    $status_translations = array_column($all_statuses, 'status_name_ar', 'status_key');

    $items_stmt = $db->prepare("SELECT * FROM order_items WHERE order_id = ? ORDER BY id");
    $items_stmt->execute([$order_id]);
    $original_items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);

    $damaged_items_stmt = $db->prepare("SELECT * FROM order_damaged_items WHERE order_id = ? ORDER BY id");
    $damaged_items_stmt->execute([$order_id]);
    $original_damaged_items = $damaged_items_stmt->fetchAll(PDO::FETCH_ASSOC);

    $attachments_stmt = $db->prepare("SELECT * FROM order_attachments WHERE order_id = ? AND (file_type IS NULL OR file_type NOT LIKE 'image/%') AND file_name NOT REGEXP '\\.(jpg|jpeg|png|gif|webp|bmp|svg)$' ORDER BY created_at DESC");
    $attachments_stmt->execute([$order_id]);
    $existing_attachments = array_values(array_filter($attachments_stmt->fetchAll(PDO::FETCH_ASSOC), static function (array $file): bool {
        $mime = strtolower((string)($file['file_type'] ?? ''));
        $ext = strtolower(pathinfo((string)($file['file_name'] ?? ''), PATHINFO_EXTENSION));
        return !str_starts_with($mime, 'image/') && !in_array($ext, ['jpg','jpeg','png','gif','webp','bmp','svg'], true);
    }));
    $orderLinkHost = strtolower((string)parse_url((string)($order['order_link'] ?? ''), PHP_URL_HOST));
    $isSheinImportedOrder = ($order['shein_exchange_rate_sar_yer'] ?? null) !== null
        || $orderLinkHost === 'shein.com'
        || str_ends_with($orderLinkHost, '.shein.com');

} catch (PDOException $e) {
    error_log('Unable to load order edit form: ' . $e->getMessage());
    http_response_code(500);
    exit('تعذر تحميل بيانات الطلب حالياً. حاول مرة أخرى أو تواصل مع مدير النظام.');
}

// ---------------------------------------------------------
// HANDLE FORM SUBMISSION
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !empty($order) && yaman_order_status_is_cancelled($db, (string)$order['status'])) {
    // Cancelled orders are frozen: amounts stay as they were at cancellation.
    $error_message = 'هذا الطلب ملغي ولا يمكن تعديله؛ مبالغه مجمدة كما كانت وقت الإلغاء.';
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && !empty($order)) {
    yaman_setup_gate_response($db);

    $notes        = trim($_POST['notes'] ?? '');
    $order_status = $order['status'];
    if (isset($_POST['status'])) $order_status = trim((string)$_POST['status']);
    if (!yaman_customer_order_status_exists($db, (string)$order_status)) $error_message='الحالة المحددة غير صالحة. اختر حالة من القائمة.';
    $posted_items         = $_POST['items'] ?? [];
    $posted_damaged_items = $_POST['damaged_items'] ?? [];
    $order_link           = trim($_POST['order_link'] ?? '');
    $additional_link      = trim($_POST['additional_link'] ?? '');

    $shipping_cost           = floatval($_POST['shipping_cost'] ?? 0);
    $additional_discount     = floatval($_POST['additional_discount'] ?? 0);
    $manual_override         = isset($_POST['manual_override']) && $_POST['manual_override'] == '1';
    $manual_subtotal         = $manual_override ? floatval($_POST['manual_subtotal'] ?? 0) : 0;
    $manual_primary_discount = $manual_override ? floatval($_POST['manual_primary_discount'] ?? 0) : 0;
    $manual_total_after_discount = $manual_override ? floatval($_POST['manual_total_after_discount'] ?? 0) : 0;
    $manual_final_total      = $manual_override ? floatval($_POST['manual_final_total'] ?? 0) : 0;

    $editImportToken = trim((string)($_POST['shein_cart_import_token'] ?? ''));
    $editImportEntry = $editImportToken !== '' ? yaman_shein_get_import($editImportToken, 'admin', (int)$_SESSION['user_id']) : null;
    $editImport = is_array($editImportEntry['cart'] ?? null) ? $editImportEntry['cart'] : null;
    if ($editImportToken !== '' && !$editImport) {
        $error_message = 'بيانات استيراد سلة SHEIN انتهت؛ أعد جلب السلة قبل الحفظ.';
    } elseif ($editImport) {
        try {
            $order['shein_exchange_rate_sar_yer'] = (float)($editImport['exchange_rate_sar_yer'] ?? 0);
            $submittedSheinRows = is_array($_POST['shein_items'] ?? null) ? $_POST['shein_items'] : [];
            // Only fetched cart lines can be added. Submitted rows past the
            // saved basket (former manual rows) are ignored, never appended,
            // and the line count is never padded with placeholder lines.
            $editTotals = yaman_shein_recalculate_items(
                is_array($editImport['items'] ?? null) ? $editImport['items'] : [],
                (float)$editImport['exchange_rate_sar_yer'],
                $submittedSheinRows
            );
            $validImportRows = yaman_shein_filter_valid_order_items($editTotals['items']);
            if ($validImportRows['errors']) throw new InvalidArgumentException(implode(' ', $validImportRows['errors']));

            $seenImportKeys = [];
            foreach (array_merge($original_items, is_array($posted_items) ? $posted_items : []) as $existing) {
                $existingSku = strtolower(trim((string)($existing['shein_sku'] ?? $existing['sku'] ?? '')));
                $existingLink = trim((string)($existing['product_link'] ?? $existing['link'] ?? ''));
                $existingColor = strtolower(trim((string)($existing['shein_color'] ?? $existing['color'] ?? '')));
                $existingSize = strtolower(trim((string)($existing['shein_size'] ?? $existing['size'] ?? '')));
                if ($existingSku !== '' || $existingLink !== '') $seenImportKeys[implode('|', [$existingSku, $existingLink, $existingColor, $existingSize])] = true;
            }
            foreach ($validImportRows['items'] as $product) {
                $sku = trim((string)($product['goods_sn'] ?? ''));
                $link = trim((string)($product['product_url'] ?? ''));
                $color = trim((string)($product['color'] ?? ''));
                $size = trim((string)($product['size'] ?? ''));
                $key = implode('|', [strtolower($sku), $link, strtolower($color), strtolower($size)]);
                if (($sku !== '' || $link !== '') && isset($seenImportKeys[$key])) continue;
                $seenImportKeys[$key] = true;
                $quantity = max(1, (int)($product['quantity'] ?? 1));
                $posted_items[] = [
                    'id' => 0, 'name' => mb_substr((string)($product['title'] ?? $product['name'] ?? ''), 0, 255, 'UTF-8'), 'quantity' => $quantity,
                    'unit_price_sar' => number_format((float)($product['unit_price_sar'] ?? 0), 2, '.', ''),
                    'price_edited' => '1', 'total' => number_format((float)($product['line_total_yer'] ?? 0), 2, '.', ''),
                    'sku' => $sku, 'status' => 'available', 'notes' => '', 'link' => $link,
                    '_unit_price_sar' => (float)($product['unit_price_sar'] ?? 0),
                    '_unit_price_yer' => (float)($product['unit_price_yer'] ?? 0),
                    '_shein_imported_unit_price_sar' => (float)($product['imported_unit_price_sar'] ?? $product['unit_price_sar'] ?? 0),
                    '_shein_original_unit_price_sar' => (float)($product['original_unit_price_sar'] ?? $product['unit_price_sar'] ?? 0),
                    '_shein_image_url' => (string)($product['image_url'] ?? ''), '_shein_color' => $color, '_shein_size' => $size,
                    '_shein_details' => (string)($product['attributes'] ?? ''), '_shein_store_name' => (string)($product['seller_name'] ?? ''),
                    '_shein_short_note' => (string)($product['short_note'] ?? ''), '_shein_imported' => true,
                ];
            }
        } catch (Throwable $importError) {
            $error_message = 'تعذر التحقق من سلة SHEIN: ' . $importError->getMessage();
        }
    }

    $line_errors = [];
    // Posted lines are filtered the same for flat orders: manual lines
    // raised via عدد القطع must survive even with no stored lines.
    {
    $originalItemIds = [];
    foreach ($original_items as $originalItem) $originalItemIds[(int)$originalItem['id']] = true;
    $posted_items = array_values(array_filter(is_array($posted_items) ? $posted_items : [], static function ($item) use (&$line_errors, $original_items, $originalItemIds): bool {
        if (!is_array($item)) return false;
        $id = max(0, (int)($item['id'] ?? 0));
        $name = trim((string)($item['name'] ?? ''));
        $sku = trim((string)($item['sku'] ?? ''));
        // Manual lines exist only because عدد القطع was raised past the
        // stored/fetched pieces; they post with manual_line=1, qty=1.
        $isManualLine = !empty($item['manual_line']);
        $priceValue = $item['unit_price_sar'] ?? $item['unit_price'] ?? '';
        $hasPrice = (is_numeric($priceValue) && is_finite((float)$priceValue) && (float)$priceValue > 0)
            || (is_numeric($item['total'] ?? null) && is_finite((float)$item['total']) && (float)$item['total'] > 0);
        if ($id === 0 && $name === '' && $sku === '' && !$hasPrice && !$isManualLine) return false;
        // New lines come from a fetched SHEIN cart (_shein_imported) or from
        // raising عدد القطع (manual_line). Existing lines keep saving by
        // id; any other new line is rejected.
        if (empty($item['_shein_imported']) && !$isManualLine && !isset($originalItemIds[$id])) {
            $line_errors[] = 'لا يمكن إضافة سطر منتج يدوي جديد إلا برفع عدد القطع؛ السطور الجديدة تأتي من سلة SHEIN أو من رفع عدد القطع.';
            return false;
        }
        $isGenericManual = ($name === 'قطع يدوية' && $sku === '') || $isManualLine;
        // A line carrying only an SKU (or only a price) is valid, as at create time;
        // its name may be empty and is preserved from the stored line on save.
        if (!$isGenericManual && $sku === '' && !$hasPrice) {
            if ($id > 0 && $name === '' && $sku === '' && !$hasPrice) {
                foreach ($original_items as $original) {
                    if ((int)$original['id'] !== $id) continue;
                    $oldName = trim((string)($original['product_name'] ?? ''));
                    $oldSku = trim((string)($original['shein_sku'] ?? ''));
                    $oldTotal = (float)($original['total_price'] ?? 0);
                    if ($oldName === '' && $oldSku === '' && $oldTotal <= 0) return false;
                    break;
                }
            }
            $line_errors[] = 'أكمل اسم المنتج وأدخل SKU أو سعراً أكبر من صفر، أو اترك السطر فارغاً ليتم تجاهله.';
            return false;
        }
        return true;
    }));
    }
    if ($line_errors) $error_message = implode(' ', array_unique($line_errors));
    // Mark pieces-raised manual lines before totals: their price is stored
    // on the line but never moves the typed/stored total (F4).
    if (is_array($posted_items)) {
        foreach ($posted_items as &$postedRow) {
            if (!empty($postedRow['manual_line']) && (int)($postedRow['id'] ?? 0) === 0) {
                $postedRow['_manual_new'] = true;
                if (trim((string)($postedRow['name'] ?? '')) === '') $postedRow['name'] = 'منتج يدوي';
                $postedRow['quantity'] = 1;
            }
        }
        unset($postedRow);
    }
    $postedTotalPieces = null;
    if ($error_message === '' && isset($_POST['edit_total_pieces']) && $_POST['edit_total_pieces'] !== ''
        && ($original_items || $editImport || ($order['flat_item_count'] ?? null) !== null)) {
        $postedTotalPieces = max(0, min(10000, (int)$_POST['edit_total_pieces']));
        $fetchedPiecesCount = 0;
        $currentPiecesCount = 0;
        foreach ($posted_items as $pi) {
            $q = max(1, (int)($pi['quantity'] ?? 1));
            $currentPiecesCount += $q;
            if (!empty($pi['sku']) || !empty($pi['shein_sku'])) {
                $fetchedPiecesCount += $q;
            }
        }
        // Legacy flat order with no stored lines: the stored flat count is
        // the baseline and posted manual lines are the excess over it.
        $flatBaselinePieces = (!$original_items && !$editImport && ($order['flat_item_count'] ?? null) !== null)
            ? max(0, (int)$order['flat_item_count']) : 0;
        $effectivePiecesCount = $currentPiecesCount + $flatBaselinePieces;
        if ($postedTotalPieces < $fetchedPiecesCount) {
            $error_message = 'عدد القطع لا يمكن أن يكون أقل من عدد القطع المجلوبة من SHEIN (' . $fetchedPiecesCount . ').';
        } elseif ($postedTotalPieces < $effectivePiecesCount && $flatBaselinePieces === 0) {
            // The form warns/asks and normalises before submit; a mismatch
            // here is a stale POST, refused visibly rather than trapped.
            $error_message = 'عدد القطع أقل من قطع سطور الطلب (' . $effectivePiecesCount . ').';
        } elseif ($postedTotalPieces > $effectivePiecesCount) {
            // Raising عدد القطع past the lines creates qty=1 manual lines:
            // posted manual rows fill most of the excess, any remainder
            // becomes empty manual lines that still save and sort.
            for ($extra = $effectivePiecesCount; $extra < $postedTotalPieces; $extra++) {
                $posted_items[] = [
                    'id' => 0, 'name' => 'منتج يدوي', 'quantity' => 1, 'unit_price' => '',
                    'price_edited' => '0', 'total' => '0.00', 'sku' => '', 'status' => 'available',
                    'notes' => '', 'link' => '', 'manual_line' => '1', '_manual_new' => true,
                ];
            }
        }
        // Flat baseline with fewer pieces is a plain count lowering (no
        // stored lines to delete); the form asks first, then it saves.
    }

    if ($error_message !== '') {
        // Keep the form values and show the Arabic row validation message.
    } elseif (empty($posted_items) && empty($posted_damaged_items) && ($order['flat_item_count'] ?? null) === null) {
        $error_message = 'يجب إضافة منتج واحد على الأقل';
    } else {
        try {
            $db->beginTransaction();
            $posted_damaged_items = yaman_normalize_order_edit_damaged_items($posted_damaged_items);
            $posted_damaged_items = yaman_preserve_unposted_order_edit_damaged_items($posted_damaged_items, $original_damaged_items);

            // Refresh the settlement fields under a row lock so a payment posted
            // at the same time cannot leave the new customer credit understated.
            $settlement_stmt = $db->prepare('SELECT customer_id, paid_amount, updated_at FROM customer_orders WHERE id = ? FOR UPDATE');
            $settlement_stmt->execute([$order_id]);
            $settlement = $settlement_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$settlement) {
                throw new Exception('الطلب غير موجود.');
            }
            $submittedUpdatedAt = trim((string)($_POST['order_updated_at'] ?? ''));
            if ($submittedUpdatedAt === '' || $submittedUpdatedAt !== (string)$settlement['updated_at']) {
                throw new RuntimeException('STALE_ORDER_EDIT');
            }
            $order['customer_id'] = $settlement['customer_id'];
            $order['paid_amount'] = $settlement['paid_amount'];

            // --- Detect if financial values should be preserved (no manual override, no shipping/discount changes, no damaged items changes) ---
            // Compare by total sum — catches add, delete, AND price edits reliably
            $original_damaged_total_check = 0;
            foreach ($original_damaged_items as $d) { $original_damaged_total_check += floatval($d['price']); }
            $posted_damaged_total_check = 0;
            foreach ($posted_damaged_items as $d) { $posted_damaged_total_check += floatval($d['price'] ?? 0); }

            $damaged_items_changed = (
                count($original_damaged_items) !== count($posted_damaged_items) ||
                abs($original_damaged_total_check - $posted_damaged_total_check) > 0.001
            );

            // --- 1. Calculate new totals from the stored header plus line deltas. ---
            $posted_item_subtotal = 0.0;
            $new_total_quantity = 0;
            foreach ($posted_items as $itemIndex => &$item) {
                if (!is_array($item) || !is_numeric($item['quantity'] ?? null) || !is_numeric($item['total'] ?? null)) {
                    throw new Exception('بيانات المنتج أو الكمية غير صالحة.');
                }
                $qty = (int)$item['quantity'];
                $line_total = round((float)$item['total'], 2);
                if ($qty < 1 || abs((float)$item['quantity'] - $qty) > 0.000001 || !is_finite($line_total) || $line_total < 0) {
                    throw new Exception('يجب أن تكون كمية المنتج صحيحة وإجماليه غير سالب.');
                }
                $itemId = max(0, (int)($item['id'] ?? 0));
                $isSarPrice = array_key_exists('unit_price_sar', $item);
                $priceKey = $isSarPrice ? 'unit_price_sar' : 'unit_price';
                $rawUnitPrice = $item[$priceKey] ?? null;
                $priceEdited = ($item['price_edited'] ?? '0') === '1';
                if (!empty($item['_manual_new']) && ($rawUnitPrice === null || trim((string)$rawUnitPrice) === '')) {
                    $priceEdited = false;
                    $line_total = 0.0;
                    $item['total'] = 0.0;
                    $item['_unit_price_yer'] = 0.0;
                }
                if (!$priceEdited && $rawUnitPrice !== null && (!is_scalar($rawUnitPrice) || trim((string)$rawUnitPrice) !== '')) {
                    if ($itemId === 0) {
                        $priceEdited = true;
                    } else {
                        $matchedOriginalPrice = false;
                        foreach ($original_items as $originalItem) {
                            if ((int)$originalItem['id'] !== $itemId) continue;
                            $matchedOriginalPrice = true;
                            $storedUnitPrice = $isSarPrice ? ($originalItem['unit_price_sar'] ?? null) : ($originalItem['unit_price'] ?? null);
                            $priceEdited = !is_numeric($rawUnitPrice) || $storedUnitPrice === null || abs((float)$rawUnitPrice - (float)$storedUnitPrice) > 0.00001;
                            break;
                        }
                        if (!$matchedOriginalPrice) $priceEdited = true;
                    }
                }
                if ($priceEdited) {
                    $unitPriceYer = yaman_order_edit_calculate_line_total(
                        $rawUnitPrice,
                        1,
                        $isSarPrice ? 'SAR' : 'YER',
                        (float)($order['shein_exchange_rate_sar_yer'] ?? 1)
                    );
                    $line_total = yaman_order_edit_calculate_line_total($unitPriceYer, $qty);
                    $item['total'] = $line_total;
                    $item['_unit_price_yer'] = $unitPriceYer;
                    if ($isSarPrice) $item['_unit_price_sar'] = round((float)$rawUnitPrice, 2);
                }
                $posted_item_subtotal += $line_total;
                $new_total_quantity += $qty;
            }
            unset($item);
            $posted_item_subtotal = round($posted_item_subtotal, 2);
            $subtotal_amount = yaman_order_edit_subtotal_after_line_changes(
                (float)$order['subtotal_amount'], $original_items, $posted_items, $posted_damaged_items,
                $manual_override, $manual_subtotal, !$isSheinImportedOrder
            );
            if (!$original_items && array_key_exists('flat_item_count', $order) && ($order['flat_item_count'] ?? null) !== null) {
                $flatCount = max(1, (int)($postedTotalPieces ?? $_POST['flat_item_count'] ?? $order['flat_item_count'] ?? 1));
                $order['flat_item_count'] = $flatCount;
                $subtotal_amount = $manual_override ? $manual_subtotal : (float)$order['subtotal_amount'];
            } elseif ($editImport) {
                $order['flat_item_count'] = null;
            } elseif (($order['flat_item_count'] ?? null) !== null && $postedTotalPieces !== null) {
                // Keep the flat count in step with pieces-raised manual lines.
                $order['flat_item_count'] = max(1, $postedTotalPieces);
            }
            $expected_existing_tax = round(max(0, (float)$order['total_amount'] + (float)$order['shipping_cost']) * ($configured_tax_rate / 100), 2);
            $preserve_financial_values = !$manual_override &&
                                         abs($subtotal_amount - floatval($order['subtotal_amount'])) <= 0.001 &&
                                         abs(floatval($order['shipping_cost']) - $shipping_cost) <= 0.001 &&
                                         abs(floatval($order['additional_discount']) - $additional_discount) <= 0.001 &&
                                         abs((float)($order['tax_amount'] ?? 0) - $expected_existing_tax) <= 0.001 &&
                                         !$damaged_items_changed;

            // Calculate damaged total from posted damaged items
            $damaged_total = 0;
            foreach ($posted_damaged_items as $damaged) {
                $damaged_total += floatval($damaged['price'] ?? 0);
            }

            if ($preserve_financial_values) {
                // No financial change — preserve DB values entirely
                $calculated_discount = floatval($order['discount_amount'] ?? 0);
                $final_automatic_discount_amount = floatval($order['automatic_discount_amount'] ?? 0);
                $discount_percentage_for_calculation = floatval($order['automatic_discount_percentage']);
                // Preserve original totals exactly from DB — do NOT recalculate
                $total_amount = floatval($order['total_amount']);
                $final_amount = floatval($order['final_amount']);
                $tax_amount = (float)($order['tax_amount'] ?? 0);
                $final_coupon_discount_amount = floatval($order['coupon_discount_amount'] ?? 0);
                $total_discount_for_journal = $calculated_discount + $additional_discount;
            } else {
                // Recalculate discount and final totals when manual override or financial changes (shipping, additional discount, damaged items)
                $net_value_for_discount = $subtotal_amount - $damaged_total;

                // --- Discount Calculation ---
                $calculated_discount              = 0;
                $final_automatic_discount_amount  = 0;
                $discount_percentage_for_calculation = floatval($order['automatic_discount_percentage']);
                $coupon_details = [];

                if ((!empty($order['coupon_id']) || !empty($order['coupon_code'])) && !empty($order['coupon_discount_type'])) {
                    $coupon_details = [
                        'type'       => $order['coupon_discount_type'],
                        'value'      => floatval($order['coupon_discount_value']),
                        'max_amount' => floatval($order['coupon_max_discount_amount']),
                        'code'       => $order['coupon_code'],
                    ];
                    $discount_percentage_for_calculation = 0;
                }

                $final_coupon_discount_amount = floatval($order['coupon_discount_amount'] ?? 0);
                if ($coupon_details) {
                    if ($coupon_details['type'] === 'percentage') {
                        $calculated_discount = $net_value_for_discount * ($coupon_details['value'] / 100);
                        if ($coupon_details['max_amount'] > 0 && $calculated_discount > $coupon_details['max_amount']) {
                            $calculated_discount = $coupon_details['max_amount'];
                        }
                    } elseif ($coupon_details['type'] === 'fixed') {
                        $calculated_discount = min($coupon_details['value'], $net_value_for_discount);
                    }
                    $final_automatic_discount_amount = 0;
                    $final_coupon_discount_amount = round(max(0, $calculated_discount), 2);
                } elseif (floatval($order['coupon_discount_amount'] ?? 0) > 0) {
                    $calculated_discount = min(floatval($order['coupon_discount_amount']), max(0, $net_value_for_discount));
                    $final_automatic_discount_amount = 0;
                    $discount_percentage_for_calculation = 0;
                    $final_coupon_discount_amount = round(max(0, $calculated_discount), 2);
                } elseif ($discount_percentage_for_calculation > 0) {
                    $calculated_discount             = $net_value_for_discount * ($discount_percentage_for_calculation / 100);
                    $final_automatic_discount_amount = $calculated_discount;
                }

                // --- Final totals (with optional manual override) ---
                if ($manual_override) {
                    // Manual totals are supported, but the subtotal still reflects the
                    // saved item rows; any adjustment is represented in the final total.
                    $calculated_discount = $manual_primary_discount;
                    $total_amount        = $manual_total_after_discount > 0
                        ? $manual_total_after_discount
                        : $subtotal_amount - $damaged_total - $calculated_discount - $additional_discount;
                } else {
                    $total_amount = $subtotal_amount - $damaged_total - $calculated_discount - $additional_discount;
                }

                $taxable_amount = max(0, $total_amount + $shipping_cost);
                $tax_amount = round($taxable_amount * ($configured_tax_rate / 100), 2);
                $final_amount = round($taxable_amount + $tax_amount, 2);
                if ($manual_override && $manual_final_total > 0 && abs($manual_final_total - $final_amount) > 0.01) {
                    throw new Exception(sprintf(
                        'الإجمالي النهائي اليدوي (%s ريال) لا يطابق الإجمالي المحسوب بعد الضريبة (%s ريال). عدّل حقل «الإجمالي النهائي» في الملخص المالي أو صحّح الخصم/الشحن ثم أعد الحفظ.',
                        number_format($manual_final_total, 2, '.', ','),
                        number_format($final_amount, 2, '.', ',')
                    ));
                }

                $total_discount_for_journal = yaman_order_edit_journal_discount_total($calculated_discount, $additional_discount, $damaged_total);
            }

            if ($damaged_total - $subtotal_amount > 0.009) {
                throw new Exception('قيمة التالف أكبر من إجمالي الطلب.');
            }
            if (!is_finite($shipping_cost) || $shipping_cost < 0 || !is_finite($additional_discount) || $additional_discount < 0 || $total_amount < -0.009 || $final_amount < -0.009) {
                throw new Exception('لا يمكن أن تكون تكاليف الشحن أو الخصم سالبة.');
            }
            if ($manual_override) {
                $expectedManualTotal = $subtotal_amount - $damaged_total - $calculated_discount - $additional_discount;
                if (abs($manual_subtotal - $subtotal_amount) > 0.01 || abs($total_amount - $expectedManualTotal) > 0.01) {
                    throw new Exception(sprintf(
                        'إجمالي الطلب اليدوي بعد الخصم (%s ريال) لا يطابق المحسوب من المجموع الفرعي والخصومات (%s ريال = %s − تالف %s − خصم %s − خصم إضافي %s). عدّل حقل «الإجمالي بعد الخصم» أو «المجموع الفرعي» في الملخص المالي ثم أعد الحفظ.',
                        number_format($total_amount, 2, '.', ','),
                        number_format($expectedManualTotal, 2, '.', ','),
                        number_format($subtotal_amount, 2, '.', ','),
                        number_format($damaged_total, 2, '.', ','),
                        number_format($calculated_discount, 2, '.', ','),
                        number_format($additional_discount, 2, '.', ',')
                    ));
                }
            }

            $financial_figures_changed = yaman_order_edit_financial_figures_changed($order, [
                'subtotal_amount' => $subtotal_amount,
                'automatic_discount_percentage' => $discount_percentage_for_calculation,
                'automatic_discount_amount' => $final_automatic_discount_amount,
                'discount_amount' => $calculated_discount,
                'total_amount' => $total_amount,
                'tax_amount' => $tax_amount,
                'final_amount' => $final_amount,
                'shipping_cost' => $shipping_cost,
                'additional_discount' => $additional_discount,
            ]);

            $paid_amount = (float)($order['paid_amount'] ?? 0);
            $customer_credit = round(max(0, $paid_amount - $final_amount), 2);
            if ($customer_credit > 0.009) {
                if (empty($order['customer_id'])) {
                    throw new Exception('لا يمكن تسجيل رصيد دائن لهذا الطلب دون ربطه بعميل.');
                }
                $credit_account_id = (int)(get_accounting_setting($db, 'default_customer_deposit_liability_id') ?: 0);
                if (!$credit_account_id || get_account_type($db, $credit_account_id) !== 'liability') {
                    throw new Exception('إعداد حساب التزامات أرصدة العملاء مطلوب قبل خفض إجمالي طلب مدفوع.');
                }
                $allocated_stmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM customer_refund_allocations WHERE order_id = ?');
                $allocated_stmt->execute([$order_id]);
                $already_refunded = (float)$allocated_stmt->fetchColumn();
                if ($customer_credit + 0.009 < $already_refunded) {
                    throw new Exception('قيمة التعديل أقل من المبالغ التي سبق ردها للعميل لهذا الطلب.');
                }
            }

            // --- 2. Update Main Order ---
            $update_stmt = $db->prepare("
                UPDATE customer_orders SET
                    subtotal_amount = ?, automatic_discount_percentage = ?,
                    automatic_discount_amount = ?, coupon_discount_amount = ?, discount_amount = ?,
                    total_amount = ?, tax_amount = ?, final_amount = ?, shipping_cost = ?,
                    additional_discount = ?, notes = ?, status = ?,
                    order_link = ?, additional_link = ?,
                    shein_exchange_rate_sar_yer = COALESCE(?, shein_exchange_rate_sar_yer),
                    flat_item_count = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $update_stmt->execute([
                $subtotal_amount,
                $discount_percentage_for_calculation,
                $final_automatic_discount_amount,
                $final_coupon_discount_amount,
                $calculated_discount,
                $total_amount,
                $tax_amount,
                $final_amount,
                $shipping_cost,
                $additional_discount,
                $notes,
                $order_status,
                empty($order_link) ? null : $order_link,
                empty($additional_link) ? null : $additional_link,
                $editImport ? (float)$editImport['exchange_rate_sar_yer'] : null,
                array_key_exists('flat_item_count', $order) ? $order['flat_item_count'] : null,
                $order_id,
            ]);

            // --- 3. Sync Invoice ---
            $total_discount_for_journal = yaman_order_edit_journal_discount_total($calculated_discount, $additional_discount, $damaged_total);

            if (!$preserve_financial_values) {
                $invoice_base_amount  = $total_amount + $shipping_cost;
                $invoice_tax_amount   = $tax_amount;
                $invoice_total_amount = $final_amount;
                $db->prepare("UPDATE customer_invoices SET amount = ?, tax_amount = ?, total_amount = ?, updated_at = NOW() WHERE order_id = ?")
                   ->execute([$invoice_base_amount, $invoice_tax_amount, $invoice_total_amount, $order_id]);
            }

            // --- 4. Update Order Items (Preserve sorting status) ---
            // Build a map of existing items by their ID
            $existing_items_map = [];
            foreach ($original_items as $orig_item) {
                $existing_items_map[$orig_item['id']] = $orig_item;
            }

            // Track which existing items have been processed
            $processed_ids = [];

            foreach ($posted_items as $postedIndex => $item) {
                $qty        = intval($item['quantity']);
                $total_price = floatval($item['total']);
                $unit_price  = isset($item['_unit_price_yer']) ? (float)$item['_unit_price_yer'] : (($qty > 0) ? ($total_price / $qty) : 0);
                $sku_value   = trim($item['sku'] ?? '') !== '' ? trim($item['sku']) : null;
                $item_status = trim($item['status'] ?? 'available');
                if (empty($item_status)) {
                    $item_status = 'available';
                }
                $item_notes  = $item['notes'] ?? ($item['notes_hidden'] ?? '');
                $item_link   = $item['link'] ?? ($item['link_hidden'] ?? '');
                $item_id     = intval($item['id'] ?? 0);
                $item_name   = trim((string)($item['name'] ?? ''));
                if ($item_name === '' && !empty($item['_manual_new'])) $item_name = 'منتج يدوي';
                if ($item_name === '' && $item_id > 0 && isset($existing_items_map[$item_id])) {
                    $item_name = (string)($existing_items_map[$item_id]['product_name'] ?? '');
                }
                $itemImagePath = null;
                $existing_item_for_image = $existing_items_map[$item_id] ?? [];
                $isImportedSheinLine = $isSheinImportedOrder
                    && !empty($existing_item_for_image['shein_sku'])
                    && !empty($existing_item_for_image['unit_price_sar']);
                if (!$isImportedSheinLine) {
                    $itemImageUpload = yaman_upload_entry_at($_FILES['item_images'] ?? [], (string)$postedIndex);
                    $itemImagePath = $itemImageUpload ? yaman_store_order_upload($itemImageUpload, $order_id, (int)$_SESSION['user_id'], $db, 0, true) : null;
                    if ($itemImagePath !== null) $uploadedFilesToCleanup[] = yaman_order_upload_absolute_path($itemImagePath);
                }

                if ($item_id > 0 && isset($existing_items_map[$item_id])) {
                    // BUG 12 FIX: Preserve 'scanned' status — never overwrite it from form post
                    $existing_item = $existing_items_map[$item_id];
                    $safe_status = ($existing_item['product_status'] === 'scanned') ? 'scanned' : $item_status;
                    // Also preserve shein_sku if form posted empty
                    $safe_sku = (!empty($sku_value)) ? $sku_value : ($existing_item['shein_sku'] ?? null);
                    $safeImagePath = $itemImagePath ?? ($existing_item['shein_image_url'] ?? null);
                    $unit_price_sar = array_key_exists('_unit_price_sar', $item)
                        ? (float)$item['_unit_price_sar']
                        : ($existing_item['unit_price_sar'] ?? null);

                    $update_stmt = $db->prepare("
                        UPDATE order_items SET
                            product_name = ?, quantity = ?, unit_price = ?, unit_price_sar = ?, total_price = ?,
                            notes = ?, product_link = ?, product_status = ?, shein_sku = ?, shein_image_url = ?,
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $update_stmt->execute([
                        $item_name, $qty, $unit_price, $unit_price_sar, $total_price,
                        $item_notes, $item_link, $safe_status, $safe_sku, $safeImagePath,
                        $item_id
                    ]);
                    $processed_ids[] = $item_id;
                } else {
                    // Insert new item
                    $item_stmt = $db->prepare("INSERT INTO order_items (order_id, product_name, quantity, unit_price, unit_price_sar, shein_imported_unit_price_sar, shein_original_unit_price_sar, total_price, notes, product_link, product_status, shein_sku, shein_image_url, shein_color, shein_size, shein_details, shein_store_name, shein_short_note, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
                    $item_stmt->execute([
                        $order_id, $item_name, $qty, $unit_price, $item['_unit_price_sar'] ?? null,
                        $item['_shein_imported_unit_price_sar'] ?? null, $item['_shein_original_unit_price_sar'] ?? null,
                        $total_price, $item_notes, $item_link, $item_status, $sku_value,
                        $item['_shein_image_url'] ?? $itemImagePath, $item['_shein_color'] ?? null, $item['_shein_size'] ?? null,
                        $item['_shein_details'] ?? null, $item['_shein_store_name'] ?? null, $item['_shein_short_note'] ?? null,
                    ]);
                }
            }

            // Delete items that were removed in the edit
            foreach ($existing_items_map as $existing_id => $existing_item) {
                if (!in_array($existing_id, $processed_ids)) {
                    $db->prepare("DELETE FROM order_items WHERE id = ?")->execute([$existing_id]);
                }
            }

            // --- 5. Update Damaged Items ---
            yaman_replace_order_edit_damaged_items($db, $order_id, $posted_damaged_items);

            $willBeCancelledStatus = yaman_order_status_is_cancelled($db, (string)$order_status);
            if ((string)$order['status'] !== (string)$order_status) {
                yaman_apply_order_status_accounting($db, $order, (string)$order_status, (int)$_SESSION['user_id']);
            }

            // --- 6. Accounting (reverse the prior entry, then post the replacement) ---
            if ($financial_figures_changed && !$willBeCancelledStatus) {
                try {
                    $ar_account_id = (int)get_accounting_setting($db, 'default_accounts_receivable_id');
                    $discount_account_id = (int)get_accounting_setting($db, 'default_sales_discount_id');
                    $activeJournalStmt = $db->prepare("SELECT je.id FROM journal_entries je WHERE je.source_module = 'orders' AND je.source_id = ? AND NOT EXISTS (SELECT 1 FROM journal_entries rev WHERE rev.source_module = 'orders_reversal' AND rev.source_id = je.id) ORDER BY je.id DESC LIMIT 1 FOR UPDATE");
                    $activeJournalStmt->execute([$order_id]);
                    $activeJournalId = (int)$activeJournalStmt->fetchColumn();
                    $embeddedPaymentLines = [];
                    $embeddedPaymentTotal = 0.0;
                    if ($activeJournalId > 0) {
                        $paymentLinesStmt = $db->prepare('SELECT jei.account_id, jei.amount FROM journal_entry_items jei JOIN accounts a ON a.id = jei.account_id WHERE jei.entry_id = ? AND jei.type = \'debit\' AND a.type = \'asset\' AND jei.account_id <> ? AND jei.account_id <> ? ORDER BY jei.id');
                        $paymentLinesStmt->execute([$activeJournalId, $ar_account_id, $discount_account_id]);
                        foreach ($paymentLinesStmt->fetchAll(PDO::FETCH_ASSOC) as $paymentLine) {
                            $paymentAmount = round((float)$paymentLine['amount'], 2);
                            if ($paymentAmount <= 0) continue;
                            $embeddedPaymentLines[] = ['account_id' => (int)$paymentLine['account_id'], 'type' => 'debit', 'amount' => $paymentAmount];
                            $embeddedPaymentTotal += $paymentAmount;
                        }
                    }
                    yaman_reverse_active_order_cogs($db,$order_id,date('Y-m-d'),'عكس تكلفة المبيعات لتعديل الطلب رقم ' . $order['order_number'],(int)$_SESSION['user_id']);
                    yaman_reverse_order_revenue(
                        $db,
                        $order_id,
                        date('Y-m-d'),
                        'عكس القيد السابق لتعديل الطلب رقم ' . $order['order_number'],
                        (int)$_SESSION['user_id']
                    );
                    $sales_account_id    = get_accounting_setting($db, 'default_sales_revenue_id');
                    $shipping_account_id = get_accounting_setting($db, 'default_shipping_revenue_id');
                    $tax_payable_id      = get_accounting_setting($db, 'default_vat_payable_id');
                    $description         = "تعديل إيراد الطلب رقم " . $order['order_number'];
                    $entry_items = [
                        ...$embeddedPaymentLines,
                        // Keep collected cash matched against receivables. Any excess
                        // collection becomes a customer liability available for payout.
                        ['account_id' => $ar_account_id,       'type' => 'debit',  'amount' => max(0, max($final_amount, $paid_amount) - $embeddedPaymentTotal)],
                        ['account_id' => $sales_account_id,    'type' => 'credit', 'amount' => round($subtotal_amount, 2)],
                        ['account_id' => $shipping_account_id, 'type' => 'credit', 'amount' => $shipping_cost],
                    ];
                    if ($total_discount_for_journal > 0.009) {
                        array_splice($entry_items, count($embeddedPaymentLines) + 1, 0, [[
                            'account_id' => $discount_account_id, 'type' => 'debit', 'amount' => $total_discount_for_journal,
                        ]]);
                    }
                    if ($customer_credit > 0.009) {
                        $entry_items[] = ['account_id' => $credit_account_id, 'type' => 'credit', 'amount' => $customer_credit];
                    }
                    if ($tax_amount > 0) {
                        if (empty($tax_payable_id) || get_account_type($db, (int)$tax_payable_id) !== 'liability') {
                            throw new Exception('اربط حساب ضريبة المبيعات قبل تعديل طلب خاضع للضريبة.');
                        }
                        $entry_items[] = ['account_id' => (int)$tax_payable_id, 'type' => 'credit', 'amount' => $tax_amount];
                    }
                    create_journal_entry($db, date('Y-m-d'), $description, $entry_items, 'orders', $order_id, $_SESSION['user_id']);
                    $costOrder=array_merge($order,['final_amount'=>$final_amount]);
                    yaman_post_order_cogs($db,$costOrder,(int)$_SESSION['user_id']);
                } catch (Exception $acc_e) {
                    error_log("Accounting update failed for Order ID $order_id: " . $acc_e->getMessage());
                    if (str_contains($acc_e->getMessage(), 'تكلفة البضاعة')) throw new Exception($acc_e->getMessage(), 0, $acc_e);
                    // Keep the order and its journal entry atomic: never commit
                    // an edited order after removing its previous journal entry.
                    throw new Exception('تعذر تحديث القيد المحاسبي للطلب. لم يتم حفظ التعديل.');
                }
            }

            // F8: re-saving a delivered order posts any missing COGS (e.g. the
            // basket/group link was added after delivery). The active-entry
            // guard inside makes this a no-op when COGS already posted, so a
            // re-save never doubles the cost.
            if (!$willBeCancelledStatus) {
                yaman_post_delivered_order_cogs(
                    $db,
                    array_merge($order, ['status' => (string)$order_status, 'final_amount' => $final_amount]),
                    (int)$_SESSION['user_id']
                );
            }

            // --- 9. Change Logging ---
            $change_descriptions = [];
            $old_final_amount = floatval($order['final_amount'] ?? 0);

            // Calculate total quantity before and after
            $original_total_quantity = 0;
            foreach ($original_items as $item) {
                $original_total_quantity += intval($item['quantity'] ?? 0);
            }
            $new_total_quantity = 0;
            foreach ($posted_items as $item) {
                $new_total_quantity += intval($item['quantity'] ?? 0);
            }

            // Log quantity change if different
            if ($original_total_quantity !== $new_total_quantity) {
                $change_descriptions[] = "تم تعديل القطع من {$original_total_quantity} إلى {$new_total_quantity}.";
            }

            // Damaged items log
            $original_damaged_map = array_column($original_damaged_items, null, 'id');
            $reason_labels = ['damaged' => 'تالف', 'expired' => 'منتهي الصلاحية', 'defective' => 'مفقود'];

            foreach ($original_damaged_map as $orig_id => $orig_d) {
                $found = false;
                foreach ($posted_damaged_items as $d) {
                    if (intval($d['id'] ?? 0) === $orig_id) { $found = true; break; }
                }
                if (!$found) {
                    $change_descriptions[] = "تم إزالة تسجيل المنتج {$reason_labels[$orig_d['reason']]} \"{$orig_d['product_name']}\".";
                }
            }
            foreach ($posted_damaged_items as $d) {
                $d_id    = intval($d['id'] ?? 0);
                $d_name  = trim($d['name'] ?? '');
                $d_price = floatval($d['price'] ?? 0);
                $d_reason = $reason_labels[$d['reason'] ?? 'damaged'] ?? $d['reason'];
                if ($d_id === 0) {
                    $change_descriptions[] = "تم تسجيل منتج {$d_reason} \"{$d_name}\" (القيمة: " . number_format($d_price, 2) . " ريال).";
                } elseif (isset($original_damaged_map[$d_id])) {
                    $orig_d  = $original_damaged_map[$d_id];
                    if (abs(floatval($orig_d['price']) - $d_price) > 0.001) {
                        $change_descriptions[] = "تم تحديث قيمة المنتج {$d_reason} \"{$d_name}\" من " . number_format(floatval($orig_d['price']), 2) . " ريال إلى " . number_format($d_price, 2) . " ريال.";
                    }
                }
            }

            // Item-level changes (name, quantity, line total) so the log never says "no changes" when items changed
            foreach ($posted_items as $pi) {
                $pi_id = intval($pi['id'] ?? 0);
                if ($pi_id > 0 && isset($existing_items_map[$pi_id])) {
                    $oi = $existing_items_map[$pi_id];
                    $oi_name = (string)($oi['product_name'] ?? '');
                    $pi_name = trim((string)($pi['name'] ?? ''));
                    $pi_qty = intval($pi['quantity'] ?? 0);
                    $pi_total = floatval($pi['total'] ?? 0);
                    $oi_total = floatval($oi['total_price'] ?? 0);
                    if ($pi_name !== '' && $pi_name !== trim($oi_name)) {
                        $change_descriptions[] = "تم تغيير اسم المنتج من \"{$oi_name}\" إلى \"{$pi_name}\".";
                    }
                    if ($pi_qty !== intval($oi['quantity'] ?? 0)) {
                        $change_descriptions[] = "تم تغيير كمية \"{$oi_name}\" من " . intval($oi['quantity'] ?? 0) . " إلى {$pi_qty}.";
                    }
                    if (abs($pi_total - $oi_total) > 0.001) {
                        $change_descriptions[] = "تم تغيير سعر \"{$oi_name}\" من " . number_format($oi_total, 2) . " ريال إلى " . number_format($pi_total, 2) . " ريال.";
                    }
                }
            }

            // Financial / admin changes
            if (abs(floatval($order['shipping_cost']) - $shipping_cost) > 0.001) {
                $change_descriptions[] = "تم تغيير تكلفة الشحن من " . number_format(floatval($order['shipping_cost']), 2) . " ريال إلى " . number_format($shipping_cost, 2) . " ريال.";
            }
            if (abs(floatval($order['additional_discount']) - $additional_discount) > 0.001) {
                $change_descriptions[] = "تم تغيير الخصم الإضافي من " . number_format(floatval($order['additional_discount']), 2) . " ريال إلى " . number_format($additional_discount, 2) . " ريال.";
            }
            if ($order['status'] !== $order_status) {
                $old_status_label = $status_translations[$order['status']] ?? $order['status'];
                $new_status_label = $status_translations[$order_status] ?? $order_status;
                $change_descriptions[] = "تم تغيير حالة الطلب من \"{$old_status_label}\" إلى \"{$new_status_label}\".";
            }
            if (($order['order_link'] ?? '') !== $order_link || ($order['additional_link'] ?? '') !== $additional_link) {
                $change_descriptions[] = "تم تحديث روابط الطلب.";
            }
            if (($order['notes'] ?? '') !== $notes) {
                $change_descriptions[] = "تم تحديث ملاحظات الطلب.";
            }

            // Build natural Arabic log
            if (!empty($change_descriptions)) {
                $log_notes = "تم إجراء التعديلات التالية:\n\n";
                foreach ($change_descriptions as $description) {
                    $log_notes .= "• {$description}\n";
                }
                // Always log الإجمالي السابق و الإجمالي الجديد
                $log_notes .= "\nالإجمالي السابق: " . number_format($old_final_amount, 2) . " ريال.\n";
                $log_notes .= "الإجمالي الجديد: " . number_format($final_amount, 2) . " ريال.";
            } else {
                $log_notes = "تم حفظ الطلب بدون تغييرات ملحوظة.\n\nالإجمالي السابق: " . number_format($old_final_amount, 2) . " ريال.\nالإجمالي الجديد: " . number_format($final_amount, 2) . " ريال.";
            }

            $log_stmt = $db->prepare("
                INSERT INTO order_status_history (order_id, status, notes, created_by, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $log_stmt->execute([$order_id, $order_status, $log_notes, $_SESSION['user_id']]);

            // Status change also goes to order_state_history (same as the status dropdown),
            // so it shows in the status history tab, not only inside the edit log
            if ($order['status'] !== $order_status) {
                $state_old_ar = $status_translations[$order['status']] ?? $order['status'];
                $state_new_ar = $status_translations[$order_status] ?? $order_status;
                $state_stmt = $db->prepare("INSERT INTO order_state_history (order_id, status, changed_by_id, notes, created_at) VALUES (?, ?, ?, ?, NOW())");
                $state_stmt->execute([$order_id, $state_new_ar, $_SESSION['user_id'], "تم تغيير الحالة من '{$state_old_ar}' إلى '{$state_new_ar}'."]);
            }

            $db->commit();

            $_SESSION['success_message'] = 'تم تحديث الطلب بنجاح';
            header('Location: view.php?id=' . $order_id);
            exit();

        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            foreach ($uploadedFilesToCleanup as $uploadedPath) {
                if (is_string($uploadedPath) && is_file($uploadedPath)) @unlink($uploadedPath);
            }
            $uploadedFilesToCleanup = [];
            error_log('Unable to update order ' . $order_id . ': ' . $e->getMessage());
            $knownValidationMessages = [
                'قيمة التالف أكبر من إجمالي الطلب.',
                'لا يمكن أن تكون تكاليف الشحن أو الخصم سالبة.',
                'الإجمالي النهائي اليدوي',
                'إجمالي الطلب اليدوي بعد الخصم',
            ];
            $isKnownValidation = $e instanceof InvalidArgumentException;
            foreach ($knownValidationMessages as $knownPrefix) {
                if (str_starts_with($e->getMessage(), $knownPrefix)) $isKnownValidation = true;
            }
            if ($e instanceof RuntimeException && $e->getMessage() === 'STALE_ORDER_EDIT') {
                $error_message = 'تم تعديل هذا الطلب في تبويب آخر. أعد تحميل الصفحة قبل حفظ تغييراتك.';
            } elseif ($isKnownValidation) {
                $error_message = $e->getMessage();
            } else {
                $error_message = 'حدث خطأ أثناء تحديث الطلب. لم يتم حفظ أي تغييرات.';
            }
        }
    }
}

// ---------------------------------------------------------
// PREPARE VIEW VARIABLES (used whether GET or failed POST)
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error_message !== '' && is_array($_POST['damaged_items'] ?? null)) {
    $preservedDamaged = [];
    foreach ($_POST['damaged_items'] as $dRow) {
        if (!is_array($dRow)) continue;
        $preservedDamaged[] = [
            'id' => max(0, (int)($dRow['id'] ?? 0)),
            'product_name' => (string)($dRow['name'] ?? ''),
            'product_link' => (string)($dRow['link'] ?? ''),
            'price' => is_numeric($dRow['price'] ?? null) ? (float)$dRow['price'] : 0.0,
            'reason' => (string)($dRow['reason'] ?? 'damaged'),
            'notes' => (string)($dRow['notes'] ?? ''),
            'source_item_id' => max(0, (int)($dRow['source_item_id'] ?? 0)),
            'source_line_total' => is_numeric($dRow['source_line_total'] ?? null) ? (float)$dRow['source_line_total'] : 0.0,
        ];
    }
    if ($preservedDamaged) {
        $original_damaged_items = $preservedDamaged;
    }
}
$is_coupon_discount = !empty($order['coupon_id']) || !empty($order['coupon_code']) || floatval($order['coupon_discount_amount'] ?? 0) > 0;

$val_subtotal          = floatval($order['subtotal_amount'] ?? 0);
$editSheinLineSum = array_sum(array_map(static fn($item) => (float)($item['total_price'] ?? 0), $original_items));
$editSheinAdjustment = round($val_subtotal - $editSheinLineSum, 2);

// Existing lines render as stored, manual ones included, so every row
// keeps its id and quantity on save (no split rows with a lost id).
$display_items = $original_items;
$val_damaged           = 0;
foreach ($original_damaged_items as $d) { $val_damaged += floatval($d['price']); }
$val_primary_discount  = floatval($order['discount_amount'] ?? 0);
$val_additional        = floatval($order['additional_discount'] ?? 0);
$val_total_after_discount = floatval($order['total_amount'] ?? 0);
$val_shipping          = floatval($order['shipping_cost'] ?? 0);
$val_final             = floatval($order['final_amount'] ?? 0);

// Build the discount badge HTML
if ($is_coupon_discount) {
    $coupon_type  = !empty($order['coupon_discount_type']) ? $order['coupon_discount_type'] : 'fixed';
    $coupon_val   = !empty($order['coupon_discount_type']) ? floatval($order['coupon_discount_value'] ?? 0) : floatval($order['coupon_discount_amount'] ?? 0);
    $badge_label  = ($coupon_type === 'percentage') ? number_format($coupon_val, 0) . '%' : number_format($coupon_val, 2) . ' ريال';
    $discount_display_html = '<span class="text-xs bg-amber-100 text-amber-700 border border-amber-300 rounded px-1 py-0.5 mr-1">كوبون ' . $badge_label . '</span>';
} elseif (floatval($order['automatic_discount_percentage'] ?? 0) > 0) {
    $auto_pct = number_format(floatval($order['automatic_discount_percentage']), 0);
    $discount_display_html = '<span class="text-xs bg-green-100 text-green-700 border border-green-300 rounded px-1 py-0.5 mr-1">خصم تلقائي ' . $auto_pct . '%</span>';
} else {
    $discount_display_html = '';
}

include '../../includes/header.php';
?>

<style>
    .case-card { background: #fff; border-radius: 0.75rem; border: 1px solid #e5e7eb; box-shadow: 0 1px 3px rgba(0,0,0,.06); overflow: hidden; }
    .form-input { width: 100%; border: 1px solid #d1d5db; border-radius: 0.375rem; padding: 0.45rem 0.75rem; font-size: 0.9rem; transition: border-color .15s, box-shadow .15s; background: #fff; }
    .form-input:focus { outline: none; border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,.15); }
    .form-input[readonly] { cursor: default; }
    .btn { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.5rem 1rem; border-radius: 0.5rem; font-weight: 600; font-size: 0.9rem; cursor: pointer; border: none; transition: background .15s, transform .1s; }
    .btn:active { transform: scale(.97); }
    .btn-primary { background: #6366f1; color: #fff; }
    .btn-primary:hover { background: #4f46e5; }
    .btn-secondary { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
    .btn-secondary:hover { background: #e5e7eb; }
    .btn-danger { background: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; }
    .btn-danger:hover { background: #dc2626; color: #fff; }
    .summary-panel { position: sticky; top: 1.5rem; }
    .dir-ltr { direction: ltr; }
    .money-input-group { margin-bottom: 0.75rem; }
    .money-input-group label { display: flex; align-items: center; justify-content: space-between; font-size: 0.85rem; color: #4b5563; margin-bottom: 0.25rem; font-weight: 600; }
    .money-input-group .input-wrapper { position: relative; }
    .money-input-group input { padding-left: 3rem; text-align: left; direction: ltr; font-weight: bold; }
    .money-input-group .currency { position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: #9ca3af; font-size: 0.85rem; pointer-events: none; }
    .btn-delete-row { background-color: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; border-radius: 0.375rem; padding: 0.3rem 0.65rem; font-size: 0.85rem; font-weight: 700; cursor: pointer; line-height: 1; transition: background .15s; }
    .btn-delete-row:hover { background-color: #dc2626; color: #fff; border-color: #dc2626; }
    @media (max-width: 640px) {
        .damaged-items-table{min-width:600px} /* F17 same table, scrolls sideways */
    }
</style>

<div class="min-h-screen bg-gray-50 py-8" dir="rtl">
    <div class="max-w-7xl mx-auto px-4">

        <?php if (!empty($order) && yaman_order_status_is_cancelled($db, (string)$order['status'])): ?>
            <div role="alert" class="bg-amber-100 border-r-4 border-amber-500 text-amber-800 p-4 mb-4 rounded shadow-sm">
                <p class="font-bold">طلب ملغي</p>
                <p>هذا الطلب ملغي ولا يمكن تعديله؛ مبالغه مجمدة كما كانت وقت الإلغاء.</p>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div id="editSaveError" role="alert" class="bg-red-100 border-r-4 border-red-500 text-red-700 p-4 mb-4 rounded shadow-sm">
                <p class="font-bold">خطأ!</p>
                <p><?php echo htmlspecialchars($error_message); ?></p>
                <?php if (str_contains($error_message, 'أعد تحميل الصفحة')): ?>
                    <a class="inline-flex mt-2 underline font-semibold" href="edit.php?id=<?php echo $order_id; ?>">إعادة تحميل الصفحة</a>
                <?php endif; ?>
            </div>
            <script>document.getElementById('editSaveError')?.scrollIntoView({behavior:'smooth',block:'center'});</script>
        <?php endif; ?>

        <form method="POST" id="editOrderForm" enctype="multipart/form-data" novalidate>
            <div id="editValidationBanner" class="hidden mb-4 p-4 rounded-lg border border-red-300 bg-red-50 text-red-800 font-bold text-sm" role="alert">تعذر الحفظ: تحقق من الحقول المظللة</div>
            <?php echo yaman_csrf_field(); ?>
            <input type="hidden" name="order_updated_at" value="<?php echo htmlspecialchars((string)($order['updated_at'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
            <?php if (($order['flat_item_count'] ?? null) !== null): ?><div class="mb-5 rounded-xl border border-gray-200 bg-white p-5"><h3 class="mb-3 text-lg font-bold">بيانات الطلب</h3><label class="block text-sm font-semibold">عدد القطع<input type="number" name="flat_item_count" id="flat_item_count_input" value="<?php echo (int)$order['flat_item_count']; ?>" min="1" step="1" class="form-input mt-1"></label><div class="mt-2 text-sm text-gray-600">الإجمالي الحالي: <?php echo number_format((float)$order['subtotal_amount'], 2, '.', ','); ?> ريال — لتعديله فعّل «التعديل اليدوي» وعدّل حقل «المجموع الفرعي» في الملخص المالي.</div></div><?php endif; ?>
            <?php $sheinImportEndpoint = 'ajax/fetch_shein_cart.php'; $sheinOrderLinkSelector = '#order_link'; $sheinExistingLinesCounter = true; include '../../includes/shein_cart_import_form.php'; ?>
            <?php if ($isSheinImportedOrder && (float)($order['shein_exchange_rate_sar_yer'] ?? 0) > 0): ?>
                <div class="mb-5 rounded-lg border border-purple-200 bg-purple-50 p-3 text-sm text-purple-900">
                    سعر الصرف المحفوظ لهذا الطلب: 1 SAR = <strong><?php echo number_format((float)$order['shein_exchange_rate_sar_yer'], 2, '.', ','); ?> YER</strong>
                </div>
            <?php endif; ?>
            <?php if ($isSheinImportedOrder && $order['shein_app_checkout_total_sar'] !== null): ?>
                <div class="mb-5 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                    <strong>SHEIN account discount / adjustment:</strong>
                    <?php echo number_format((float)$order['shein_account_discount_sar'], 2, '.', ','); ?> SAR ·
                    <?php echo number_format((float)$order['shein_account_discount_yer'], 2, '.', ','); ?> YER
                    <span class="block mt-1">SHEIN app checkout total: <?php echo number_format((float)$order['shein_app_checkout_total_sar'], 2, '.', ','); ?> SAR<?php if (($order['shein_app_checkout_total_yer'] ?? null) !== null): ?> · <?php echo number_format((float)$order['shein_app_checkout_total_yer'], 2, '.', ','); ?> YER<?php endif; ?></span>
                </div>
            <?php endif; ?>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 items-start">

                <!-- Right Column: Products & Damaged -->
                <div class="lg:col-span-2 space-y-8">

                    <!-- 1. Order Items -->
                    <div class="case-card">
                        <div class="p-4 border-b flex justify-between items-center" style="cursor:pointer;" onclick="toggleOrderItems(event)">
                            <h3 class="text-xl font-bold text-gray-800 flex items-center gap-2">
                                <i class="fas fa-shopping-basket text-indigo-500"></i>منتجات الطلب
                                <span id="items-count-badge" class="text-xs font-normal bg-indigo-100 text-indigo-700 px-2 py-0.5 rounded-full"></span>
                            </h3>
                            <div class="flex items-center gap-2">
                <i id="order-items-chevron" class="fas fa-chevron-down text-gray-400" style="transition:transform .2s; transform:rotate(180deg);"></i>
                            </div>
                        </div>
                        <div id="order-items-body" style="display:block;">
                        <div class="p-4 overflow-x-auto">
                            <table class="w-full min-w-[600px]">
                                <thead class="border-b bg-gray-50">
                                    <tr class="text-sm text-gray-600">
                                        <th class="py-2 text-right px-2">المنتج</th>
                                        <th class="p-2 w-24 text-center">الكمية</th>
                                        <th class="p-2 w-32 text-center">سعر الوحدة / السعر</th>
                                        <th class="p-2 w-32 text-center">الإجمالي</th>
                                        <th class="p-2 w-36 text-center">SKU</th>
                                        <th class="w-16 text-center">حذف</th>
                                    </tr>
                                </thead>
                                <tbody id="items-container">
                                    <?php foreach ($display_items as $index => $item): ?>
                                    <tr class="item-row border-b last:border-0" data-original-total="<?php echo number_format((float)($item['total_price'] ?? 0), 2, '.', ''); ?>" data-original-sar="<?php echo number_format((float)($item['shein_original_unit_price_sar'] ?? 0), 2, '.', ''); ?>">
                                        <?php if ($isSheinImportedOrder && !empty($item['shein_sku'])): ?>
                                        <?php
                                            $sheinImage = (string)($item['shein_image_url'] ?? '');
                                            $sheinImageHost = strtolower((string)parse_url($sheinImage, PHP_URL_HOST));
                                            $showSheinImage = parse_url($sheinImage, PHP_URL_SCHEME) === 'https' && in_array($sheinImageHost, ['img.ltwebstatic.com', 'img.shein.com'], true);
                                            $sheinOriginalSar = (float)($item['shein_original_unit_price_sar'] ?? $item['unit_price_sar'] ?? 0);
                                            $sheinCurrentSar = (float)($item['unit_price_sar'] ?? 0);
                                            $sheinDiscountPercent = yaman_shein_card_discount_percent($sheinCurrentSar, $sheinOriginalSar);
                                            $sheinQuantity = max(1, (int)($item['quantity'] ?? 1));
                                            $sheinLineYer = (float)($item['total_price'] ?? ((float)($item['unit_price'] ?? 0) * $sheinQuantity));
                                        ?>
                                        <td class="p-2" colspan="6">
                                            <input type="hidden" name="items[<?php echo $index; ?>][id]" value="<?php echo (int)$item['id']; ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][status]" value="<?php echo htmlspecialchars($item['product_status'] ?? 'available'); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][notes_hidden]" value="<?php echo htmlspecialchars($item['notes'] ?? ''); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][link_hidden]" value="<?php echo htmlspecialchars($item['product_link'] ?? ''); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][price_edited]" value="0" class="price-edited-flag">
                                            <article class="shein-cart-card">
                                                <?php if ($showSheinImage): ?><img class="shein-cart-image" src="<?php echo htmlspecialchars($sheinImage, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($item['product_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" loading="lazy"><?php endif; ?>
                                                <div class="shein-cart-content">
            <textarea rows="2" name="items[<?php echo $index; ?>][name]" class="shein-cart-title shein-cart-edit-title"><?php echo htmlspecialchars($item['product_name'] ?? ''); ?></textarea>
                                                    <?php if (!empty($item['shein_store_name'])): ?><div class="shein-cart-seller"><?php echo htmlspecialchars($item['shein_store_name']); ?></div><?php endif; ?>
                                                    <?php $variantText = trim((string)($item['shein_details'] ?? '')); if ($variantText === '') $variantText = trim(implode(' / ', array_filter([$item['shein_color'] ?? '', $item['shein_size'] ?? '']))); ?>
                                                    <?php if ($variantText !== ''): ?><div class="shein-cart-variant"><?php echo htmlspecialchars($variantText); ?></div><?php endif; ?>
                                                    <?php if (!empty($item['shein_short_note'])): ?><div class="shein-cart-note"><?php echo htmlspecialchars($item['shein_short_note']); ?></div><?php endif; ?>
                                                    <div class="shein-cart-price-line">
                                                        <?php if ($item['unit_price_sar'] !== null): ?><label class="text-sm font-semibold">السعر (SAR)<input type="number" name="items[<?php echo $index; ?>][unit_price_sar]" value="<?php echo number_format($sheinCurrentSar, 2, '.', ''); ?>" min="0" step="0.01" class="form-input item-unit-price shein-item-price-sar dir-ltr" data-price-currency="SAR" aria-label="سعر المنتج بالريال السعودي"></label><?php endif; ?>
                                                        <?php if ($sheinOriginalSar > $sheinCurrentSar): ?><s class="shein-cart-original-price"><?php echo number_format($sheinOriginalSar, 2, '.', ','); ?> SAR</s><span class="shein-cart-discount">−<?php echo $sheinDiscountPercent; ?>%</span><?php endif; ?>
                                                    </div>
                                                    <div class="shein-cart-yer-line" data-line-yer><?php echo number_format($sheinLineYer, 2, '.', ','); ?> YER</div>
                                                    <?php if (!empty($item['shein_sku'])): ?><div class="shein-cart-sku text-xs font-mono text-gray-500" dir="ltr">SKU: <?php echo htmlspecialchars($item['shein_sku']); ?></div><?php endif; ?>
                                                    <div class="shein-cart-quantity-selector">
                                                        <button type="button" class="shein-edit-quantity-step" data-delta="-1" aria-label="تقليل الكمية">−</button>
                                                        <input type="number" name="items[<?php echo $index; ?>][quantity]" value="<?php echo $sheinQuantity; ?>" data-previous-quantity="<?php echo $sheinQuantity; ?>" min="1" max="10000" class="item-quantity" aria-label="الكمية">
                                                        <button type="button" class="shein-edit-quantity-step" data-delta="1" aria-label="زيادة الكمية">+</button>
                                                    </div>
                                                    <input type="hidden" name="items[<?php echo $index; ?>][total]" value="<?php echo number_format($sheinLineYer, 2, '.', ''); ?>" class="item-total shein-line-total-input">
                                                    <details class="shein-cart-secondary-fields"><summary>تفاصيل داخلية</summary><label>SKU <input type="text" name="items[<?php echo $index; ?>][sku]" value="<?php echo htmlspecialchars($item['shein_sku'] ?? ''); ?>" class="form-input text-sm dir-ltr" autocomplete="off" spellcheck="false"></label></details>
                                                </div>
                                                <button type="button" class="btn-delete-row self-start" onclick="removeItem(this)" title="حذف">&#10005;</button>
                                            </article>
                                        </td>
                                        <?php else: ?>
                                        <td class="p-2">
                                            <input type="hidden" name="items[<?php echo $index; ?>][id]" value="<?php echo $item['id']; ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][status]" value="<?php echo htmlspecialchars($item['product_status'] ?? 'available'); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][notes_hidden]" value="<?php echo htmlspecialchars($item['notes'] ?? ''); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][link_hidden]" value="<?php echo htmlspecialchars($item['product_link'] ?? ''); ?>">
                                            <input type="hidden" name="items[<?php echo $index; ?>][price_edited]" value="0" class="price-edited-flag">
                                            <div class="flex items-start gap-3">
                                                <?php
                                                    $sheinImageSource = (string)($item['shein_image_url'] ?? '');
                                                    $sheinImageHost = strtolower((string)parse_url($sheinImageSource, PHP_URL_HOST));
                                                    $showRemoteSheinImage = $isSheinImportedOrder && parse_url($sheinImageSource, PHP_URL_SCHEME) === 'https' && in_array($sheinImageHost, ['img.ltwebstatic.com', 'img.shein.com'], true);
                                                    $showLocalManualImage = str_starts_with(ltrim($sheinImageSource, '/'), 'uploads/orders/images/') && !str_contains($sheinImageSource, '..');
                                                    $sheinImageUrl = $showLocalManualImage ? '/' . ltrim($sheinImageSource, '/') : $sheinImageSource;
                                                ?>
                                                <?php if ($showRemoteSheinImage || $showLocalManualImage): ?>
                                                    <img src="<?php echo htmlspecialchars($sheinImageUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="صورة <?php echo htmlspecialchars($item['product_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" class="h-20 w-20 flex-none rounded-lg border bg-white object-contain" loading="lazy">
                                                <?php endif; ?>
                                                <div class="min-w-0 flex-1 space-y-2">
                                                    <input type="text" name="items[<?php echo $index; ?>][name]" value="<?php echo htmlspecialchars($item['product_name'] ?? ''); ?>" class="form-input text-sm" placeholder="اسم المنتج">
                                                    <?php if (empty($item['shein_sku']) || empty($item['unit_price_sar'])): ?>
                                                        <input type="hidden" name="items[<?php echo $index; ?>][existing_image_path]" value="<?php echo htmlspecialchars($sheinImageSource, ENT_QUOTES, 'UTF-8'); ?>">
                                                        <label class="block text-xs text-gray-500">تغيير صورة المنتج<input type="file" name="item_images[<?php echo $index; ?>]" accept="image/*" class="mt-1 block w-full rounded border p-2"></label>
                                                    <?php endif; ?>
                                                    <?php if ($isSheinImportedOrder && !empty($item['shein_sku'])): ?>
                                                        <div class="space-y-1 rounded bg-purple-50 p-2 text-xs text-gray-700">
                                                            <div class="flex flex-wrap gap-x-3 gap-y-1">
                                                                <?php if ($item['unit_price_sar'] !== null): ?><span>سعر الرابط المستورد: <?php echo number_format((float)($item['shein_imported_unit_price_sar'] ?? $item['unit_price_sar']), 2, '.', ','); ?> SAR · السعر المعتمد: <b><?php echo number_format((float)$item['unit_price_sar'], 2, '.', ','); ?> SAR</b> · سعر التجزئة: <s><?php echo number_format((float)($item['shein_original_unit_price_sar'] ?? $item['unit_price_sar']), 2, '.', ','); ?> SAR</s></span><?php endif; ?>
                                                                <span>سعر الوحدة المحول: <b><?php echo number_format((float)($item['unit_price'] ?? 0), 2, '.', ','); ?> YER</b></span>
                                                                <?php if (!empty($item['shein_color'])): ?><span>اللون: <b><?php echo htmlspecialchars($item['shein_color']); ?></b></span><?php endif; ?>
                                                                <?php if (!empty($item['shein_size'])): ?><span>المقاس: <b><?php echo htmlspecialchars($item['shein_size']); ?></b></span><?php endif; ?>
                                                            </div>
                                                            <?php if (!empty($item['shein_details'])): ?><div>تفاصيل المنتج: <?php echo htmlspecialchars($item['shein_details']); ?></div><?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="p-2">
                                            <input type="number" name="items[<?php echo $index; ?>][quantity]" value="<?php echo $item['quantity'] ?? 1; ?>" data-previous-quantity="<?php echo max(1, (int)($item['quantity'] ?? 1)); ?>" min="1" max="10000" class="form-input text-center item-quantity text-sm">
                                        </td>
                                        <td class="p-2">
                                            <label class="text-xs text-gray-500">سعر الوحدة (YER)
                                                <input type="number" name="items[<?php echo $index; ?>][unit_price]" value="<?php echo (float)($item['unit_price'] ?? 0) > 0 ? number_format((float)$item['unit_price'], 2, '.', '') : ''; ?>" min="0" step="0.01" class="form-input text-center dir-ltr item-unit-price item-unit-price-yer text-sm" data-price-currency="YER" placeholder="غير مسجل">
                                            </label>
                                            <div class="mt-1 text-xs font-mono text-gray-500" dir="ltr">SKU: <?php echo htmlspecialchars((string)($item['shein_sku'] ?? 'غير مسجل')); ?></div>
                                        </td>
                                        <td class="p-2">
                                            <input type="number" name="items[<?php echo $index; ?>][total]" value="<?php echo number_format(floatval($item['total_price'] ?? 0) ?: (floatval($item['unit_price'] ?? 0) * max(1, intval($item['quantity'] ?? 1))), 2, '.', ''); ?>" step="0.01" class="form-input text-center dir-ltr item-total text-sm">
                                        </td>
                                        <td class="p-2">
                                            <input type="text" name="items[<?php echo $index; ?>][sku]" value="<?php echo htmlspecialchars($item['shein_sku'] ?? ''); ?>" class="form-input text-sm dir-ltr" placeholder="SKU" autocomplete="off" spellcheck="false">
                                        </td>
                                        <td class="p-2 text-center">
                                            <button type="button" class="btn-delete-row" onclick="removeItem(this)" title="حذف">&#10005;</button>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        </div>
                    </div>

                    <!-- 2. Damaged Items -->
                    <div class="case-card">
                        <div class="p-4 border-b flex justify-between items-center">
                            <h3 class="text-xl font-bold text-gray-800 flex items-center gap-2">
                                <i class="fas fa-exclamation-triangle text-red-500"></i>خصم المنتجات التالفة
                            </h3>
                            <button type="button" class="btn btn-danger text-sm" onclick="addModificationRow()">+ إضافة منتج تالف</button>
                        </div>
                        <div class="p-4 overflow-x-auto">
                            <table class="damaged-items-table w-full min-w-[600px]">
                                <thead class="border-b bg-gray-50">
                                    <tr class="text-sm text-gray-600">
                                        <th class="py-2 text-right px-2">المنتج</th>
                                        <th class="p-2 w-32">السبب</th>
                                        <th class="p-2 w-32 text-center">القيمة المخصومة</th>
                                        <th class="p-2">ملاحظة</th>
                                        <th class="w-16 text-center">حذف</th>
                                    </tr>
                                </thead>
                                <tbody id="modification-table-body">
                                    <?php if (empty($original_damaged_items)): ?>
                                        <tr id="no-damaged-row"><td colspan="5" class="py-8 text-center text-gray-500 text-sm">لا توجد منتجات تالفة مضافة.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($original_damaged_items as $index => $item): ?>
                                        <tr class="modification-row border-b last:border-0">
                                            <td class="p-2" data-label="المنتج">
                                                <input type="hidden" name="damaged_items[<?php echo $index; ?>][id]" value="<?php echo $item['id']; ?>">
                                                <input type="hidden" name="damaged_items[<?php echo $index; ?>][source_item_id]" value="<?php echo (int)($item['source_item_id'] ?? 0); ?>">
                                                <input type="hidden" name="damaged_items[<?php echo $index; ?>][source_line_total]" value="<?php echo number_format((float)($item['source_line_total'] ?? 0), 2, '.', ''); ?>">
                                                <input type="hidden" name="damaged_items[<?php echo $index; ?>][source_original_total]" value="<?php echo number_format((float)($item['source_line_total'] ?? 0), 2, '.', ''); ?>">
                                                <input type="text" name="damaged_items[<?php echo $index; ?>][name]" value="<?php echo htmlspecialchars($item['product_name']); ?>" class="form-input text-sm" required>
                                            </td>
                                            <td class="p-2" data-label="السبب">
                                                <select name="damaged_items[<?php echo $index; ?>][reason]" class="form-input text-sm" required>
                                                    <option value="damaged"   <?php echo $item['reason'] == 'damaged'   ? 'selected' : ''; ?>>تالف</option>
                                                    <option value="expired"   <?php echo $item['reason'] == 'expired'   ? 'selected' : ''; ?>>منتهي</option>
                                                    <?php if (empty($item['source_item_id'])): ?><option value="defective" <?php echo $item['reason'] == 'defective' ? 'selected' : ''; ?>>مفقود</option><?php endif; ?>
                                                </select>
                                            </td>
                                            <td class="p-2" data-label="القيمة المخصومة">
                                                <input type="number" name="damaged_items[<?php echo $index; ?>][price]" value="<?php echo number_format(floatval($item['price']), 2, '.', ''); ?>" step="0.01" min="0" class="form-input text-center dir-ltr damaged-price text-sm" required>
                                            </td>
                                            <td class="p-2" data-label="ملاحظة"><input type="text" name="damaged_items[<?php echo $index; ?>][notes]" value="<?php echo htmlspecialchars((string)($item['notes'] ?? '')); ?>" class="form-input text-sm" placeholder="ملاحظة اختيارية"></td>
                                            <td class="p-2 text-center" data-label="حذف">
                                                <button type="button" class="btn-delete-row" onclick="removeModificationRow(this)" title="حذف" aria-label="حذف السطر التالف">&#10005;</button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Left Column: Summary & Actions -->
                <div class="lg:col-span-1">
                    <div class="summary-panel space-y-6">

                        <!-- Financial Summary -->
                        <div class="case-card">
                            <div class="p-4 border-b bg-gray-50 flex justify-between items-center">
                                <h3 class="text-xl font-bold text-gray-800 flex items-center gap-2">
                                    <i class="fas fa-receipt text-indigo-500"></i>الملخص المالي
                                </h3>
                                <button type="button" id="toggleOverrideBtn" onclick="toggleManualOverride()" class="btn text-xs px-3 py-1.5" style="background:#f3f4f6; color:#374151; border:1px solid #d1d5db;">
                                    <i class="fas fa-lock" id="overrideIcon"></i>
                                    <span id="overrideBtnText">تفعيل التعديل اليدوي</span>
                                </button>
                            </div>
                            <input type="hidden" name="manual_override"              id="manual_override_flag"             value="0">
                            <input type="hidden" name="manual_subtotal"              id="manual_subtotal_hidden"            value="<?php echo number_format($val_subtotal, 2, '.', ''); ?>">
                            <input type="hidden" name="manual_primary_discount"      id="manual_primary_discount_hidden"    value="<?php echo number_format($val_primary_discount, 2, '.', ''); ?>">
                            <input type="hidden" name="manual_total_after_discount"  id="manual_total_after_discount_hidden" value="<?php echo number_format($val_total_after_discount, 2, '.', ''); ?>">
                            <input type="hidden" name="manual_final_total"           id="manual_final_total_hidden"         value="<?php echo number_format($val_final, 2, '.', ''); ?>">
                            <div id="manualTotalsWarning" class="hidden mx-5 mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm font-semibold text-amber-900" role="alert"></div>
                            <div class="p-5 space-y-1">
                                <?php if (!empty($original_items) || ($order['flat_item_count'] ?? null) !== null):
                                    $editTotalPieces = !empty($original_items)
                                        ? array_sum(array_map(static fn($i) => max(1, (int)($i['quantity'] ?? 1)), $original_items))
                                        : (int)$order['flat_item_count'];
                                    $editBaselinePieces = empty($original_items) ? (int)$order['flat_item_count'] : 0;
                                ?>
                                <div class="money-input-group">
                                    <label><span>إجمالي القطع:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">قطعة</span>
                                        <input type="number" name="edit_total_pieces" id="edit_total_pieces_input" min="0" max="10000" step="1" data-baseline-pieces="<?php echo (int)$editBaselinePieces; ?>" class="form-input text-indigo-700 border-indigo-200 focus:border-indigo-500" value="<?php echo (int)$editTotalPieces; ?>">
                                    </div>
                                    <p id="editPiecesInlineError" class="hidden text-xs font-semibold text-red-600 mt-1" role="alert"></p>
                                </div>
                                <?php endif; ?>

                                <div class="money-input-group">
                                    <label><span>المجموع الفرعي:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" id="subtotal_input" readonly class="form-input bg-gray-50 text-gray-700 summary-field" value="<?php echo number_format($val_subtotal, 2, '.', ''); ?>">
                                    </div>
                                </div>
                                <?php if ($isSheinImportedOrder): ?><div class="money-input-group"><label><span>تعديل SHEIN:</span></label><div class="input-wrapper"><span class="currency">ريال</span><input type="number" id="shein_adjustment_preview" readonly class="form-input bg-purple-50 text-purple-700 summary-field" value="<?php echo number_format($editSheinAdjustment, 2, '.', ''); ?>"></div></div><?php endif; ?>

                                <div class="money-input-group">
                                    <label><span class="text-red-600">خصم التوالف:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" id="damaged_total_input" readonly class="form-input bg-red-50 text-red-700 border-red-200 summary-field" value="<?php echo number_format($val_damaged, 2, '.', ''); ?>">
                                    </div>
                                </div>

                                <div class="money-input-group">
                                    <label>
                                        <span class="text-amber-600">الخصم (تلقائي/كوبون):</span>
                                        <?php echo $discount_display_html; ?>
                                    </label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" name="primary_discount_amount" id="primary_discount_input"
                                               data-is-coupon="<?php echo $is_coupon_discount ? 'true' : 'false'; ?>"
                                               data-discount-type="<?php echo htmlspecialchars($order['coupon_discount_type'] ?? 'automatic'); ?>"
                                               data-discount-value="<?php echo htmlspecialchars($is_coupon_discount ? $order['coupon_discount_value'] : $order['automatic_discount_percentage']); ?>"
                                               data-max-discount="<?php echo floatval($order['coupon_max_discount_amount'] ?? 0); ?>"
                                               step="0.01" class="form-input bg-amber-50 text-amber-700 border-amber-200 summary-field"
                                               value="<?php echo number_format($val_primary_discount, 2, '.', ''); ?>" readonly>
                                    </div>
                                    <?php if (!empty($order['coupon_code'])): ?>
                                        <div class="text-xs text-gray-400 mt-1 dir-ltr text-right">كود الكوبون: <span class="font-mono bg-gray-100 px-1 rounded"><?php echo htmlspecialchars($order['coupon_code']); ?></span></div>
                                    <?php endif; ?>
                                </div>

                                <div class="money-input-group">
                                    <label><span class="text-orange-600">خصم إضافي:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" name="additional_discount" id="additional_discount_input" step="0.01" class="form-input text-orange-700 border-orange-200 focus:border-orange-500" value="<?php echo number_format($val_additional, 2, '.', ''); ?>">
                                    </div>
                                </div>

                                <hr class="border-gray-200 my-4">

                                <div class="money-input-group">
                                    <label><span>الإجمالي بعد الخصم:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" id="total_after_discount" readonly class="form-input bg-gray-50 summary-field" value="<?php echo number_format($val_total_after_discount, 2, '.', ''); ?>">
                                    </div>
                                </div>

                                <div class="money-input-group">
                                    <label><span>تكلفة الشحن:</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" name="shipping_cost" id="shipping_cost_input" step="0.01" class="form-input" value="<?php echo number_format($val_shipping, 2, '.', ''); ?>">
                                    </div>
                                </div>

                                <div class="money-input-group">
                                    <label><span>ضريبة القيمة المضافة (<?php echo number_format($configured_tax_rate, 2); ?>%):</span></label>
                                    <div class="input-wrapper">
                                        <span class="currency">ريال</span>
                                        <input type="number" id="tax_amount_display" readonly class="form-input bg-gray-50 summary-field" value="<?php echo number_format((float)($order['tax_amount'] ?? 0), 2, '.', ''); ?>">
                                    </div>
                                </div>

                                <div class="pt-3 border-t-2 border-dashed mt-2 bg-indigo-50 -mx-5 px-5 pb-3 mb-[-1.25rem] rounded-b-lg">
                                    <div class="flex justify-between items-center mb-1">
                                        <span class="text-xl font-bold text-indigo-700">الإجمالي النهائي:</span>
                                    </div>
                                    <div class="input-wrapper">
                                        <input type="number" id="final_total_display" readonly class="form-input bg-white text-2xl text-indigo-700 border-indigo-200 text-center font-black summary-field" value="<?php echo number_format($val_final, 2, '.', ''); ?>">
                                    </div>
                                    <div class="text-center text-gray-400 text-xs mt-1">ريال يمني</div>
                                    <div class="money-input-group mt-3"><label><span>المتبقي بعد التعديل:</span></label><div class="input-wrapper"><span class="currency">ريال</span><input type="number" id="remaining_preview" readonly class="form-input bg-white text-center font-bold" value="<?php echo number_format($val_final - (float)($order['paid_amount'] ?? 0), 2, '.', ''); ?>"></div></div>
                                </div>
                            </div>
                        </div>

                        <div class="case-card p-5 space-y-4">
                            <div>
                                <label for="order_link" class="block text-sm font-medium text-gray-700 mb-1"><i class="fas fa-link ml-1 text-blue-500"></i> رابط الطلب</label>
                                <input type="text" id="order_link" name="order_link" value="<?php echo htmlspecialchars($order['order_link'] ?? ''); ?>" class="form-input" placeholder="https://example.com/order أو وصف نصي">
                            </div>
                            <div>
                                <label for="additional_link" class="block text-sm font-medium text-gray-700 mb-1"><i class="fas fa-link ml-1 text-purple-500"></i> رابط إضافي</label>
                                <input type="url" id="additional_link" name="additional_link" value="<?php echo htmlspecialchars($order['additional_link'] ?? ''); ?>" class="form-input" placeholder="https://example.com/additional">
                            </div>
                            <div>
                                <label for="notes" class="block text-sm font-medium text-gray-700 mb-1">ملاحظات الطلب</label>
                                <textarea id="notes" name="notes" rows="3" class="form-input"><?php echo htmlspecialchars($order['notes'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <?php if (!empty($existing_attachments)): ?>
                        <div class="case-card p-5 space-y-3">
                            <h4 class="font-bold text-gray-800">مرفقات الطلب</h4>
                            <?php foreach ($existing_attachments as $attachment): ?>
                                <a class="block text-sm text-blue-700 hover:underline" href="../../<?= htmlspecialchars(ltrim((string)$attachment['file_path'], '/')) ?>" target="_blank" rel="noopener"><?= htmlspecialchars((string)$attachment['file_name']) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <div class="case-card p-5 space-y-4">
                            <div>
                                <label for="status" class="block text-sm font-medium text-gray-700 mb-1"><i class="fas fa-info-circle text-blue-600 ml-1"></i>حالة الطلب</label>
                                <select id="status" name="status" class="form-input">
                                    <?php foreach ($all_statuses as $status): ?>
                                        <option value="<?php echo htmlspecialchars($status['status_key']); ?>" <?php echo ($order['status'] == $status['status_key']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($status['status_name_ar']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="flex flex-col gap-3">
                            <button type="submit" class="btn btn-primary w-full justify-center text-lg py-3"><i class="fas fa-save"></i>حفظ التعديلات</button>
                            <a href="view.php?id=<?php echo $order_id; ?>" class="btn btn-secondary w-full justify-center text-lg py-3">إلغاء</a>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script src="../../assets/js/shein_cart_import.js"></script>
<script>
let itemIndex        = <?php echo count($display_items); ?>;
let editImportedQuantity = 0;
let editImportedSkuPieces = 0;
let modificationIndex = <?php echo count($original_damaged_items); ?>;
let manualOverrideActive = false;
let savedSummaryValues = null;

function toggleOrderItems(e) {
    if (e && e.target && e.target.closest('button')) return;
    const body    = document.getElementById('order-items-body');
    const chevron = document.getElementById('order-items-chevron');
    const isVisible = body.style.maxHeight !== '0px';
    if (isVisible) {
        body.style.maxHeight = '0px';
        body.style.overflow  = 'hidden';
        chevron.style.transform = '';
    } else {
        body.style.maxHeight = '9999px';
        body.style.overflow  = 'visible';
        chevron.style.transform = 'rotate(180deg)';
    }
}

function updateItemsBadge() {
    const count = document.querySelectorAll('#items-container .item-row').length;
    const badge = document.getElementById('items-count-badge');
    if (badge) badge.textContent = count + ' منتج';
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]));
}

function toggleManualOverride() {
    manualOverrideActive = !manualOverrideActive;
    const btn     = document.getElementById('toggleOverrideBtn');
    const icon    = document.getElementById('overrideIcon');
    const btnText = document.getElementById('overrideBtnText');
    const flag    = document.getElementById('manual_override_flag');

    const summaryFields = [
        document.getElementById('subtotal_input'),
        document.getElementById('damaged_total_input'),
        document.getElementById('primary_discount_input'),
        document.getElementById('total_after_discount'),
        document.getElementById('final_total_display')
    ];

    if (manualOverrideActive) {
        // Save current values so we can restore them if user cancels
        savedSummaryValues = {
            subtotal:           document.getElementById('subtotal_input').value,
            damaged:            document.getElementById('damaged_total_input').value,
            primaryDiscount:    document.getElementById('primary_discount_input').value,
            totalAfterDiscount: document.getElementById('total_after_discount').value,
            finalTotal:         document.getElementById('final_total_display').value
        };
        // Sync hidden fields with current displayed values when activating manual override
        syncHiddenManualFields();
        summaryFields.forEach(f => {
            f.removeAttribute('readonly');
            f.classList.remove('bg-gray-50', 'bg-red-50', 'bg-amber-50');
            f.classList.add('bg-white', 'ring-2', 'ring-yellow-400');
        });
        btn.style.background   = '#fef3c7';
        btn.style.color        = '#92400e';
        btn.style.borderColor  = '#f59e0b';
        icon.className         = 'fas fa-lock-open';
        btnText.textContent    = 'إلغاء التعديل اليدوي';
        flag.value             = '1';
        summaryFields.forEach(f => f.addEventListener('input', () => reconcileManualTotals(f.id)));
        syncHiddenManualFields();
    } else {
        summaryFields.forEach(f => {
            f.setAttribute('readonly', true);
            f.classList.add('bg-gray-50');
            f.classList.remove('bg-white', 'ring-2', 'ring-yellow-400');
        });
        document.getElementById('damaged_total_input').classList.add('bg-red-50');
        document.getElementById('primary_discount_input').classList.add('bg-amber-50');
        btn.style.background   = '#f3f4f6';
        btn.style.color        = '#374151';
        btn.style.borderColor  = '#d1d5db';
        icon.className         = 'fas fa-lock';
        btnText.textContent    = 'تفعيل التعديل اليدوي';
        flag.value             = '0';
        manualTotalTypedByAdmin = false;
        const warning = document.getElementById('manualTotalsWarning');
        if (warning) { warning.textContent = ''; warning.classList.add('hidden'); }
        // Restore original values instead of resetting to zero
        if (savedSummaryValues) {
            document.getElementById('subtotal_input').value             = savedSummaryValues.subtotal;
            document.getElementById('damaged_total_input').value        = savedSummaryValues.damaged;
            document.getElementById('primary_discount_input').value     = savedSummaryValues.primaryDiscount;
            document.getElementById('total_after_discount').value       = savedSummaryValues.totalAfterDiscount;
            document.getElementById('final_total_display').value        = savedSummaryValues.finalTotal;
            savedSummaryValues = null;
        } else {
            // Re-run totals based on DB values (no product calculation)
            updateAllTotals();
        }
    }
}

let manualTotalTypedByAdmin = false;
function reconcileManualTotals(changedId) {
    if (!manualOverrideActive) return;
    const num = id => parseFloat(document.getElementById(id)?.value) || 0;
    if (changedId === 'total_after_discount' || changedId === 'final_total_display') {
        manualTotalTypedByAdmin = true;
    }
    const subtotal = num('subtotal_input');
    const damaged = num('damaged_total_input');
    const primaryDiscount = num('primary_discount_input');
    const additionalDiscount = num('additional_discount_input');
    const shipping = num('shipping_cost_input');
    const expectedAfterDiscount = Math.round((subtotal - damaged - primaryDiscount - additionalDiscount) * 100) / 100;
    if (!manualTotalTypedByAdmin) {
        document.getElementById('total_after_discount').value = expectedAfterDiscount.toFixed(2);
        const taxRate = <?php echo json_encode($configured_tax_rate); ?>;
        const taxable = Math.max(0, expectedAfterDiscount + shipping);
        const taxAmount = Math.round(taxable * taxRate) / 100;
        const finalTotal = Math.round((taxable + taxAmount) * 100) / 100;
        document.getElementById('tax_amount_display').value = taxAmount.toFixed(2);
        document.getElementById('final_total_display').value = finalTotal.toFixed(2);
        const remaining = document.getElementById('remaining_preview');
        if (remaining) remaining.value = (finalTotal - PAID_AMOUNT).toFixed(2);
    }
    const typedAfterDiscount = num('total_after_discount');
    const warning = document.getElementById('manualTotalsWarning');
    if (warning) {
        if (Math.abs(typedAfterDiscount - expectedAfterDiscount) > 0.01) {
            const fmt = v => v.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            warning.textContent = `الإجمالي بعد الخصم المكتوب (${fmt(typedAfterDiscount)} ريال) لا يطابق المحسوب (${fmt(expectedAfterDiscount)} ريال = المجموع الفرعي ${fmt(subtotal)} − تالف ${fmt(damaged)} − خصم ${fmt(primaryDiscount)} − خصم إضافي ${fmt(additionalDiscount)}). عدّل أحد الحقلين قبل الحفظ.`;
            warning.classList.remove('hidden');
        } else {
            warning.textContent = '';
            warning.classList.add('hidden');
        }
    }
    syncHiddenManualFields();
}

function syncHiddenManualFields() {
    document.getElementById('manual_subtotal_hidden').value             = document.getElementById('subtotal_input').value             || '0';
    document.getElementById('manual_primary_discount_hidden').value     = document.getElementById('primary_discount_input').value     || '0';
    document.getElementById('manual_total_after_discount_hidden').value = document.getElementById('total_after_discount').value       || '0';
    document.getElementById('manual_final_total_hidden').value          = document.getElementById('final_total_display').value        || '0';
}

document.addEventListener('DOMContentLoaded', () => {
    updateItemsBadge();

    const itemsContainer = document.getElementById('items-container');
    itemsContainer?.addEventListener('change', event => {
        if (!event.target.matches('input[type="file"][name^="items"]')) return;
        const file = event.target.files?.[0];
        if (!file) return;
        let preview = event.target.closest('td')?.querySelector('[data-manual-image-preview]');
        if (!preview) {
            preview = document.createElement('img');
            preview.dataset.manualImagePreview = '1';
            preview.className = 'mt-2 h-20 w-20 rounded-lg border bg-white object-contain';
            event.target.insertAdjacentElement('beforebegin', preview);
        }
        preview.src = URL.createObjectURL(file);
        preview.alt = file.name;
    });
    const updateLineTotal = (row) => {
        if (!row) return;
        const quantityInput = row.querySelector('.item-quantity');
        const priceInput = row.querySelector('.item-unit-price');
        const totalInput = row.querySelector('.item-total');
        if (!quantityInput || !priceInput || !totalInput || priceInput.value.trim() === '') return;
        const price = Number(priceInput.value);
        const quantity = Math.max(1, Math.min(10000, parseInt(quantityInput.value, 10) || 1));
        quantityInput.value = String(quantity);
        if (!Number.isFinite(price) || price < 0) return;
        let unitYer = price;
        if (priceInput.dataset.priceCurrency === 'SAR') unitYer = Math.round(price * <?php echo json_encode((float)($order['shein_exchange_rate_sar_yer'] ?? 1)); ?> * 100) / 100;
        const lineTotal = Math.round(unitYer * quantity * 100) / 100;
        totalInput.value = lineTotal.toFixed(2);
        const display = row.querySelector('[data-line-yer]');
        if (display) display.textContent = `${lineTotal.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})} YER`;
        if (priceInput.dataset.priceCurrency === 'SAR') {
            const discount = row.querySelector('.shein-cart-discount');
            const original = Number(row.dataset.originalSar || 0);
            if (discount && original > price) discount.textContent = `−${Math.round((original - price) / original * 100)}%`;
            else if (discount) discount.remove();
        }
        updateAllTotals();
    };
    const updateSheinLineTotal = (card, oldQuantity = null) => {
        if (!card) return;
        const row = card.closest('.item-row');
        const price = card.querySelector('.item-unit-price');
        const flag = card.querySelector('.price-edited-flag');
        if (price && price.value.trim() !== '' && flag?.value === '1') {
            updateLineTotal(row);
            return;
        }
        const quantityInput = card.querySelector('.item-quantity');
        const totalInput = card.querySelector('.shein-line-total-input');
        if (!quantityInput || !totalInput) return;
        const quantity = Math.max(1, Math.min(10000, parseInt(quantityInput.value, 10) || 1));
        const previous = oldQuantity || Math.max(1, parseInt(quantityInput.dataset.previousQuantity, 10) || quantity);
        const unitYer = (parseFloat(totalInput.value) || 0) / Math.max(1, previous);
        const lineYer = Math.round(unitYer * quantity * 100) / 100;
        totalInput.value = lineYer.toFixed(2);
        quantityInput.dataset.previousQuantity = String(quantity);
        const display = card.querySelector('[data-line-yer]');
        if (display) display.textContent = `${lineYer.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})} YER`;
        updateAllTotals();
    };
    itemsContainer?.addEventListener('click', event => {
        const button = event.target.closest('.shein-edit-quantity-step');
        if (!button) return;
        const card = button.closest('.shein-cart-card');
        const input = card?.querySelector('.item-quantity');
        if (!input) return;
        const oldQuantity = Math.max(1, parseInt(input.value, 10) || 1);
        input.value = String(Math.max(1, Math.min(10000, oldQuantity + Number(button.dataset.delta || 0))));
        updateSheinLineTotal(card, oldQuantity);
    });
    itemsContainer?.addEventListener('change', event => {
        if (!event.target.matches('.item-quantity')) return;
        const row = event.target.closest('.item-row');
        if (row.querySelector('.shein-cart-card')) updateSheinLineTotal(row.querySelector('.shein-cart-card'));
        else if (row.querySelector('.item-unit-price')?.value.trim() !== '') updateLineTotal(row);
        else {
            // No unit price recorded: scale the line total by the quantity change
            // so raising quantity recalculates the total instead of keeping it flat.
            const qtyInput = event.target;
            const totalInput = row.querySelector('.item-total');
            const quantity = Math.max(1, Math.min(10000, parseInt(qtyInput.value, 10) || 1));
            const previous = Math.max(1, parseInt(qtyInput.dataset.previousQuantity, 10) || quantity);
            if (totalInput && previous !== quantity) {
                const unitYer = (parseFloat(totalInput.value) || 0) / previous;
                totalInput.value = (Math.round(unitYer * quantity * 100) / 100).toFixed(2);
            }
            qtyInput.value = String(quantity);
            qtyInput.dataset.previousQuantity = String(quantity);
            updateAllTotals();
        }
    });
    itemsContainer?.addEventListener('input', event => {
        if (event.target.matches('.item-unit-price')) {
            const row = event.target.closest('.item-row');
            event.target.setCustomValidity('');
            row?.querySelector('.price-edited-flag')?.setAttribute('value', '1');
            if (row?.querySelector('.price-edited-flag')) row.querySelector('.price-edited-flag').value = '1';
            updateLineTotal(row);
        } else if (event.target.matches('.item-total')) updateAllTotals();
    });
    itemsContainer?.addEventListener('change', event => {
        if (event.target.matches('.item-unit-price')) updateLineTotal(event.target.closest('.item-row'));
        else if (event.target.matches('.item-total')) updateAllTotals();
    });

    // Delegated listener for ALL damaged price changes (existing + dynamically added)
    document.getElementById('modification-table-body').addEventListener('input', (e) => {
        if (!manualOverrideActive && e.target.classList.contains('damaged-price')) {
            updateAllTotals();
        }
    });
    document.getElementById('modification-table-body').addEventListener('change', (e) => {
        if (!manualOverrideActive && e.target.classList.contains('damaged-price')) {
            updateAllTotals();
        }
    });

    document.getElementById('shipping_cost_input').addEventListener('input',      () => { if (!manualOverrideActive) updateAllTotals(); else reconcileManualTotals('shipping_cost_input'); });
    document.getElementById('shipping_cost_input').addEventListener('change',     () => { if (!manualOverrideActive) updateAllTotals(); else reconcileManualTotals('shipping_cost_input'); });
    const editPiecesInput = document.getElementById('edit_total_pieces_input');
    if (editPiecesInput) {
        editPiecesInput.addEventListener('invalid', () => {
            editPiecesInput.setCustomValidity('');
            if (editPiecesInput.validity.rangeOverflow) {
                editPiecesInput.setCustomValidity(`عدد القطع يجب أن يكون أقل من أو يساوي ${editPiecesInput.max}.`);
            } else if (editPiecesInput.validity.valueMissing || editPiecesInput.validity.badInput) {
                editPiecesInput.setCustomValidity('يرجى إدخال عدد قطع صالح.');
            }
        });
        editPiecesInput.addEventListener('input', () => {
            editPiecesInput.setCustomValidity('');
            editPiecesInput.dataset.userEdited = '1';
            syncManualEditRows();
            validateEditPieces();
        });
        document.getElementById('flat_item_count_input')?.addEventListener('input', event => {
            editPiecesInput.value = event.target.value;
            editPiecesInput.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }
    document.addEventListener('yaman:shein-cart-change', event => {
        const piecesEl = document.getElementById('edit_total_pieces_input');
        if (piecesEl) delete piecesEl.dataset.userEdited;
        editImportedQuantity = event.detail ? (Number(event.detail.item_count) || 0) : 0;
        editImportedSkuPieces = event.detail
            ? (event.detail.items || []).filter(item => !item._removed && String(item.goods_sn || '').trim() !== '')
                .reduce((sum, item) => sum + Math.max(1, parseInt(item.quantity, 10) || 1), 0)
            : 0;
        updateAllTotals();
    });
    document.getElementById('additional_discount_input').addEventListener('input', () => { if (!manualOverrideActive) updateAllTotals(); else reconcileManualTotals('additional_discount_input'); });
    document.getElementById('additional_discount_input').addEventListener('change',() => { if (!manualOverrideActive) updateAllTotals(); else reconcileManualTotals('additional_discount_input'); });

    function clearEditInlineErrors(scopeEl) {
        (scopeEl || document).querySelectorAll('[data-edit-field-error]').forEach(el => el.remove());
        (scopeEl || document).querySelectorAll('.border-red-500').forEach(el => el.classList.remove('border-red-500'));
    }

    function showEditInlineError(el, msg) {
        if (!el || !msg) return;
        el.classList.add('border-red-500');
        const anchor = (el.parentElement && el.parentElement.classList.contains('flex')) ? el.parentElement : el;
        const next = anchor.nextElementSibling;
        if (next && next.matches('[data-edit-field-error]')) {
            next.textContent = msg;
        } else {
            const p = document.createElement('p');
            p.setAttribute('data-edit-field-error', '1');
            p.className = 'text-xs font-semibold text-red-600 mt-1';
            p.textContent = msg;
            anchor.insertAdjacentElement('afterend', p);
        }
    }

    const editForm = document.getElementById('editOrderForm');
    const editBanner = document.getElementById('editValidationBanner');
    editForm.addEventListener('input', e => {
        const el = e.target;
        if (el && typeof el.setCustomValidity === 'function') el.setCustomValidity('');
        el?.classList?.remove('border-red-500');
        const anchor = (el?.parentElement && el.parentElement.classList.contains('flex')) ? el.parentElement : el;
        if (anchor?.nextElementSibling?.matches?.('[data-edit-field-error]')) {
            anchor.nextElementSibling.remove();
        }
        if (editBanner && !editForm.querySelector(':invalid')) {
            editBanner.classList.add('hidden');
        }
    });

    // Sync hidden manual fields on submit so values are never zero
    editForm.addEventListener('submit', function(event) {
        clearEditInlineErrors(editForm);
        if (editBanner) editBanner.classList.add('hidden');

        validateEditPieces();
        const piecesInput = document.getElementById('edit_total_pieces_input');
        if (piecesInput) {
            syncManualEditRows();
            const baseline = parseInt(piecesInput.dataset.baselinePieces || '0', 10) || 0;
            const effectivePieces = baseline + editLiveLineCounts().totalPieces;
            const piecesNow = parseInt(piecesInput.value, 10);
            if (!Number.isInteger(piecesNow) || piecesNow < effectivePieces) {
                const loweringFlatCount = baseline > 0 && Number.isInteger(piecesNow) && piecesNow >= 1;
                const question = loweringFlatCount
                    ? `عدد القطع (${piecesNow}) أقل من العدد الحالي (${effectivePieces}). هل تريد الحفظ بالعدد الأقل؟`
                    : `عدد القطع (${Number.isInteger(piecesNow) ? piecesNow : 0}) أقل من قطع سطور الطلب (${effectivePieces}). هل تريد الحفظ بعدد قطع السطور؟`;
                if (!window.confirm(question)) {
                    event.preventDefault();
                    if (editBanner) {
                        editBanner.textContent = document.getElementById('editPiecesInlineError')?.textContent || 'تعذر الحفظ: تحقق من عدد القطع';
                        editBanner.classList.remove('hidden');
                        editBanner.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    setTimeout(() => piecesInput.focus({ preventScroll: true }), 350);
                    return;
                }
                if (!loweringFlatCount) piecesInput.value = String(effectivePieces);
                delete piecesInput.dataset.userEdited;
                const flatInput = document.getElementById('flat_item_count_input');
                if (flatInput) flatInput.value = piecesInput.value;
            }
        }

        if (!editForm.checkValidity()) {
            event.preventDefault();
            if (editBanner) {
                editBanner.textContent = 'تعذر الحفظ: تحقق من الحقول المظللة';
                editBanner.classList.remove('hidden');
            }
            const invalids = Array.from(editForm.querySelectorAll(':invalid'));
            invalids.forEach(el => {
                showEditInlineError(el, el.validationMessage || 'يرجى التحقق من هذا الحقل.');
            });
            if (invalids[0]) {
                invalids[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                setTimeout(() => invalids[0].focus({ preventScroll: true }), 0);
            }
            return;
        }

        manualEditRows().forEach(row => {
            const priceInput = row.querySelector('.item-unit-price');
            const totalInput = row.querySelector('.item-total');
            if (priceInput && priceInput.value.trim() === '' && totalInput) totalInput.value = '0.00';
        });
        const invalidPrice = [...document.querySelectorAll('.price-edited-flag')].find(flag => {
            if (flag.value !== '1') return false;
            if (flag.closest('.item-row')?.dataset.manualLine === '1') return false;
            const input = flag.closest('.item-row')?.querySelector('.item-unit-price');
            return !input || input.value.trim() === '' || !Number.isFinite(Number(input.value)) || Number(input.value) < 0;
        });
        if (invalidPrice) {
            const priceInput = invalidPrice.closest('.item-row')?.querySelector('.item-unit-price');
            if (priceInput) {
                priceInput.setCustomValidity('أدخل سعراً رقمياً غير سالب.');
                showEditInlineError(priceInput, 'أدخل سعراً رقمياً غير سالب.');
                if (editBanner) {
                    editBanner.textContent = 'تعذر الحفظ: تحقق من الحقول المظللة';
                    editBanner.classList.remove('hidden');
                }
                priceInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            event.preventDefault();
            return;
        }
        if (manualOverrideActive) syncHiddenManualFields();
        const itemRowCount = document.querySelectorAll('#items-container .item-row').length;
        const isFlatOrder = !!document.querySelector('input[name="flat_item_count"]');
        if (itemRowCount === 0 && !isFlatOrder) {
            if (!window.confirm('هل تريد حفظ الطلب بدون أي سطور منتجات؟')) {
                event.preventDefault();
                return;
            }
        }
    });

    const modTableBody = document.getElementById('modification-table-body');
    modTableBody?.addEventListener('invalid', event => {
        if (!event.target.classList?.contains('damaged-price')) return;
        event.target.setCustomValidity('');
        if (event.target.validity.valueMissing || event.target.validity.badInput) {
            event.target.setCustomValidity('يرجى إدخال قيمة المنتج التالف.');
        }
    }, true);
    modTableBody?.addEventListener('input', event => {
        if (event.target.classList?.contains('damaged-price')) {
            event.target.setCustomValidity('');
        }
    });
});

// DB values loaded from PHP — never recalculate from products
const DB_SUBTOTAL           = <?php echo number_format($val_subtotal, 2, '.', ''); ?>;
const PAID_AMOUNT           = <?php echo number_format((float)($order['paid_amount'] ?? 0), 2, '.', ''); ?>;
const ORIGINAL_ITEM_TOTALS  = <?php echo json_encode(array_map(static fn($item) => ['id' => (int)$item['id'], 'total' => (float)($item['total_price'] ?? 0)], $original_items), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
const EDIT_IS_SHEIN         = <?php echo $isSheinImportedOrder ? 'true' : 'false'; ?>;
const EDIT_SHEIN_APP_TOTAL_YER = <?php echo ($order['shein_app_checkout_total_yer'] ?? null) !== null ? json_encode((float)$order['shein_app_checkout_total_yer']) : 'null'; ?>;
const DB_PRIMARY_DISCOUNT   = <?php echo number_format($val_primary_discount, 2, '.', ''); ?>;
const DISCOUNT_IS_COUPON    = <?php echo $is_coupon_discount ? 'true' : 'false'; ?>;
const DISCOUNT_TYPE         = '<?php echo htmlspecialchars($is_coupon_discount ? (!empty($order['coupon_discount_type']) ? $order['coupon_discount_type'] : 'fixed') : 'automatic'); ?>';
const DISCOUNT_VALUE        = <?php echo floatval($is_coupon_discount ? (!empty($order['coupon_discount_type']) ? $order['coupon_discount_value'] : ($order['coupon_discount_amount'] ?? 0)) : $order['automatic_discount_percentage']); ?>;
const DISCOUNT_MAX          = <?php echo floatval($order['coupon_max_discount_amount'] ?? 0); ?>;

// Pieces validation lives on the field, not at submit time. The count must
// match the live lines (existing table + fetched cart); removing a line
// auto-adjusts it in updateAllTotals instead of trapping on a stale minimum.
function editLiveLineCounts() {
    let skuPieces = editImportedSkuPieces;
    let totalPieces = editImportedQuantity;
    document.querySelectorAll('#items-container .item-row').forEach(row => {
        const qty = Math.max(1, parseInt(row.querySelector('.item-quantity')?.value, 10) || 1);
        const hasSku = Array.from(row.querySelectorAll('input[name$="[sku]"], input[name$="[shein_sku]"]'))
            .some(input => input.value.trim() !== '');
        totalPieces += qty;
        if (hasSku) skuPieces += qty;
    });
    return { skuPieces, totalPieces };
}

// Manual lines are created only by raising عدد القطع past the live line
// pieces (7 -> 10 creates 3 qty=1 rows, editable SKU/name/price). They post
// with manual_line=1 and save as sortable order_items; their price never
// moves the stored/typed total on the save that creates them (F4).
function manualEditRows() {
    return Array.from(document.querySelectorAll('#items-container .item-row[data-manual-line="1"]'));
}
function manualEditRowHasData(row) {
    const name = row.querySelector('input[name$="[name]"]')?.value.trim() || '';
    const sku = row.querySelector('input[name$="[sku]"]')?.value.trim() || '';
    const price = row.querySelector('.item-unit-price')?.value.trim() || '';
    return name !== '' || sku !== '' || (price !== '' && Number(price) > 0);
}
function appendManualEditRow() {
    const tbody = document.getElementById('items-container');
    if (!tbody) return;
    const index = itemIndex++;
    const row = document.createElement('tr');
    row.className = 'item-row border-b last:border-0';
    row.dataset.manualLine = '1';
    row.dataset.originalTotal = '0.00';
    row.dataset.originalSar = '0.00';
    row.innerHTML = `
        <td class="p-2">
            <input type="hidden" name="items[${index}][id]" value="0">
            <input type="hidden" name="items[${index}][status]" value="available">
            <input type="hidden" name="items[${index}][notes_hidden]" value="">
            <input type="hidden" name="items[${index}][link_hidden]" value="">
            <input type="hidden" name="items[${index}][price_edited]" value="0" class="price-edited-flag">
            <input type="hidden" name="items[${index}][manual_line]" value="1">
            <input type="text" name="items[${index}][name]" value="" class="form-input text-sm" placeholder="اسم المنتج اليدوي (اختياري)">
        </td>
        <td class="p-2"><input type="number" name="items[${index}][quantity]" value="1" data-previous-quantity="1" min="1" max="10000" readonly title="سطر يدوي: قطعة واحدة" class="form-input text-center item-quantity text-sm bg-gray-50"></td>
        <td class="p-2"><label class="text-xs text-gray-500">سعر الوحدة (YER)<input type="number" name="items[${index}][unit_price]" value="" min="0" step="0.01" class="form-input text-center dir-ltr item-unit-price item-unit-price-yer text-sm" data-price-currency="YER" placeholder="0.00"></label></td>
        <td class="p-2"><input type="number" name="items[${index}][total]" value="0.00" step="0.01" class="form-input text-center dir-ltr item-total text-sm"></td>
        <td class="p-2"><input type="text" name="items[${index}][sku]" value="" class="form-input text-sm dir-ltr" placeholder="SKU" autocomplete="off" spellcheck="false"></td>
        <td class="p-2 text-center"><button type="button" class="btn-delete-row" onclick="removeItem(this)" title="حذف">&#10005;</button></td>`;
    tbody.appendChild(row);
    const body = document.getElementById('order-items-body');
    if (body) { body.style.maxHeight = '9999px'; body.style.overflow = 'visible'; }
    updateItemsBadge();
}
// Sync manual rows to pieces - (baseline + non-manual live pieces).
// Lowering pieces removes manual rows from the end, asking first when a
// removed row carries typed data; cancelling restores the pieces value.
function syncManualEditRows() {
    const piecesInput = document.getElementById('edit_total_pieces_input');
    if (!piecesInput) return true;
    const pieces = parseInt(piecesInput.value, 10);
    if (!Number.isInteger(pieces)) return true;
    const baseline = parseInt(piecesInput.dataset.baselinePieces || '0', 10) || 0;
    const manualQty = manualEditRows().length;
    const nonManualPieces = baseline + Math.max(0, editLiveLineCounts().totalPieces - manualQty);
    const desired = Math.max(0, pieces - nonManualPieces);
    const rows = manualEditRows();
    if (rows.length > desired) {
        const removing = rows.slice(desired);
        if (removing.some(manualEditRowHasData)
            && !window.confirm('تقليل عدد القطع سيحذف ' + removing.length + ' سطرًا يدويًا فيه بيانات مكتوبة. هل تريد الحذف؟')) {
            piecesInput.value = String(nonManualPieces + rows.length);
            return false;
        }
        removing.forEach(row => row.remove());
        updateItemsBadge();
    }
    while (manualEditRows().length < desired) appendManualEditRow();
    const flatInput = document.getElementById('flat_item_count_input');
    if (flatInput) flatInput.value = piecesInput.value;
    return true;
}

function validateEditPieces() {
    const piecesInput = document.getElementById('edit_total_pieces_input');
    const errorEl = document.getElementById('editPiecesInlineError');
    if (!piecesInput || !errorEl) return true;
    const { skuPieces, totalPieces } = editLiveLineCounts();
    const baseline = parseInt(piecesInput.dataset.baselinePieces || '0', 10) || 0;
    const effectivePieces = baseline + totalPieces;
    const pieces = parseInt(piecesInput.value, 10);
    let message = '';
    if (effectivePieces === 0) {
        message = 'لا توجد سطور منتجات في الطلب؛ اجلب سلة SHEIN أو أعد تحميل الصفحة.';
    } else if (!Number.isInteger(pieces) || pieces < skuPieces) {
        // Warn only: submit asks and normalises, never traps the save.
        message = `عدد القطع (${Number.isInteger(pieces) ? pieces : 0}) أقل من قطع سطور SHEIN (${skuPieces}). عند الحفظ سيتم اعتماد عدد قطع السطور.`;
    } else if (pieces < effectivePieces) {
        message = baseline > 0
            ? `عدد القطع (${pieces}) أقل من العدد الحالي (${effectivePieces}). عند الحفظ سيتم تأكيد التقليل.`
            : `عدد القطع (${pieces}) أقل من قطع سطور الطلب (${effectivePieces}). عند الحفظ سيتم اعتماد عدد قطع السطور.`;
    }
    // pieces > live lines is fine: the excess is manual lines.
    errorEl.textContent = message;
    errorEl.classList.toggle('hidden', message === '');
    piecesInput.classList.toggle('border-red-500', message !== '');
    return true;
}

function updateAllTotals() {
    const originalById = new Map(ORIGINAL_ITEM_TOTALS.map(item => [Number(item.id), Number(item.total)]));
    const postedById = new Map();
    let subtotalDelta = 0;
    document.querySelectorAll('#items-container .item-row').forEach(row => {
        const total = Number(row.querySelector('.item-total')?.value || 0);
        const id = Number(row.querySelector('input[name$="[id]"]')?.value || 0);
        if (id > 0) postedById.set(id, total);
        // Pieces-raised manual lines live inside the typed total (F4).
        else if (row.dataset.manualLine !== '1') subtotalDelta += total;
    });
    const transferred = new Set();
    document.querySelectorAll('#modification-table-body .modification-row').forEach(row => {
        const sourceId = Number(row.querySelector('input[name$="[source_item_id]"]')?.value || 0);
        if (sourceId > 0 && originalById.has(sourceId)) {
            transferred.add(sourceId);
            subtotalDelta += Number(row.querySelector('input[name$="[source_line_total]"]')?.value || 0) - originalById.get(sourceId);
        }
    });
    originalById.forEach((originalTotal, id) => {
        if (postedById.has(id)) subtotalDelta += postedById.get(id) - originalTotal;
        else if (!transferred.has(id)) subtotalDelta -= originalTotal;
    });
    // Manual order-level total not represented in the lines: once lines are
    // priced, line totals are the subtotal (no stale total added on top).
    const originalLineSum = [...originalById.values()].reduce((sum, total) => sum + total, 0);
    const postedLineSum = originalLineSum + subtotalDelta;
    const baseSubtotal = (!EDIT_IS_SHEIN && originalById.size > 0 && Math.abs(DB_SUBTOTAL - originalLineSum) > 0.01 && postedLineSum > 0.009)
        ? postedLineSum
        : DB_SUBTOTAL + subtotalDelta;
    const subtotal = Math.round(baseSubtotal * 100) / 100;
    document.getElementById('subtotal_input').value = subtotal.toFixed(2);
    // Pieces auto-adjust to the live lines (existing + fetched cart) on
    // every totals update — quantity edits and line removals included,
    // down to zero when the last line is removed. No native minimum: a
    // stale min trapped the form after a removal; inline validation rules.
    const piecesInput = document.getElementById('edit_total_pieces_input');
    if (piecesInput) {
        piecesInput.min = '0';
        // Auto-adjust to live lines unless the admin typed a lower count
        // that submit still has to ask about (warn/ask, never trap).
        if (piecesInput.dataset.userEdited !== '1') {
            const baseline = parseInt(piecesInput.dataset.baselinePieces || '0', 10) || 0;
            piecesInput.value = String(baseline + editLiveLineCounts().totalPieces);
            const flatInput = document.getElementById('flat_item_count_input');
            if (flatInput) flatInput.value = piecesInput.value;
        }
    }
    updateItemsBadge();
    document.dispatchEvent(new CustomEvent('yaman:existing-lines-change'));
    validateEditPieces();
    const lineSum = Array.from(document.querySelectorAll('#items-container .item-row .item-total'))
        .reduce((sum, input) => sum + (parseFloat(input.value) || 0), 0);
    const sheinAdjustment = document.getElementById('shein_adjustment_preview');
    if (sheinAdjustment) {
        sheinAdjustment.value = (subtotal - lineSum).toFixed(2);
    }
    const diffWarning = document.getElementById('sheinPriceDifferenceWarning');
    if (diffWarning && EDIT_IS_SHEIN) {
        const hasAppDiff = EDIT_SHEIN_APP_TOTAL_YER !== null
            ? Math.abs(lineSum - EDIT_SHEIN_APP_TOTAL_YER) >= 0.01
            : Math.abs(subtotal - lineSum) >= 0.01;
        diffWarning.classList.toggle('hidden', !hasAppDiff);
    }

    // Damaged total = sum of damaged inputs
    let damagedTotal = 0;
    document.querySelectorAll('.modification-row .damaged-price').forEach(input => {
        const val = parseFloat(input.value);
        damagedTotal += isNaN(val) ? 0 : val;
    });
    document.getElementById('damaged_total_input').value = damagedTotal.toFixed(2);

    // Net base for discount = subtotal - damaged (allow negative)
    const netBase = subtotal - damagedTotal;

    // Primary discount calculated on netBase
    let calculatedDiscount = 0;
    if (DISCOUNT_IS_COUPON) {
        if (DISCOUNT_TYPE === 'percentage') {
            calculatedDiscount = netBase * (DISCOUNT_VALUE / 100);
            if (DISCOUNT_MAX > 0 && calculatedDiscount > DISCOUNT_MAX) calculatedDiscount = DISCOUNT_MAX;
        } else if (DISCOUNT_TYPE === 'fixed') {
            calculatedDiscount = Math.min(DISCOUNT_VALUE, netBase);
        }
    } else {
        if (DISCOUNT_VALUE > 0) calculatedDiscount = netBase * (DISCOUNT_VALUE / 100);
    }
    document.getElementById('primary_discount_input').value = calculatedDiscount.toFixed(2);

    // total_after_discount = netBase - primaryDiscount - additionalDiscount
    const additionalDiscount = parseFloat(document.getElementById('additional_discount_input').value) || 0;
    const shippingCost       = parseFloat(document.getElementById('shipping_cost_input').value) || 0;
    const totalAfterDeductions = netBase - calculatedDiscount - additionalDiscount;
    const taxRate = <?php echo json_encode($configured_tax_rate); ?>;
    const taxableAmount = Math.max(0, totalAfterDeductions + shippingCost);
    const taxAmount = Math.round(taxableAmount * taxRate) / 100;
    const finalTotal = taxableAmount + taxAmount;

    document.getElementById('total_after_discount').value = totalAfterDeductions.toFixed(2);
    document.getElementById('tax_amount_display').value = taxAmount.toFixed(2);
    document.getElementById('final_total_display').value  = finalTotal.toFixed(2);
    const remaining = document.getElementById('remaining_preview');
    if (remaining) remaining.value = (finalTotal - PAID_AMOUNT).toFixed(2);
}

function removeItem(button) {
    const row = button.closest('.item-row');
    if (!row) return;
    const piecesEl = document.getElementById('edit_total_pieces_input');
    if (piecesEl) delete piecesEl.dataset.userEdited;
    if (row.dataset.manualLine === '1') {
        // A pieces-raised manual line was never in the total: deleting it
        // must not create a damaged deduction either.
        row.remove();
        updateItemsBadge();
        updateAllTotals();
        return;
    }
    const name = row.querySelector('input[name$="[name]"], textarea[name$="[name]"]')?.value.trim() || '';
    const total = Number(row.querySelector('.item-total')?.value || 0);
    const sku = row.querySelector('input[name$="[sku]"]')?.value.trim() || '';
    const sourceId = Number(row.querySelector('input[name$="[id]"]')?.value || 0);
    const original = Number(row.dataset.originalTotal || 0);
    // Priced lines move to damaged; empty/manual lines just go. Pieces
    // auto-adjust in updateAllTotals after the row is removed.
    if (total > 0) {
        addModificationRow({name, amount: total, sourceId, sourceTotal: total, sourceOriginal: original});
    }
    row.remove();
    updateItemsBadge();
    updateAllTotals();
}

function addModificationRow(source = null) {
    const tbody = document.getElementById('modification-table-body');
    document.getElementById('no-damaged-row')?.remove();
    const newRow = document.createElement('tr');
    newRow.className = 'modification-row border-b last:border-0';
    newRow.innerHTML = `
        <td class="p-2" data-label="المنتج">
            <input type="hidden" name="damaged_items[${modificationIndex}][id]" value="0">
            <input type="hidden" name="damaged_items[${modificationIndex}][source_item_id]" value="${source?.sourceId || 0}">
            <input type="hidden" name="damaged_items[${modificationIndex}][source_line_total]" value="${Number(source?.sourceTotal || 0).toFixed(2)}">
            <input type="hidden" name="damaged_items[${modificationIndex}][source_original_total]" value="${Number(source?.sourceOriginal || 0).toFixed(2)}">
            <input type="text" name="damaged_items[${modificationIndex}][name]" value="${escapeHtml(source?.name || '')}" class="form-input text-sm" placeholder="اسم المنتج" required>
        </td>
        <td class="p-2" data-label="السبب">
            <select name="damaged_items[${modificationIndex}][reason]" class="form-input text-sm" required>
                ${source ? '<option value="damaged">تالف</option><option value="expired">منتهي</option>' : '<option value="damaged">تالف</option><option value="expired">منتهي</option><option value="defective">مفقود</option>'}
            </select>
        </td>
        <td class="p-2" data-label="القيمة المخصومة"><input type="number" name="damaged_items[${modificationIndex}][price]" value="${Number(source?.amount || 0).toFixed(2)}" step="0.01" min="0" class="form-input text-center dir-ltr damaged-price text-sm" required></td>
        <td class="p-2" data-label="ملاحظة"><input type="text" name="damaged_items[${modificationIndex}][notes]" class="form-input text-sm" placeholder="ملاحظة اختيارية"></td>
        <td class="p-2 text-center" data-label="حذف"><button type="button" class="btn-delete-row" onclick="removeModificationRow(this)" title="حذف">&#10005;</button></td>
    `;
    tbody.appendChild(newRow);
    modificationIndex++;
    // Recalculate totals after adding a new row (price=0, so damagedTotal stays same — no zeros bug)
    if (!manualOverrideActive) updateAllTotals();
}

function removeModificationRow(button) {
    const row = button.closest('tr');
    if (!row) return;
    if (!window.confirm('هل تريد حذف هذا الخصم التالف؟')) return;
    row.remove();
    const tbody = document.getElementById('modification-table-body');
    const remaining = Array.from(tbody.querySelectorAll('.modification-row'));
    remaining.forEach((tr, idx) => {
        tr.querySelectorAll('input[name], select[name]').forEach(el => {
            el.name = el.name.replace(/damaged_items\[\d+\]/, `damaged_items[${idx}]`);
        });
    });
    modificationIndex = remaining.length;
    if (remaining.length === 0) {
        tbody.innerHTML = `<tr id="no-damaged-row"><td colspan="5" class="py-8 text-center text-gray-500 text-sm">لا توجد منتجات تالفة مضافة.</td></tr>`;
    }
    if (!manualOverrideActive) updateAllTotals();
    let toast = document.getElementById('editModToast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'editModToast';
        toast.className = 'fixed bottom-4 left-4 z-50 rounded-lg bg-emerald-700 text-white px-4 py-2 text-sm font-semibold shadow-lg';
        document.body.appendChild(toast);
    }
    toast.textContent = 'تم حذف السطر التالف';
    toast.classList.remove('hidden');
    setTimeout(() => toast.classList.add('hidden'), 2500);
}

</script>

<?php include '../../includes/footer.php'; ?>
