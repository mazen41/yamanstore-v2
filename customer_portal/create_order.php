<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/shein_cart_session.php';
require_once __DIR__ . '/../includes/order_totals.php';
require_once __DIR__ . '/../includes/order_upload_helpers.php';
require_once __DIR__ . '/../includes/delegate_clients_helpers.php';
require_once __DIR__ . '/portal_helpers.php';
yaman_csrf_require_post();

// --- 1. Customer Authentication via Token ---
$token = $_GET['token'] ?? '';
if (empty($token)) {
    http_response_code(401);
    $errorTitle = 'رابط الدخول غير صالح';
    $errorHint = 'اطلب من مرسل رابط البوابة إرسال رابط جديد.';
    require __DIR__ . '/sorting_error_card.php';
    exit;
}

$stmt = $db->prepare("
    SELECT c.*, ct.id as customer_type_id_from_table, ct.name as customer_type_name
    FROM customers c
    LEFT JOIN customer_types ct ON c.customer_type_id = ct.id
    WHERE c.portal_token = ? AND c.is_active = 1
");
$stmt->execute([$token]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    http_response_code(401);
    $errorTitle = 'رابط الدخول غير صالح';
    $errorHint = 'اطلب من مرسل رابط البوابة إرسال رابط جديد.';
    require __DIR__ . '/sorting_error_card.php';
    exit;
}

$customer_id = $customer['id'];
$customer_name = $customer['name'];
$customer_currency = $customer['currency'] ?? 'ريال يمني '; 
$customer_type_id_for_discount = $customer['customer_type_id_from_table'] ?? null;
$customer_type_name = htmlspecialchars($customer['customer_type_name'] ?? '');

$allow_no_deposit = $customer['allow_no_deposit_orders'] ?? 0;
$isDelegate = !empty($customer['is_sorting_delegate']);
$delegateActiveClients = $isDelegate ? yaman_delegate_list_clients($db, (int)$customer_id, '', true) : [];
$selectedDelegateClientValue = '';
if ($isDelegate) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $selectedDelegateClientValue = trim((string)($_POST['delegate_customer_id'] ?? ''));
    } elseif (!empty($_GET['client_id'])) {
        $prefillClientId = (int)$_GET['client_id'];
        foreach ($delegateActiveClients as $dcRow) {
            if ((int)$dcRow['id'] === $prefillClientId) {
                $selectedDelegateClientValue = (string)$prefillClientId;
                break;
            }
        }
    }
}
$exchange_rate_sar_yer_for_ui = 0.0;
try {
    $exchangeRateStmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $exchange_rate_sar_yer_for_ui = max(0.0, (float)$exchangeRateStmt->fetchColumn());
} catch (PDOException $e) {
    error_log('Could not load SAR to YER exchange rate for portal order form: ' . $e->getMessage());
}

// Fetch company phone from system settings
$company_phone_stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'company_phone'");
$company_phone_stmt->execute();
$raw_company_phone = $company_phone_stmt->fetchColumn() ?? '';

// Clean phone number for WhatsApp
$clean_phone = preg_replace('/[^0-9]/', '', $raw_company_phone);
if (strlen($clean_phone) == 9 && substr($clean_phone, 0, 1) === '5') {
    $clean_phone = '966' . $clean_phone;
} elseif (strlen($clean_phone) == 10 && substr($clean_phone, 0, 2) === '05') {
    $clean_phone = '966' . substr($clean_phone, 1);
} elseif (strlen($clean_phone) > 1 && substr($clean_phone, 0, 2) === '00') {
    $clean_phone = substr($clean_phone, 2);
} elseif (strlen($clean_phone) > 1 && substr($clean_phone, 0, 1) === '+') {
    $clean_phone = substr($clean_phone, 1);
}
if (strlen($clean_phone) < 10 && !empty($clean_phone) && substr($clean_phone, 0, 3) !== '966') {
     $clean_phone = '966' . $clean_phone; 
}
$whatsapp_number = $clean_phone; 

$order_success_data = $_SESSION['order_success_data'] ?? null;
unset($_SESSION['order_success_data']);

// --- Function to get coupon discount ---
function getCouponDiscount($db, $coupon_code, $total_amount, $customer_id) {
    if (empty($coupon_code) || $total_amount <= 0) {
        return ['discount_amount' => 0, 'message' => ''];
    }

    $current_date = date('Y-m-d');
    $coupon_discount_amount = 0;

    try {
        $coupon_code = strtoupper(trim($coupon_code));
        $coupon_columns = $db->query('DESCRIBE coupons')->fetchAll(PDO::FETCH_COLUMN);
        $start_column = in_array('start_date', $coupon_columns, true) ? 'start_date' : (in_array('valid_from', $coupon_columns, true) ? 'valid_from' : null);
        $end_column = in_array('end_date', $coupon_columns, true) ? 'end_date' : (in_array('valid_to', $coupon_columns, true) ? 'valid_to' : null);
        if (!$start_column || !$end_column) return ['discount_amount' => 0, 'message' => 'تعذر التحقق من فترة صلاحية الكوبون'];
        $start_expression = in_array('start_date', $coupon_columns, true) && in_array('valid_from', $coupon_columns, true)
            ? 'COALESCE(c.start_date, c.valid_from)' : 'c.`' . $start_column . '`';
        $end_expression = in_array('end_date', $coupon_columns, true) && in_array('valid_to', $coupon_columns, true)
            ? 'COALESCE(c.end_date, c.valid_to)' : 'c.`' . $end_column . '`';
        $stmt = $db->prepare("SELECT c.*, {$start_expression} AS starts_on, {$end_expression} AS ends_on FROM coupons c WHERE UPPER(coupon_code) = ? AND is_active = 1");
        $stmt->execute([$coupon_code]);
        $coupon = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$coupon || $current_date < $coupon['starts_on'] || $current_date > $coupon['ends_on'] || $total_amount < $coupon['min_order_amount']) {
            return ['discount_amount' => 0, 'message' => 'كوبون غير صالح أو منتهي الصلاحية'];
        }

        if ($coupon['usage_limit'] !== null) {
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM order_approvals WHERE UPPER(coupon_code) = ? AND status != 'cancelled'");
            $usageStmt->execute([$coupon_code]);
            if ($usageStmt->fetchColumn() >= $coupon['usage_limit']) return ['discount_amount' => 0, 'message' => 'تم استهلاك الكوبون بالكامل'];
        }

        if ($coupon['user_usage_limit'] !== null) {
            $userUsageStmt = $db->prepare("SELECT COUNT(*) FROM order_approvals WHERE customer_id = ? AND UPPER(coupon_code) = ? AND status != 'cancelled'");
            $userUsageStmt->execute([$customer_id, $coupon_code]);
            if ($userUsageStmt->fetchColumn() >= $coupon['user_usage_limit']) return ['discount_amount' => 0, 'message' => 'تجاوزت الحد المسموح لاستخدام هذا الكوبون'];
        }

        if ($coupon['discount_type'] === 'percentage') {
            $coupon_discount_amount = $total_amount * (floatval($coupon['discount_value']) / 100);
        } else {
            $coupon_discount_amount = floatval($coupon['discount_value']);
        }

        if ($coupon['max_discount_amount'] !== null && $coupon_discount_amount > floatval($coupon['max_discount_amount'])) {
            $coupon_discount_amount = floatval($coupon['max_discount_amount']);
        }
        
        if ($coupon_discount_amount > $total_amount) $coupon_discount_amount = $total_amount;

        return ['discount_amount' => round($coupon_discount_amount, 2), 'message' => ''];

    } catch (PDOException $e) {
        return ['discount_amount' => 0, 'message' => 'خطأ داخلي في التحقق من الكوبون'];
    }
}

