(function (window, document) {
    'use strict';
    const panel = document.getElementById('sheinImportPanel');
    if (!panel) return;

    const urlInput = document.getElementById('sheinBasketUrl');
    const fetchButton = document.getElementById('fetchSheinCartBtn');
    const message = document.getElementById('sheinCartImportMessage');
    const tokenInput = document.getElementById('sheinCartImportToken');
    const rows = document.getElementById('sheinProductGroups');
    const reviewRows = document.getElementById('adminSheinReviewCards') || document.getElementById('portalSheinReviewCards');
    const summary = document.getElementById('sheinImportSummary');
    const appTotalInput = document.getElementById('sheinAppCheckoutTotalSar');
    const formWarning = document.getElementById('sheinFormValidationMessage');
    const priceDifferenceWarning = document.getElementById('sheinPriceDifferenceWarning');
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
            const priceInput = card.querySelector('.shein-item-price-sar');
            const qty = Math.max(1, Math.min(10000, parseInt(input.value, 10) || 1));
            input.value = qty;
            const price = Math.max(0, Number(priceInput.value) || 0);
            item.unit_price_sar = Math.round((price + Number.EPSILON) * 100) / 100;
            item.unit_price_yer = Math.round((item.unit_price_sar * importedCart.exchange_rate_sar_yer + Number.EPSILON) * 100) / 100;
            item.quantity = qty;
            const lineSar = Math.round((item.unit_price_sar * qty + Number.EPSILON) * 100) / 100;
            const lineYer = Math.round((item.unit_price_yer * qty + Number.EPSILON) * 100) / 100;
            const lineOriginalSar = Math.round((item.original_unit_price_sar * qty + Number.EPSILON) * 100) / 100;
            const discountPercent = item.original_unit_price_sar > item.unit_price_sar
                ? Math.round((1 - item.unit_price_sar / item.original_unit_price_sar) * 100)
                : 0;
            quantity += qty;
            totalSar += lineSar;
            totalYer += lineYer;
            originalSar += lineOriginalSar;
            card.querySelector('.shein-line-sar').textContent = formatMoney(lineSar);
            card.querySelector('.shein-line-yer').textContent = formatMoney(lineYer);
            card.querySelector('.shein-cart-yer-line').textContent = `${formatMoney(item.unit_price_yer)} YER · ${formatMoney(lineYer)} YER`;
            const discount = card.querySelector('.shein-discount-badge');
            discount.textContent = `−${discountPercent}%`;
            discount.classList.toggle('hidden', discountPercent <= 0);
            const originalPrice = card.querySelector('.shein-cart-original-price');
            originalPrice.textContent = `${formatMoney(item.original_unit_price_sar)} SAR`;
            originalPrice.classList.toggle('hidden', item.original_unit_price_sar <= item.unit_price_sar);
            card.querySelector('.shein-price-edited').classList.toggle('hidden', Math.abs(item.unit_price_sar - item.imported_unit_price_sar) < 0.005);
        });
        totalSar = Math.round((totalSar + Number.EPSILON) * 100) / 100;
        totalYer = Math.round((totalYer + Number.EPSILON) * 100) / 100;
        originalSar = Math.round((originalSar + Number.EPSILON) * 100) / 100;
        importedCart.item_count = quantity;
        importedCart.item_rows_total_sar = totalSar;
        importedCart.item_rows_total_yer = totalYer;
        const appTotal = appTotalInput.value.trim() === '' ? null : Number(appTotalInput.value);
        const hasAppTotal = appTotal !== null && Number.isFinite(appTotal) && appTotal >= 0;
        const accountDiscountSar = hasAppTotal ? Math.round((appTotal - totalSar + Number.EPSILON) * 100) / 100 : null;
        const accountDiscountYer = hasAppTotal ? Math.round((accountDiscountSar * importedCart.exchange_rate_sar_yer + Number.EPSILON) * 100) / 100 : null;
        const effectiveTotalYer = hasAppTotal
            ? Math.round((appTotal * importedCart.exchange_rate_sar_yer + Number.EPSILON) * 100) / 100
            : totalYer;
        importedCart.cart_total_sar = hasAppTotal ? appTotal : totalSar;
        importedCart.cart_total_yer = effectiveTotalYer;
        importedCart.shein_app_checkout_total_sar = hasAppTotal ? appTotal : null;
        importedCart.shein_account_discount_sar = accountDiscountSar;
        importedCart.shein_account_discount_yer = accountDiscountYer;
        document.getElementById('sheinTotalSar').textContent = formatMoney(totalSar);
        document.getElementById('sheinExchangeRate').textContent = formatMoney(importedCart.exchange_rate_sar_yer);
        document.getElementById('sheinTotalYer').textContent = formatMoney(totalYer);
        document.getElementById('sheinOriginalTotalSar').textContent = formatMoney(originalSar);
        document.getElementById('sheinProductDiscountSar').textContent = formatMoney(Math.max(0, originalSar - totalSar));
        document.getElementById('sheinAccountDiscountSar').textContent = hasAppTotal ? formatMoney(accountDiscountSar) : '—';
        document.getElementById('sheinAccountDiscountYer').textContent = hasAppTotal ? formatMoney(accountDiscountYer) : '—';
        document.getElementById('sheinEffectiveTotalYer').textContent = formatMoney(effectiveTotalYer);
        const linkTotal = Number(importedCart.link_cart_total_sar ?? totalSar);
        priceDifferenceWarning.classList.toggle('hidden', hasAppTotal && linkTotal > 0 && Math.abs(appTotal - linkTotal) / linkTotal <= 0.01);
        const orderLinkSelector = panel.dataset.orderLinkSelector;
        const orderLink = orderLinkSelector ? document.querySelector(orderLinkSelector) : null;
        if (orderLink) orderLink.value = urlInput.value.trim();
        document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: importedCart }));
        renderReviewCards();
    }

    function renderReviewCards() {
        if (!reviewRows || !importedCart) return;
        reviewRows.hidden = false;
        reviewRows.innerHTML = importedCart.items.map(item => {
            const title = escapeHtml(item.title || '');
            const image = item.image_url ? `<img src="${escapeHtml(item.image_url)}" alt="${title}" class="shein-cart-image" loading="eager">` : '';
            const variant = item.attributes || [item.color, item.size].filter(Boolean).join(' / ');
            const note = item.short_note || (item.availability === 'sold_out' ? 'نفدت الكمية' : '');
            const original = Number(item.original_unit_price_sar) || 0;
            const current = Number(item.unit_price_sar) || 0;
            const discount = original > current ? Math.round((1 - current / original) * 100) : 0;
            return `<article class="shein-cart-card${image ? '' : ' shein-cart-card-no-image'}">${image}<div class="shein-cart-content">
                <h4 class="shein-cart-title" title="${title}">${title}</h4>
                ${item.seller_name ? `<div class="shein-cart-seller">${escapeHtml(item.seller_name)}</div>` : ''}
                ${variant ? `<div class="shein-cart-variant">${escapeHtml(variant)}</div>` : ''}
                ${note ? `<div class="shein-cart-note">${escapeHtml(note)}</div>` : ''}
                <div class="shein-cart-price-line"><strong class="shein-cart-current-price">${formatMoney(current)} <span>SAR</span></strong>
                    ${original > current ? `<s class="shein-cart-original-price">${formatMoney(original)} SAR</s><span class="shein-cart-discount">−${discount}%</span>` : ''}
                </div><div class="shein-cart-yer-line">${formatMoney(Number(item.unit_price_yer))} YER · ${formatMoney(Number(item.unit_price_yer) * Number(item.quantity))} YER</div>
                <div class="shein-cart-readonly-quantity"><span class="shein-cart-readonly-chevron">⌄</span><span>${Math.max(1, parseInt(item.quantity, 10) || 1)}</span></div>
            </div></article>`;
        }).join('');
    }

    function renderCart(cart) {
        importedCart = cart;
        rows.replaceChildren();
        cart.items.forEach((item, index) => {
            const card = document.createElement('article');
            card.className = `shein-cart-card${item.image_url ? '' : ' shein-cart-card-no-image'}`;
            card.dataset.sheinIndex = String(index);
            const image = item.image_url
                ? `<img src="${escapeHtml(item.image_url)}" alt="${escapeHtml(item.title)}" loading="eager" class="shein-cart-image">`
                : '';
            const variant = item.attributes || [item.color, item.size].filter(Boolean).join(' / ');
            const note = item.short_note || (item.availability === 'sold_out' ? 'نفدت الكمية' : '');
            const original = Number(item.original_unit_price_sar) || 0;
            const discountPercent = original > Number(item.unit_price_sar)
                ? Math.round((1 - Number(item.unit_price_sar) / original) * 100)
                : 0;
            card.innerHTML = `${image}<div class="shein-cart-content">
                <h4 class="shein-cart-title" title="${escapeHtml(item.title)}">${escapeHtml(item.title)}</h4>
                ${item.seller_name ? `<div class="shein-cart-seller"><i class="fas fa-store shein-cart-store-icon" aria-hidden="true"></i>${escapeHtml(item.seller_name)}</div>` : ''}
                ${variant ? `<div class="shein-cart-variant">${escapeHtml(variant)}</div>` : ''}
                ${note ? `<div class="shein-cart-note">${escapeHtml(note)}</div>` : ''}
                <div class="shein-cart-price-line">
                    <input type="number" min="0" step="0.01" inputmode="decimal" aria-label="سعر الوحدة بالريال السعودي" name="shein_items[${index}][unit_price_sar]" value="${formatMoney(item.unit_price_sar).replace(/,/g, '')}" class="shein-item-price-sar shein-cart-edit-price">
                    <span class="shein-price-edited hidden shein-cart-price-edited">edited</span>
                    <s class="shein-cart-original-price${original > Number(item.unit_price_sar) ? '' : ' hidden'}">${original > Number(item.unit_price_sar) ? `${formatMoney(original)} SAR` : ''}</s>
                    <span class="shein-cart-discount shein-discount-badge${discountPercent > 0 ? '' : ' hidden'}">−${discountPercent}%</span>
                </div>
                <div class="shein-cart-yer-line">${formatMoney(item.unit_price_yer)} YER · ${formatMoney(item.unit_price_yer * item.quantity)} YER</div>
                <div class="shein-cart-quantity-selector">
                    <button type="button" class="shein-quantity-step" data-delta="-1" aria-label="تقليل الكمية">−</button>
                    <input type="number" min="1" max="10000" value="${Math.max(1, parseInt(item.quantity, 10) || 1)}" class="shein-item-quantity" name="shein_items[${index}][quantity]" aria-label="الكمية">
                    <button type="button" class="shein-quantity-step" data-delta="1" aria-label="زيادة الكمية">+</button>
                </div>
                <span class="shein-line-sar hidden">${formatMoney(item.unit_price_sar * item.quantity)}</span>
                <span class="shein-line-yer hidden">${formatMoney(item.unit_price_yer * item.quantity)}</span>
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
        if (event.target.matches('.shein-item-quantity, .shein-item-price-sar')) recalculate();
    });

    appTotalInput.addEventListener('input', recalculate);

    function setManualFieldsEnabled(enabled) {
        const selector = panel.dataset.manualFieldsSelector;
        const manualFields = selector ? document.querySelector(selector) : null;
        if (!manualFields) return;
        manualFields.classList.toggle('hidden', !enabled);
        manualFields.querySelectorAll('input, select, textarea, button').forEach(input => { input.disabled = !enabled; });
    }

    const form = panel.closest('form');
    if (form) {
        form.addEventListener('invalid', () => {
            formWarning.textContent = 'يرجى مراجعة الحقول المطلوبة المشار إليها قبل إرسال الطلب.';
            formWarning.classList.remove('hidden');
        }, true);
        form.addEventListener('input', () => formWarning.classList.add('hidden'));
    }

    fetchButton.addEventListener('click', async () => {
        const url = urlInput.value.trim();
        if (!url) return showMessage('أدخل رابط سلة SHEIN أولاً.', 'error');
        fetchButton.disabled = true;
        fetchButton.textContent = 'جاري جلب السلة…';
        message.className = 'hidden';
        appTotalInput.value = '';
        priceDifferenceWarning.classList.add('hidden');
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
            data.link_cart_total_sar = Number(data.cart_total_sar);
            renderCart(data);
            renderReviewCards();
            setManualFieldsEnabled(false);
            formWarning.classList.add('hidden');
            showMessage(`تم جلب ${data.product_count} منتجًا. تحقق من الكميات والأسعار قبل الإرسال.`, 'success');
        } catch (error) {
            importedCart = null;
            tokenInput.value = '';
            rows.replaceChildren();
            if (reviewRows) { reviewRows.replaceChildren(); reviewRows.hidden = true; }
            summary.classList.add('hidden');
            setManualFieldsEnabled(true);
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
        if (reviewRows) { reviewRows.replaceChildren(); reviewRows.hidden = true; }
        summary.classList.add('hidden');
        appTotalInput.value = '';
        priceDifferenceWarning.classList.add('hidden');
        setManualFieldsEnabled(true);
        message.className = 'hidden';
        document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: null }));
    });
})(window, document);
