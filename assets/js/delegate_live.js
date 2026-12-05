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
    var scanStatusEl = document.getElementById('dsScanStatus');
    var scanDebugEl = document.getElementById('dsScanDebug');
    var currentSku = '';
    var scanBusy = false;

    function normalizeSku(raw) {
        return String(raw || '').replace(/[\s\r\n]+/g, '').trim().toUpperCase();
    }

    function setScanStatus(msg, tone) {
        if (!scanStatusEl) { return; }
        scanStatusEl.textContent = msg || '';
        scanStatusEl.style.color = tone === 'err' ? '#b91c1c' : (tone === 'ok' ? '#047857' : '#475569');
    }

    function updateDebug(info) {
        if (!scanDebugEl) { return; }
        var parts = [
            'val=' + (info.val || '—'),
            'status=' + (info.status !== undefined ? String(info.status) : '—'),
            'results=' + (info.count !== undefined ? String(info.count) : '—')
        ];
        if (info.note) { parts.push(info.note); }
        scanDebugEl.textContent = parts.join(' | ');
    }

    function updateBulkButtons() {
        var picked = document.querySelectorAll('#dsScanResults .ds-pick:checked').length;
        ['dsSortSelected', 'dsUnsortSelected'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { el.disabled = picked === 0; el.textContent = (id === 'dsSortSelected' ? 'فرز المحدد' : 'إلغاء فرز المحدد') + ' (' + picked + ')'; }
        });
    }

    function renderScanResults(lines, searchedSku) {
        if (!scanResults) { return; }
        if (!lines.length) {
            var noResMsg = 'لا توجد منتجات بهذا الرمز (' + esc(searchedSku || currentSku) + ') في طلباتك.';
            scanResults.innerHTML = '<div class="ds-card sub">' + noResMsg + '</div>';
            setScanStatus(noResMsg, 'err');
            updateBulkButtons();
            return;
        }
        setScanStatus('تم العثور على ' + lines.length + ' سطر للرمز ' + (searchedSku || currentSku), 'ok');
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

    function searchSku(rawSku) {
        var sku = normalizeSku(rawSku);
        if (!sku) {
            setScanStatus('أدخل رمز SKU صحيحاً', 'err');
            DS.toast('أدخل رمز SKU', 'err');
            updateDebug({ val: '(empty)', status: 'client-skip', count: 0 });
            return Promise.resolve(null);
        }
        if (scanInput) { scanInput.value = sku; }
        currentSku = sku;
        scanBusy = true;
        setScanStatus('جارٍ البحث عن ' + sku + '…', 'info');
        updateDebug({ val: sku, status: 'pending', count: '…' });
        console.log('[ds-scan] find_sku request', { raw: rawSku, normalized: sku });

        return DS.postJson('ajax/find_sku.php', { sku: sku }).then(function (res) {
            var httpStatus = res.__status !== undefined ? res.__status : '?';
            console.log('[ds-scan] find_sku response', { status: httpStatus, res: res });

            if (httpStatus === 0) {
                var netMsg = 'تعذر الاتصال بالخادم؛ تحقق من الإنترنت وحاول مرة أخرى.';
                setScanStatus(netMsg, 'err');
                DS.toast(netMsg, 'err');
                updateDebug({ val: sku, status: 0, count: 0, note: 'network-error' });
                if (scanResults) { scanResults.innerHTML = '<div class="ds-card sub" style="color:#b91c1c">' + esc(netMsg) + '</div>'; }
                return null;
            }
            if (httpStatus === 401 || httpStatus === 403) {
                var authMsg = res.message || 'انتهت صلاحية الجلسة؛ حدّث الصفحة وأعد المحاولة.';
                setScanStatus(authMsg, 'err');
                DS.toast(authMsg, 'err');
                updateDebug({ val: sku, status: httpStatus, count: 0, note: 'auth-or-csrf' });
                if (scanResults) { scanResults.innerHTML = '<div class="ds-card sub" style="color:#b91c1c">' + esc(authMsg) + '</div>'; }
                return null;
            }
            if (!res.success) {
                var errMsg = res.message || 'تعذر البحث';
                setScanStatus(errMsg, 'err');
                DS.toast(errMsg, 'err');
                updateDebug({ val: sku, status: httpStatus, count: 0, note: errMsg });
                return null;
            }
            var lines = Array.isArray(res.lines) ? res.lines : [];
            updateDebug({ val: sku, status: httpStatus, count: lines.length });
            renderScanResults(lines, sku);
            return lines;
        }).finally(function () {
            scanBusy = false;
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
            searchSku(scanInput ? scanInput.value : '');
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

    // ---------- camera scan: reference OCR capture (admin scanner) + BarcodeDetector ----------
    var startBtn = document.getElementById('dsScanStart');
    var camScanBtn = document.getElementById('dsCamScan');
    var video = document.getElementById('dsScanVideo');
    var stream = null;
    var detector = null;
    var timer = null;
    var lastCode = '';
    var lastCodeAt = 0;

    function stopCamera() {
        if (timer) { clearInterval(timer); }
        timer = null;
        if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); }
        stream = null;
        detector = null;
        lastCode = '';
        lastCodeAt = 0;
        if (video) { video.srcObject = null; video.hidden = true; }
        if (camScanBtn) { camScanBtn.hidden = true; }
        if (startBtn) { startBtn.textContent = 'تشغيل الكاميرا'; }
    }

    function extractSkuFromText(text) {
        var clean = normalizeSku(text);
        var m = clean.match(/S[KA][A-Z0-9_\-]{6,25}/);
        if (m) { return m[0]; }
        var fixed = clean
            .replace(/^5K/, 'SK').replace(/SKK/, 'SK').replace(/5K(?=[A-Z0-9])/, 'SK')
            .replace(/^5A/, 'SA').replace(/SAA/, 'SA').replace(/5A(?=[A-Z0-9])/, 'SA')
            .replace(/[Il|](?=[0-9])/g, '1')
            .replace(/O(?=[0-9])/g, '0')
            .replace(/(?<=[0-9])O/g, '0');
        m = fixed.match(/S[KA][A-Z0-9_\-]{6,25}/);
        return m ? m[0] : null;
    }

    function captureFrameBlob(videoEl) {
        return new Promise(function (resolve, reject) {
            var canvas = document.createElement('canvas');
            canvas.width = videoEl.videoWidth || 640;
            canvas.height = videoEl.videoHeight || 480;
            canvas.getContext('2d').drawImage(videoEl, 0, 0, canvas.width, canvas.height);
            canvas.toBlob(function (blob) {
                if (blob) { resolve(blob); }
                else { reject(new Error('فشل التقاط الصورة من الكاميرا')); }
            }, 'image/jpeg', 0.92);
        });
    }

    function scanOnce() {
        if (!detector || !video || !video.videoWidth || scanBusy) { return; }
        detector.detect(video).then(function (codes) {
            if (!codes || !codes.length) { return; }
            var raw = codes[0].rawValue || '';
            var normalized = normalizeSku(raw);
            if (!normalized) { return; }
            var now = Date.now();
            if (normalized === lastCode && (now - lastCodeAt) < 3000) { return; }
            lastCode = normalized;
            lastCodeAt = now;
            console.log('[ds-scan] BarcodeDetector decoded', { raw: raw, normalized: normalized, format: codes[0].format });
            updateDebug({ val: normalized, status: 'decoded', count: '…', note: 'fmt=' + (codes[0].format || '?') });
            searchSku(normalized);
        }).catch(function (err) {
            console.warn('[ds-scan] BarcodeDetector detect error', err);
        });
    }

    if (camScanBtn) {
        camScanBtn.addEventListener('click', function () {
            if (!stream || !video || video.videoWidth < 20) {
                setScanStatus('الكاميرا غير نشطة؛ شغّلها أولاً', 'err');
                return;
            }
            var csrfMeta = document.querySelector('meta[name="ds-csrf"]');
            var csrfVal = csrfMeta ? csrfMeta.getAttribute('content') : '';
            var portalToken = new URLSearchParams(window.location.search).get('token') || '';
            camScanBtn.disabled = true;
            camScanBtn.textContent = 'جارٍ قراءة SKU…';
            setScanStatus('جارٍ قراءة الملصق من الكاميرا…', 'info');
            captureFrameBlob(video).then(function (blob) {
                var fd = new FormData();
                fd.append('image', blob, 'frame.jpg');
                fd.append('portal_token', portalToken);
                return fetch('ajax/ocr_proxy.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': csrfVal },
                    body: fd
                });
            }).then(function (res) {
                return res.json().catch(function () {
                    return { success: false, message: 'تعذر قراءة استجابة الخادم' };
                }).then(function (data) {
                    data.__status = res.status;
                    return data;
                });
            }).then(function (data) {
                console.log('[ds-scan] ocr_proxy response', data);
                if (data.__status === 401 || data.__status === 403) {
                    var authErr = data.message || 'انتهت صلاحية الجلسة؛ حدّث الصفحة';
                    setScanStatus(authErr, 'err');
                    DS.toast(authErr, 'err');
                    updateDebug({ val: 'ocr', status: data.__status, count: 0, note: 'auth-error' });
                    return;
                }
                if (!data.success) {
                    var ocrErr = data.message || 'تعذر قراءة الملصق';
                    setScanStatus(ocrErr, 'err');
                    DS.toast(ocrErr, 'err');
                    updateDebug({ val: 'ocr', status: data.__status || 0, count: 0, note: ocrErr });
                    return;
                }
                var sku = data.sku || extractSkuFromText(data.raw_text || '');
                if (!sku) {
                    var noSkuMsg = 'لم يُعثر على رمز SKU واضح في الصورة؛ قرّب الكاميرا أو اكتبه يدوياً.';
                    setScanStatus(noSkuMsg, 'err');
                    DS.toast(noSkuMsg, 'err');
                    updateDebug({ val: data.raw_text || '(none)', status: 200, count: 0, note: 'no-sku-in-ocr' });
                    return;
                }
                searchSku(sku);
            }).catch(function (err) {
                console.error('[ds-scan] ocr error', err);
                var msg = (err && err.message) ? err.message : 'تعذر الاتصال بخدمة قراءة الملصق';
                setScanStatus(msg, 'err');
                DS.toast(msg, 'err');
            }).finally(function () {
                camScanBtn.disabled = false;
                camScanBtn.textContent = 'قراءة SKU من الكاميرا';
            });
        });
    }

    if (startBtn) {
        startBtn.addEventListener('click', function () {
            if (stream) { stopCamera(); return; }
            if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                var unavailMsg = 'الكاميرا غير متاحة في هذا المتصفح (تأكد من فتح الرابط عبر HTTPS)؛ اكتب رمز SKU يدوياً.';
                setScanStatus(unavailMsg, 'err');
                DS.toast(unavailMsg, 'err');
                updateDebug({ val: '—', status: 'no-mediaDevices', count: 0 });
                return;
            }
            navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } }
            }).then(function (s) {
                stream = s;
                video.srcObject = s;
                video.hidden = false;
                return video.play();
            }).then(function () {
                startBtn.textContent = 'إيقاف الكاميرا';
                if (camScanBtn) { camScanBtn.hidden = false; }
                var bdSupported = ('BarcodeDetector' in window);
                if (bdSupported) {
                    try {
                        detector = new BarcodeDetector({ formats: ['code_128', 'ean_13', 'ean_8', 'qr_code', 'code_39'] });
                        timer = setInterval(scanOnce, 600);
                    } catch (bdErr) {
                        console.warn('[ds-scan] BarcodeDetector init failed', bdErr);
                        detector = null;
                    }
                }
                setScanStatus(
                    bdSupported
                        ? 'الكاميرا تعمل — وجّهها على الباركود أو اضغط «قراءة SKU من الكاميرا»'
                        : 'الكاميرا تعمل — وجّهها على الملصق ثم اضغط «قراءة SKU من الكاميرا»',
                    'ok'
                );
                updateDebug({ val: 'camera-ready', status: bdSupported ? 'bd+ocr' : 'ocr-only', count: '—' });
                console.log('[ds-scan] camera started', { barcodeDetector: bdSupported });
            }).catch(function (err) {
                stopCamera();
                console.error('[ds-scan] getUserMedia error', err);
                var name = (err && err.name) || '';
                var msg = (name === 'NotAllowedError' || name === 'PermissionDeniedError')
                    ? 'تم رفض إذن الكاميرا؛ اسمح بالوصول للكاميرا من إعدادات المتصفح.'
                    : 'الكاميرا غير متاحة أو قيد الاستخدام في تطبيق آخر؛ اكتب رمز SKU يدوياً.';
                setScanStatus(msg, 'err');
                DS.toast(msg, 'err');
                updateDebug({ val: '—', status: name || 'cam-error', count: 0 });
            });
        });
    }
})();