$page_title = 'إرسال طلب للموافقة';
$error_message = '';
$success_message = '';
$uploadedManualImages = [];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $items = $_POST['items'] ?? [];
    $notes = trim($_POST['notes'] ?? '');
    
    $coupon_code = strtoupper(trim($_POST['coupon_code'] ?? ''));
    $paid_amount = floatval($_POST['paid_amount'] ?? 0);
    $errors = [];
    // SHEIN basket fetch is admin-only now (approval page); the customer portal never imports products.
    $cartImportToken = '';
    $cartImportEntry = $cartImportToken !== '' ? yaman_shein_get_import($cartImportToken, 'portal', (int)$customer_id) : null;
    $cartImport = is_array($cartImportEntry['cart'] ?? null) ? $cartImportEntry['cart'] : null;
    $isSheinImport = $cartImportToken !== '';
    $sheinItems = [];
    $sheinExchangeRate = null;
    $sheinAppTotalSar = null;
    $sheinAppTotalYer = null;
    $sheinAccountDiscountSar = null;
    $sheinAccountDiscountYer = null;
    $requestedSheinLineCount = max(0, (int)($_POST['shein_requested_line_count'] ?? 0));

    if ($isSheinImport) {
        if (!$cartImport) {
            $errors[] = 'بيانات استيراد سلة SHEIN انتهت أو لا تخص رابط العميل الحالي؛ أعد جلب السلة.';
        } else {
            $sheinExchangeRate = (float)($cartImport['exchange_rate_sar_yer'] ?? 0);
            try {
                $submittedSheinRows = is_array($_POST['shein_items'] ?? null) ? $_POST['shein_items'] : [];
                $importRows = yaman_shein_append_manual_rows(
                    is_array($cartImport['items'] ?? null) ? $cartImport['items'] : [],
                    $submittedSheinRows,
                    $sheinExchangeRate
                );
                $savedTotals = yaman_shein_recalculate_items($importRows, $sheinExchangeRate, $submittedSheinRows);
                $requestedSheinLineCount = max(count($savedTotals['items']), $requestedSheinLineCount);
                $savedTotals['items'] = yaman_shein_expand_order_lines($savedTotals['items'], $requestedSheinLineCount);
            } catch (InvalidArgumentException $e) {
                $errors[] = 'تعذر التحقق من كميات أو أسعار سلة SHEIN؛ أعد مراجعة السطور.';
                $savedTotals = ['items' => [], 'item_count' => 0, 'cart_total_sar' => 0, 'cart_total_yer' => 0];
            }
            $validSheinRows = yaman_shein_filter_valid_order_items($savedTotals['items']);
            foreach ($validSheinRows['items'] as $product) {
                $isManualLine = !empty($product['is_manual']);
                $sheinItems[] = [
                    'quantity' => (int)$product['quantity'],
                    'total' => (float)$product['line_total_yer'],
                    'unit_price_yer' => (float)$product['unit_price_yer'],
                    'unit_price_sar' => (float)$product['unit_price_sar'],
                    'imported_unit_price_sar' => (float)$product['imported_unit_price_sar'],
                    'original_unit_price_sar' => (float)($product['original_unit_price_sar'] ?? $product['imported_unit_price_sar']),
                    'goods_sn' => (string)($product['goods_sn'] ?? ''),
                    'name' => (string)$product['title'],
                    'image_url' => $isManualLine ? '' : (string)($product['image_url'] ?? ''),
                    'color' => (string)($product['color'] ?? ''),
                    'size' => (string)($product['size'] ?? ''),
                    'attributes' => (string)($product['attributes'] ?? ''),
                    'seller_name' => (string)($product['seller_name'] ?? ''),
                    'short_note' => (string)($product['short_note'] ?? ''),
                    'product_url' => (string)$product['product_url'],
                    'is_manual' => $isManualLine,
                    'submitted_index' => (string)($product['_submitted_index'] ?? ''),
                ];
            }
            if ($validSheinRows['errors']) $errors = array_merge($errors, $validSheinRows['errors']);
            if ($sheinExchangeRate <= 0 || (int)$savedTotals['item_count'] < 1) {
                $errors[] = 'تعذر التحقق من سعر الصرف أو محتوى سلة SHEIN.';
            }
            $cartImport['items'] = $savedTotals['items'];
            $cartImport['cart_total_sar'] = $savedTotals['cart_total_sar'];
            $cartImport['cart_total_yer'] = $savedTotals['cart_total_yer'];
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
                $sheinExchangeRate,
                !$manualAppTotal
            );
            $sheinAppTotalSar = $appAdjustment['app_total_sar'];
            $sheinAppTotalYer = $appAdjustment['app_total_yer'];
            $sheinAccountDiscountSar = $appAdjustment['account_discount_sar'];
            $sheinAccountDiscountYer = $appAdjustment['account_discount_yer'];
            $effectiveSheinTotalYer = $appAdjustment['effective_total_yer'];
            $items = [[
                'product_link' => (string)($cartImport['share_url'] ?? ''),
                'item_count' => (int)$savedTotals['item_count'],
                'total' => $effectiveSheinTotalYer,
                'notes' => '',
            ]];
            $customer_currency = 'YER';
        }
    }

    $portalSheinSummary = $_SESSION['portal_shein_summaries'][$customer_id] ?? null;
    $usedAuthoritativeSummary = false;
    $submittedPortalLink = trim((string)($items[0]['product_link'] ?? ''));
    if (is_array($portalSheinSummary)
        && $submittedPortalLink !== ''
        && hash_equals((string)($portalSheinSummary['url'] ?? ''), $submittedPortalLink)
        && (time() - (int)($portalSheinSummary['created_at'] ?? 0)) <= 3600
    ) {
        $items[0]['item_count'] = (int)$portalSheinSummary['item_count'];
        $items[0]['total'] = (float)$portalSheinSummary['subtotal_yer'];
        $usedAuthoritativeSummary = true;
    }

    $clean_items = array_filter($items, function($item) {
        // Ensure that at least one of product_link or additional_link exists and item_count > 0, and total > 0
        return ((floatval($item['total'] ?? 0) > 0) || !empty(trim($item['product_link'] ?? '')) || !empty(trim($item['additional_link'] ?? ''))) && (intval($item['item_count'] ?? 0) > 0);
    });
    $items = $clean_items;

    if (empty($items)) {
        $errors[] = 'يرجى إضافة منتج واحد على الأقل (الرابط إلزامي، السعر إلزامي، وإجمالي القطع إلزامي ويجب أن يكون أكبر من صفر).';
    } else {
        foreach ($items as $index => $item) {
            $pLink = trim((string)($item['product_link'] ?? ''));
            if (empty($pLink) && empty(trim($item['additional_link'] ?? ''))) {
                 $errors[] = 'المنتج ' . ($index + 1) . ': رابط المنتج أو رابط إضافي إلزامي.';
            } elseif ($pLink !== '') {
                $pParts = parse_url($pLink);
                $pScheme = strtolower((string)($pParts['scheme'] ?? ''));
                $pHost = strtolower((string)($pParts['host'] ?? ''));
                $validSheinHost = in_array($pHost, ['onelink.shein.com', 'm.shein.com', 'ar.shein.com', 'shein.com'], true)
                    || str_ends_with($pHost, '.shein.com');
                if ($pScheme !== 'https' || !$validSheinHost) {
                    $errors[] = 'أدخل رابط سلة SHEIN صالحًا (مثل https://onelink.shein.com/...).';
                }
            }
            if (intval($item['item_count'] ?? 0) <= 0 || intval($item['item_count'] ?? 0) > 500) {
                $errors[] = 'المنتج ' . ($index + 1) . ': إجمالي القطع يجب أن يكون بين 1 و 500.';
            }
             if (floatval($item['total'] ?? 0) <= 0) {
                $errors[] = 'المنتج ' . ($index + 1) . ': الإجمالي إلزامي ويجب أن يكون أكبر من صفر.';
            }
        }
    }
    
    if (!$allow_no_deposit) {
        if (empty($_FILES['payment_proof']['name'])) {
            $errors[] = 'يرجى إرفاق إثبات الدفع.';
        }
        if ($paid_amount <= 0) {
            $errors[] = 'يرجى إدخال المبلغ المدفوع.';
        }
    }

    $subtotal_amount = 0;
    foreach ($items as $item) {
        $subtotal_amount += floatval($item['total'] ?? 0);
    }
    
    $discount_result = getTieredCustomerDiscount($db, $customer_type_id_for_discount, $subtotal_amount, $customer_currency);
    $calculated_automatic_discount_percentage = $discount_result['discount_percentage'];
    $calculated_automatic_discount_amount = round($subtotal_amount * ($calculated_automatic_discount_percentage / 100), 2);

    $coupon_discount_data = getCouponDiscount($db, $coupon_code, $subtotal_amount, $customer_id);
    $coupon_discount_amount = $coupon_discount_data['discount_amount'];
    if (!empty($coupon_discount_data['message']) && $coupon_discount_amount == 0) {
        $errors[] = $coupon_discount_data['message'];
        $coupon_code = ''; 
    }

    // A valid coupon replaces the customer-type automatic discount (they do not stack).
