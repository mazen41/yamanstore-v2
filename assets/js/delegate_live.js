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

    // ---------- scan page: SKU lookup + YamanSkuScanner (auto camera, no server OCR) ----------
    var scanForm = document.getElementById('dsScanForm');
    var scanInput = document.getElementById('dsScanSku');
    var scanResults = document.getElementById('dsScanResults');
    var scanStatusEl = document.getElementById('dsScanStatus');
    var scanDebugEl = document.getElementById('dsScanDebug');
    var debugEnabled = new URLSearchParams(window.location.search).get('debug') === '1';
    if (scanDebugEl) { scanDebugEl.hidden = !debugEnabled; }
    var sessionSortedEl = document.getElementById('dsSessionSortedCount');
    var autoSortToggle = document.getElementById('dsAutoSortToggle');
    var currentSku = '';
    var knownSkus = [];
    var sessionSortedCount = 0;

    function normalizeSku(raw) {
        if (window.YamanSkuScanner && window.YamanSkuScanner.normalizeSku) {
            return window.YamanSkuScanner.normalizeSku(raw);
        }
        return String(raw || '').replace(/[\s\r\n]+/g, '').trim().toUpperCase();
    }

    function setScanStatus(msg, tone) {
        if (!scanStatusEl) { return; }
        scanStatusEl.textContent = msg || '';
        scanStatusEl.style.color = tone === 'err' ? '#b91c1c' : (tone === 'ok' ? '#047857' : '#475569');
    }

    function updateDebug(info) {
        if (!scanDebugEl) { return; }
        if (info.workerState !== undefined) {
            var wTxt = info.workerState + (info.workerError ? '(' + info.workerError + ')' : '');
            var candsTxt = Array.isArray(info.cands) && info.cands.length ? info.cands.join(',') : '—';
            var confTxt = info.conf !== null && info.conf !== undefined ? info.conf + '%' : '—';
            scanDebugEl.textContent = 'worker:' + wTxt
                + ' | skus:' + info.knownCount
                + ' | fps:' + info.fps
                + ' | ms:' + info.ms
                + ' | conf:' + confTxt
                + ' | raw:"' + String(info.raw || '—').replace(/\s+/g, ' ').slice(0, 40) + '"'
                + ' | cands:' + candsTxt
                + ' | match:' + (info.matched || '—')
                + (info.reason ? ' (' + info.reason + ')' : '');
            return;
        }
        var raw = info.raw !== undefined ? info.raw : '—';
        var sku = info.sku !== undefined ? info.sku : (info.matched !== undefined ? info.matched : '—');
        var ms = info.ms !== undefined ? info.ms + ' ms' : '—';
        var st = info.status !== undefined ? ' | status=' + info.status : '';
        var cnt = info.count !== undefined ? ' | results=' + info.count : '';
        scanDebugEl.textContent = 'skus:' + knownSkus.length + ' | raw: ' + raw + ' | sku: ' + sku + ' | ' + ms + st + cnt;
    }

    function bumpSessionSorted(delta) {
        sessionSortedCount = Math.max(0, sessionSortedCount + delta);
        if (sessionSortedEl) { sessionSortedEl.textContent = String(sessionSortedCount); }
    }

    function loadKnownSkus() {
        return DS.postJson('ajax/list_skus.php', {}).then(function (res) {
            if (res && res.success && Array.isArray(res.skus)) {
                knownSkus = res.skus;
                updateDebug({ raw: 'init', sku: '—', ms: 0 });
            }
            return knownSkus;
        });
    }

    function showUndoToast(message, undoIds) {
        var stack = document.getElementById('dsToasts');
        if (!stack) {
            DS.toast(message, 'ok');
            return;
        }
        var el = document.createElement('div');
        el.className = 'ds-toast ok';
        el.style.display = 'flex';
        el.style.alignItems = 'center';
        el.style.gap = '10px';
        var span = document.createElement('span');
        span.textContent = message;
        var undoBtn = document.createElement('button');
        undoBtn.type = 'button';
        undoBtn.textContent = 'تراجع';
        undoBtn.style.cssText = 'background:#fff;color:#166534;border:0;border-radius:6px;padding:4px 10px;font-weight:800;cursor:pointer';
        undoBtn.addEventListener('click', function () {
            el.remove();
            DS.postJson('ajax/item_sort.php', { ids: undoIds, sorted: false }).then(function (r) {
                if (r && r.success) {
                    bumpSessionSorted(-(r.changed || 0));
                    DS.toast('تم التراجع عن الفرز', 'ok');
                    if (currentSku) { searchSku(currentSku, false); }
                }
            });
        });
        el.appendChild(span);
        el.appendChild(undoBtn);
        stack.appendChild(el);
        setTimeout(function () { if (el.parentNode) { el.remove(); } }, 5500);
    }

    function updateBulkButtons() {
        var picked = document.querySelectorAll('#dsScanResults .ds-pick:checked').length;
        ['dsSortSelected', 'dsUnsortSelected'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { el.disabled = picked === 0; el.textContent = (id === 'dsSortSelected' ? 'فرز المحدد' : 'إلغاء فرز المحدد') + ' (' + picked + ')'; }
        });
    }

    var pageToken = '';
    try {
        pageToken = new URLSearchParams(window.location.search || '').get('token') || '';
    } catch (_) {}

    function renderScanResults(lines, searchedSku) {
        if (!scanResults) { return; }
        if (!lines.length) {
            var noResMsg = 'SKU غير موجود في طلباتك (' + esc(searchedSku || currentSku) + ').';
            scanResults.innerHTML = '<div class="ds-card sub">' + noResMsg + '</div>';
            setScanStatus(noResMsg, 'err');
            updateBulkButtons();
            return;
        }
        setScanStatus('تم العثور على ' + lines.length + ' سطر للرمز ' + (searchedSku || currentSku), 'ok');
        var shownLines = lines.slice(0, 30);
        scanResults.innerHTML = shownLines.map(function (l) {
            var id = Number(l.id);
            var orderId = Number(l.order_id || 0);
            var isSorted = Number(l.is_sorted) === 1;
            // Result row carries exactly two actions: معلومات الطلب and حذف الطلب.
            // Sorting happens through the bulk buttons above the results.
            var infoLink = orderId > 0
                ? '<a class="ds-btn ds-btn-ghost" style="min-height:44px" href="order.php?token=' + encodeURIComponent(pageToken) + '&id=' + orderId + '">معلومات الطلب</a>'
                : '';
            var deleteBtn = orderId > 0
                ? '<button class="ds-btn ds-btn-danger" type="button" style="min-height:44px" data-scan-action="delete-order" data-order-id="' + orderId + '">حذف الطلب</button>'
                : '';
            return '<article class="ds-line' + (isSorted ? ' is-sorted' : '') + '">'
                + '<div><input type="checkbox" class="ds-pick" value="' + id + '" aria-label="تحديد" style="width:20px;height:20px"></div>'
                + '<div><div class="title">' + esc(l.product_name) + '</div>'
                + '<div class="sub">العميل: ' + esc(l.client_name) + ' · الطلب: <span class="ds-num">' + esc(l.order_number) + '</span>'
                + ' · الكمية: <span class="ds-num">' + Number(l.qty) + '</span></div>'
                + '<div style="margin-top:6px"><span class="ds-badge' + (isSorted ? ' ok' : '') + '">' + (isSorted ? 'مفروز' : 'غير مفروز') + '</span></div></div>'
                + '<div style="display:flex;gap:6px;flex-wrap:wrap">' + infoLink + deleteBtn + '</div>'
                + '</article>';
        }).join('') + (lines.length > shownLines.length
            ? '<div class="ds-card sub">يظهر أول ' + shownLines.length + ' سطر من ' + lines.length + ' — حدّد وافرز ثم ابحث مجدداً لبقية السطور.</div>'
            : '');
        updateBulkButtons();
    }

    function searchSku(rawSku, allowAutoSort) {
        var sku = normalizeSku(rawSku);
        if (!sku) {
            setScanStatus('أدخل رمز SKU صحيحاً', 'err');
            DS.toast('أدخل رمز SKU', 'err');
            updateDebug({ raw: rawSku || '(empty)', sku: '—', status: 'client-skip', count: 0 });
            return Promise.resolve(null);
        }
        if (scanInput) { scanInput.value = sku; }
        currentSku = sku;
        var t0 = typeof performance !== 'undefined' ? performance.now() : Date.now();
        setScanStatus('جارٍ البحث عن ' + sku + '…', 'info');

        return DS.postJson('ajax/find_sku.php', { sku: sku }).then(function (res) {
            var ms = Math.round((typeof performance !== 'undefined' ? performance.now() : Date.now()) - t0);
            var httpStatus = res.__status !== undefined ? res.__status : '?';
            if (httpStatus === 0) {
                var netMsg = 'تعذر الاتصال بالخادم؛ تحقق من الإنترنت وحاول مرة أخرى.';
                setScanStatus(netMsg, 'err');
                DS.toast(netMsg, 'err');
                updateDebug({ raw: rawSku, sku: sku, ms: ms, status: 0, count: 0 });
                if (scanResults) { scanResults.innerHTML = '<div class="ds-card sub" style="color:#b91c1c">' + esc(netMsg) + '</div>'; }
                return null;
            }
            if (httpStatus === 401 || httpStatus === 403) {
                var authMsg = res.message || 'انتهت صلاحية الجلسة؛ حدّث الصفحة وأعد المحاولة.';
                setScanStatus(authMsg, 'err');
                DS.toast(authMsg, 'err');
                updateDebug({ raw: rawSku, sku: sku, ms: ms, status: httpStatus, count: 0 });
                if (scanResults) { scanResults.innerHTML = '<div class="ds-card sub" style="color:#b91c1c">' + esc(authMsg) + '</div>'; }
                return null;
            }
            if (!res.success) {
                var errMsg = res.message || 'تعذر البحث';
                setScanStatus(errMsg, 'err');
                DS.toast(errMsg, 'err');
                updateDebug({ raw: rawSku, sku: sku, ms: ms, status: httpStatus, count: 0 });
                return null;
            }
            var lines = Array.isArray(res.lines) ? res.lines : [];
            updateDebug({ raw: rawSku, sku: sku, ms: ms, status: httpStatus, count: lines.length });
            renderScanResults(lines, sku);

            if (allowAutoSort && autoSortToggle && autoSortToggle.checked && lines.length) {
                var unsortedLines = lines.filter(function (l) { return Number(l.is_sorted) === 0; });
                if (unsortedLines.length === 1) {
                    var targetLine = unsortedLines[0];
                    var targetId = Number(targetLine.id);
                    DS.postJson('ajax/item_sort.php', { ids: [targetId], sorted: true }).then(function (sortRes) {
                        if (sortRes && sortRes.success) {
                            bumpSessionSorted(sortRes.changed || 1);
                            showUndoToast('تم الفرز التلقائي: ' + targetLine.order_number, [targetId]);
                            searchSku(sku, false).then(function () {
                                setScanStatus('تم فرز السطر تلقائياً (' + targetLine.order_number + ')', 'ok');
                            });
                        }
                    });
                } else if (unsortedLines.length > 1) {
                    var multiMsg = 'توجد عدة سطور مطابقة (' + unsortedLines.length + ') — اختر السطر المطلوب للفرز';
                    setScanStatus(multiMsg, 'info');
                    DS.toast(multiMsg, 'ok');
                }
            }
            return lines;
        });
    }

    function applyLines(ids, sorted) {
        if (!ids.length) { return; }
        if (!sorted && !window.confirm(ids.length > 1 ? UNSORT_MANY_CONFIRM : UNSORT_CONFIRM)) { return; }
        DS.postJson('ajax/item_sort.php', { ids: ids, sorted: sorted }).then(function (res) {
            if (!res.success) { DS.toast(res.message || 'تعذر حفظ التغيير', 'err'); return; }
            bumpSessionSorted(sorted ? (res.changed || 0) : -(res.changed || 0));
            DS.toast(res.message, 'ok');
            var doneStatus = ids.length > 1
                ? (sorted ? 'تم فرز المحدد بنجاح' : 'تم إلغاء فرز المحدد')
                : (sorted ? 'تم فرز السطر بنجاح' : 'تم إلغاء فرز السطر');
            if (currentSku) {
                searchSku(currentSku, false).then(function () { setScanStatus(doneStatus, 'ok'); });
            } else {
                setScanStatus(doneStatus, 'ok');
            }
        });
    }

    if (scanForm) {
        scanForm.addEventListener('submit', function (event) {
            event.preventDefault();
            searchSku(scanInput ? scanInput.value : '', true);
        });
    }

    if (scanResults) {
        scanResults.addEventListener('click', function (event) {
            var btn = event.target.closest('[data-scan-action]');
            if (!btn) { return; }
            if (btn.dataset.scanAction === 'delete-order') {
                if (!window.confirm('سيتم حذف الطلب نهائياً بجميع منتجاته. هل تريد المتابعة؟')) { return; }
                btn.disabled = true;
                DS.postJson('ajax/order_delete.php', { order_id: Number(btn.dataset.orderId) }).then(function (res) {
                    if (res.success) {
                        DS.toast(res.message || 'تم حذف الطلب', 'ok');
                        if (currentSku) { searchSku(currentSku, false); }
                    } else {
                        btn.disabled = false;
                        DS.toast(res.message || 'تعذر حذف الطلب', 'err');
                    }
                });
                return;
            }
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

    if (scanForm && window.YamanSkuScanner) {
        loadKnownSkus();
        var startBtn = document.getElementById('dsScanStart');
        var camWrap = document.getElementById('dsCamWrap');
        var videoEl = document.getElementById('dsScanVideo');
        var guideEl = document.getElementById('dsScanGuide');
        var torchBtn = document.getElementById('dsTorchBtn');
        var zoomWrap = document.getElementById('dsZoomWrap');
        var zoomRange = document.getElementById('dsZoomRange');
        var torchOn = false;

        var scanner = window.YamanSkuScanner.createScanner({
            video: videoEl,
            guide: guideEl,
            vendorBase: '../../assets/vendor/scanner',
            getKnownSkus: function () { return knownSkus; },
            onState: function (state, msg) {
                if (state === 'idle') {
                    if (camWrap) { camWrap.hidden = true; }
                    if (startBtn) { startBtn.textContent = 'تشغيل الكاميرا'; }
                    torchOn = false;
                    if (torchBtn) { torchBtn.setAttribute('aria-pressed', 'false'); }
                    return;
                }
                if (state === 'scanning') {
                    if (camWrap) { camWrap.hidden = false; }
                    if (startBtn) { startBtn.textContent = 'إيقاف الكاميرا'; }
                }
                setScanStatus(msg, (state === 'denied' || state === 'unavailable' || state === 'https_required') ? 'err' : 'ok');
                if (state === 'denied' || state === 'unavailable' || state === 'https_required') {
                    DS.toast(msg, 'err');
                }
            },
            onCapabilities: function (caps) {
                if (torchBtn) { torchBtn.hidden = !caps.torch; }
                if (zoomWrap && zoomRange) {
                    if (caps.zoom) {
                        zoomRange.min = String(caps.zoom.min);
                        zoomRange.max = String(caps.zoom.max);
                        zoomRange.step = String(caps.zoom.step || 0.1);
                        zoomRange.value = String(caps.zoom.value);
                        var zoomValEl = document.getElementById('dsZoomVal');
                        if (zoomValEl) { zoomValEl.textContent = Number(caps.zoom.value).toFixed(1) + 'x'; }
                        zoomWrap.hidden = false;
                    } else {
                        zoomWrap.hidden = true;
                    }
                }
            },
            onDetected: function (sku, meta) {
                updateDebug({ raw: meta.raw, sku: sku, ms: meta.ms });
                var all = (meta && Array.isArray(meta.allSkus) && meta.allSkus.length > 1) ? meta.allSkus : null;
                if (!all) {
                    searchSku(sku, true);
                    return;
                }
                Promise.all(all.map(function (s) {
                    return DS.postJson('ajax/find_sku.php', { sku: s }).then(function (r) { return (r && r.success && Array.isArray(r.lines)) ? r.lines : []; });
                })).then(function (groups) {
                    var merged = [];
                    groups.forEach(function (g) { merged = merged.concat(g); });
                    currentSku = all[0];
                    if (scanInput) { scanInput.value = all.join(', '); }
                    renderScanResults(merged, all.join(' + '));
                });
            },
            onNotFound: function (candidate, meta) {
                setScanStatus('SKU غير موجود في طلباتك (' + candidate + ')', 'err');
                updateDebug({ raw: candidate, sku: 'not_found', ms: meta.ms });
            },
            onDebug: function (info) {
                updateDebug(info);
            }
        });

        if (startBtn) {
            startBtn.addEventListener('click', function () {
                if (scanner.isRunning()) { scanner.stop(); return; }
                if (camWrap) { camWrap.hidden = false; }
                loadKnownSkus();
                scanner.start().catch(function () {});
            });
        }
        if (torchBtn) {
            torchBtn.addEventListener('click', function () {
                torchOn = !torchOn;
                scanner.setTorch(torchOn);
                torchBtn.setAttribute('aria-pressed', torchOn ? 'true' : 'false');
            });
        }
        if (zoomRange) {
            zoomRange.addEventListener('input', function () {
                var zoomValEl = document.getElementById('dsZoomVal');
                if (zoomValEl) { zoomValEl.textContent = Number(zoomRange.value).toFixed(1) + 'x'; }
                scanner.setZoom(zoomRange.value);
            });
        }
        if (videoEl) {
            videoEl.addEventListener('click', function (ev) {
                var rect = videoEl.getBoundingClientRect();
                if (!rect.width || !rect.height) { return; }
                var nx = Math.min(1, Math.max(0, (ev.clientX - rect.left) / rect.width));
                var ny = Math.min(1, Math.max(0, (ev.clientY - rect.top) / rect.height));
                scanner.tapToFocus(nx, ny);
            });
        }
    }
})();
