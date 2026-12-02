(function (window, document) {
    'use strict';
    const panel = document.getElementById('sheinImportPanel');
    if (!panel) return;

    const urlInput = document.getElementById('sheinBasketUrl');
    const fetchButton = document.getElementById('fetchSheinCartBtn');
    const message = document.getElementById('sheinCartImportMessage');
    const tokenInput = document.getElementById('sheinCartImportToken');
    const rows = document.getElementById('sheinProductGroups');
    const summary = document.getElementById('sheinImportSummary');
    let importedCart = null;

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[char]));
    }

    function formatMoney(value) {
        return (Number(value) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function showMessage(text, type) {
        message.textContent = text;
        message.className = `rounded-lg p-3 text-sm ${type === 'error' ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800'}`;
    }

    function recalculate() {
        if (!importedCart) return;
        let quantity = 0;
        let totalSar = 0;
        let totalYer = 0;
        let originalSar = 0;
        rows.querySelectorAll('[data-shein-index]').forEach(card => {
            const index = Number(card.dataset.sheinIndex);
            const item = importedCart.items[index];
            const input = card.querySelector('.shein-item-quantity');
            const qty = Math.max(1, Math.min(10000, parseInt(input.value, 10) || 1));
            input.value = qty;
            item.quantity = qty;
            const lineSar = Math.round((item.unit_price_sar * qty + Number.EPSILON) * 100) / 100;
            const lineYer = Math.round((item.unit_price_yer * qty + Number.EPSILON) * 100) / 100;
            const lineOriginalSar = Math.round((item.original_unit_price_sar * qty + Number.EPSILON) * 100) / 100;
            quantity += qty;
            totalSar += lineSar;
            totalYer += lineYer;
            originalSar += lineOriginalSar;
            card.querySelector('.shein-line-sar').textContent = formatMoney(lineSar);
            card.querySelector('.shein-line-yer').textContent = formatMoney(lineYer);
        });
        totalSar = Math.round((totalSar + Number.EPSILON) * 100) / 100;
        totalYer = Math.round((totalYer + Number.EPSILON) * 100) / 100;
        originalSar = Math.round((originalSar + Number.EPSILON) * 100) / 100;
        importedCart.item_count = quantity;
        importedCart.cart_total_sar = totalSar;
        importedCart.cart_total_yer = totalYer;
        document.getElementById('sheinTotalSar').textContent = formatMoney(totalSar);
        document.getElementById('sheinExchangeRate').textContent = formatMoney(importedCart.exchange_rate_sar_yer);
        document.getElementById('sheinTotalYer').textContent = formatMoney(totalYer);
        document.getElementById('sheinOriginalTotalSar').textContent = formatMoney(originalSar);
        document.getElementById('sheinProductDiscountSar').textContent = formatMoney(Math.max(0, originalSar - totalSar));
        const orderLinkSelector = panel.dataset.orderLinkSelector;
        const orderLink = orderLinkSelector ? document.querySelector(orderLinkSelector) : null;
        if (orderLink) orderLink.value = urlInput.value.trim();
        document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: importedCart }));
    }

    function renderCart(cart) {
        importedCart = cart;
        rows.replaceChildren();
        cart.items.forEach((item, index) => {
            const card = document.createElement('article');
            card.className = 'grid grid-cols-1 gap-4 rounded-xl border border-gray-200 bg-white p-3 sm:grid-cols-[112px_1fr]';
            card.dataset.sheinIndex = String(index);
            const image = item.image_url
                ? `<img src="${escapeHtml(item.image_url)}" alt="${escapeHtml(item.title)}" loading="eager" class="h-28 w-28 rounded-lg bg-gray-50 object-contain">`
                : `<div class="flex h-28 w-28 items-center justify-center rounded-lg bg-gray-100 text-xs text-gray-500">لا توجد صورة</div>`;
            card.innerHTML = `${image}<div class="space-y-2">
                <h4 class="font-bold text-gray-900">${escapeHtml(item.title)}</h4>
                <div class="grid grid-cols-1 gap-1 text-sm text-gray-700 sm:grid-cols-2">
                    <div><span class="text-gray-500">قبل خصم SHEIN:</span> <s>${formatMoney(item.original_unit_price_sar)} SAR</s> · السعر الحالي: <strong>${formatMoney(item.unit_price_sar)} SAR</strong> (<strong>${formatMoney(item.unit_price_yer)} YER</strong>)</div>
                    <div>خصم سعر المنتج: ${formatMoney(item.unit_discount_sar)} SAR · الحالة: ${item.availability === 'sold_out' ? 'نفد من المخزون' : 'متوفر حسب بيانات SHEIN'}</div>
                    <div>اللون: ${escapeHtml(item.color || 'غير محدد')}</div>
                    <div>المقاس: ${escapeHtml(item.size || 'غير محدد')}</div>
                    <div>SKU: <span dir="ltr" class="inline-block">${escapeHtml(item.goods_sn)}</span></div>
                    <div class="sm:col-span-2">تفاصيل: ${escapeHtml(item.attributes || '—')}</div>
                </div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t pt-2 text-sm">
                    <span>الكمية</span>
                    <button type="button" class="shein-quantity-step rounded border px-3 py-1 font-bold" data-delta="-1" aria-label="تقليل الكمية">−</button>
                    <input type="number" min="1" max="10000" value="${Math.max(1, parseInt(item.quantity, 10) || 1)}" class="shein-item-quantity w-20 rounded border p-1 text-center" name="shein_items[${index}][quantity]">
                    <button type="button" class="shein-quantity-step rounded border px-3 py-1 font-bold" data-delta="1" aria-label="زيادة الكمية">+</button>
                    <span>إجمالي SAR: <strong class="shein-line-sar">${formatMoney(item.unit_price_sar * item.quantity)}</strong></span>
                    <span>إجمالي YER: <strong class="shein-line-yer">${formatMoney(item.unit_price_yer * item.quantity)}</strong></span>
                </div>
            </div>`;
            rows.appendChild(card);
        });
        summary.classList.remove('hidden');
        recalculate();
    }

    rows.addEventListener('click', event => {
        const button = event.target.closest('.shein-quantity-step');
        if (!button) return;
        const input = button.closest('[data-shein-index]').querySelector('.shein-item-quantity');
        input.value = Math.max(1, (parseInt(input.value, 10) || 1) + Number(button.dataset.delta || 0));
        recalculate();
    });
    rows.addEventListener('input', event => {
        if (event.target.matches('.shein-item-quantity')) recalculate();
    });

    fetchButton.addEventListener('click', async () => {
        const url = urlInput.value.trim();
        if (!url) return showMessage('أدخل رابط سلة SHEIN أولاً.', 'error');
        fetchButton.disabled = true;
        fetchButton.textContent = 'جاري جلب السلة…';
        message.className = 'hidden';
        try {
            const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';
            const portalToken = new URLSearchParams(window.location.search).get('token') || '';
            const response = await fetch(panel.dataset.endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ url, portal_token: portalToken })
            });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'تعذر جلب السلة.');
            tokenInput.value = data.import_token;
            renderCart(data);
            const manualFields = panel.dataset.manualFieldsSelector ? document.querySelector(panel.dataset.manualFieldsSelector) : null;
            manualFields?.classList.add('hidden');
            manualFields?.querySelectorAll('[required]').forEach(input => { input.dataset.sheinRequired = '1'; input.required = false; });
            showMessage(`تم جلب ${data.product_count} منتجًا. تحقق من الكميات والأسعار قبل الإرسال.`, 'success');
        } catch (error) {
            importedCart = null;
            tokenInput.value = '';
            rows.replaceChildren();
            summary.classList.add('hidden');
            const manualFields = panel.dataset.manualFieldsSelector ? document.querySelector(panel.dataset.manualFieldsSelector) : null;
            manualFields?.classList.remove('hidden');
            manualFields?.querySelectorAll('[data-shein-required="1"]').forEach(input => { input.required = true; delete input.dataset.sheinRequired; });
            document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: null }));
            showMessage(error.message || 'حدث خطأ أثناء جلب سلة SHEIN.', 'error');
        } finally {
            fetchButton.disabled = false;
            fetchButton.innerHTML = '<i class="fas fa-cloud-download-alt ml-1"></i> جلب سلة SHEIN';
        }
    });

    urlInput.addEventListener('input', () => {
        if (!tokenInput.value) return;
        tokenInput.value = '';
        importedCart = null;
        rows.replaceChildren();
        summary.classList.add('hidden');
        const manualFields = panel.dataset.manualFieldsSelector ? document.querySelector(panel.dataset.manualFieldsSelector) : null;
        manualFields?.classList.remove('hidden');
        manualFields?.querySelectorAll('[data-shein-required="1"]').forEach(input => { input.required = true; delete input.dataset.sheinRequired; });
        message.className = 'hidden';
        document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: null }));
    });
})(window, document);
