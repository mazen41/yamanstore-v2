/* Delegate Sorting: live sort/unsort on the order page and the scan page.
   Depends on delegate_sorting.js (window.DelegateSorting). Plain JS, no dependencies. */
(function () {
    'use strict';

    var DS = window.DelegateSorting;
    if (!DS) { return; }

    var UNSORT_CONFIRM = 'إلغاء فرز هذا المنتج؟ سيعود إلى قائمة غير المفروز.';
    var UNSORT_MANY_CONFIRM = 'إلغاء فرز المنتجات المحددة؟';

    function esc(text) {
        return String(text === null || text === undefined ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // ---------- order page: sort / unsort one line, then refresh header, tabs, progress and lines ----------
    function refreshOrderView() {
        return fetch(window.location.href, { credentials: 'same-origin' })
            .then(function (res) { return res.text(); })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                ['dsOrderHead', 'dsOrderLines', 'dsOrderDelete'].forEach(function (id) {
                    var oldEl = document.getElementById(id);
                    var newEl = doc.getElementById(id);
                    if (oldEl && newEl) { oldEl.replaceWith(newEl); }
                    else if (oldEl && !newEl) { oldEl.remove(); }
                });
            });
    }

    document.addEventListener('click', function (event) {
        var btn = event.target.closest('[data-ds-line-action]');
        if (!btn || btn.dataset.busy === '1') { return; }
        var sorted = btn.dataset.dsLineAction !== 'unsort';
        if (!sorted && !window.confirm(UNSORT_CONFIRM)) { return; }
        btn.dataset.busy = '1';
        btn.disabled = true;
        DS.postJson('ajax/item_sort.php', { ids: [Number(btn.dataset.lineId)], sorted: sorted })
            .then(function (res) {
                if (!res.success) { DS.toast(res.message || 'تعذر حفظ التغيير', 'err'); return null; }
                DS.toast(res.message, 'ok');
                return refreshOrderView();
            })
            .finally(function () { btn.dataset.busy = ''; btn.disabled = false; });
    });

    // Tabs on the order page (all / sorted / unsorted). Delegated, so they keep working after a refresh.
    document.addEventListener('click', function (event) {
        var tab = event.target.closest('.ds-tab[data-ds-tab]');
        if (!tab) { return; }
        var key = tab.dataset.dsTab;
        document.querySelectorAll('.ds-tab').forEach(function (t) {
            t.setAttribute('aria-selected', t === tab ? 'true' : 'false');
        });
        document.querySelectorAll('#dsOrderLines .ds-line').forEach(function (line) {
            line.style.display = (key === 'all' || line.dataset.dsLine === key) ? '' : 'none';
        });
    });

    // ---------- scan page: SKU lookup across this delegate's lines only ----------
    var scanForm = document.getElementById('dsScanForm');
    var scanInput = document.getElementById('dsScanSku');
    var scanResults = document.getElementById('dsScanResults');
    var currentSku = '';

    function updateBulkButtons() {
        var picked = document.querySelectorAll('#dsScanResults .ds-pick:checked').length;
        ['dsSortSelected', 'dsUnsortSelected'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { el.disabled = picked === 0; el.textContent = (id === 'dsSortSelected' ? 'فرز المحدد' : 'إلغاء فرز المحدد') + ' (' + picked + ')'; }
        });
    }

    function renderScanResults(lines) {
        if (!scanResults) { return; }
        if (!lines.length) {
            scanResults.innerHTML = '<div class="ds-card sub">لا توجد منتجات بهذا الرمز في طلباتك.</div>';
            updateBulkButtons();
            return;
        }
        scanResults.innerHTML = lines.map(function (l) {
            var id = Number(l.id);
            var isSorted = Number(l.is_sorted) === 1;
            var action = isSorted
                ? '<button class="ds-btn ds-btn-ghost" type="button" data-scan-action="unsort" data-line-id="' + id + '">إلغاء الفرز</button>'
                : '<button class="ds-btn ds-btn-primary" type="button" data-scan-action="sort" data-line-id="' + id + '">فرز</button>';
            return '<article class="ds-line' + (isSorted ? ' is-sorted' : '') + '">'
                + '<div><input type="checkbox" class="ds-pick" value="' + id + '" aria-label="تحديد"></div>'
                + '<div><div class="title">' + esc(l.product_name) + '</div>'
                + '<div class="sub">العميل: ' + esc(l.client_name) + ' · الطلب: <span class="ds-num">' + esc(l.order_number) + '</span>'
                + ' · الكمية: <span class="ds-num">' + Number(l.qty) + '</span></div>'
                + '<div style="margin-top:6px"><span class="ds-badge' + (isSorted ? ' ok' : '') + '">' + (isSorted ? 'مفروز' : 'غير مفروز') + '</span></div></div>'
                + '<div>' + action + '</div>'
                + '</article>';
        }).join('');
        updateBulkButtons();
    }

    function searchSku(sku) {
        sku = String(sku || '').trim();
        if (!sku) { DS.toast('أدخل رمز SKU', 'err'); return; }
        currentSku = sku;
        DS.postJson('ajax/find_sku.php', { sku: sku }).then(function (res) {
            if (!res.success) { DS.toast(res.message || 'تعذر البحث', 'err'); return; }
            renderScanResults(res.lines || []);
        });
    }

    function applyLines(ids, sorted) {
        if (!ids.length) { return; }
        if (!sorted && !window.confirm(ids.length > 1 ? UNSORT_MANY_CONFIRM : UNSORT_CONFIRM)) { return; }
        DS.postJson('ajax/item_sort.php', { ids: ids, sorted: sorted }).then(function (res) {
            if (!res.success) { DS.toast(res.message || 'تعذر حفظ التغيير', 'err'); return; }
            DS.toast(res.message, 'ok');
            if (currentSku) { searchSku(currentSku); }
        });
    }

    if (scanForm) {
        scanForm.addEventListener('submit', function (event) {
            event.preventDefault();
            searchSku(scanInput.value);
        });
    }

    if (scanResults) {
        scanResults.addEventListener('click', function (event) {
            var btn = event.target.closest('[data-scan-action]');
            if (!btn) { return; }
            applyLines([Number(btn.dataset.lineId)], btn.dataset.scanAction === 'sort');
        });
        scanResults.addEventListener('change', function (event) {
            if (event.target.classList.contains('ds-pick')) { updateBulkButtons(); }
        });
    }

    function pickedIds() {
        return Array.prototype.map.call(document.querySelectorAll('#dsScanResults .ds-pick:checked'), function (c) {
            return Number(c.value);
        });
    }

    var sortSelected = document.getElementById('dsSortSelected');
    var unsortSelected = document.getElementById('dsUnsortSelected');
    if (sortSelected) { sortSelected.addEventListener('click', function () { applyLines(pickedIds(), true); }); }
    if (unsortSelected) { unsortSelected.addEventListener('click', function () { applyLines(pickedIds(), false); }); }
    updateBulkButtons();

    // ---------- camera barcode scan (BarcodeDetector where the browser supports it) ----------
    var startBtn = document.getElementById('dsScanStart');
    var video = document.getElementById('dsScanVideo');
    var stream = null;
    var detector = null;
    var timer = null;
    var lastCode = '';

    function stopCamera() {
        if (timer) { clearInterval(timer); }
        timer = null;
        if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); }
        stream = null;
        lastCode = '';
        if (video) { video.hidden = true; }
        if (startBtn) { startBtn.textContent = 'تشغيل الكاميرا'; }
    }

    function scanOnce() {
        if (!detector || !video || !video.videoWidth) { return; }
        detector.detect(video).then(function (codes) {
            if (!codes.length) { return; }
            var value = codes[0].rawValue;
            if (value === lastCode) { return; }
            lastCode = value;
            scanInput.value = value;
            searchSku(value);
        }).catch(function () {});
    }

    if (startBtn) {
        startBtn.addEventListener('click', function () {
            if (stream) { stopCamera(); return; }
            if (!('BarcodeDetector' in window) || !navigator.mediaDevices) {
                DS.toast('المتصفح لا يدعم قراءة الباركود هنا؛ اكتب رمز SKU يدوياً', 'err');
                return;
            }
            navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (s) {
                stream = s;
                video.srcObject = s;
                video.hidden = false;
                return video.play();
            }).then(function () {
                detector = new BarcodeDetector({ formats: ['code_128', 'ean_13', 'ean_8', 'qr_code', 'code_39'] });
                startBtn.textContent = 'إيقاف الكاميرا';
                timer = setInterval(scanOnce, 600);
            }).catch(function () {
                stopCamera();
                DS.toast('تعذر تشغيل الكاميرا؛ تحقق من الإذن أو اكتب رمز SKU يدوياً', 'err');
            });
        });
    }
})();
