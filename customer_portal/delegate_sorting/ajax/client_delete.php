<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$clientId = (int)($body['client_id'] ?? 0);
$res = ds_delete_client($db, $ownerId, $clientId);
if (!$res['ok']) {
    ds_json(['success' => false, 'message' => $res['message']], (int)$res['status']);
}
ds_json([
    'success' => true,
    'message' => 'تم حذف العميل وطلباته',
    'deleted_orders' => (int)($res['deleted_orders'] ?? 0),
]);
