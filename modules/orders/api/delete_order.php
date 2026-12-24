<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once '../../../config/database.php';
require_once '../../../includes/check_permissions.php';
require_once '../../../includes/order_credit_transfer_helpers.php';
require_once '../../../includes/csrf.php';
yaman_csrf_require_post();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['success'=>false,'message'=>'طريقة الطلب غير مسموحة']); exit; }
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1) { http_response_code(401); echo json_encode(['success'=>false,'message'=>'يرجى تسجيل الدخول']); exit; }
if (!hasPermission($userId, 'orders', 'delete')) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'ليس لديك صلاحية حذف الطلبات']); exit; }

function yaman_table_exists(PDO $db, string $table): bool {
    $stmt=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $stmt->execute([$table]); return (int)$stmt->fetchColumn()>0;
}
function yaman_delete_by_order(PDO $db, string $table, int $orderId): void {
    if (!preg_match('/^[a-z_]+$/', $table) || !yaman_table_exists($db,$table)) return;
    $column=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=\'order_id\'');
    $column->execute([$table]); if ((int)$column->fetchColumn()===0) return;
    $db->prepare("DELETE FROM `{$table}` WHERE order_id=?")->execute([$orderId]);
}

$input=json_decode(file_get_contents('php://input'),true)?:[];
$orderId=(int)($input['order_id']??0);
if ($orderId<1) { http_response_code(422); echo json_encode(['success'=>false,'message'=>'معرف الطلب غير صالح']); exit; }
try {
    $db->beginTransaction();
    $stmt=$db->prepare('SELECT o.*,c.name AS customer_name FROM customer_orders o LEFT JOIN customers c ON c.id=o.customer_id WHERE o.id=? FOR UPDATE');
    $stmt->execute([$orderId]); $order=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) { $db->commit(); echo json_encode(['success'=>true,'message'=>'الطلب غير موجود أو تم حذفه']); exit; }
    $status=strtolower(trim((string)$order['status']));
    $restoredTransfers = yaman_reverse_outgoing_order_transfers($db, $orderId, 'عكس ترحيل رصيد لحذف الطلب #' . ($order['order_number'] ?? $orderId), $userId);
    if ($restoredTransfers > 0) {
        $order['paid_amount'] = round((float)$order['paid_amount'] + $restoredTransfers, 2);
    }
    $paymentCount = 0;
    foreach (['order_payments'=>['order_id'], 'payments'=>['order_id','customer_order_id'], 'customer_payments'=>['order_id','customer_order_id'], 'collections'=>['order_id','customer_order_id'], 'customer_collections'=>['order_id','customer_order_id']] as $table=>$candidateColumns) {
        if (!yaman_table_exists($db,$table)) continue;
        foreach ($candidateColumns as $columnName) {
            $column=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
            $column->execute([$table,$columnName]);
            if ((int)$column->fetchColumn()===0) continue;
            $payment=$db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$columnName}`=? FOR UPDATE");
            $payment->execute([$orderId]);
            $paymentCount+=(int)$payment->fetchColumn();
        }
    }
    $invoiceIds=$db->prepare('SELECT id FROM customer_invoices WHERE order_id=? FOR UPDATE'); $invoiceIds->execute([$orderId]); $ids=array_map('intval',$invoiceIds->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        foreach (['payments','customer_payments'] as $table) {
            if (!yaman_table_exists($db,$table)) continue;
            $column=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=\'invoice_id\'');
            $column->execute([$table]);
            if ((int)$column->fetchColumn()===0) continue;
            $paymentRows=$db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE invoice_id IN ({$marks}) FOR UPDATE");
            $paymentRows->execute($ids); $paymentCount+=(int)$paymentRows->fetchColumn();
        }
    }
    yaman_delete_by_order($db,'customer_refund_allocations',$orderId);

    // Legacy orders_cogs entries are deliberately NOT deleted: deleting an
    // order must change nothing in 5000/1300 (cost sits at basket purchase).
    $journal=$db->prepare("SELECT id,source_module FROM journal_entries WHERE source_id=? AND source_module IN ('orders','order_cancel_reversal') ORDER BY id FOR UPDATE");
    $journal->execute([$orderId]); $roots=$journal->fetchAll(PDO::FETCH_ASSOC);
    // Include the known reversal chains. Any additional entry that points at one
    // of these ids is treated as an external dependency and makes deletion stop.
    $allowedIds=[]; $idsByModule=['orders'=>[],'order_cancel_reversal'=>[]];
    foreach($roots as $root){$id=(int)$root['id'];$allowedIds[]=$id;$idsByModule[$root['source_module']][]=$id;}
    $childModules=[
        'orders'=>'orders_reversal',
        'order_cancel_reversal'=>'order_cancel_reversal_reversal',
    ];
    $childrenByModule=[];
    foreach($childModules as $parentModule=>$childModule){
        $parentIds=$idsByModule[$parentModule]??[]; if(!$parentIds) continue;
        $marks=implode(',',array_fill(0,count($parentIds),'?'));
        $children=$db->prepare("SELECT id FROM journal_entries WHERE source_module=? AND source_id IN ({$marks}) FOR UPDATE");
        $children->execute([$childModule,...$parentIds]);
        $childIds=array_map('intval',$children->fetchAll(PDO::FETCH_COLUMN));
        $allowedIds=array_merge($allowedIds,$childIds); $childrenByModule[$childModule]=$childIds;
    }
    foreach(['orders_reversal'=>'orders_reversal_reversal'] as $parentModule=>$childModule){
        $parentIds=$childrenByModule[$parentModule]??[]; if(!$parentIds) continue;
        $marks=implode(',',array_fill(0,count($parentIds),'?'));
        $children=$db->prepare("SELECT id FROM journal_entries WHERE source_module=? AND source_id IN ({$marks}) FOR UPDATE");
        $children->execute([$childModule,...$parentIds]);
        $childIds=array_map('intval',$children->fetchAll(PDO::FETCH_COLUMN));
        $allowedIds=array_merge($allowedIds,$childIds);
    }
    $allowedIds=array_values(array_unique($allowedIds));
    if ($allowedIds) {
        $marks=implode(',',array_fill(0,count($allowedIds),'?'));
        $external=$db->prepare("SELECT id,source_module,source_id FROM journal_entries WHERE source_id IN ({$marks}) AND id NOT IN ({$marks})");
        $external->execute([...$allowedIds,...$allowedIds]);
        $refs=$external->fetchAll(PDO::FETCH_ASSOC);
        foreach ($refs as $ref) $allowedIds[] = (int)$ref['id']; $allowedIds = array_values(array_unique($allowedIds));
    }

    if (yaman_table_exists($db,'order_approvals')) $db->prepare('UPDATE order_approvals SET final_order_id=NULL WHERE final_order_id=?')->execute([$orderId]);
    if (yaman_table_exists($db,'shipment_orders')) $db->prepare("DELETE FROM shipment_orders WHERE order_id=? AND order_source='customer'")->execute([$orderId]);
    foreach (['basket_items','order_damaged_items','order_damages','order_items','order_images','order_attachments','order_status_history','order_state_history','sorting_scans','sorting_notifications','order_notes','order_logs','order_notifications','order_payments','order_assignments','order_shipping_addresses','order_sorting_details','order_stages','order_accounting_postings'] as $table) yaman_delete_by_order($db,$table,$orderId);
    if (yaman_table_exists($db,'notifications')) $db->prepare("DELETE FROM notifications WHERE related_table='customer_orders' AND related_id=?")->execute([$orderId]);
    // F5: payments and their journal entries go with the order.
    $payIds = [];
    foreach (['customer_payments','payments'] as $pt) {
        if (!yaman_table_exists($db,$pt)) continue;
        $cols = $db->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name IN ('order_id','customer_order_id','invoice_id')");
        $cols->execute([$pt]);
        foreach ($cols->fetchAll(PDO::FETCH_COLUMN) as $col) {
            if ($col === 'invoice_id' && $ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $q = $db->prepare("SELECT id FROM `{$pt}` WHERE invoice_id IN ({$marks})"); $q->execute($ids);
            } elseif ($col !== 'invoice_id') {
                $q = $db->prepare("SELECT id FROM `{$pt}` WHERE `{$col}`=?"); $q->execute([$orderId]);
            } else continue;
            $payIds = array_merge($payIds, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
        }
        yaman_delete_by_order($db,$pt,$orderId);
        if ($ids) { $marks=implode(',',array_fill(0,count($ids),'?')); $hasInv=$db->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name='invoice_id'"); $hasInv->execute([$pt]); if ((int)$hasInv->fetchColumn()>0) $db->prepare("DELETE FROM `{$pt}` WHERE invoice_id IN ({$marks})")->execute($ids); }
    }
    if ($payIds) {
        $marks = implode(',', array_fill(0, count($payIds), '?'));
        $je = $db->prepare("SELECT id FROM journal_entries WHERE source_module LIKE 'payments%' AND source_id IN ({$marks})");
        $je->execute($payIds);
        $allowedIds = array_values(array_unique(array_merge($allowedIds, array_map('intval', $je->fetchAll(PDO::FETCH_COLUMN)))));
    }
    // Invoices are deleted with the order.
    yaman_delete_by_order($db,'customer_invoices',$orderId);
    if ($allowedIds) { $marks=implode(',',array_fill(0,count($allowedIds),'?')); $db->prepare("DELETE FROM journal_entry_items WHERE entry_id IN ({$marks})")->execute($allowedIds); $db->prepare("DELETE FROM journal_entries WHERE id IN ({$marks}) AND source_module <> 'year_close'")->execute($allowedIds); }
    $db->prepare('DELETE FROM customer_orders WHERE id=?')->execute([$orderId]);
    $bad=$db->query("SELECT je.id FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id GROUP BY je.id HAVING ABS(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0)-COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0))>0.01 LIMIT 1")->fetchColumn();
    if ($bad) throw new RuntimeException('تم إيقاف الحذف لأن القيد المتبقي رقم ' . (int)$bad . ' غير متوازن.');
    $db->prepare('INSERT INTO deleted_orders_log (order_id,order_number,customer,final_amount,paid_amount,status,journal_entry_ids,deleted_by,deleted_at) VALUES (?,?,?,?,?,?,?,?,NOW())')->execute([
        $orderId,(string)$order['order_number'],(string)($order['customer_name']??''),(float)$order['final_amount'],(float)$order['paid_amount'],(string)$order['status'],json_encode($allowedIds),$userId
    ]);
    $db->commit();
    $_SESSION['success_message']='تم حذف الطلب نهائياً';
    echo json_encode(['success'=>true,'message'=>'تم حذف الطلب نهائياً']);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code($e instanceof DomainException ? 409 : 500);
    if (!$e instanceof DomainException) error_log('Hard delete order failed for ' . $orderId . ': ' . $e->getMessage());
    echo json_encode(['success'=>false,'message'=>$e instanceof DomainException ? $e->getMessage() : 'تعذر حذف الطلب بسبب خطأ داخلي. لم يتم تغيير أي بيانات.'],JSON_UNESCAPED_UNICODE);
}
