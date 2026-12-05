<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/delegate_sorting.php';
require_once __DIR__ . '/_layout.php';

try {
    $token = (string)($_GET['token'] ?? '');
    $delegate = ds_auth_delegate($db, $token);
    if ($delegate === null) {
        ds_forbidden_and_exit();
    }
    $tq = 'token=' . rawurlencode($token);
    ds_page_start('فحص الطلبات', 'index.php?' . $tq);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<section class="ds-card">
    <div class="name" style="font-weight:800">فحص المنتجات بالـ SKU</div>
    <div class="sub">يعرض المنتجات المطابقة من طلباتك وعملائك فقط. يمكنك الفرز أو إلغاء الفرز لكل منتج أو للمحدد.</div>
    <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <button class="ds-btn ds-btn-primary" type="button" id="dsScanStart">تشغيل الكاميرا</button>
        <button class="ds-btn ds-btn-ghost" type="button" id="dsCamScan" hidden>قراءة SKU من الكاميرا</button>
    </div>
    <video id="dsScanVideo" playsinline muted hidden style="width:100%;max-width:420px;border-radius:12px;margin-top:10px;background:#000"></video>
    <form id="dsScanForm" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
        <input id="dsScanSku" class="ds-input ds-num" type="text" inputmode="latin" autocomplete="off" placeholder="رمز SKU" style="flex:1 1 220px" dir="ltr">
        <button class="ds-btn ds-btn-primary" type="submit">بحث</button>
    </form>
    <p id="dsScanStatus" class="sub" role="status" aria-live="polite" style="margin:8px 0 0;font-weight:700"></p>
    <div id="dsScanDebug" class="sub ds-num" dir="ltr" style="margin-top:6px;font-size:.75rem;opacity:.8;word-break:break-all">debug: waiting</div>
</section>

<section class="ds-card" style="display:flex;gap:8px;flex-wrap:wrap">
    <button class="ds-btn ds-btn-primary" type="button" id="dsSortSelected" disabled>فرز المحدد (0)</button>
    <button class="ds-btn ds-btn-ghost" type="button" id="dsUnsortSelected" disabled>إلغاء فرز المحدد (0)</button>
</section>

<div id="dsScanResults" class="ds-lines">
    <div class="ds-card sub">أدخل رمز SKU أو امسح الباركود لعرض المنتجات.</div>
</div>
<?php ds_page_end();
