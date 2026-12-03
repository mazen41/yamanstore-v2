<?php
// modules/orders/api/approve_order.php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);
session_start();

// --- 0. PRE-FLIGHT CHECKS ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Invalid request method.');
}

if (!isset($_SESSION['user_id']) || !isset($_POST['approval_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized access or missing essential data.']);
    exit();
}

$new_proof_absolute_path = null;
$delete_old_proof_after_commit = null;
$new_approval_image_paths = [];
$migrated_order_image_paths = [];

require_once '../../../config/database.php';
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/csrf.php';
require_once '../../../includes/accounting_functions.php';
require_once '../../../includes/auto_generate_helpers.php'; // Ensure this is included for generateOrderNumber and createInvoiceForOrder
yaman_csrf_require_post();

if (!canApproveOrderApprovals($_SESSION['user_id'])) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لإجراء الموافقة.';
    header('Location: ../approvals.php');
    exit();
}
yaman_setup_gate_response($db, true);

$approval_id = (int)$_POST['approval_id'];
$user_id = $_SESSION['user_id'];

try {
    // START TRANSACTION
    if (!$db->inTransaction()) {
        $db->beginTransaction();
    }

    // --- 1. FETCH ORIGINAL APPROVAL DATA ---
    $app_stmt = $db->prepare("SELECT * FROM order_approvals WHERE id = ? AND status = 'pending' FOR UPDATE");
    $app_stmt->execute([$approval_id]);
    $approval = $app_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$approval) {
        throw new Exception("Approval record #{$approval_id} not found or has already been processed.");
    }
    $storedApprovalItemsStmt = $db->prepare('SELECT * FROM order_approval_items WHERE approval_id = ? ORDER BY id');
    $storedApprovalItemsStmt->execute([$approval_id]);
    $storedApprovalItems = $storedApprovalItemsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // --- 2. FETCH CUSTOMER DETAILS ---
    $customer_stmt = $db->prepare("
        SELECT c.*, ct.name as customer_type_name
        FROM customers c
        LEFT JOIN customer_types ct ON c.customer_type_id = ct.id
        WHERE c.id = ?
    ");
    $customer_stmt->execute([$approval['customer_id']]);
    $customer = $customer_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new Exception("Associated customer (ID: {$approval['customer_id']}) not found.");
    }

    // --- 3. GATHER FINAL DATA from POST ---
    $final_items = $_POST['items'] ?? [];
    
    if (empty($final_items)) {
        throw new Exception("لا يمكن الموافقة على طلب بدون منتجات.");
    }

    $final_data = [
        'notes' => trim($_POST['notes'] ?? ''),
        'shipping_cost' => floatval($_POST['shipping_cost'] ?? 0),
        'expected_delivery_date' => $_POST['expected_delivery_date'] ?: null,
        'coupon_code' => trim($_POST['coupon_code'] ?? ''),
        'paid_amount' => floatval($_POST['paid_amount'] ?? 0),
        'automatic_discount_percentage' => floatval($_POST['automatic_discount_percentage'] ?? 0),
        'automatic_discount_amount' => floatval($_POST['automatic_discount_amount'] ?? 0),
        'coupon_discount_amount' => floatval($_POST['coupon_discount_amount'] ?? 0),
        'customer_type_id' => $customer['customer_type_id'],
        'customer_type_name' => $customer['customer_type_name'] ?? 'عام',
        'items' => $final_items,
        // NEW PAYMENT DATA
        'payment_method' => trim($_POST['payment_method'] ?? ''),
        'bank_account_id' => isset($_POST['bank_account_id']) ? intval($_POST['bank_account_id']) : null,
        'customer_card_number' => trim($_POST['customer_card_number'] ?? ''),
        'reference_number' => trim($_POST['reference_number'] ?? ''),
    ];

    // جلب ملاحظات الإدارة الإضافية
    $admin_notes = trim($_POST['admin_notes'] ?? '');

    // --- 4. RECALCULATE FINAL AMOUNTS BASED ON POSTED DATA ---
    $subtotal_amount = 0;
    foreach ($final_data['items'] as $item) {
        if (!is_array($item) || !is_numeric($item['total'] ?? null) || !is_finite((float)$item['total']) || (float)$item['total'] < 0) {
            throw new Exception('قيمة أحد المنتجات غير صالحة.');
        }
        $subtotal_amount += (float)$item['total'];
    }
    if (($approval['shein_app_checkout_total_yer'] ?? null) !== null) {
        $subtotal_amount = round((float)$approval['shein_app_checkout_total_yer'], 2);
    } elseif (($approval['shein_app_checkout_total_sar'] ?? null) !== null) {
        $subtotal_amount = round($subtotal_amount + (float)($approval['shein_account_discount_yer'] ?? 0), 2);
        if ($subtotal_amount < 0) throw new Exception('إجمالي سلة SHEIN بعد تسوية خصم الحساب غير صالح.');
    }
    if (!is_finite($final_data['shipping_cost']) || $final_data['shipping_cost'] < 0
        || !is_finite($final_data['paid_amount']) || $final_data['paid_amount'] < 0) {
        throw new Exception('قيمة الشحن أو الدفعة غير صالحة.');
    }

    // A valid coupon cancels the customer-type automatic discount (they do not stack).
    if ($final_data['coupon_discount_amount'] > 0) {
        $final_data['automatic_discount_percentage'] = 0;
    }
    $final_data['automatic_discount_amount'] = round($subtotal_amount * ($final_data['automatic_discount_percentage'] / 100), 2);
    
    $total_discount_amount = $final_data['automatic_discount_amount'] + $final_data['coupon_discount_amount'];
    $total_amount_before_shipping = $subtotal_amount - $total_discount_amount;
    if ($total_amount_before_shipping < 0) $total_amount_before_shipping = 0;
    
    $configured_tax_rate = 0.0;
    try {
        $tax_rate_stmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tax_rate' LIMIT 1");
        $configured_tax_rate = max(0.0, min(100.0, (float)$tax_rate_stmt->fetchColumn()));
    } catch (PDOException $taxSettingError) {
        error_log('Could not load configured tax rate during approval: ' . $taxSettingError->getMessage());
    }
    $taxable_amount = max(0, $total_amount_before_shipping + $final_data['shipping_cost']);
    $tax_amount = round($taxable_amount * ($configured_tax_rate / 100), 2);
    $final_amount = $taxable_amount + $tax_amount;

    if ($final_amount < 0) $final_amount = 0;
    if ($final_data['paid_amount'] > $final_amount + 0.009) {
        throw new Exception('المبلغ المدفوع لا يمكن أن يتجاوز إجمالي الطلب.');
    }
    
    $allowed_payment_methods = ['cash', 'transfer', 'customer_card'];
    if ($final_data['paid_amount'] > 0.009 && !in_array($final_data['payment_method'], $allowed_payment_methods, true)) {
        throw new Exception('طريقة الدفع المحددة غير مدعومة.');
    }
    if (empty($final_data['payment_method'])) {
        throw new Exception('يرجى اختيار طريقة الدفع قبل الموافقة.');
    }

    // --- NEW: Payment Method Server-Side Validation ---
    $customer_card_id = null; // Will store the actual card ID if using customer_card method
    if ($final_data['paid_amount'] > 0) {
        if ($final_data['payment_method'] === 'transfer' && empty($final_data['bank_account_id'])) {
            throw new Exception('يرجى اختيار الحساب البنكي عند استخدام طريقة التحويل البنكي ودفع مبلغ.');
        } elseif ($final_data['payment_method'] === 'customer_card') {
            if (empty($final_data['customer_card_number'])) {
                throw new Exception('يرجى إدخال رقم بطاقة العميل عند استخدام طريقة "بطاقة العميل" ودفع مبلغ.');
            }
            $card_check_stmt = $db->prepare("SELECT id, current_balance, customer_id FROM customer_cards WHERE card_number = ? AND status = 'active' FOR UPDATE");
            $card_check_stmt->execute([$final_data['customer_card_number']]);
            $card_data = $card_check_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$card_data) {
                throw new Exception('رقم بطاقة العميل المحدد غير صالح أو غير نشط.');
            }
            elseif ((int)$card_data['customer_id'] !== (int)$approval['customer_id']) {
                throw new Exception('بطاقة العميل هذه لا تنتمي للعميل المحدد للطلب.');
            }
            elseif ($final_data['paid_amount'] > $card_data['current_balance']) {
                throw new Exception('المبلغ المدفوع يتجاوز الرصيد المتاح في البطاقة.');
            } else {
                $customer_card_id = $card_data['id']; // Store the valid card ID
            }
        }
    }


    // --- 5. HANDLE PAYMENT PROOF EDIT/UPLOAD/DELETE ---
    // This logic handles a new proof upload, or deleting an existing one.
    $new_payment_proof_path_for_order = $approval['payment_proof_path']; // Default to existing

    if (isset($_FILES['new_payment_proof_image']) && $_FILES['new_payment_proof_image']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = '../../../uploads/payment_proofs/';
        if (!is_dir($upload_dir)) { mkdir($upload_dir, 0755, true); }
        
        $file_ext = pathinfo($_FILES['new_payment_proof_image']['name'], PATHINFO_EXTENSION);
        $new_filename = 'proof_' . $approval['customer_id'] . '_' . time() . '_upd.' . $file_ext;
        
        if (move_uploaded_file($_FILES['new_payment_proof_image']['tmp_name'], $upload_dir . $new_filename)) {
            $new_payment_proof_path_for_order = 'uploads/payment_proofs/' . $new_filename;
            $new_proof_absolute_path = $upload_dir . $new_filename;
        } else {
             throw new Exception('فشل رفع إيصال الدفع الجديد.');
        }
    } 
    elseif (isset($_POST['delete_payment_proof']) && $_POST['delete_payment_proof'] === 'on') {
        $new_payment_proof_path_for_order = null; // Mark as deleted for the new order
        $delete_old_proof_after_commit = !empty($approval['payment_proof_path']) ? realpath('../../../' . $approval['payment_proof_path']) : null;
    }

    // ===================================================================
    // START: FIX FOR ORDER NUMBER AND INVOICE NUMBER GENERATION
    // ===================================================================

    // Generate the final, sequential order number using our helper function
    $order_number = generateOrderNumber($db); // This returns an int, convert to string for DB if needed later

    // Construct the invoice number based on the desired format: inv-YYYY-NNNN
    $invoice_number_for_order = "inv-" . date('Y') . "-" . str_pad($order_number, 4, '0', STR_PAD_LEFT);

    // ===================================================================
    // END: FIX FOR ORDER NUMBER AND INVOICE NUMBER GENERATION
    // ===================================================================
    
    // --- 7. INSERT INTO customer_orders ---
    $order_stmt = $db->prepare("
        INSERT INTO customer_orders (
            order_number, customer_id, subtotal_amount, total_amount, tax_amount, final_amount,
            discount_type, discount_value, discount_amount, paid_amount, status, shipping_cost, expected_delivery_date, 
            notes, created_by, customer_type_id, customer_type_name, 
            automatic_discount_percentage, automatic_discount_amount, coupon_code, coupon_discount_amount, currency,
            invoice_number, shein_exchange_rate_sar_yer, shein_app_checkout_total_sar, shein_app_checkout_total_yer,
            shein_account_discount_sar, shein_account_discount_yer
        ) VALUES (
            :on, :cid, :sub_amt, :total_amt, :tax_amt, :final, :disc_type, :disc_val, :disc_amt, :paid, 'new', :ship, :exp_date,
            :notes, :uid, :ctid, :ctn, :adp, :ada, :cc, :cda, :curr,
            :inv_num, :shein_exchange_rate, :shein_app_checkout_total_sar, :shein_app_checkout_total_yer,
            :shein_account_discount_sar, :shein_account_discount_yer
        )
    ");
    $order_stmt->execute([
        ':on' => $order_number, 
        ':cid' => $approval['customer_id'], 
        ':sub_amt' => $subtotal_amount, 
        ':total_amt' => $total_amount_before_shipping, 
        ':tax_amt' => $tax_amount,
        ':final' => $final_amount, 
        ':disc_type' => (!empty($final_data['coupon_code']) ? 'coupon' : 'automatic'), 
        ':disc_val' => (!empty($final_data['coupon_code']) ? $final_data['coupon_discount_amount'] : $final_data['automatic_discount_percentage']), 
        ':disc_amt' => $total_discount_amount, 
        ':paid' => $final_data['paid_amount'], 
        ':ship' => $final_data['shipping_cost'], 
        ':exp_date' => $final_data['expected_delivery_date'], 
        ':notes' => $final_data['notes'], 
        ':uid' => $user_id, 
        ':ctid' => $final_data['customer_type_id'], 
        ':ctn' => $final_data['customer_type_name'], 
        ':adp' => $final_data['automatic_discount_percentage'], 
        ':ada' => $final_data['automatic_discount_amount'], 
        ':cc' => $final_data['coupon_code'], 
        ':cda' => $final_data['coupon_discount_amount'], // Ensure this is stored
        ':curr' => $approval['currency'],
        ':inv_num' => $invoice_number_for_order,
        ':shein_exchange_rate' => $approval['shein_exchange_rate_sar_yer'] ?? null,
        ':shein_app_checkout_total_sar' => $approval['shein_app_checkout_total_sar'] ?? null,
        ':shein_app_checkout_total_yer' => $approval['shein_app_checkout_total_yer'] ?? null,
        ':shein_account_discount_sar' => $approval['shein_account_discount_sar'] ?? null,
        ':shein_account_discount_yer' => $approval['shein_account_discount_yer'] ?? null
    ]);
    $order_id = $db->lastInsertId();

    $primary_order_link = '';
    $primary_additional_link = '';
    foreach ($final_data['items'] as $it) {
        if ($primary_order_link === '' && !empty(trim($it['product_link'] ?? ''))) {
            $primary_order_link = trim($it['product_link']);
        }
        if ($primary_additional_link === '' && !empty(trim($it['additional_link'] ?? ''))) {
            $primary_additional_link = trim($it['additional_link']);
        }
    }
    $db->prepare('UPDATE customer_orders SET order_link = ?, additional_link = ? WHERE id = ?')->execute([
        $primary_order_link !== '' ? $primary_order_link : null,
        $primary_additional_link !== '' ? $primary_additional_link : null,
        $order_id,
    ]);

    // --- 8. INSERT ORDER ITEMS ---
    $hasStoredSheinItems = array_reduce($storedApprovalItems, static function (bool $carry, array $row): bool {
        return $carry || !empty($row['shein_sku']);
    }, false);
    if (!$hasStoredSheinItems) {
        // Manual approval behavior remains unchanged.
        $db->prepare("DELETE FROM order_approval_items WHERE approval_id = ?")->execute([$approval_id]);
    }

    $item_stmt = $db->prepare("
        INSERT INTO order_items 
        (order_id, product_name, quantity, unit_price, total_price, notes, product_link, product_status) 
        VALUES (?, ?, ?, ?, ?, ?, ?, 'available')
    ");

    $approval_item_insert_stmt = $db->prepare("
        INSERT INTO order_approval_items 
        (approval_id, product_link, item_count, total, notes, additional_link) 
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $shein_item_stmt = $db->prepare("
        INSERT INTO order_items (
            order_id, product_name, shein_sku, shein_image_url, shein_color, shein_size,
            shein_details, shein_store_name, shein_short_note, unit_price_sar, shein_imported_unit_price_sar, shein_original_unit_price_sar, quantity, unit_price, total_price, notes, product_link, product_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'available')
    ");

    foreach ($final_data['items'] as $key => $item_data) {
        $qty = max(1, intval($item_data['item_count'] ?? 1));
        $total = floatval($item_data['total'] ?? 0);
        $unit_price = ($qty > 0) ? ($total / $qty) : 0;

        $prod_link_val = trim($item_data['product_link'] ?? '');
        $additional_link_val = trim($item_data['additional_link'] ?? ''); // NEW: Added additional link
        $item_notes = trim($item_data['notes'] ?? '');

        $storedItem = $storedApprovalItems[$key] ?? [];
        if (!empty($storedItem['shein_sku'])) {
            $product_name = trim((string)($storedItem['shein_product_name'] ?? '')) ?: 'SHEIN SKU ' . $storedItem['shein_sku'];
            $savedUnitYer = (float)($storedItem['unit_price_yer'] ?? 0);
            $unit_price = $savedUnitYer > 0 && abs(round($savedUnitYer * $qty, 2) - $total) < 0.011
                ? $savedUnitYer
                : ($qty > 0 ? round($total / $qty, 2) : 0);
            $shein_item_stmt->execute([
                $order_id,
                mb_substr($product_name, 0, 255, 'UTF-8'),
                $storedItem['shein_sku'],
                $storedItem['shein_image_url'] ?: null,
                $storedItem['shein_color'] ?: null,
                $storedItem['shein_size'] ?: null,
                $storedItem['shein_details'] ?: null,
                $storedItem['shein_store_name'] ?: null,
                $storedItem['shein_short_note'] ?: null,
                $storedItem['unit_price_sar'] ?? null,
                $storedItem['shein_imported_unit_price_sar'] ?? $storedItem['unit_price_sar'] ?? null,
                $storedItem['shein_original_unit_price_sar'] ?? null,
                $qty,
                $unit_price,
                round($total, 2),
                $item_notes,
                $prod_link_val
            ]);
            $db->prepare("UPDATE order_approval_items SET product_link = ?, item_count = ?, total = ?, notes = ?, additional_link = ? WHERE id = ? AND approval_id = ?")
                ->execute([$prod_link_val, $qty, round($total, 2), $item_notes, $additional_link_val, $storedItem['id'], $approval_id]);
            continue;
        }

        $product_name = (!empty($prod_link_val)) 
            ? $prod_link_val 
            : 'منتج #' . ($key + 1);

        // Insert ONE order_items row PER PHYSICAL UNIT (quantity = 1 each), the same
        // one-piece-per-row model used by the SHEIN import path in modules/orders/create.php.
        // This lets the SKU/sorting pages assign and track a distinct SKU per individual
        // piece instead of one SKU covering an entire multi-unit line.
        // Rounding note: unit_price * qty may not exactly equal $total due to division
        // rounding, so the last unit absorbs the remainder to keep the sum exact.
        $remaining_total = $total;
        for ($unit_index = 1; $unit_index <= $qty; $unit_index++) {
            $row_total = ($unit_index === $qty)
                ? round($remaining_total, 2)
                : round($unit_price, 2);
            $remaining_total -= $row_total;

            $item_stmt->execute([
                $order_id,
                $product_name,
                1, // quantity is always 1 per row now — see note above
                $unit_price,
                $row_total,
                $item_notes,
                $prod_link_val
            ]);
        }

        $approval_item_insert_stmt->execute([
            $approval_id,
            $prod_link_val,
            $qty,
            $total,
            $item_notes,
            $additional_link_val // NEW: Insert additional link
        ]);
    }
    
    // --- 9. IMAGE MANAGEMENT (Order Approval Images) ---
    // (This block is fine, no changes needed)
    $deleted_images_json = $_POST['deleted_images'] ?? '[]';
    $deleted_image_ids = json_decode($deleted_images_json, true);

    if (!empty($deleted_image_ids) && is_array($deleted_image_ids)) {
        foreach ($deleted_image_ids as $img_id) {
            $delete_stmt = $db->prepare("SELECT image_path FROM order_approvals_images WHERE id = ? AND approval_id = ?");
            $delete_stmt->execute([$img_id, $approval_id]);
            $image_to_delete = $delete_stmt->fetchColumn();

            if ($image_to_delete) {
                $full_path = '../../../' . $image_to_delete;
                $safe_project_root = realpath(__DIR__ . '/../../..');
                $safe_image_path = realpath($full_path);
                if ($safe_project_root && $safe_image_path && str_starts_with($safe_image_path, $safe_project_root . DIRECTORY_SEPARATOR)) {
                    $db->prepare("DELETE FROM order_approvals_images WHERE id = ? AND approval_id = ?")->execute([(int)$img_id, $approval_id]);
                    $delete_approval_image_paths[] = $safe_image_path;
                }
            }
        }
    }

    if (isset($_FILES['new_approval_images']) && is_array($_FILES['new_approval_images']['name'])) {
        $upload_dir_approval_images = '../../../uploads/order_approval_images/';
        if (!is_dir($upload_dir_approval_images)) { mkdir($upload_dir_approval_images, 0755, true); }
        
        $image_insert_stmt = $db->prepare("INSERT INTO order_approvals_images (approval_id, image_path, image_name, image_type, image_size, display_order) VALUES (?, ?, ?, ?, ?, ?)");

        foreach ($_FILES['new_approval_images']['name'] as $key => $filename) {
            if ($_FILES['new_approval_images']['error'][$key] === UPLOAD_ERR_OK) {
                $file_tmp = $_FILES['new_approval_images']['tmp_name'][$key];
                $file_type = $_FILES['new_approval_images']['type'][$key];
                $file_size = $_FILES['new_approval_images']['size'][$key];
                $file_ext = pathinfo($filename, PATHINFO_EXTENSION);
                $new_filename = 'approval_' . $approval_id . '_' . $customer['id'] . '_' . time() . '_' . $key . '.' . $file_ext;
                
                if (move_uploaded_file($file_tmp, $upload_dir_approval_images . $new_filename)) {
                    $new_approval_image_paths[] = $upload_dir_approval_images . $new_filename;
                    $image_insert_stmt->execute([$approval_id, 'uploads/order_approval_images/' . $new_filename, $filename, $file_type, $file_size, $key]);
                }
            }
        }
    }

    // --- 9a. IMAGE MIGRATION ---
    // (This block is fine, no changes needed)
    $approval_images_stmt = $db->prepare("SELECT * FROM order_approvals_images WHERE approval_id = ?");
    $approval_images_stmt->execute([$approval_id]);
    $approval_images_to_migrate = $approval_images_stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($approval_images_to_migrate)) {
        $source_dir_base = '../../../uploads/order_approval_images/'; 
        $destination_dir_base = '../../../uploads/orders/images/'; 
        $db_path_prefix = 'uploads/orders/images/';

        if (!is_dir($destination_dir_base)) { mkdir($destination_dir_base, 0755, true); }

        $order_image_stmt = $db->prepare("INSERT INTO order_images (order_id, image_path, image_name, image_type, image_size, display_order, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)");

        foreach ($approval_images_to_migrate as $image) {
            $original_file_name = basename($image['image_path']);
            $source_file = $source_dir_base . $original_file_name;
            
            $file_ext = pathinfo($original_file_name, PATHINFO_EXTENSION);
            $new_filename = 'order_' . $order_id . '_' . time() . '_' . $image['id'] . '.' . $file_ext;
            $destination_file = $destination_dir_base . $new_filename;
            
            if (file_exists($source_file) && rename($source_file, $destination_file)) {
                $migrated_order_image_paths[] = ['source' => $source_file, 'destination' => $destination_file];
                $order_image_stmt->execute([$order_id, $db_path_prefix . $new_filename, $image['image_name'], $image['image_type'], $image['image_size'], $image['display_order'], $user_id]);
                $db->prepare("DELETE FROM order_approvals_images WHERE id = ?")->execute([$image['id']]);
            } else {
                error_log("Approval Image Migration FAILED: Could not find or move file: " . $source_file);
                throw new Exception('تعذر نقل إحدى صور الطلب؛ تم إلغاء الاعتماد للحفاظ على الملفات المرتبطة.');
            }        }
    }

    // --- 10. CREATE INVOICE AND PAYMENT ---
    // Use the $invoice_number_for_order variable we generated earlier
    $generated_invoice_number = createInvoiceForOrder($db, $order_id, $user_id);
    if (!$generated_invoice_number) { throw new Exception("Failed to create the invoice record."); }

    $inv_id_stmt = $db->prepare("SELECT id FROM customer_invoices WHERE invoice_number = ?");
    $inv_id_stmt->execute([$generated_invoice_number]); // Use the returned invoice number
    $invoice_id = $inv_id_stmt->fetchColumn();
    if (!$invoice_id) { throw new Exception("Invoice ID retrieval failed after creation."); }
    
    if ($final_data['paid_amount'] > 0) {
        
        // ======================= Payment Number Generation FIX ==========================
        // This payment number generation is self-contained and seems to be working,
        // so we'll keep it here, but simplify the logic slightly to remove race condition attempts.
        $payment_number = 'PAY-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
        // Removed the loop as generateOrderNumber is already ensuring uniqueness for orders,
        // and this one is less critical for a primary key conflict if it's based on MAX.
        // If PAY-NNNNN can genuinely collide often, consider a more robust unique ID method.
        // ======================== Payment Number Generation FIX END ===========================
        
        $payment_stmt = $db->prepare("
            INSERT INTO customer_payments 
            (payment_number, invoice_id, customer_id, amount, currency, payment_date, payment_method, bank_account_id, customer_card_id, reference_number, notes, created_by, receipt_image_path) 
            VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, 'دفعة مقدمة عند الموافقة', ?, ?)
        ");
        $payment_stmt->execute([
            $payment_number, 
            $invoice_id, 
            $approval['customer_id'], 
            $final_data['paid_amount'], 
            $approval['currency'], 
            $final_data['payment_method'],
            $final_data['bank_account_id'],
            $customer_card_id,
            $final_data['reference_number'],
            $user_id, 
            $new_payment_proof_path_for_order // Use the potentially updated path
        ]);
        $payment_id = $db->lastInsertId();
        if ($final_data['payment_method'] === 'customer_card') {
            $db->prepare('UPDATE customer_payments SET review_status = \'reviewed\', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?')
                ->execute([$user_id, $payment_id]);
        }

        // NEW: Update Customer Card Balance and Log Transaction
        if ($final_data['payment_method'] === 'customer_card' && !empty($customer_card_id)) {
            $card_debit = $db->prepare("UPDATE customer_cards SET current_balance = current_balance - ? WHERE id = ? AND status = 'active' AND current_balance >= ?");
            $card_debit->execute([$final_data['paid_amount'], $customer_card_id, $final_data['paid_amount']]);
            if ($card_debit->rowCount() !== 1) {
                throw new Exception('رصيد بطاقة العميل لم يعد كافياً لإتمام الموافقة.');
            }
            
            $db->prepare("INSERT INTO customer_card_transactions (card_id, transaction_type, amount, description, reference_id, created_by) VALUES (?, 'spend', ?, ?, ?, ?)")
               ->execute([$customer_card_id, $final_data['paid_amount'], 'استخدام للدفعة رقم ' . $payment_number . ' (لطلب رقم ' . $order_number . ')', $payment_id, $user_id]);

            $card_balance_check = $db->prepare("SELECT current_balance FROM customer_cards WHERE id = ?");
            $card_balance_check->execute([$customer_card_id]);
            if (($card_balance_check->fetchColumn() ?? 0) <= 0.01) {
                $db->prepare("UPDATE customer_cards SET status = 'inactive' WHERE id = ?")->execute([$customer_card_id]);
            }
        }
        // --- UPDATE INVOICE PAID AMOUNT AND STATUS ---
        // Fetch current invoice total and update paid amount
        $db->prepare("UPDATE customer_invoices SET paid_amount = (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE invoice_id = ?), remaining_amount = GREATEST(0, total_amount - (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE invoice_id = ?)), updated_at = NOW() WHERE id = ?")
            ->execute([$invoice_id, $invoice_id, $invoice_id]);
        $invoice_state = $db->prepare('SELECT total_amount, paid_amount FROM customer_invoices WHERE id = ?');
        $invoice_state->execute([$invoice_id]);
        $invoice_row = $invoice_state->fetch(PDO::FETCH_ASSOC);
        $current_invoice_total = (float)$invoice_row['total_amount'];
        $total_paid_on_invoice = (float)$invoice_row['paid_amount'];
        
        $new_invoice_status = 'pending';
        if ($total_paid_on_invoice >= $current_invoice_total - 0.01) { // Use a small tolerance for float comparison
            $new_invoice_status = 'paid';
        } elseif ($total_paid_on_invoice > 0) {
            $new_invoice_status = 'partially_paid';
        }
        $db->prepare("UPDATE customer_invoices SET status = ? WHERE id = ?")->execute([$new_invoice_status, $invoice_id]);
    }
    
    // --- 11. ACCOUNTING ENTRIES ---
    $ar_account_id = get_accounting_setting($db, 'default_accounts_receivable_id');
    $sales_account_id = get_accounting_setting($db, 'default_sales_revenue_id');
    $shipping_account_id = get_accounting_setting($db, 'default_shipping_revenue_id');
    $discount_account_id = get_accounting_setting($db, 'default_sales_discount_id');
    $tax_payable_id = get_accounting_setting($db, 'default_vat_payable_id');
    $cash_account_id = get_accounting_setting($db, 'default_cash_account_id');
    $customer_deposit_liability_id = get_accounting_setting($db, 'default_customer_deposit_liability_id'); // NEW

    if (empty($ar_account_id) || empty($sales_account_id)
        || ($total_discount_amount > 0 && empty($discount_account_id))
        || ($final_data['shipping_cost'] > 0 && empty($shipping_account_id))
        || ($final_data['paid_amount'] > 0 && $final_data['payment_method'] === 'customer_card' && empty($customer_deposit_liability_id))) {
        throw new Exception('إعدادات حسابات العملاء والمبيعات والخصومات والشحن غير مكتملة؛ لم تتم الموافقة على الطلب.');
    }
    if ($final_data['paid_amount'] > 0 && $final_data['payment_method'] === 'customer_card'
        && get_account_type($db, (int)$customer_deposit_liability_id) !== 'liability') {
        throw new Exception('حساب أرصدة العملاء المرتبطة بالبطاقات غير مضبوط كحساب التزام.');
    }
    {
        // Journal entry for the order itself (Revenue, AR, Discounts, Shipping)
        $order_entry_items = [
            ['account_id' => $ar_account_id, 'type' => 'debit', 'amount' => max(0, $final_amount - $final_data['paid_amount'])],
            ['account_id' => $sales_account_id, 'type' => 'credit', 'amount' => $subtotal_amount]
        ];
        if ($total_discount_amount > 0 && $discount_account_id) { $order_entry_items[] = ['account_id' => $discount_account_id, 'type' => 'debit', 'amount' => $total_discount_amount]; }
        if ($final_data['shipping_cost'] > 0 && $shipping_account_id) { $order_entry_items[] = ['account_id' => $shipping_account_id, 'type' => 'credit', 'amount' => $final_data['shipping_cost']]; }
        if ($tax_amount > 0) {
            if (empty($tax_payable_id) || get_account_type($db, (int)$tax_payable_id) !== 'liability') {
                throw new Exception('اربط حساب ضريبة المبيعات قبل الموافقة على طلب خاضع للضريبة.');
            }
            $order_entry_items[] = ['account_id' => (int)$tax_payable_id, 'type' => 'credit', 'amount' => $tax_amount];
        }
        
        create_journal_entry($db, date('Y-m-d'), "إيراد الطلب رقم " . $order_number, $order_entry_items, 'orders', $order_id, $user_id);
        $db->prepare('UPDATE order_approvals SET final_order_id = ? WHERE id = ?')->execute([$order_id, $approval_id]);

        if ($final_data['paid_amount'] > 0 && isset($payment_id)) {
            $db->prepare('UPDATE customer_orders SET paid_amount = ? WHERE id = ?')->execute([$final_data['paid_amount'], $order_id]);
        }
        
        // Journal entry for the initial payment, if any
        if ($final_data['paid_amount'] > 0 && isset($payment_id)) {
            $payment_receiving_account_id = null;
            $payment_bank = null;
            if ($final_data['payment_method'] === 'transfer' && !empty($final_data['bank_account_id'])) {
                $bank_stmt = $db->prepare("SELECT id, account_id, currency, current_balance FROM bank_accounts WHERE id = ? AND is_active = 1 FOR UPDATE");
                $bank_stmt->execute([$final_data['bank_account_id']]);
                $payment_bank = $bank_stmt->fetch(PDO::FETCH_ASSOC);
                if (!$payment_bank || strtoupper((string)$payment_bank['currency']) !== strtoupper((string)$approval['currency'])) {
                    throw new Exception('حساب البنك المحدد غير نشط أو لا يطابق عملة الطلب.');
                }
                $payment_receiving_account_id = $payment_bank['account_id'];
            } elseif ($final_data['payment_method'] === 'cash') {
                $payment_receiving_account_id = $cash_account_id;
            } elseif ($final_data['payment_method'] === 'customer_card') {
                $payment_receiving_account_id = $customer_deposit_liability_id;
            }

            if (!empty($payment_receiving_account_id) || ($final_data['payment_method'] === 'customer_card' && !empty($customer_deposit_liability_id))) {
                if ($final_data['payment_method'] === 'customer_card') $payment_receiving_account_id = $customer_deposit_liability_id;
                $payment_entry_items = [];
                if ($final_data['payment_method'] === 'customer_card') {
                    // Debit: Customer Deposit Liability (reduces liability)
                    // Credit: Accounts Receivable (reduces customer debt)
                    $payment_entry_items = [
                        ['account_id' => $payment_receiving_account_id, 'type' => 'debit', 'amount' => $final_data['paid_amount']], // Debit Liability
                        ['account_id' => $ar_account_id, 'type' => 'credit', 'amount' => $final_data['paid_amount']],      // Credit AR
                    ];
                } else {
                    // Debit: Cash/Bank (money came in)
                    // Credit: Accounts Receivable (customer debt decreased)
                    $payment_entry_items = [
                        ['account_id' => $payment_receiving_account_id, 'type' => 'debit', 'amount' => $final_data['paid_amount']],
                        ['account_id' => $ar_account_id, 'type' => 'credit', 'amount' => $final_data['paid_amount']],
                    ];
                }
                create_journal_entry($db, date('Y-m-d'), "تحصيل دفعة للطلب رقم " . $order_number . " (بطريقة " . $final_data['payment_method'] . ")", $payment_entry_items, 'payments', $payment_id, $user_id);
                if ($payment_bank) {
                    $balance_before = (float)$payment_bank['current_balance'];
                    $db->prepare('UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?')
                        ->execute([$final_data['paid_amount'], $payment_bank['id']]);
                    $bank_balance = $db->prepare('SELECT current_balance FROM bank_accounts WHERE id = ?');
                    $bank_balance->execute([$payment_bank['id']]);
                    $balance_after = (float)$bank_balance->fetchColumn();
                    $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, 'deposit', ?, ?, ?, ?, ?)")
                        ->execute([$payment_bank['id'], $final_data['paid_amount'], $balance_before, $balance_after, 'دفعة أولية لطلب ' . $order_number, $user_id]);
                } elseif ($final_data['payment_method'] === 'cash') {
                    $cash_box = $db->prepare("SELECT id FROM bank_accounts WHERE bank_name = 'الصندوق' AND is_active = 1 ORDER BY id LIMIT 1 FOR UPDATE");
                    $cash_box->execute();
                    $cash_box_id = (int)$cash_box->fetchColumn();
                    if ($cash_box_id > 0) $db->prepare('UPDATE bank_accounts SET current_balance = COALESCE(current_balance, 0) + ? WHERE id = ?')->execute([$final_data['paid_amount'], $cash_box_id]);
                    $db->prepare("INSERT INTO cash_transactions (amount, type, description, created_by) VALUES (?, 'in', ?, ?)")
                        ->execute([$final_data['paid_amount'], 'دفعة أولية لطلب ' . $order_number, $user_id]);
                }
            } else {
                throw new Exception('تعذر تحديد حساب استلام الدفعة؛ لم تتم الموافقة على الطلب.');
            }
        }
    }
    
    // --- 12. UPDATE APPROVAL & HISTORY ---
    $db->prepare("UPDATE order_approvals SET status = 'approved', approved_by = ?, approved_at = NOW(), final_order_id = ?, notes = ?, admin_notes = ?, shipping_cost = ?, expected_delivery_date = ?, coupon_code = ?, paid_amount = ?, automatic_discount_percentage = ?, automatic_discount_amount = ?, coupon_discount_amount = ?, payment_proof_path = ? WHERE id = ? AND status = 'pending'")->execute([
        $user_id, 
        $order_id, 
        $final_data['notes'], 
        $admin_notes, // تم إضافة حقل ملاحظات الإدارة هنا
        $final_data['shipping_cost'], 
        $final_data['expected_delivery_date'], 
        $final_data['coupon_code'], 
        $final_data['paid_amount'], 
        $final_data['automatic_discount_percentage'], 
        $final_data['automatic_discount_amount'], 
        $final_data['coupon_discount_amount'], 
        $new_payment_proof_path_for_order, // Use the path that was updated or kept
        $approval_id
    ]);
    
    $db->prepare("INSERT INTO order_status_history (order_id, status, notes, created_by) VALUES (?, 'new', 'تمت الموافقة على الطلب وتحويله لسجل دائم', ?)")->execute([$order_id, $user_id]);
    $db->prepare("UPDATE notifications SET is_read = 1 WHERE related_id = ? AND related_table = 'order_approvals'")->execute([$approval_id]);

    // 13. Create customer notification records for selected contacts
    $selected_numbers = [];
    $uses_contact_picker = !empty($_POST['whatsapp_contacts_form']);
    $posted_contacts = (isset($_POST['whatsapp_contacts']) && is_array($_POST['whatsapp_contacts'])) ? $_POST['whatsapp_contacts'] : [];

    if ($uses_contact_picker) {
        foreach ($posted_contacts as $c) {
            $c = trim((string) $c);
            if ($c === 'mobile' && !empty($customer['mobile_number'])) {
                $selected_numbers[] = trim($customer['mobile_number']);
            }
            if ($c === 'whatsapp' && !empty($customer['whatsapp_number'])) {
                $selected_numbers[] = trim($customer['whatsapp_number']);
            }
        }
    } elseif (!empty($_POST['whatsapp_contact']) && $_POST['whatsapp_contact'] === '2' && !empty($customer['whatsapp_number'])) {
        $selected_numbers[] = trim($customer['whatsapp_number']);
    } elseif (!empty($_POST['whatsapp_contact']) && $_POST['whatsapp_contact'] === '1' && !empty($customer['mobile_number'])) {
        $selected_numbers[] = trim($customer['mobile_number']);
    } elseif (!$uses_contact_picker && !empty($customer['mobile_number'])) {
        $selected_numbers[] = trim($customer['mobile_number']);
    }
    $selected_numbers = array_values(array_unique(array_filter($selected_numbers)));

    if (!empty($selected_numbers)) {
        $notif_stmt = $db->prepare("
            INSERT INTO notifications (customer_id, related_id, related_table, message, is_read, created_at)
            VALUES (?, ?, 'order_approvals', ?, 0, NOW())
        ");
        $notif_message = 'عزيزي ' . ($customer['name'] ?? 'العميل') . '، نود إبلاغك بأنه تمت الموافقة على طلبك #' . $approval_id . ' (رقم الطلب: ' . $order_number . ')';
        foreach ($selected_numbers as $num) {
            $notif_stmt->execute([$customer['id'] ?? null, $approval_id, $notif_message . ' - رقم التواصل: ' . $num]);
        }
    }

    // COMMIT
    if ($db->inTransaction()) { $db->commit(); }
    if (!empty($delete_old_proof_after_commit) && is_file($delete_old_proof_after_commit)) {
        $project_root = realpath(__DIR__ . '/../../..');
        if ($project_root && str_starts_with($delete_old_proof_after_commit, $project_root . DIRECTORY_SEPARATOR)) {
            @unlink($delete_old_proof_after_commit);
        }
    }
    if (!empty($new_proof_absolute_path) && !empty($approval['payment_proof_path'])) {
        $project_root = realpath(__DIR__ . '/../../..');
        $old_proof = realpath('../../../' . $approval['payment_proof_path']);
        if ($project_root && $old_proof && str_starts_with($old_proof, $project_root . DIRECTORY_SEPARATOR)) @unlink($old_proof);
    }
    foreach (($delete_approval_image_paths ?? []) as $path) {
        if (is_file($path)) @unlink($path);
    }
    foreach ($migrated_order_image_paths as $migrated_image) {
        if (!empty($migrated_image['source']) && !empty($migrated_image['destination'])
            && is_file($migrated_image['destination']) && !file_exists($migrated_image['source'])) {
            @unlink($migrated_image['source']);
        }
    }

    // Build WhatsApp message and redirect with WA send option (matching rejection flow)
    $currency_symbol = in_array(strtoupper((string)($approval['currency'] ?? 'YER')), ['YER', 'SAR'], true)
        ? strtoupper((string)($approval['currency'] ?? 'YER'))
        : 'YER';
    $wa_message = 'عزيزي ' . ($customer['name'] ?? 'العميل') . '،' . "\n"
        . 'تمت الموافقة على طلبك بنجاح واعتماده برقم: ' . $order_number . "\n"
        . 'إجمالي المبلغ: ' . number_format($final_amount, 2) . ' ' . $currency_symbol . "\n";
    if ($final_data['paid_amount'] > 0) {
        $wa_message .= 'المبلغ المدفوع: ' . number_format($final_data['paid_amount'], 2) . ' ' . $currency_symbol . "\n";
        $remaining = max(0, $final_amount - $final_data['paid_amount']);
        if ($remaining > 0) {
            $wa_message .= 'المبلغ المتبقي: ' . number_format($remaining, 2) . ' ' . $currency_symbol . "\n";
        }
    }
    $wa_message .= 'شكراً لتسوقكم معنا!';
    $wa_phones = $selected_numbers;

    if (!empty($wa_phones)) {
        $_SESSION['whatsapp_pending'] = [
            'phones'  => $wa_phones,
            'message' => $wa_message,
            'label'   => 'إشعار اعتماد الطلب #' . $order_number,
        ];
    }

    $_SESSION['success_message'] = 'تمت الموافقة بنجاح. تم إنشاء الطلب النهائي رقم: ' . $order_number . (!empty($wa_phones) ? ' يرجى إرسال إشعار الواتساب للعميل.' : '');
    header('Location: ../approvals.php');
    exit();

} catch (Exception $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    if (!empty($new_proof_absolute_path) && is_file($new_proof_absolute_path)) {
        $project_root = realpath(__DIR__ . '/../../..');
        $uploaded_path = realpath($new_proof_absolute_path);
        if ($project_root && $uploaded_path && str_starts_with($uploaded_path, $project_root . DIRECTORY_SEPARATOR)) @unlink($uploaded_path);
    }
    foreach ($new_approval_image_paths as $path) {
        if (!is_file($path)) continue;
        $project_root = realpath(__DIR__ . '/../../..');
        $uploaded_path = realpath($path);
        if ($project_root && $uploaded_path && str_starts_with($uploaded_path, $project_root . DIRECTORY_SEPARATOR)) @unlink($uploaded_path);
    }
    foreach ($migrated_order_image_paths as $migrated_image) {
        $source = $migrated_image['source'] ?? '';
        $destination = $migrated_image['destination'] ?? '';
        if ($source === '' || $destination === '' || !is_file($destination)) continue;
        $project_root = realpath(__DIR__ . '/../../..');
        $source_real = realpath($source);
        $destination_real = realpath($destination);
        if ($project_root && $source_real && $destination_real
            && str_starts_with($source_real, $project_root . DIRECTORY_SEPARATOR)
            && str_starts_with($destination_real, $project_root . DIRECTORY_SEPARATOR)) {
            @rename($destination_real, $source_real);
        }
    }
    error_log("Approval Error for ID $approval_id: " . $e->getMessage());
    $_SESSION['error_message'] = 'فشل إجراء الموافقة: ' . $e->getMessage();
    header('Location: ../view_approval.php?id=' . $approval_id);
    exit();
}
