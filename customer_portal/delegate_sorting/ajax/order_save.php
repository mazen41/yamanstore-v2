<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../../includes/shein_cart_session.php';

try {
    [$delegate, $body] = ds_ajax_begin($db);
    $ownerId = (int)$delegate['id'];
    $clientId = (int)($body['client_id'] ?? 0);
    $link = trim((string)($body['shein_link'] ?? ''));
    $extra = trim((string)($body['extra_link'] ?? ''));
    $importToken = trim((string)($body['import_token'] ?? ''));

    if ($clientId < 1) {
        ds_json(['success' => false, 'message' => 'اختر العميل أولًا.'], 422);
    }
    if ($link === '' || $importToken === '') {
        ds_json(['success' => false, 'message' => 'اجلب السلة أولًا قبل الحفظ.'], 422);
    }
    // Ownership: the client must belong to this delegate.
    if (ds_get_client($db, $ownerId, $clientId) === null) {
        ds_json(['success' => false, 'message' => 'غير مصرح: هذا العميل ليس ضمن عملائك.'], 403);
    }

    // Single use: consume the import token before creating, so a double click or a
    // replayed request cannot create a second order from the same basket.
    $entry = yaman_shein_get_import($importToken, 'portal', $ownerId);
    unset($_SESSION['shein_cart_imports'][$importToken]);
    $cart = is_array($entry['cart'] ?? null) ? $entry['cart'] : null;
    if ($cart === null) {
        ds_json(['success' => false, 'message' => 'انتهت صلاحية جلب السلة أو تم حفظها بالفعل؛ اجلبها مرة أخرى.'], 422);
    }
    if ((string)($cart['share_url'] ?? '') !== $link) {
        ds_json(['success' => false, 'message' => 'السلة المجلوبة لا تطابق الرابط الحالي؛ اجلبها مرة أخرى.'], 422);
    }

    $res = ds_create_order($db, $ownerId, $clientId, $link, $extra, $cart);
    if (!$res['ok']) {
        ds_json(['success' => false, 'message' => $res['message']], 422);
    }
    ds_json([
        'success' => true,
        'message' => 'تم حفظ الطلب ' . $res['order_number'],
        'order_id' => $res['id'],
        'redirect' => 'order.php?token=' . rawurlencode((string)$body['portal_token']) . '&id=' . (int)$res['id'],
    ]);
} catch (Throwable $e) {
    error_log('[delegate order_save] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    ds_json(['success' => false, 'message' => 'تعذر حفظ الطلب بسبب خطأ في الخادم؛ لم يُحفظ أي منتج. أبلغ الدعم إن تكرر.'], 500);
}
