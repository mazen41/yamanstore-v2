<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$clientId = (int)($body['client_id'] ?? 0);
$active = !empty($body['active']);
if (!ds_set_client_active($db, $ownerId, $clientId, $active)) {
    ds_json(['success' => false, 'message' => 'غير مصرح: هذا العميل ليس ضمن عملائك.'], 403);
}
ds_json(['success' => true, 'message' => $active ? 'تم تفعيل العميل' : 'تم إيقاف العميل وإخفاؤه من الطلبات الجديدة']);