if ($coupon_discount_amount > 0) {
    $calculated_automatic_discount_percentage = 0;
    $calculated_automatic_discount_amount = 0;
}
$portalTotals = yaman_portal_order_total_and_deposit(
    $subtotal_amount,
    $calculated_automatic_discount_amount,
    $coupon_discount_amount
);
$total_after_discounts = $portalTotals['final_total'];
$final_amount = $portalTotals['final_total'];
    
    if (!$allow_no_deposit) {
        // Exact comparison in integer minor units (no rounding of the total or the 25% minimum).
        $finalCents = (int)round($portalTotals['final_total'] * 100);
        $paidCents = (int)round($paid_amount * 100);
        $minimumCentsTimesFour = $finalCents; // paid >= final / 4  <=>  paid * 4 >= final
        if ($paidCents * 4 < $minimumCentsTimesFour) {
            $minimumDisplay = number_format($portalTotals['final_total'] / 4, 2, '.', ',');
            $errors[] = 'المبلغ المدفوع يجب أن يكون على الأقل ربع قيمة الطلب (' . $minimumDisplay . ' ' . $customer_currency . ').';
        }
        if ($paidCents > $finalCents) {
            $errors[] = 'المبلغ المدفوع لا يمكن أن يتجاوز قيمة الطلب (' . number_format($portalTotals['final_total'], 2, '.', ',') . ' ' . $customer_currency . ').';
        }
    }

    if (!empty($errors)) {
        $error_message = implode(' • ', $errors);
    } else {
        try {
            $db->beginTransaction();

            $payment_proof_path = null;
            if (!$allow_no_deposit && isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = '../uploads/payment_proofs/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0755, true);
                }
                $file_ext = pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION);
                $new_filename = 'proof_' . $customer_id . '_' . time() . '.' . $file_ext;
                
                if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $upload_dir . $new_filename)) {
                    $payment_proof_path = 'uploads/payment_proofs/' . $new_filename;
                } else {
                    throw new Exception('فشل رفع ملف إثبات الدفع.');
                }
            }

            $selectedDelegateClientId = null;
            if ($isDelegate) {
                $postedClientChoice = trim((string)($_POST['delegate_customer_id'] ?? ''));
                if ($postedClientChoice === '') {
                    throw new Exception('يرجى اختيار العميل أو طلب ذاتي.');
                }
                if ($postedClientChoice !== 'self') {
                    $chosenClientId = (int)$postedClientChoice;
                    $chosenClient = $chosenClientId > 0 ? yaman_delegate_get_client($db, (int)$customer_id, $chosenClientId) : null;
                    if (!$chosenClient || (int)($chosenClient['is_active'] ?? 0) !== 1) {
                        throw new Exception('العميل المحدد غير صالح أو غير مصرح به.');
                    }
                    $selectedDelegateClientId = $chosenClientId;
                }
            }

            $stmt = $db->prepare("
                INSERT INTO order_approvals (
                    customer_id, delegate_customer_id, customer_name, subtotal_amount, notes, 
                    coupon_code, coupon_discount_amount, paid_amount, payment_proof_path, currency, status,
                    automatic_discount_percentage, automatic_discount_amount, total_after_discounts, shein_exchange_rate_sar_yer,
                    shein_app_checkout_total_sar, shein_app_checkout_total_yer, shein_account_discount_sar, shein_account_discount_yer
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $customer_id,
                $selectedDelegateClientId,
                $customer['name'],
                $subtotal_amount,
                $notes,
                $coupon_code, 
                $coupon_discount_amount,
                $paid_amount,
                $payment_proof_path,
                $customer_currency,
                $calculated_automatic_discount_percentage, 
                $calculated_automatic_discount_amount, 
                $total_after_discounts,
                $isSheinImport ? $sheinExchangeRate : null,
                $isSheinImport ? $sheinAppTotalSar : null,
                $isSheinImport ? $sheinAppTotalYer : null,
                $isSheinImport ? $sheinAccountDiscountSar : null,
                $isSheinImport ? $sheinAccountDiscountYer : null
            ]);
            $approval_id = $db->lastInsertId();

            if ($isSheinImport) {
                $item_stmt = $db->prepare("
                    INSERT INTO order_approval_items (
                        approval_id, product_link, additional_link, shein_sku, shein_product_name,
                        shein_image_url, shein_color, shein_size, shein_details, shein_store_name, shein_short_note,
                        unit_price_sar, shein_imported_unit_price_sar, shein_original_unit_price_sar, unit_price_yer, item_count, total, notes, is_manual_line
                    ) VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?)
                ");
                foreach ($sheinItems as $item) {
                    if ($item['is_manual']) {
                        $uploadedImage = yaman_upload_entry_at($_FILES['item_images'] ?? [], $item['submitted_index']);
                        if ($uploadedImage) {
                            $item['image_url'] = yaman_store_order_upload($uploadedImage, (int)$approval_id, (int)$customer_id, $db, 0, true) ?? '';
                            if ($item['image_url'] !== '') $uploadedManualImages[] = yaman_order_upload_absolute_path($item['image_url']);
                        }
                    }
                    $item_stmt->execute([
                        $approval_id,
                        $item['product_url'],
                        $item['goods_sn'],
                        mb_substr($item['name'], 0, 255, 'UTF-8'),
                        $item['image_url'] !== '' ? $item['image_url'] : null,
                        $item['color'] !== '' ? mb_substr($item['color'], 0, 255, 'UTF-8') : null,
                        $item['size'] !== '' ? mb_substr($item['size'], 0, 255, 'UTF-8') : null,
                        $item['attributes'] !== '' ? mb_substr($item['attributes'], 0, 500, 'UTF-8') : null,
                        $item['seller_name'] !== '' ? mb_substr($item['seller_name'], 0, 255, 'UTF-8') : null,
                        $item['short_note'] !== '' ? mb_substr($item['short_note'], 0, 255, 'UTF-8') : null,
                        $item['unit_price_sar'],
                        $item['imported_unit_price_sar'],
                        $item['original_unit_price_sar'],
                        $item['unit_price_yer'],
                        $item['quantity'],
                        $item['total'],
                        $item['is_manual'] ? 1 : 0,
                    ]);
                }
            } else {
                $item_stmt = $db->prepare("
                    INSERT INTO order_approval_items (approval_id, product_link, additional_link, item_count, total, notes)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                foreach ($items as $item) {
                    $item_stmt->execute([
                        $approval_id,
                        trim($item['product_link'] ?? ''),
                        trim($item['additional_link'] ?? ''),
                        intval($item['item_count'] ?? 0),
                        floatval($item['total'] ?? 0),
                        trim($item['notes'] ?? '')
                    ]);
                }
            }

            $notification_message = "تم استلام طلب جديد للموافقة من العميل: " . htmlspecialchars($customer['name']);
            if ($allow_no_deposit) $notification_message .= " (طلب بدون دفع مسبق)";

            $notif_stmt = $db->prepare(
                "INSERT INTO notifications (customer_id, related_id, related_table, message) VALUES (?, ?, 'order_approvals', ?)"
            );
            $notif_stmt->execute([$customer_id, $approval_id, $notification_message]);

            $db->commit();
            unset($_SESSION['portal_shein_summaries'][$customer_id]);
            if ($cartImportToken !== '') unset($_SESSION['shein_cart_imports'][$cartImportToken]);
            
            // ========================================================
            // جلب البيانات الإضافية للقالب الذكي للواتساب
            // ========================================================
            $total_items_count = 0;
            $all_product_links = [];
            $all_additional_links =[];

            foreach ($items as $item) {
                $total_items_count += intval($item['item_count'] ?? 0);
                if (!empty(trim($item['product_link'] ?? ''))) {
                    $all_product_links[] = trim($item['product_link']);
                }
                if (!empty(trim($item['additional_link'] ?? ''))) {
                    $all_additional_links[] = trim($item['additional_link']);
                }
            }

            $product_links_str = implode("\n", $all_product_links);
            $additional_links_str = implode("\n", $all_additional_links);

            $total_discount_amount = $subtotal_amount - $final_amount;
            $total_discount_percentage = ($subtotal_amount > 0) ? round(($total_discount_amount / $subtotal_amount) * 100, 2) : 0;
            $remaining_amount_for_template = $final_amount - $paid_amount;

            $whatsapp_template_stmt = $db->prepare("SELECT message_content FROM whatsapp_template WHERE target_event = 'order_created_admin' AND is_active = 1 LIMIT 1");
            $whatsapp_template_stmt->execute();
            $template_row = $whatsapp_template_stmt->fetch(PDO::FETCH_ASSOC);

            // القالب الافتراضي إذا لم يتم وضع قالب في لوحة التحكم
            if ($template_row && !empty(trim($template_row['message_content']))) {
                $whatsapp_message_content = $template_row['message_content'];
            } else {
                $whatsapp_message_content = "*🔔 تنبيه | طلب جديد بانتظار المراجعة*\n\n" .
                                         "الرجاء مراجعة و تأكيد الطلب التالي:\n\n" .
                                         "○ تــــــاريخ الطـــــــلب: {order_date}\n" .
                                         "○ عـــــــــــدد القطـــــع: {order_quantity}\n\n" .
                                         "○ الإجمالي قبل الخصم: {gross_total}\n" .
                                         "○ الإجمالي بعد ا لخصم: {order_total}\n" .
                                         "○ الخصــ({discount_percentage}%)ـــــــم: {discount_amount}\n" .
                                         "○ المبلــــــغ المدفـــــوع: {payment_amount}\n" .
                                         "○ المبلــــــغ المتبـقـــــي: {remaining_amount}\n\n" .
                                         "◾️ رابط الكـــل ◾️\n{order_link}\n\n" .
                                         "◾️ المكــــــرر ◾️\n{additional_link}";
            }

            // قراءة المتغيرات القديمة والجديدة التي طلبها العميل في سؤاله
            $search_tags =[
                '{{customer-name}}', '{customer_name}',
                '{{approval-id}}', '{approval_id}',
                '{{total-amount}}', '{order_total}',
                '{{paid-amount}}', '{payment_amount}',
                '{{remaining-amount}}', '{remaining_amount}',
                '{{currency}}',
                '{order_date}',
                '{order_quantity}',
                '{gross_total}',
                '{discount_percentage}',
                '{discount_amount}',
                '{order_link}',
                '{additional_link}'
            ];

            $replace_values =[
                $customer_name, $customer_name,
                $approval_id, $approval_id,
                number_format($final_amount, 0), number_format($final_amount, 0),
                number_format($paid_amount, 0), number_format($paid_amount, 0),
                number_format($remaining_amount_for_template, 0), number_format($remaining_amount_for_template, 0),
                $customer_currency,
                date('Y-m-d'),
                $total_items_count,
                number_format($subtotal_amount, 0),
                $total_discount_percentage,
                number_format($total_discount_amount, 0),
                empty($product_links_str) ? 'لا يوجد' : $product_links_str,
                empty($additional_links_str) ? 'لا يوجد' : $additional_links_str
            ];

            $whatsapp_message_final = str_replace($search_tags, $replace_values, $whatsapp_message_content);

            $_SESSION['order_success_data'] =[
                'success' => true,
                'approval_id' => $approval_id,
                'token' => $token, 
                'whatsapp_message' => $whatsapp_message_final 
            ];
            header('Location: ' . $_SERVER['PHP_SELF'] . '?token=' . $token);
            exit();

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            foreach ($uploadedManualImages as $uploadedPath) {
                if ($uploadedPath && is_file($uploadedPath)) @unlink($uploadedPath);
            }
            $error_message = 'حدث خطأ: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/shein-cart-cards.css">
    <style>
        body { font-family: 'Cairo', sans-serif; }
        .coupon-input-success { border-color: #10B981; }
        .coupon-input-error { border-color: #EF4444; }
    </style>
</head>
<body class="bg-gray-100">

    <div class="max-w-5xl mx-auto py-10 px-4">
        <div class="bg-white rounded-2xl shadow-xl overflow-hidden">
            <div class="p-6 sm:p-8 text-white bg-[linear-gradient(to_left,#C7A46D,#B8956A)]">
                <h1 class="text-2xl sm:text-3xl font-bold flex items-center">
                    <i class="fas fa-paper-plane mr-3"></i> <?php echo $page_title; ?>
                </h1>
                <p class="mt-2 opacity-90">مرحباً, <?php echo htmlspecialchars($customer_name); ?>! يرجى ملء النموذج أدناه.</p>
            </div>

            <?php if ($error_message): ?>
                <div class="m-6 bg-red-100 border-l-4 border-red-500 text-red-700 p-4 rounded-lg">
                    <p class="font-bold">خطأ!</p>
                    <p><?php echo $error_message; ?></p>
                </div>
            <?php endif; ?>

<?php
$oldPortalProductLink = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['product_link'] ?? '') : '';
$oldPortalAdditionalLink = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['additional_link'] ?? '') : '';
$oldPortalItemCount = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['item_count'] ?? '') : '';
$oldPortalItemTotal = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['items'][0]['total'] ?? '') : '';
// After a validation reload, restore the fetched SHEIN summary (still held in session) so the form keeps its fetched state.
$restoredPortalSummary = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sumSess = $_SESSION['portal_shein_summaries'][$customer_id] ?? null;
    $postedSumLink = trim((string)($_POST['items'][0]['product_link'] ?? ''));
    if (is_array($sumSess) && $postedSumLink !== ''
        && hash_equals((string)($sumSess['url'] ?? ''), $postedSumLink)
        && (time() - (int)($sumSess['created_at'] ?? 0)) <= 3600) {
        $restoredPortalSummary = [
            'url' => (string)$sumSess['url'],
            'item_count' => (int)$sumSess['item_count'],
            'order_total_yer' => (float)$sumSess['order_total_yer'],
        ];
    }
}
$oldPortalCoupon = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['coupon_code'] ?? '') : '';
$oldPortalPaid = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['paid_amount'] ?? '') : '';
$oldPortalNotes = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['notes'] ?? '') : '';
?>
            <form method="POST" enctype="multipart/form-data" class="p-6 sm:p-8 space-y-8">
                <?php echo yaman_csrf_field(); ?>
                <!-- Hidden inputs -->
                <input type="hidden" name="automatic_discount_amount" id="automaticDiscountAmountHidden" value="0">
                <input type="hidden" name="automatic_discount_percentage" id="automaticDiscountPercentageHidden" value="0">
                <input type="hidden" name="coupon_discount_amount" id="couponDiscountAmountHidden" value="0">
                
                <!-- Order Items Section -->
                <div class="p-6 border border-gray-200 rounded-lg">
                    <h3 class="text-lg font-bold text-gray-800 mb-4"><i class="fas fa-shopping-basket mr-2 text-blue-500"></i>تفاصيل الطلب</h3>
                    <div id="itemsContainer">
                        <div id="portalManualFields" class="space-y-4 item-row">
                            <?php if ($isDelegate): ?>
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label for="delegateClientSelect" class="block text-sm font-medium text-gray-700">العميل *</label>
                                    <a href="delegate_clients.php?token=<?php echo rawurlencode($token); ?>" class="text-xs font-semibold text-indigo-600 hover:underline">إدارة عملائي</a>
                                </div>
                                <select id="delegateClientSelect" name="delegate_customer_id" required class="w-full p-2 border border-gray-300 rounded-md bg-white">
                                    <option value="">-- اختر العميل --</option>
                                    <option value="self" <?php echo $selectedDelegateClientValue === 'self' ? 'selected' : ''; ?>>طلب ذاتي</option>
                                    <?php foreach ($delegateActiveClients as $dcOption): ?>
                                        <option value="<?php echo (int)$dcOption['id']; ?>" <?php echo $selectedDelegateClientValue === (string)(int)$dcOption['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars((string)$dcOption['name'] . (!empty($dcOption['phone']) ? ' (' . $dcOption['phone'] . ')' : ''), ENT_QUOTES, 'UTF-8'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">رابط سلة SHEIN *</label>
                                <div class="flex gap-2">
                                    <input type="url" id="portalProductLink" name="items[0][product_link]" value="<?php echo htmlspecialchars($oldPortalProductLink, ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 p-2 border border-gray-300 rounded-md" placeholder="https://onelink.shein.com/..." required dir="ltr">
                                    <button type="button" id="fetchPortalSheinBtn" class="shrink-0 rounded-lg bg-purple-600 px-4 py-2 text-sm font-semibold text-white hover:bg-purple-700 transition">جلب السلة</button>
                                </div>
                                <div id="portalSheinErrorBar" class="hidden mt-2 rounded-lg bg-red-100 border border-red-300 p-3 text-sm font-semibold text-red-800" role="alert"></div>
                                <div id="portalSheinUnconfirmedWarning" class="hidden mt-2 rounded-lg bg-amber-100 border border-amber-300 p-3 text-sm font-semibold text-amber-900" role="status">
                                    تنبيه: لم يتم تأكيد الإجمالي من السلة؛ يمكنك متابعة الإرسال بالرابط مع إدخال القيم يدوياً أو إعادة الجلب.
                                </div>
                                <div id="portalSheinSummary" class="hidden mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm">
                                    <div class="flex items-center justify-between rounded-lg bg-white px-3 py-2">
                                        <span class="font-semibold text-gray-600">عدد القطع</span>
                                        <strong id="portalSummaryPieces" class="text-base font-bold text-gray-900">0</strong>
                                    </div>
                                    <div class="flex items-center justify-between rounded-lg bg-white px-3 py-2">
                                        <span class="font-semibold text-gray-600">إجمالي الطلب (YER)</span>
                                        <strong id="portalSummaryTotalYer" class="text-base font-bold text-indigo-700" dir="ltr">0</strong>
                                    </div>
                                </div>
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">رابط إضافي للمنتج (اختياري)</label>
                                <input type="text" name="items[0][additional_link]" value="<?php echo htmlspecialchars($oldPortalAdditionalLink, ENT_QUOTES, 'UTF-8'); ?>" class="w-full p-2 border border-gray-300 rounded-md" placeholder="رابط آخر للمنتج">
                            </div>

                            <div class="manual-order-item grid grid-cols-1 sm:grid-cols-2 gap-4 rounded-lg border border-gray-200 p-3">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">إجمالي القطع *</label>
                                    <div class="flex items-center gap-2">
                                        <button type="button" data-quantity-step="-1" class="rounded border px-3 py-2" aria-label="تقليل الكمية">−</button>
                                        <input type="number" name="items[0][item_count]" value="<?php echo htmlspecialchars($oldPortalItemCount, ENT_QUOTES, 'UTF-8'); ?>" min="1" max="500" class="w-full p-2 border border-gray-300 rounded-md item-quantity text-center" oninput="updateTotals()" required>
                                        <button type="button" data-quantity-step="1" class="rounded border px-3 py-2" aria-label="زيادة الكمية">+</button>
                                    </div>
                                    <p class="mt-1 text-xs text-gray-500">سعر القطعة المحسوب: <span data-unit-price-preview>0.00</span> <?php echo htmlspecialchars($customer_currency); ?></p>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">الإجمالي <?php echo htmlspecialchars($customer_currency); ?> *</label>
                                    <input type="number" name="items[0][total]" value="<?php echo htmlspecialchars($oldPortalItemTotal, ENT_QUOTES, 'UTF-8'); ?>" min="0" step="0.01" class="w-full p-2 border border-gray-300 rounded-md item-total-input" oninput="updateTotals()" required>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- تم حذف زر "إضافة منتج آخر" هنا -->

                <!-- Financial & Notes Section -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                    
                    <div class="space-y-6">
                        <div class="p-6 border border-gray-200 rounded-lg space-y-5 bg-white">
                            <h3 class="text-lg font-bold text-gray-800 mb-2 border-b pb-3"><i class="fas fa-edit mr-2 text-blue-500"></i>بيانات الدفع والملاحظات</h3>
                            
                            <div>
                                <label for="coupon_code" class="block text-sm font-medium text-gray-700 mb-1">كود الكوبون (اختياري)</label>
                                <div class="flex items-center space-x-2 rtl:space-x-reverse">
                                    <input type="text" id="coupon_code" name="coupon_code" value="<?php echo htmlspecialchars($oldPortalCoupon, ENT_QUOTES, 'UTF-8'); ?>" class="flex-grow p-2 border border-gray-300 rounded-md uppercase" placeholder="أدخل الكود إن وجد">
                                    <button type="button" onclick="applyCoupon()" class="px-4 py-2 bg-indigo-500 text-white font-semibold rounded-md hover:bg-indigo-600 transition">تطبيق</button>
                                    <button type="button" id="cancelCouponBtn" onclick="cancelCoupon()" class="hidden px-4 py-2 bg-red-500 text-white font-semibold rounded-md hover:bg-red-600 transition whitespace-nowrap"><i class="fas fa-times ml-1"></i>إلغاء الكوبون</button>
                                </div>
                                <p id="couponMessage" class="mt-1 text-sm text-gray-600"></p>
                            </div>

                            <?php if (!$allow_no_deposit): ?>
                                <div>
                                    <label for="paid_amount" class="block text-sm font-medium text-gray-700 mb-1">المبلغ المدفوع *</label>
                                    <input type="number" id="paid_amount" name="paid_amount" value="<?php echo htmlspecialchars($oldPortalPaid, ENT_QUOTES, 'UTF-8'); ?>" min="0" step="0.01" class="w-full p-2 border border-gray-300 rounded-md" required oninput="updateTotals()">
                                    <p class="text-xs text-gray-500 mt-1">يجب أن يكون ربع الإجمالي على الأقل: <strong id="requiredPayment">0</strong> <?php echo htmlspecialchars($customer_currency); ?></p>
                                    <p class="text-xs text-red-500 mt-1">سعر الصرف الحالي: 1 SAR = <?php echo number_format($exchange_rate_sar_yer_for_ui, 2, '.', ','); ?> YER.</p>
                                </div>

                                <div>
                                    <label for="payment_proof" class="block text-sm font-medium text-gray-700 mb-1">إرفاق إثبات الدفع *</label>
                                    <input type="file" id="payment_proof" name="payment_proof" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100" required onchange="previewPaymentProof(this)">
                                    <div id="paymentProofPreview" class="mt-4 hidden"></div>
                <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($error_message)): ?>
                <p class="mt-2 text-sm font-semibold text-amber-700">يرجى إعادة إرفاق إثبات الدفع فقط؛ بقية البيانات محفوظة كما هي.</p>
                <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <div class="p-4 bg-green-50 text-green-700 border border-green-200 rounded-lg">
                                    <i class="fas fa-check-circle mr-2"></i> مسموح لك برفع الطلب بدون دفع مسبق (عربون).
                                </div>
                            <?php endif; ?>

                            <div>
                                <label for="notes" class="block text-sm font-medium text-gray-700 mb-1">ملاحظات إضافية</label>
                                <textarea id="notes" name="notes" rows="3" class="w-full p-2 border border-gray-300 rounded-md" placeholder="أضف أي ملاحظات تخص الطلب هنا..."><?php echo htmlspecialchars($oldPortalNotes, ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                        </div>
                    </div>

                    <div>
                        <div class="p-6 bg-white border border-gray-200 rounded-2xl shadow-sm">
                            <div class="flex justify-between items-center mb-6">
                                <h3 class="text-xl font-bold text-[#C7A46D]">الملخص المالي</h3>
                                <div class="w-10 h-10 rounded-full bg-[#fdfaf5] flex items-center justify-center text-[#C7A46D]">
                                    <i class="fas fa-file-invoice-dollar text-lg"></i>
                                </div>
                            </div>

                            <div class="space-y-3">
                                <div class="flex justify-between items-center text-gray-600 font-semibold text-sm">
                                    <span>المجموع الفرعي</span>
                                    <span class="whitespace-nowrap" dir="ltr"><span id="subtotalDisplay">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                </div>

                                <div class="flex justify-between items-center text-[#e89945] font-semibold text-sm bg-orange-50 p-2 rounded hidden" id="automaticDiscountRow">
                                    <span>خصم تلقائي (<span id="discountPercentDisplay">0</span>%)</span>
                                    <span class="whitespace-nowrap" dir="ltr">-<span id="automaticDiscountDisplay">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                </div>

                                <div class="flex justify-between items-center text-purple-600 font-semibold text-sm bg-purple-50 p-2 rounded hidden" id="couponDiscountRow">
                                    <span>خصم الكوبون <span id="couponDiscountDisplayPercent"></span></span>
                                    <span class="whitespace-nowrap" dir="ltr">-<span id="couponDiscountDisplayAmount">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                </div>

                                <div class="border-t-2 border-dashed border-gray-200 my-4"></div>

                                <div class="bg-[#F8F9FA] rounded-xl p-5 border border-gray-100 space-y-4">
                                    <div class="flex justify-between items-center font-bold text-gray-800 text-lg">
                                        <span>الإجمالي النهائي</span>
                                        <span class="text-[#C7A46D] whitespace-nowrap" dir="ltr"><span id="finalTotal">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                    </div>
                                    
                                    <div class="border-t border-gray-200 w-full my-2"></div>

                                    <div class="flex justify-between items-center font-bold text-[#10B981] text-sm">
                                        <span>المدفوع</span>
                                        <span class="whitespace-nowrap" dir="ltr"><span id="paidDisplay">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                    </div>
                                    
                                    <div class="flex justify-between items-center font-bold text-[#EF4444] text-sm">
                                        <span>المتبقي</span>
                                        <span class="whitespace-nowrap" dir="ltr"><span id="remainingDisplay">0</span> <?php echo htmlspecialchars($customer_currency); ?></span>
                                    </div>
                                    <div id="portalFormValidityError" class="hidden rounded-lg border border-red-300 bg-red-50 p-2.5 text-xs font-semibold text-red-700" role="alert"></div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Submission Buttons -->
                <div class="pt-6 border-t border-gray-200 flex items-center justify-end gap-4">
                    <a href="portal.php?token=<?php echo htmlspecialchars($token); ?>" class="px-6 py-2 bg-gray-200 text-gray-800 rounded-lg hover:bg-gray-300 font-semibold transition">
                        إلغاء
                    </a>
                    <button type="submit" id="submitOrderBtn" class="px-8 py-2 text-white rounded-lg hover:opacity-90 font-semibold transition bg-[linear-gradient(to_left,#C7A46D,#B8956A)]">
                        <i class="fas fa-paper-plane mr-2"></i> إرسال للموافقة
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- WhatsApp Success Modal - Reverted to original design -->
    <div id="whatsappSuccessModal" class="fixed inset-0 bg-gray-600 bg-opacity-75 flex items-center justify-center p-4 z-50 hidden">
        <div class="bg-white rounded-lg shadow-xl p-8 max-w-sm w-full text-center">
            <button onclick="closeWhatsappModal()" class="absolute top-4 left-4 text-gray-400 hover:text-gray-600 focus:outline-none">
                <i class="fas fa-times text-xl"></i>
            </button>
            <div class="text-green-500 text-5xl mb-4">
                <i class="fas fa-check-circle"></i>
            </div>
            <h3 class="text-2xl font-bold text-gray-800 mb-2">تم إرسال الطلب بنجاح!</h3>
            <p class="text-gray-600 mb-6">يمكنك التواصل مع المسؤول للمتابعة.</p>

            <h4 class="text-xl font-bold text-gray-800 mb-4">
                <i class="fab fa-whatsapp text-green-500 mr-2"></i> إرسال طلبك لإدارة شركة يمان
            </h4>
            
            <a id="whatsappLink" href="#" target="_blank" class="inline-flex items-center justify-center bg-green-500 text-white font-bold py-3 px-6 rounded-full text-lg hover:bg-green-600 transition duration-300">
                <i class="fab fa-whatsapp text-2xl ml-3"></i> مراسلة عبر واتساب
            </a>
           
        </div>
    </div>

<script src="../assets/js/order_totals.js"></script>
<script>
    const customerTypeIdForDiscount = <?php echo json_encode($customer_type_id_for_discount); ?>;
    const customerTypeName = <?php echo json_encode($customer_type_name); ?>;
    const customerCurrency = <?php echo json_encode($customer_currency); ?>;
    const customerId = <?php echo json_encode($customer_id); ?>;
    const allowNoDeposit = <?php echo json_encode((bool)$allow_no_deposit); ?>;
    
    // Removed itemCounter and related functions as "Add another product" button is removed.
    let currentCouponDiscountAmount = 0;
    let currentCouponDisplayPercentage = '';
    let cachedAutomaticDiscountPercentage = 0;
    let cachedAutomaticDiscountAmount = 0;
    let lastSubtotalForDiscount = -1;

    const whatsappNumber = <?php echo json_encode($whatsapp_number); ?>;
    const orderSuccessData = <?php echo json_encode($order_success_data); ?>;

    // The addItemRow and removeItemRow functions are no longer needed
    // function addItemRow() { ... }
    // function removeItemRow(button) { ... }

    async function applyCoupon() {
        const couponCodeInput = document.getElementById('coupon_code');
        const couponCode = couponCodeInput.value.trim();
        const couponMessageElement = document.getElementById('couponMessage');
        const subtotal = parseFloat(document.getElementById('subtotalDisplay').textContent.replace(/,/g, '')) || 0;

        currentCouponDiscountAmount = 0; 
        currentCouponDisplayPercentage = ''; 

        couponCodeInput.classList.remove('coupon-input-success', 'coupon-input-error');
        couponMessageElement.classList.remove('text-green-600', 'text-red-600');
        couponMessageElement.classList.add('text-gray-600');

        if (couponCode === '') {
            couponMessageElement.textContent = 'الرجاء إدخال كود الكوبون.';
            couponCodeInput.classList.add('coupon-input-error');
            couponMessageElement.classList.add('text-red-600');
            updateTotals(); 
            return;
        }

        couponMessageElement.textContent = 'جاري التحقق...';

        try {
            const response = await fetch(`check_coupon.php?coupon_code=${encodeURIComponent(couponCode)}&total_amount=${subtotal}&customer_id=${customerId}&currency=${encodeURIComponent(customerCurrency)}`);
            const data = await response.json();

            if (data.success && data.coupon_discount_amount > 0) {
                couponMessageElement.textContent = data.message;
                couponMessageElement.classList.add('text-green-600');
                couponCodeInput.classList.add('coupon-input-success');
                
                currentCouponDiscountAmount = data.coupon_discount_amount;
                currentCouponDisplayPercentage = data.coupon_discount_percentage_display || '';
            } else {
                couponMessageElement.textContent = data.message;
                couponMessageElement.classList.add('text-red-600');
                couponCodeInput.classList.add('coupon-input-error');
            }
        } catch (error) {
            console.error(error);
            couponMessageElement.textContent = 'حدث خطأ بالاتصال.';
            couponMessageElement.classList.add('text-red-600');
        }
        updateTotals();
    }

    // Cancel the applied coupon: clears the code and message, and brings back the customer-type automatic discount.
    function cancelCoupon() {
        const couponCodeInput = document.getElementById('coupon_code');
        const couponMessageElement = document.getElementById('couponMessage');
        couponCodeInput.value = '';
        couponCodeInput.classList.remove('coupon-input-success', 'coupon-input-error');
        couponMessageElement.textContent = 'تم إلغاء الكوبون.';
        couponMessageElement.classList.remove('text-green-600', 'text-red-600');
        couponMessageElement.classList.add('text-gray-600');
        currentCouponDiscountAmount = 0;
        currentCouponDisplayPercentage = '';
        updateTotals();
    }

    function fmt(value) {
        return (Number(value) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    async function updateTotals() {
        const qtyEl = document.querySelector('input[name="items[0][item_count]"]');
        const totalEl = document.querySelector('.item-total-input');
        const paidEl = document.getElementById('paid_amount');
        const validityErrEl = document.getElementById('portalFormValidityError');
        const submitBtn = document.getElementById('submitOrderBtn');

        const rawQty = qtyEl && qtyEl.value.trim() !== '' ? Number(qtyEl.value) : 1;
        const rawTotal = totalEl && totalEl.value.trim() !== '' ? Number(totalEl.value) : 0;
        const rawPaid = paidEl && paidEl.value.trim() !== '' ? Number(paidEl.value) : 0;
        let invalidMsg = '';
        if (qtyEl && qtyEl.value.trim() !== '' && (!Number.isFinite(rawQty) || rawQty < 1 || rawQty > 500 || Math.floor(rawQty) !== rawQty)) {
            invalidMsg = 'عدد القطع يجب أن يكون رقماً صحيحاً بين 1 و 500.';
        } else if (totalEl && totalEl.value.trim() !== '' && (!Number.isFinite(rawTotal) || rawTotal < 0)) {
            invalidMsg = 'الإجمالي لا يمكن أن يكون سالباً.';
        } else if (paidEl && paidEl.value.trim() !== '' && (!Number.isFinite(rawPaid) || rawPaid < 0)) {
            invalidMsg = 'المبلغ المدفوع لا يمكن أن يكون سالباً.';
        }

        if (invalidMsg) {
            if (validityErrEl) {
                validityErrEl.textContent = invalidMsg;
                validityErrEl.classList.remove('hidden');
            }
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.classList.add('opacity-60', 'cursor-not-allowed');
            }
            document.getElementById('subtotalDisplay').textContent = '0.00';
            document.getElementById('automaticDiscountDisplay').textContent = '0.00';
            document.getElementById('finalTotal').textContent = '0.00';
            document.getElementById('paidDisplay').textContent = '0.00';
            document.getElementById('remainingDisplay').textContent = '0.00';
            const reqEl = document.getElementById('requiredPayment');
            if (reqEl) reqEl.textContent = '0.00';
            return;
        }

        if (validityErrEl) {
            validityErrEl.textContent = '';
            validityErrEl.classList.add('hidden');
        }
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.classList.remove('opacity-60', 'cursor-not-allowed');
        }

        let subtotal = 0;
        document.querySelectorAll('.item-total-input').forEach(input => {
            subtotal += Math.max(0, parseFloat(input.value) || 0);
        });

        let automaticDiscountPercentage = 0;
        let automaticDiscountAmount = 0;

        // Only re-fetch automatic discount when subtotal actually changed
        if (subtotal !== lastSubtotalForDiscount) {
            lastSubtotalForDiscount = subtotal;
            if (customerTypeIdForDiscount && subtotal > 0) {
                try {
                    const response = await fetch(`../modules/orders/get_customer_discount.php?customer_type_id=${customerTypeIdForDiscount}&amount=${subtotal}`);
                    const data = await response.json();

                    if (data.success && data.discount_percentage > 0) {
                        automaticDiscountPercentage = data.discount_percentage;
                        automaticDiscountAmount = subtotal * (automaticDiscountPercentage / 100);
                        document.getElementById('automaticDiscountRow').classList.remove('hidden');
                    } else {
                        document.getElementById('automaticDiscountRow').classList.add('hidden');
                    }
                } catch (error) {
                    console.error("Error fetching customer discount:", error);
                    document.getElementById('automaticDiscountRow').classList.add('hidden');
                }
            } else {
                document.getElementById('automaticDiscountRow').classList.add('hidden');
            }
            cachedAutomaticDiscountPercentage = automaticDiscountPercentage;
            cachedAutomaticDiscountAmount = automaticDiscountAmount;
        } else {
            // Subtotal unchanged — reuse cached automatic discount
            automaticDiscountPercentage = cachedAutomaticDiscountPercentage;
            automaticDiscountAmount = cachedAutomaticDiscountAmount;
            if (automaticDiscountAmount > 0) {
                document.getElementById('automaticDiscountRow').classList.remove('hidden');
            }
        }

        // A valid coupon cancels the customer-type automatic discount (they do not stack).
        if (currentCouponDiscountAmount > 0) {
            automaticDiscountPercentage = 0;
            automaticDiscountAmount = 0;
            document.getElementById('automaticDiscountRow').classList.add('hidden');
        }

        document.getElementById('cancelCouponBtn').classList.toggle('hidden', !(currentCouponDiscountAmount > 0));

        let totalAfterDiscounts = subtotal - automaticDiscountAmount - currentCouponDiscountAmount;
        if (totalAfterDiscounts < 0) totalAfterDiscounts = 0; 
        
        const finalAmount = totalAfterDiscounts;
        
        let paidVal = 0;
        let requiredPayment = 0;

        if (!allowNoDeposit) {
            const paidAmountInput = document.getElementById('paid_amount');
            if (paidAmountInput) {
                paidVal = parseFloat(paidAmountInput.value) || 0;
                requiredPayment = window.yamanCalculateMinimumDeposit(finalAmount);
                
                if (paidVal < requiredPayment && paidVal > 0) {
                    paidAmountInput.classList.remove('border-gray-300', 'border-green-500');
                    paidAmountInput.classList.add('border-red-500'); 
                } else if (paidVal >= requiredPayment && paidVal > 0) {
                    paidAmountInput.classList.remove('border-gray-300', 'border-red-500');
                    paidAmountInput.classList.add('border-green-500'); 
                } else {
                     paidAmountInput.classList.remove('border-red-500', 'border-green-500');
                     paidAmountInput.classList.add('border-gray-300'); 
                }
                
                const reqEl = document.getElementById('requiredPayment');
                if(reqEl) reqEl.textContent = fmt(requiredPayment);
            }
        }

        const remainingVal = finalAmount - paidVal;

        document.getElementById('subtotalDisplay').textContent = fmt(subtotal);
        document.getElementById('automaticDiscountDisplay').textContent = fmt(automaticDiscountAmount);
        document.getElementById('discountPercentDisplay').textContent = Math.round(automaticDiscountPercentage);
        document.getElementById('finalTotal').textContent = fmt(finalAmount);
        document.getElementById('paidDisplay').textContent = fmt(paidVal);
        document.getElementById('remainingDisplay').textContent = fmt(remainingVal);
        
        const couponRow = document.getElementById('couponDiscountRow');
        if (currentCouponDiscountAmount > 0) {
            couponRow.classList.remove('hidden');
            document.getElementById('couponDiscountDisplayAmount').textContent = fmt(currentCouponDiscountAmount);
            document.getElementById('couponDiscountDisplayPercent').textContent = currentCouponDisplayPercentage ? `(${currentCouponDisplayPercentage})` : '';
        } else {
            couponRow.classList.add('hidden');
        }
        
        document.getElementById('automaticDiscountAmountHidden').value = automaticDiscountAmount.toFixed(2);
        document.getElementById('automaticDiscountPercentageHidden').value = automaticDiscountPercentage.toFixed(2);
        document.getElementById('couponDiscountAmountHidden').value = currentCouponDiscountAmount.toFixed(2);
    }

    document.addEventListener('DOMContentLoaded', () => {
        // No longer need to count existing items for itemCounter
        // const existingItems = document.querySelectorAll('.item-row');
        // if (existingItems.length > 0) {
        //     itemCounter = existingItems.length - 1; 
        // }

        document.querySelectorAll('.item-quantity, .item-total-input').forEach(input => {
            input.addEventListener('input', updateTotals);
        });
        
        const paidAmountInput = document.getElementById('paid_amount');
        if (paidAmountInput) {
            paidAmountInput.addEventListener('input', updateTotals);
        }
        
        updateTotals(); 

        const orderForm = document.querySelector('form[method="POST"]');
        if (orderForm) {
            orderForm.addEventListener('submit', function() {
                const submitBtn = document.getElementById('submitOrderBtn');
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.classList.add('opacity-60', 'cursor-not-allowed');
                    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin ml-2"></i> جاري رفع الصور وإرسال الطلب...';
                }
            });
        }

        if (orderSuccessData && orderSuccessData.success) {
            const modal = document.getElementById('whatsappSuccessModal');
            const whatsappLink = document.getElementById('whatsappLink');
            const whatsappMessage = orderSuccessData.whatsapp_message;
            const encodedMessage = encodeURIComponent(whatsappMessage);
            const whatsappUrl = `https://api.whatsapp.com/send/?phone=${whatsappNumber}&text=${encodedMessage}`;
            
            whatsappLink.href = whatsappUrl;
            modal.classList.remove('hidden'); 
            
            // Redirect after clicking WhatsApp button (after a short delay)
            whatsappLink.addEventListener('click', function() {
                setTimeout(function() {
                    window.location.href = 'portal.php?token=' + orderSuccessData.token;
                }, 2000);
            });
        }
    });

    function previewImages(input) {
        const container = document.getElementById('imagePreviewContainer');
        container.innerHTML = ''; 
        if (input.files && input.files.length > 50) {
            alert('يمكن رفع 50 صورة كحد أقصى.');
            input.value = '';
            container.classList.add('hidden');
            return;
        }
        if (input.files && input.files.length > 0) {
            container.classList.remove('hidden');
            for (const file of input.files) {
                const reader = new FileReader();
                reader.onload = e => {
                    let previewHtml;
                    if (file.type.startsWith('image/')) {
                        previewHtml = `<div class="relative group"><img src="${e.target.result}" class="w-full h-24 sm:h-32 object-cover rounded-lg border"></div>`;
                    } else {
                        previewHtml = `<div class="relative group w-full h-24 sm:h-32 flex flex-col items-center justify-center bg-gray-100 border rounded-lg p-2">
                            <i class="fas fa-file-alt text-4xl text-gray-400"></i>
                            <span class="text-xs text-center text-gray-600 mt-2 break-all">${file.name}</span>
                        </div>`;
                    }
                    container.innerHTML += previewHtml;
                };
                reader.readAsDataURL(file);
            }
        } else {
            container.classList.add('hidden');
        }
    }

    function previewPaymentProof(input) {
        const container = document.getElementById('paymentProofPreview');
        container.innerHTML = '';
        if (input.files && input.files[0]) {
            container.classList.remove('hidden');
            const file = input.files[0];
            const reader = new FileReader();

            reader.onload = e => {
                let previewHtml;
                if (file.type.startsWith('image/')) {
                    previewHtml = `<img src="${e.target.result}" class="max-w-xs h-32 object-contain rounded-lg border">`;
                } else {
                    previewHtml = `<div class="w-full max-w-xs h-32 flex flex-col items-center justify-center bg-gray-100 border rounded-lg p-2">
                        <i class="fas fa-file-alt text-4xl text-gray-400"></i>
                        <span class="text-xs text-center text-gray-600 mt-2 break-all">${file.name}</span>
                    </div>`;
                }
                container.innerHTML = previewHtml;
            };
            reader.readAsDataURL(file);
        } else {
            container.classList.add('hidden');
        }
    }

    // Function to close WhatsApp success modal
    function closeWhatsappModal() {
        document.getElementById('whatsappSuccessModal').classList.add('hidden');
    }

    document.addEventListener('DOMContentLoaded', () => {
        const portalLink = document.getElementById('portalProductLink');
        const fetchBtn = document.getElementById('fetchPortalSheinBtn');
        const errorBar = document.getElementById('portalSheinErrorBar');
        const unconfirmedWarn = document.getElementById('portalSheinUnconfirmedWarning');
        const summaryBox = document.getElementById('portalSheinSummary');
        const summaryPieces = document.getElementById('portalSummaryPieces');
        const summaryTotalYer = document.getElementById('portalSummaryTotalYer');
        const qtyInput = document.querySelector('input[name="items[0][item_count]"]');
        const totalInput = document.querySelector('input[name="items[0][total]"]');
        const formEl = portalLink?.closest('form');
        const portalToken = <?php echo json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const csrfToken = <?php echo json_encode(yaman_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        let sheinFetchState = 'idle'; // idle | loading | fetched | failed
        let fetchedUrl = '';
        let autoFetchTimer = null;

        function isSheinUrl(val) {
            try {
                const u = new URL(String(val || '').trim());
                const host = u.hostname.toLowerCase();
                return u.protocol === 'https:' && (host === 'shein.com' || host.endsWith('.shein.com'));
            } catch (_) {
                return false;
            }
        }

        function showSheinError(msg) {
            if (!errorBar) return;
            if (!msg) {
                errorBar.textContent = '';
                errorBar.classList.add('hidden');
            } else {
                errorBar.textContent = msg;
                errorBar.classList.remove('hidden');
            }
        }

        function clearFetchedSummary() {
            sheinFetchState = 'idle';
            fetchedUrl = '';
            summaryBox?.classList.add('hidden');
            unconfirmedWarn?.classList.add('hidden');
            showSheinError('');
        }

        async function runPortalSheinFetch() {
            const url = (portalLink?.value || '').trim();
            if (!isSheinUrl(url)) {
                showSheinError('أدخل رابط سلة SHEIN صالحًا (مثل https://onelink.shein.com/...).');
                summaryBox?.classList.add('hidden');
                sheinFetchState = 'failed';
                unconfirmedWarn?.classList.remove('hidden');
                return;
            }
            if (!fetchBtn) return;
            sheinFetchState = 'loading';
            fetchBtn.disabled = true;
            fetchBtn.textContent = 'جاري الجلب…';
            showSheinError('');
            unconfirmedWarn?.classList.add('hidden');
            try {
                const resp = await fetch('ajax_shein_summary.php?token=' + encodeURIComponent(portalToken), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ url, portal_token: portalToken })
                });
                const data = await resp.json();
                if (!resp.ok || !data.success) {
                    throw new Error(data.message || 'تعذر جلب بيانات السلة');
                }
                fetchedUrl = url;
                sheinFetchState = 'fetched';
                if (summaryPieces) summaryPieces.textContent = String(data.item_count);
                if (summaryTotalYer) summaryTotalYer.textContent = fmt(data.order_total_yer);
                summaryBox?.classList.remove('hidden');
                if (qtyInput) qtyInput.value = String(data.item_count);
                if (totalInput) totalInput.value = Number(data.order_total_yer || 0).toFixed(2);
                qtyInput?.dispatchEvent(new Event('input', { bubbles: true }));
                if (typeof updateTotals === 'function') updateTotals();
            } catch (err) {
                sheinFetchState = 'failed';
                fetchedUrl = '';
                summaryBox?.classList.add('hidden');
                showSheinError(err.message || 'تعذر جلب بيانات السلة');
                unconfirmedWarn?.classList.remove('hidden');
            } finally {
                fetchBtn.disabled = false;
                fetchBtn.textContent = 'جلب السلة';
            }
        }

        fetchBtn?.addEventListener('click', runPortalSheinFetch);

        const fieldLabels = {
            'items[0][product_link]': 'رابط سلة SHEIN',
            'items[0][item_count]': 'إجمالي القطع',
            'items[0][total]': 'الإجمالي',
            'paid_amount': 'المبلغ المدفوع',
            'payment_proof': 'إثبات الدفع',
        };
        const fieldCustomMessages = {
            'items[0][product_link]': {
                missing: 'يرجى إدخال رابط سلة SHEIN.',
                typeMismatch: 'أدخل رابط سلة SHEIN صالحًا (مثل https://onelink.shein.com/...).'
            },
            'items[0][item_count]': {
                over: 'الحد الأقصى لعدد القطع هو 500 قطعة.'
            },
            'payment_proof': {
                missing: 'يرجى إرفاق ملف إيصال الدفع.'
            }
        };

        function getFieldLabel(el) {
            if (!el) return 'هذا الحقل';
            if (el.name && fieldLabels[el.name]) return fieldLabels[el.name];
            if (el.id && fieldLabels[el.id]) return fieldLabels[el.id];
            const container = el.closest('div');
            const labelEl = container ? container.querySelector('label') : null;
            return labelEl ? labelEl.textContent.replace('*', '').trim() : 'هذا الحقل';
        }

        function applyArabicValidity(el) {
            if (!el || typeof el.setCustomValidity !== 'function') return;
            el.setCustomValidity('');
            const label = getFieldLabel(el);
            const msgs = (el.name && fieldCustomMessages[el.name]) || (el.id && fieldCustomMessages[el.id]) || {};
            if (el.validity.valueMissing) {
                if (el.tagName === 'SELECT') {
                    el.setCustomValidity(msgs.missing || 'يرجى اختيار عنصر من القائمة.');
                } else {
                    el.setCustomValidity(msgs.missing || `يرجى ملء حقل ${label}.`);
                }
            } else if (el.validity.typeMismatch) {
                el.setCustomValidity(msgs.typeMismatch || `يرجى إدخال قيمة صالحة في حقل ${label}.`);
            } else if (el.validity.rangeUnderflow) {
                el.setCustomValidity(msgs.under || `قيمة ${label} يجب أن تكون أكبر من أو تساوي ${el.min}.`);
            } else if (el.validity.rangeOverflow) {
                el.setCustomValidity(msgs.over || `قيمة ${label} يجب أن تكون أقل من أو تساوي ${el.max}.`);
            } else if (el.validity.badInput || el.validity.stepMismatch || el.validity.patternMismatch || el.validity.tooShort || el.validity.tooLong) {
                el.setCustomValidity(`يرجى إدخال قيمة صالحة في حقل ${label}.`);
            }
        }

        function setFieldInlineError(el, msg) {
            if (!el) return;
            const anchor = (el.parentElement && el.parentElement.classList.contains('flex')) ? el.parentElement : el;
            const existing = anchor.nextElementSibling && anchor.nextElementSibling.matches('[data-portal-field-error]')
                ? anchor.nextElementSibling
                : null;
            if (!msg) {
                if (existing) existing.remove();
                el.classList.remove('border-red-500');
                return;
            }
            el.classList.add('border-red-500');
            if (existing) {
                existing.textContent = msg;
            } else {
                const p = document.createElement('p');
                p.setAttribute('data-portal-field-error', '1');
                p.className = 'mt-1 text-xs font-semibold text-red-600';
                p.textContent = msg;
                anchor.insertAdjacentElement('afterend', p);
            }
        }

        if (portalLink) {
            portalLink.addEventListener('input', () => {
                portalLink.setCustomValidity('');
                setFieldInlineError(portalLink, '');
                const current = portalLink.value.trim();
                if (current !== fetchedUrl) {
                    clearFetchedSummary();
                }
                clearTimeout(autoFetchTimer);
                if (isSheinUrl(current) && current !== fetchedUrl) {
                    autoFetchTimer = setTimeout(runPortalSheinFetch, 600);
                }
            });
        }

        formEl?.querySelectorAll('input, select, textarea').forEach(el => {
            if (el.type === 'hidden') return;
            const clearFieldError = () => {
                el.setCustomValidity('');
                setFieldInlineError(el, '');
                const validityErrEl = document.getElementById('portalFormValidityError');
                if (validityErrEl && !formEl.querySelector(':invalid')) {
                    validityErrEl.textContent = '';
                    validityErrEl.classList.add('hidden');
                }
            };
            el.addEventListener('input', clearFieldError);
            el.addEventListener('change', clearFieldError);
        });

        formEl?.addEventListener('invalid', e => {
            const el = e.target;
            applyArabicValidity(el);
            const msg = el.validationMessage || 'يرجى التحقق من الحقول المطلوبة.';
            setFieldInlineError(el, msg);
            const firstInvalid = formEl.querySelector(':invalid');
            if (el === firstInvalid) {
                const validityErrEl = document.getElementById('portalFormValidityError');
                if (validityErrEl) {
                    validityErrEl.textContent = msg;
                    validityErrEl.classList.remove('hidden');
                }
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                setTimeout(() => el.focus({ preventScroll: true }), 0);
            }
        }, true);

        // Restore fetched state after a validation reload (server still holds the fetched summary).
        const restoredSummary = <?php echo json_encode($restoredPortalSummary, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        if (restoredSummary && portalLink && portalLink.value.trim() === restoredSummary.url) {
            fetchedUrl = restoredSummary.url;
            sheinFetchState = 'fetched';
            if (summaryPieces) summaryPieces.textContent = String(restoredSummary.item_count);
            if (summaryTotalYer) summaryTotalYer.textContent = Number(restoredSummary.order_total_yer || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
            summaryBox?.classList.remove('hidden');
        }

        formEl?.addEventListener('submit', e => {
            const current = (portalLink?.value || '').trim();
            if (isSheinUrl(current) && sheinFetchState === 'idle') {
                e.preventDefault();
                showSheinError('يرجى الضغط على "جلب السلة" قبل إرسال الطلب.');
                fetchBtn?.focus();
            }
        });

        if (typeof updateTotals === 'function') updateTotals();
    });
</script>
</body>
</html>
