<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$orderId = (int)($body['order_id'] ?? 0);
$order = ds_get_order($db, $ownerId, $orderId);
$res = ds_delete_order($db, $ownerId, $orderId);
if (!$res['ok']) {
    ds_json(['success' => false, 'message' => $res['message']], (int)$res['status']);
}
ds_json([
    'success' => true,
    'message' => 'تم حذف الطلب',
    'redirect' => 'client.php?token=' . rawurlencode((string)$body['portal_token']) . '&id=' . (int)($order['delegate_client_id'] ?? 0),
]);