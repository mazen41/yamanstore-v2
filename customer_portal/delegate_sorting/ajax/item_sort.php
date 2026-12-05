<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$ids = is_array($body['ids'] ?? null) ? $body['ids'] : [];
$sorted = !empty($body['sorted']);
if ($ids === []) {
    ds_json(['success' => false, 'message' => 'لم تحدد أي منتج'], 422);
}
$res = ds_set_items_sorted($db, $ownerId, $ids, $sorted);
$verb = $sorted ? 'فرز' : 'إلغاء فرز';
ds_json([
    'success' => true,
    'changed' => $res['changed'],
    'skipped' => $res['skipped'],
    'message' => $res['changed'] . ' منتج: تم ' . $verb . ' · تخطّي ' . $res['skipped'] . ' (بالفعل أو غير متاح)',
]);
