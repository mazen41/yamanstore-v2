<?php
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/csrf.php';
yaman_csrf_require_post();
yaman_setup_gate_response($db, true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hasPermission($_SESSION['user_id'], 'shipping', 'delete')) {
    http_response_code($_SERVER['REQUEST_METHOD'] !== 'POST' ? 405 : 403);
    exit('ليس لديك صلاحية إلغاء الشحنات.');
}
$id = filter_input(INPUT_POST, 'shipment_id', FILTER_VALIDATE_INT);
try {
    if (!$id) throw new RuntimeException('رقم الشحنة غير صالح.');
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT shipment_number, status FROM shipments WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $shipment = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$shipment) throw new RuntimeException('الشحنة غير موجودة.');
    if ($shipment['status'] !== 'cancelled') {
        $reversal_id = reverse_latest_journal_entry_by_source($db, 'shipping', $id, date('Y-m-d'), 'عكس مصروف الشحنة ' . $shipment['shipment_number'], (int)$_SESSION['user_id']);
        if (!$reversal_id) throw new RuntimeException('لا يوجد قيد محاسبي سابق لعكسه؛ لم يتم إلغاء الشحنة.');
        $db->prepare("UPDATE shipments SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$id]);
        $db->prepare("INSERT INTO shipment_tracking (shipment_id, status, description, occurred_at) VALUES (?, 'cancelled', 'تم إلغاء الشحنة مع الاحتفاظ بسجلها', NOW())")->execute([$id]);
        $orders = $db->prepare('SELECT order_id, order_source FROM shipment_orders WHERE shipment_id = ?');
        $orders->execute([$id]);
        foreach ($orders->fetchAll(PDO::FETCH_ASSOC) as $linkedOrder) {
            if ($linkedOrder['order_source'] === 'shop') {
                $db->prepare("UPDATE shop_orders SET shipping_status = 'ملغي' WHERE id = ?")->execute([(int)$linkedOrder['order_id']]);
            } else {
                $db->prepare("UPDATE customer_orders SET shipping_status = 'cancelled' WHERE id = ?")->execute([(int)$linkedOrder['order_id']]);
            }
        }
    }
    $db->commit();
    $_SESSION['success_message'] = 'تم إلغاء الشحنة مع الاحتفاظ بسجلها وعكس القيد.';
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('shipment cancellation failed: ' . $e->getMessage());
    $_SESSION['error_message'] = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر إلغاء الشحنة. راجع سجل الأخطاء.';
}
header('Location: index.php');
exit();
