<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$clientId = (int)($body['client_id'] ?? 0);
$link = trim((string)($body['shein_link'] ?? ''));
$extra = trim((string)($body['extra_link'] ?? ''));
$importToken = trim((string)($body['import_token'] ?? ''));

if ($link === '' || $importToken === '') {
    ds_json(['success' => false, 'message' => 'اجلب السلة أولًا قبل الحفظ.'], 422);
}
if (ds_get_client($db, $ownerId, $clientId) === null) {
    ds_json(['success' => false, 'message' => 'غير مصرح: هذا العميل ليس ضمن عملائك.'], 403);
}
// The server copy of the scraped basket (never client-edited prices).
$entry = yaman_shein_get_import($importToken, 'portal', $ownerId);
$cart = is_array($entry['cart'] ?? null) ? $entry['cart'] : null;
if ($cart === null) {
    ds_json(['success' => false, 'message' => 'انتهت صلاحية جلب السلة؛ اجلبها مرة أخرى.'], 422);
}
if ((string)($cart['share_url'] ?? '') !== $link) {
    ds_json(['success' => false, 'message' => 'السلة المجلوبة لا تطابق الرابط؛ اجلبها مرة أخرى.'], 422);
}
$res = ds_create_order($db, $ownerId, $clientId, $link, $extra, $cart);
if (!$res['ok']) {
    ds_json(['success' => false, 'message' => $res['message']], 422);
}
unset($_SESSION['shein_cart_imports'][$importToken]);
ds_json([
    'success' => true,
    'message' => 'تم حفظ الطلب ' . $res['order_number'],
    'order_id' => $res['id'],
    'redirect' => 'order.php?token=' . rawurlencode((string)$body['portal_token']) . '&id=' . (int)$res['id'],
]);