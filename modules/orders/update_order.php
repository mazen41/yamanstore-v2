<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/order_accounting_helpers.php';
require_once '../../includes/auto_generate_helpers.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
yaman_csrf_require_post();
yaman_setup_gate_response($db, true);
if (!hasPermission($_SESSION['user_id'], 'orders', 'edit')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'ليس لديك صلاحية تعديل الطلبات']);
    exit;
}
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

try {
    $order_id = intval($_POST['order_id'] ?? 0);
    if (!$order_id) throw new Exception('Order ID required');

    $customer_name = trim(strip_tags($_POST['customer_name'] ?? ''));
    $customer_phone = trim(strip_tags($_POST['customer_phone'] ?? ''));
    $customer_phone = preg_replace('/[^0-9+\-\s]/', '', $customer_phone);
    $customer_address = trim(strip_tags($_POST['customer_address'] ?? ''));

    $db->beginTransaction();
    
    $stmt = $db->prepare("SELECT * FROM customer_orders WHERE id = ? FOR UPDATE");
    $stmt->execute([$order_id]);
    $order_before = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order_before) throw new Exception('الطلب غير موجود.');
    $customer_id = (int)$order_before['customer_id'];
    
    if ($customer_id) {
        $stmt = $db->prepare("UPDATE customers SET name = ?, phone = ?, address = ? WHERE id = ?");
        $stmt->execute([$customer_name, $customer_phone, $customer_address, $customer_id]);
    }

    $db->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$order_id]);

    $subtotal = 0;
    $items_saved = 0;

    if (isset($_POST['items']) && is_array($_POST['items'])) {
        foreach ($_POST['items'] as $i => $item) {
            $product_id = intval($item['product_id'] ?? 0);
            $product_name = trim(strip_tags($item['product_name'] ?? 'منتج'));
            
            // إذا كان product_id = 0، إنشاء منتج جديد
            if ($product_id == 0 && !empty($product_name)) {
                $stmt = $db->prepare("INSERT INTO products (name, product_code, selling_price, is_active) VALUES (?, ?, ?, 1)");
                $code = 'PROD-' . time() . '-' . rand(100, 999);
                $price = floatval(str_replace([',', ' ', 'ر.س'], '', $item['price'] ?? 0));
                $stmt->execute([$product_name, $code, $price]);
                $product_id = $db->lastInsertId();
            }
            
            if (empty($product_name) && $product_id > 0) {
                $stmt = $db->prepare("SELECT name FROM products WHERE id = ?");
                $stmt->execute([$product_id]);
                $prod = $stmt->fetch();
                $product_name = $prod ? $prod['name'] : 'منتج #' . $product_id;
            }
            
            $quantity = max(1, intval($item['quantity'] ?? 1));
            $unit_price = floatval(str_replace([',', ' ', 'ر.س'], '', $item['price'] ?? 0));
            $total_price = $quantity * $unit_price;
            
            if ($unit_price > 0) {
                $stmt = $db->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$order_id, $product_id, $product_name, $quantity, $unit_price, $total_price]);
                $subtotal += $total_price;
                $items_saved++;
            }
        }
    }

    if (isset($_POST['new_items']) && is_array($_POST['new_items'])) {
        foreach ($_POST['new_items'] as $i => $item) {
            $product_name = trim(strip_tags($item['product_name'] ?? ''));
            if (empty($product_name)) continue;
            
            // إنشاء منتج جديد
            $quantity = max(1, intval($item['quantity'] ?? 1));
            $unit_price = floatval(str_replace([',', ' ', 'ر.س'], '', $item['price'] ?? 0));
            
            $stmt = $db->prepare("INSERT INTO products (name, product_code, selling_price, is_active) VALUES (?, ?, ?, 1)");
            $code = 'PROD-' . time() . '-' . rand(100, 999);
            $stmt->execute([$product_name, $code, $unit_price]);
            $product_id = $db->lastInsertId();
            
            $total_price = $quantity * $unit_price;
            
            if ($unit_price > 0) {
                $stmt = $db->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$order_id, $product_id, $product_name, $quantity, $unit_price, $total_price]);
                $subtotal += $total_price;
                $items_saved++;
            }
        }
    }

    if ($items_saved == 0) {
        throw new Exception('يجب إضافة منتج واحد على الأقل');
    }

    $damaged_discount = floatval($_POST['damaged_discount'] ?? 0);
    $additional_discount = floatval($_POST['additional_discount'] ?? 0);
    $shipping_cost = floatval($_POST['shipping_cost'] ?? 0);
    if (!is_finite($damaged_discount) || !is_finite($additional_discount) || !is_finite($shipping_cost) || $damaged_discount < 0 || $additional_discount < 0 || $shipping_cost < 0 || $damaged_discount + $additional_discount > $subtotal) {
        throw new Exception('قيمة الخصم أو الشحن غير صالحة.');
    }
    $tax_rate = 0.0;
    try {
        $tax_rate_stmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tax_rate' LIMIT 1");
        $tax_rate = max(0.0, min(100.0, (float)$tax_rate_stmt->fetchColumn()));
    } catch (PDOException $taxSettingError) {
        error_log('Could not load tax rate in legacy order update: ' . $taxSettingError->getMessage());
    }
    $taxable_amount = max(0, $subtotal - $damaged_discount - $additional_discount + $shipping_cost);
    $tax_amount = round($taxable_amount * ($tax_rate / 100), 2);
    $final_amount = $taxable_amount + $tax_amount;
    if ($final_amount + 0.009 < (float)($order_before['paid_amount'] ?? 0)) {
        throw new Exception('لا يمكن خفض إجمالي الطلب عن المبلغ المدفوع.');
    }
    if (abs($final_amount - (float)($order_before['final_amount'] ?? 0)) > 0.009 && (float)($order_before['paid_amount'] ?? 0) > 0.009) {
        throw new Exception('لا يمكن تعديل إجمالي طلب عليه دفعات؛ استخدم إجراء تسوية أو إشعار دائن.');
    }

    $net_total = max(0, $subtotal - $damaged_discount - $additional_discount);
    $stmt = $db->prepare("UPDATE customer_orders SET subtotal = ?, subtotal_amount = ?, discount_amount = ?, additional_discount = ?, tax_amount = ?, shipping_cost = ?, final_amount = ?, total_amount = ?, notes = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$subtotal, $subtotal, $damaged_discount, $additional_discount, $tax_amount, $shipping_cost, $final_amount, $net_total, $_POST['notes'] ?? '', $order_id]);

    $orderIsCancelled = yaman_order_is_cancelled($order_before);
    if (!$orderIsCancelled) {
        yaman_reverse_active_order_cogs($db,$order_id,date('Y-m-d'),'عكس تكلفة المبيعات لتعديل الطلب رقم ' . ($order_before['order_number'] ?? $order_id),(int)$_SESSION['user_id']);
        yaman_reverse_order_revenue($db, $order_id, date('Y-m-d'), 'عكس القيد السابق لتعديل الطلب رقم ' . ($order_before['order_number'] ?? $order_id), (int)$_SESSION['user_id']);
    }
    $ar = get_accounting_setting($db, 'default_accounts_receivable_id');
    $sales = get_accounting_setting($db, 'default_sales_revenue_id');
    $discount = get_accounting_setting($db, 'default_sales_discount_id');
    $shipping = get_accounting_setting($db, 'default_shipping_revenue_id');
    $vat = get_accounting_setting($db, 'default_vat_payable_id');
    if (empty($ar) || empty($sales) || ($damaged_discount + $additional_discount > 0 && empty($discount)) || ($shipping_cost > 0 && empty($shipping)) || ($tax_amount > 0 && empty($vat))) {
        throw new Exception('إعدادات الحسابات غير مكتملة لتسجيل تعديل الطلب.');
    }
    $journal_items = [
        ['account_id' => (int)$ar, 'type' => 'debit', 'amount' => $final_amount],
        ['account_id' => (int)$sales, 'type' => 'credit', 'amount' => $subtotal],
    ];
    if ($damaged_discount + $additional_discount > 0) $journal_items[] = ['account_id' => (int)$discount, 'type' => 'debit', 'amount' => $damaged_discount + $additional_discount];
    if ($shipping_cost > 0) $journal_items[] = ['account_id' => (int)$shipping, 'type' => 'credit', 'amount' => $shipping_cost];
    if ($tax_amount > 0) $journal_items[] = ['account_id' => (int)$vat, 'type' => 'credit', 'amount' => $tax_amount];
    if (!$orderIsCancelled) {
        create_journal_entry($db, date('Y-m-d'), 'تعديل إيراد الطلب رقم ' . ($order_before['order_number'] ?? $order_id), $journal_items, 'orders', $order_id, (int)$_SESSION['user_id']);
        $costOrder=array_merge($order_before,['final_amount'=>$final_amount]);
        yaman_post_order_cogs($db,$costOrder,(int)$_SESSION['user_id']);
    }

    $invoice_base = $net_total + $shipping_cost;
    $invoice_check = $db->prepare('SELECT id FROM customer_invoices WHERE order_id = ? LIMIT 1');
    $invoice_check->execute([$order_id]);
    if ($invoice_check->fetchColumn()) {
        $db->prepare("UPDATE customer_invoices SET amount = ?, tax_amount = ?, total_amount = ?, updated_at = NOW() WHERE order_id = ?")
           ->execute([$invoice_base, $tax_amount, $final_amount, $order_id]);
    } elseif (!createInvoiceForOrder($db, $order_id, (int)$_SESSION['user_id'])) {
        throw new Exception('تعذر تحديث فاتورة الطلب.');
    }

    $db->commit();
    echo json_encode([
        'success' => true, 
        'message' => 'تم حفظ التعديلات بنجاح (' . $items_saved . ' منتج)',
        'items_saved' => $items_saved,
        'final_amount' => $final_amount
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
