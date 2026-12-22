/* Delegate Sorting: client-side behaviour. Plain JS, no dependencies. */
(function () {
    'use strict';

    var AR = {
        networkError: 'تعذر الاتصال بالخادم؛ تحقق من الإنترنت وحاول مرة أخرى.',
        fetching: 'جارٍ جلب السلة من SHEIN… قد يستغرق ذلك دقيقة',
        fetchFailed: 'تعذر جلب السلة',
        saveFailed: 'تعذر حفظ الطلب',
        confirmDelete: 'هل تريد حذف هذا الطلب نهائيًا؟ لا يمكن التراجع.',
        confirmDeactivate: 'سيتم إخفاء هذا العميل من الطلبات الجديدة. متابعة؟',
        confirmActivate: 'إعادة تفعيل هذا العميل؟'
    };

    function toast(message, type) {
        var stack = document.getElementById('dsToasts');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'dsToasts';
            stack.className = 'ds-toast-stack';
            stack.setAttribute('role', 'status');
            stack.setAttribute('aria-live', 'polite');
            document.body.appendChild(stack);
        }
        var el = document.createElement('div');
        el.className = 'ds-toast ' + (type === 'err' ? 'err' : 'ok');
        el.textContent = message;
        stack.appendChild(el);
        setTimeout(function () { el.remove(); }, 4200);
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="ds-csrf"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function postJson(url, body) {
        body = body || {};
        if (!body.portal_token) {
            body.portal_token = new URLSearchParams(window.location.search).get('token') || '';
        }
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(body || {})
        }).then(function (res) {
            return res.json().catch(function () { return { success: false, message: AR.networkError }; })
                .then(function (data) { data.__status = res.status; return data; });
        }, function () {
            return { success: false, message: AR.networkError, __status: 0 };
        });
    }

    /** Disables a button while a request runs; blocks double clicks. */
    function guardButton(btn, runner) {
        if (!btn || btn.dataset.busy === '1') return;
        btn.dataset.busy = '1';
        btn.disabled = true;
        var label = btn.innerHTML;
        btn.innerHTML = '<span class="ds-spinner" aria-hidden="true"></span>';
        return Promise.resolve().then(runner).finally(function () {
            btn.dataset.busy = '0';
            btn.disabled = false;
            btn.innerHTML = label;
        });
    }

    // ---- Client form (add / edit) ------------------------------------------
    function bindClientForms() {
        document.querySelectorAll('form[data-ds-client-form]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var btn = form.querySelector('button[type="submit"]');
                var data = Object.fromEntries(new FormData(form).entries());
                guardButton(btn, function () {
                    return postJson('ajax/client_save.php', {
                        client_id: data.client_id || null,
                        name: data.name || '',
                        phone: data.phone || '',
                        notes: data.notes || ''
                    }).then(function (res) {
                        if (res.success) {
                            toast(res.message || 'تم الحفظ', 'ok');
                            setTimeout(function () { window.location.href = res.redirect || 'clients.php'; }, 500);
                        } else {
                            showFormError(form, res.message || AR.saveFailed);
                        }
                    });
                });
            });
        });
    }

    function showFormError(form, message) {
        var box = form.querySelector('[data-ds-form-error]');
        if (box) {
            box.textContent = message;
            box.hidden = false;
            box.setAttribute('tabindex', '-1');
            box.focus();
        } else {
            toast(message, 'err');
        }
    }

    // ---- Client activation toggle ------------------------------------------
    function bindClientToggles() {
        document.querySelectorAll('[data-ds-toggle-client]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var active = btn.dataset.active === '1';
                var msg = active ? AR.confirmDeactivate : AR.confirmActivate;
                if (!window.confirm(msg)) return;
                guardButton(btn, function () {
                    return postJson('ajax/client_toggle.php', { client_id: btn.dataset.clientId, active: !active })
                        .then(function (res) {
                            if (res.success) {
                                toast(res.message, 'ok');
                                setTimeout(function () { window.location.reload(); }, 400);
                            } else {
                                toast(res.message || AR.saveFailed, 'err');
                            }
                        });
                });
            });
        });
    }

    // ---- Order: fetch basket, review, save ------------------------------------
    var currentImport = null;

    function money(value, digits) {
        var n = Number(value) || 0;
        return n.toLocaleString('en-US', { minimumFractionDigits: digits || 2, maximumFractionDigits: digits || 2 });
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function renderReview(cart) {
        var box = document.getElementById('dsReview');
        if (!box) return;
        var items = Array.isArray(cart.items) ? cart.items : [];
        var pieces = items.reduce(function (sum, it) { return sum + (parseInt(it.quantity, 10) || 1); }, 0);
        var cards = items.map(function (it) {
            var qty = parseInt(it.quantity, 10) || 1;
            var img = it.image_url ? '<img src="' + escapeHtml(it.image_url) + '" alt="" loading="lazy">' : '<div></div>';
            var variant = [it.color, it.size].filter(Boolean).join(' / ');
            return '<div class="ds-line">' + img + '<div>' +
                '<div class="title">' + escapeHtml(it.title || 'منتج') + '</div>' +
                '<div class="sub">SKU: <span class="ds-num">' + escapeHtml(it.goods_sn || '—') + '</span>' + (variant ? ' · ' + escapeHtml(variant) : '') + '</div>' +
                '<div class="sub">الكمية: <span class="ds-num">' + qty + '</span></div>' +
                '</div></div>';
        }).join('');
        box.innerHTML = '<div class="ds-stats">' +
            '<div class="ds-stat"><div class="label">عدد القطع</div><div class="value ds-num">' + pieces + '</div></div>' +
            '<div class="ds-stat"><div class="label">عدد المنتجات</div><div class="value ds-num">' + items.length + '</div></div>' +
            '</div><div class="ds-lines">' + cards + '</div>';
        box.hidden = false;
        var save = document.getElementById('dsSaveBtn');
        if (save) save.disabled = false;
    }

    function bindOrderFetch() {
        var fetchBtn = document.getElementById('dsFetchBtn');
        if (!fetchBtn) return;
        var linkInput = document.getElementById('dsSheinLink');
        var status = document.getElementById('dsFetchStatus');
        fetchBtn.addEventListener('click', function () {
            var url = (linkInput.value || '').trim();
            if (url === '') {
                status.textContent = 'أدخل رابط سلة SHEIN أولًا.';
                status.className = 'ds-error';
                linkInput.focus();
                return;
            }
            status.className = 'sub';
            status.textContent = AR.fetching;
            guardButton(fetchBtn, function () {
                return postJson('../../modules/orders/ajax/fetch_shein_cart.php', {
                    url: url,
                    portal_token: fetchBtn.dataset.token
                }).then(function (res) {
                    if (!res.success) {
                        // Invalid or expired link: nothing saved, link stays in the field.
                        currentImport = null;
                        document.getElementById('dsSaveBtn').disabled = true;
                        document.getElementById('dsReview').hidden = true;
                        status.className = 'ds-error';
                        status.textContent = res.message || AR.fetchFailed;
                        return;
                    }
                    currentImport = res;
                    document.getElementById('dsImportToken').value = res.import_token || '';
                    status.className = 'ds-badge ok';
                    status.textContent = 'تم جلب ' + (res.items ? res.items.length : 0) + ' منتج';
                    renderReview(res);
                });
            });
        });
    }

    function bindOrderSave() {
        var form = document.getElementById('dsOrderForm');
        if (!form) return;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var saveBtn = document.getElementById('dsSaveBtn');
            if (!document.getElementById('dsImportToken').value) {
                toast('اجلب السلة أولًا قبل الحفظ.', 'err');
                return;
            }
            var data = Object.fromEntries(new FormData(form).entries());
            guardButton(saveBtn, function () {
                return postJson('ajax/order_save.php', {
                    client_id: data.client_id,
                    shein_link: data.shein_link,
                    extra_link: data.extra_link || '',
                    import_token: data.import_token
                }).then(function (res) {
                    if (res.success) {
                        toast(res.message || 'تم حفظ الطلب', 'ok');
                        setTimeout(function () { window.location.href = res.redirect || 'client.php'; }, 500);
                    } else {
                        toast(res.message || AR.saveFailed, 'err');
                    }
                });
            });
        });
    }

    // ---- Order delete -----------------------------------------------------------
    function bindClientDeletes() {
        document.querySelectorAll('[data-ds-delete-client]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!window.confirm('سيتم حذف العميل وجميع طلباته نهائياً. هل تريد المتابعة؟')) return;
                guardButton(btn, function () {
                    return postJson('ajax/client_delete.php', { client_id: btn.dataset.clientId }).then(function (res) {
                        if (res.success) {
                            toast(res.message || 'تم حذف العميل', 'ok');
                            setTimeout(function () { window.location.reload(); }, 400);
                        } else {
                            toast(res.message || AR.saveFailed, 'err');
                        }
                    });
                });
            });
        });
    }

    function bindOrderDelete() {
        document.querySelectorAll('[data-ds-delete-order]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!window.confirm(AR.confirmDelete)) return;
                guardButton(btn, function () {
                    return postJson('ajax/order_delete.php', { order_id: btn.dataset.orderId }).then(function (res) {
                        if (res.success) {
                            toast('تم حذف الطلب', 'ok');
                            var target = btn.dataset.redirect || res.redirect || 'index.php';
                            setTimeout(function () { window.location.href = target; }, 400);
                        } else {
                            toast(res.message || AR.saveFailed, 'err');
                        }
                    });
                });
            });
        });
    }

    // ---- Order page tabs (all / sorted / unsorted) -------------------------------
    function bindLineTabs() {
        var tabs = document.querySelectorAll('[data-ds-tab]');
        if (!tabs.length) return;
        var lines = document.querySelectorAll('[data-ds-line]');
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                var filter = tab.dataset.dsTab;
                tabs.forEach(function (t) { t.setAttribute('aria-selected', t === tab ? 'true' : 'false'); });
                lines.forEach(function (line) {
                    var sorted = line.dataset.dsLine === 'sorted';
                    line.hidden = !(filter === 'all' || (filter === 'sorted' && sorted) || (filter === 'unsorted' && !sorted));
                });
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindClientForms();
        bindClientToggles();
        bindClientDeletes();
        bindOrderFetch();
        bindOrderSave();
        bindOrderDelete();
        bindLineTabs();
    });

    window.DelegateSorting = { toast: toast, postJson: postJson, money: money };
})();
