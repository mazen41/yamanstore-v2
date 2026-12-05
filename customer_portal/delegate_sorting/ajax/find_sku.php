<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$sku = trim((string)($body['sku'] ?? ''));
if ($sku === '' || mb_strlen($sku) > 80) {
    ds_json(['success' => false, 'message' => 'أدخل رمز SKU صحيحاً'], 422);
}
$lines = ds_find_owned_lines_by_sku($db, $ownerId, $sku);
ds_json(['success' => true, 'sku' => $sku, 'lines' => $lines]);
