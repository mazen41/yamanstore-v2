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
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
        <div class="name" style="font-weight:800">فحص المنتجات بالـ SKU</div>
        <span class="ds-badge ok">مفروز في هذه الجلسة: <strong id="dsSessionSortedCount" class="ds-num">0</strong></span>
    </div>
    <div class="sub" style="margin-top:4px">يعرض المنتجات المطابقة من طلباتك وعملائك فقط. وجّه الكاميرا تلقائياً نحو الباركود أو نص الـ SKU.</div>

    <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <button class="ds-btn ds-btn-primary" type="button" id="dsScanStart">تشغيل الكاميرا</button>
        <button class="ds-btn ds-btn-ghost" type="button" id="dsTorchBtn" hidden aria-pressed="false">الفلاش</button>
        <label style="display:inline-flex;align-items:center;gap:6px;padding:8px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:.9rem;font-weight:700;cursor:pointer;min-height:44px">
            <input type="checkbox" id="dsAutoSortToggle" style="width:18px;height:18px">
            <span>فرز تلقائي</span>
        </label>
    </div>

    <div id="dsZoomWrap" hidden style="margin-top:10px;display:flex;align-items:center;gap:10px">
        <label for="dsZoomRange" class="sub" style="white-space:nowrap">التقريب (<span id="dsZoomVal" class="ds-num">1.0x</span>):</label>
        <input type="range" id="dsZoomRange" dir="ltr" min="1" max="4" step="0.1" value="1" style="flex:1;min-height:36px">
    </div>

    <div id="dsCamWrap" hidden class="ds-cam-wrap">
        <video id="dsScanVideo" playsinline muted></video>
        <div id="dsScanGuide" class="ds-scan-guide" aria-hidden="true"></div>
    </div>

    <form id="dsScanForm" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
        <input id="dsScanSku" class="ds-input ds-num" type="text" inputmode="latin" autocomplete="off" placeholder="أدخل رمز SKU يدوياً (مثل sk2607...)" style="flex:1 1 200px;min-height:46px" dir="ltr">
        <button class="ds-btn ds-btn-primary" type="submit" style="min-height:46px">بحث</button>
    </form>

    <p id="dsScanStatus" class="sub" role="status" aria-live="polite" style="margin:8px 0 0;font-weight:700"></p>
    <div id="dsScanDebug" hidden class="sub ds-num" dir="ltr" style="margin-top:6px;font-size:.75rem;opacity:.78;word-break:break-all">raw: — | sku: — | 0 ms</div>
</section>

<section class="ds-card" style="display:flex;gap:8px;flex-wrap:wrap">
    <button class="ds-btn ds-btn-primary" type="button" id="dsSortSelected" disabled style="min-height:44px">فرز المحدد (0)</button>
    <button class="ds-btn ds-btn-ghost" type="button" id="dsUnsortSelected" disabled style="min-height:44px">إلغاء فرز المحدد (0)</button>
</section>

<div id="dsScanResults" class="ds-lines">
    <div class="ds-card sub">أدخل رمز SKU أو شغّل الكاميرا للتعرف التلقائي على الباركود والنص.</div>
</div>
<?php ds_page_end();
