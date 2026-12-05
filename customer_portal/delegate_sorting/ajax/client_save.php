<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$clientId = isset($body['client_id']) && $body['client_id'] !== '' && $body['client_id'] !== null ? (int)$body['client_id'] : null;
$res = ds_save_client($db, $ownerId, $body, $clientId);
if (!$res['ok']) {
    ds_json(['success' => false, 'message' => $res['message']], 422);
}
ds_json([
    'success' => true,
    'message' => $clientId === null ? 'تم إضافة العميل' : 'تم حفظ بيانات العميل',
    'client_id' => $res['id'],
    'redirect' => 'client.php?token=' . rawurlencode((string)$body['portal_token']) . '&id=' . (int)$res['id'],
]);