<?php
/**
 * Auto-create invoice for order
 * This script automatically generates an invoice when an order is created or updated
 */

session_start();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/auto_generate_helpers.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    yaman_csrf_require_post();
    if (!hasPermission($_SESSION['user_id'], 'orders', 'edit')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية إنشاء فواتير الطلبات.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $orderId = $_POST['order_id'] ?? null;
    
    if (!$orderId) {
        echo json_encode(['success' => false, 'message' => 'رقم الطلب مطلوب']);
        exit();
    }
    
    try {
        $invoiceNumber = getOrCreateInvoiceForOrder($db, $orderId, $_SESSION['user_id']);
        
        if ($invoiceNumber) {
            echo json_encode([
                'success' => true,
                'message' => 'تم إنشاء الفاتورة بنجاح',
                'invoice_number' => $invoiceNumber
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'فشل إنشاء الفاتورة'
            ]);
        }
        
    } catch (Exception $e) {
        error_log('Automatic order invoice creation failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'تعذر إنشاء الفاتورة حالياً.'
        ]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'طريقة غير صحيحة']);
}
?>
