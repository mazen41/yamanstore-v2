(function (window, document) {
    'use strict';
    const panel = document.getElementById('sheinImportPanel');
    if (!panel) return;

    const urlInput = document.getElementById('sheinBasketUrl');
    const fetchButton = document.getElementById('fetchSheinCartBtn');
    const addRowButton = document.getElementById('sheinAddManualRow');
    const requestedLineCount = document.getElementById('sheinRequestedLineCount');
    const message = document.getElementById('sheinCartImportMessage');
    const tokenInput = document.getElementById('sheinCartImportToken');
    const rows = document.getElementById('sheinProductGroups');
    const summary = document.getElementById('sheinImportSummary');
    const appTotalInput = document.getElementById('sheinAppCheckoutTotalSar');
    const appTotalYerInput = document.getElementById('sheinAppCheckoutTotalYer');
    const appTotalMode = document.getElementById('sheinAppCheckoutTotalMode');
    const appTotalEditedCurrency = document.getElementById('sheinAppCheckoutTotalEditedCurrency');
    const useComputedTotalButton = document.getElementById('sheinUseComputedTotal');
    const formWarning = document.getElementById('sheinFormValidationMessage');
    const priceDifferenceWarning = document.getElementById('sheinPriceDifferenceWarning');
    const lineCounter = document.getElementById('sheinLineCounter');
    const toggleProductsBtn = document.getElementById('sheinToggleProductsBtn');
    const canAddManualRows = panel.dataset.allowManualRows === '1';
    const hideSummary = panel.dataset.hideSummary === '1';
    const collapsibleProducts = panel.dataset.collapsibleProducts === '1';
    let importedCart = null;
    let appTotalManuallyEdited = false;
    let manualRows = [];
    let productsExpanded = !collapsibleProducts;

    addRowButton.disabled = !canAddManualRows;
    if (!canAddManualRows) addRowButton.classList.add('hidden');

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[char]));
    }

    function formatMoney(value) {
        return (Number(value) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function showMessage(text, type) {
        if (/HTTP غير متاح/i.test(String(text || ''))) text = 'الرابط غير صالح أو منتهي';
        if (!String(text || '').trim()) {
            message.textContent = '';
            message.className = 'hidden';
            return;
        }
        message.textContent = text;
        message.className = `rounded-lg p-3 text-sm ${type === 'error' ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800'}`;
    }

    function updateLineCounter() {
        const liveImported = importedCart?.items.filter(item => !item._removed) || [];
        const importedPieces = liveImported.reduce((sum, item) => sum + Math.max(1, parseInt(item.quantity, 10) || 1), 0);
        const importedSkuCount = liveImported.reduce((sum, item) => sum + (String(item.goods_sn || '').trim() !== '' ? Math.max(1, parseInt(item.quantity, 10) || 1) : 0), 0);
        const manualPieces = manualRows.reduce((sum, item) => {
            const hasData = String(item.name || '').trim() !== '' || String(item.sku || '').trim() !== '' || (Number(item.unit_price_sar) || 0) > 0;
            return sum + (hasData ? Math.max(1, parseInt(item.quantity, 10) || 1) : 1);
        }, 0);
        const manualSkuCount = manualRows.reduce((sum, item) => sum + (String(item.sku || '').trim() !== '' ? Math.max(1, parseInt(item.quantity, 10) || 1) : 0), 0);
        const totalPieces = importedPieces + manualPieces;
        lineCounter.textContent = `SKU: ${importedSkuCount + manualSkuCount}/${totalPieces}`;
    }

    function syncRequestedLineCount() {
        if (!importedCart) return;
        const fetchedLineCount = importedCart.items.filter(item => !item._removed).length;
        let requested = parseInt(requestedLineCount.value, 10);
        if (!Number.isInteger(requested) || requested < 1) requested = fetchedLineCount;
        requested = Math.max(fetchedLineCount, requested);
        requestedLineCount.value = String(requested);
        let desiredManualRows = requested - fetchedLineCount;
        while (manualRows.length < desiredManualRows) manualRows.push({ name: '', sku: '', unit_price_sar: '', quantity: '' });
        while (manualRows.length > desiredManualRows) {
            const last = manualRows[manualRows.length - 1];
            const blank = !String(last.name || '').trim() && !String(last.sku || '').trim()
                && !String(last.unit_price_sar || '').trim() && !String(last.quantity || '').trim();
            if (!blank) break;
            manualRows.pop();
        }
        requestedLineCount.value = String(fetchedLineCount + manualRows.length);
    }

    function recalculate() {
        if (!importedCart) {
            priceDifferenceWarning.classList.add('hidden');
            updateLineCounter();
            if (manualRows.length > 0) {
                const fallbackRate = Number(panel.dataset.exchangeRate || 0) || 140;
                let mQty = 0;
                let mTotalYer = 0;
                manualRows.forEach((item, index) => {
                    const card = rows.querySelector(`[data-shein-manual-index="${index}"]`);
                    if (!card) return;
                    const priceInput = card.querySelector('.shein-item-price-sar');
                    const quantityInput = card.querySelector('.shein-item-quantity');
                    item.name = card.querySelector('.shein-item-name').value;
                    item.sku = card.querySelector('.shein-item-sku').value;
                    item.unit_price_sar = priceInput.value;
                    const qty = Math.max(1, Math.min(10000, parseInt(quantityInput.value, 10) || 1));
                    item.quantity = String(qty);
                    const unitSar = item.unit_price_sar.trim() === '' ? 0 : Math.max(0, Number(item.unit_price_sar) || 0);
                    const lineSar = Math.round((unitSar * qty + Number.EPSILON) * 100) / 100;
                    const lineYer = Math.round((lineSar * fallbackRate + Number.EPSILON) * 100) / 100;
                    const hasData = String(item.name || '').trim() !== '' || String(item.sku || '').trim() !== '' || unitSar > 0;
                    if (hasData) mQty += qty;
                    mTotalYer = Math.round((mTotalYer + lineYer + Number.EPSILON) * 100) / 100;
                    card.querySelector('.shein-line-sar').textContent = formatMoney(lineSar);
                    card.querySelector('.shein-line-yer').textContent = formatMoney(lineYer);
                    card.querySelector('.shein-cart-yer-line').textContent = `${formatMoney(lineYer)} YER`;
                });
                document.dispatchEvent(new CustomEvent('yaman:shein-manual-only-change', { detail: { count: mQty, totalYer: mTotalYer } }));
            }
            return;
        }
        const rate = Number(importedCart.exchange_rate_sar_yer);
        let quantity = 0;
        let totalSar = 0;
        let totalYer = 0;
        let originalSar = 0;

        rows.querySelectorAll('[data-shein-index]').forEach(card => {
            const index = Number(card.dataset.sheinIndex);
            const item = importedCart.items[index];
            if (!item || item._removed) return;
            const input = card.querySelector('.shein-item-quantity');
            const priceInput = card.querySelector('.shein-item-price-sar');
            const qty = Math.max(1, Math.min(10000, parseInt(input.value, 10) || 1));
            input.value = qty;
            const price = Math.max(0, Number(priceInput.value) || 0);
            item.unit_price_sar = Math.round((price + Number.EPSILON) * 10000) / 10000;
            item.unit_price_yer = Math.round((item.unit_price_sar * rate + Number.EPSILON) * 100) / 100;
            item.quantity = qty;
            const lineSar = Math.round((item.unit_price_sar * qty + Number.EPSILON) * 100) / 100;
            const lineYer = Math.round((item.unit_price_yer * qty + Number.EPSILON) * 100) / 100;
            const lineOriginalSar = Math.round(((Number(item.original_unit_price_sar) || item.unit_price_sar) * qty + Number.EPSILON) * 100) / 100;
            const discountPercent = lineOriginalSar > lineSar && lineOriginalSar > 0
                ? Math.round((1 - item.unit_price_sar / (Number(item.original_unit_price_sar) || item.unit_price_sar)) * 100)
                : 0;
            quantity += qty;
            totalSar += lineSar;
            totalYer += lineYer;
            originalSar += lineOriginalSar;
            card.querySelector('.shein-line-sar').textContent = formatMoney(lineSar);
            card.querySelector('.shein-line-yer').textContent = formatMoney(lineYer);
            const totalSarInput = card.querySelector('.shein-item-total-sar');
            if (totalSarInput && document.activeElement !== totalSarInput) {
                totalSarInput.value = lineSar.toFixed(2);
            }
            card.querySelector('.shein-cart-yer-line').textContent = `${formatMoney(lineYer)} YER`;
            const discount = card.querySelector('.shein-discount-badge');
            discount.textContent = `−${discountPercent}%`;
            discount.classList.toggle('hidden', discountPercent <= 0);
            const originalPrice = card.querySelector('.shein-cart-original-price');
            originalPrice.textContent = `${formatMoney(Number(item.original_unit_price_sar) || item.unit_price_sar)} SAR`;
            originalPrice.classList.toggle('hidden', (Number(item.original_unit_price_sar) || item.unit_price_sar) <= item.unit_price_sar);
            card.querySelector('.shein-price-edited').classList.toggle('hidden', Math.abs(item.unit_price_sar - item.imported_unit_price_sar) < 0.005);
        });

        manualRows.forEach((item, index) => {
            const card = rows.querySelector(`[data-shein-manual-index="${index}"]`);
            if (!card) return;
            const priceInput = card.querySelector('.shein-item-price-sar');
            const quantityInput = card.querySelector('.shein-item-quantity');
            item.name = card.querySelector('.shein-item-name').value;
            item.sku = card.querySelector('.shein-item-sku').value;
            item.unit_price_sar = priceInput.value;
            const qty = Math.max(1, Math.min(10000, parseInt(quantityInput.value, 10) || 1));
            item.quantity = quantityInput.value;
            const unitSar = item.unit_price_sar.trim() === '' ? 0 : Math.max(0, Number(item.unit_price_sar) || 0);
            item.unit_price_yer = Math.round((unitSar * rate + Number.EPSILON) * 100) / 100;
            const lineSar = Math.round((unitSar * qty + Number.EPSILON) * 100) / 100;
            const lineYer = Math.round((item.unit_price_yer * qty + Number.EPSILON) * 100) / 100;
            const hasManualProduct = String(item.name || '').trim() !== '' || String(item.sku || '').trim() !== '' || unitSar > 0;
            if (hasManualProduct) quantity += qty;
            totalSar += lineSar;
            totalYer += lineYer;
            originalSar += lineSar;
            card.querySelector('.shein-line-sar').textContent = formatMoney(lineSar);
            card.querySelector('.shein-line-yer').textContent = formatMoney(lineYer);
            const totalSarInput = card.querySelector('.shein-item-total-sar');
            if (totalSarInput && document.activeElement !== totalSarInput) {
                totalSarInput.value = lineSar.toFixed(2);
            }
            card.querySelector('.shein-cart-yer-line').textContent = `${formatMoney(lineYer)} YER`;
        });

        totalSar = Math.round((totalSar + Number.EPSILON) * 100) / 100;
        totalYer = Math.round((totalYer + Number.EPSILON) * 100) / 100;
        originalSar = Math.round((originalSar + Number.EPSILON) * 100) / 100;
        importedCart.item_count = quantity;
        importedCart.item_rows_total_sar = totalSar;
        importedCart.item_rows_total_yer = totalYer;

        if (!appTotalManuallyEdited) {
            appTotalInput.value = totalSar.toFixed(2);
            appTotalYerInput.value = totalYer.toFixed(2);
        }
        const rawAppTotal = appTotalEditedCurrency.value === 'yer' ? appTotalYerInput.value.trim() : appTotalInput.value.trim();
        const enteredAppTotal = rawAppTotal === '' ? null : Number(rawAppTotal);
        let appTotalSar = totalSar;
        let appTotalYer = totalYer;
        if (appTotalManuallyEdited && enteredAppTotal !== null && Number.isFinite(enteredAppTotal) && enteredAppTotal >= 0) {
            if (appTotalEditedCurrency.value === 'yer') {
                appTotalYer = Math.round((enteredAppTotal + Number.EPSILON) * 100) / 100;
                appTotalSar = Math.round((appTotalYer / rate + Number.EPSILON) * 100) / 100;
                appTotalInput.value = appTotalSar.toFixed(2);
            } else {
                appTotalSar = Math.round((enteredAppTotal + Number.EPSILON) * 100) / 100;
                appTotalYer = Math.round((appTotalSar * rate + Number.EPSILON) * 100) / 100;
                appTotalYerInput.value = appTotalYer.toFixed(2);
            }
        }
        const hasAppTotal = appTotalManuallyEdited && enteredAppTotal !== null && Number.isFinite(enteredAppTotal) && enteredAppTotal >= 0;
        const accountDiscountSar = hasAppTotal ? Math.round((appTotalSar - totalSar + Number.EPSILON) * 100) / 100 : 0;
        const accountDiscountYer = hasAppTotal ? Math.round((appTotalYer - totalYer + Number.EPSILON) * 100) / 100 : 0;
        importedCart.cart_total_sar = appTotalSar;
        importedCart.cart_total_yer = appTotalYer;
        importedCart.shein_app_checkout_total_sar = appTotalSar;
        importedCart.shein_app_checkout_total_yer = appTotalYer;
        importedCart.shein_account_discount_sar = accountDiscountSar;
        importedCart.shein_account_discount_yer = accountDiscountYer;
        document.getElementById('sheinTotalSar').textContent = formatMoney(totalSar);
        document.getElementById('sheinExchangeRate').textContent = formatMoney(rate);
        document.getElementById('sheinTotalYer').textContent = formatMoney(totalYer);
        document.getElementById('sheinOriginalTotalSar').textContent = formatMoney(originalSar);
        document.getElementById('sheinProductDiscountSar').textContent = formatMoney(Math.max(0, originalSar - totalSar));
        document.getElementById('sheinAccountDiscountSar').textContent = hasAppTotal ? formatMoney(accountDiscountSar) : '—';
        document.getElementById('sheinAccountDiscountYer').textContent = hasAppTotal ? formatMoney(accountDiscountYer) : '—';
        document.getElementById('sheinEffectiveTotalYer').textContent = formatMoney(appTotalYer);
        const editedCurrencyComputedTotal = appTotalEditedCurrency.value === 'yer' ? totalYer : totalSar;
        priceDifferenceWarning.classList.toggle('hidden', !hasAppTotal || Math.abs(enteredAppTotal - editedCurrencyComputedTotal) < 0.005);
        useComputedTotalButton.classList.toggle('hidden', !appTotalManuallyEdited);
        appTotalMode.value = appTotalManuallyEdited ? 'manual' : 'auto';
        const orderLinkSelector = panel.dataset.orderLinkSelector;
        const orderLink = orderLinkSelector ? document.querySelector(orderLinkSelector) : null;
        if (orderLink) orderLink.value = urlInput.value.trim();
        updateLineCounter();
        document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: importedCart }));
    }

    function renderImportedItem(item, index) {
        if (item._removed) {
            const removed = document.createElement('input');
            removed.type = 'hidden';
            removed.name = `shein_items[${index}][removed]`;
            removed.value = '1';
            rows.appendChild(removed);
            return;
        }
        const card = document.createElement('article');
        card.className = `shein-cart-card${item.image_url ? '' : ' shein-cart-card-no-image'}`;
        card.dataset.sheinIndex = String(index);
        const image = item.image_url ? `<img src="${escapeHtml(item.image_url)}" alt="${escapeHtml(item.title)}" loading="eager" class="shein-cart-image">` : '';
        const variant = item.attributes || [item.color, item.size].filter(Boolean).join(' / ');
        const note = item.short_note || (item.availability === 'sold_out' ? 'نفدت الكمية' : '');
        const original = Number(item.original_unit_price_sar) || Number(item.unit_price_sar) || 0;
        const discountPercent = original > Number(item.unit_price_sar) ? Math.round((1 - Number(item.unit_price_sar) / original) * 100) : 0;
        card.innerHTML = `${image}<div class="shein-cart-content">
            <h4 class="shein-cart-title" title="${escapeHtml(item.title)}">${escapeHtml(item.title)}</h4>
            ${item.seller_name ? `<div class="shein-cart-seller"><i class="fas fa-store shein-cart-store-icon" aria-hidden="true"></i>${escapeHtml(item.seller_name)}</div>` : ''}
            ${variant ? `<div class="shein-cart-variant">${escapeHtml(variant)}</div>` : ''}
            ${note ? `<div class="shein-cart-note">${escapeHtml(note)}</div>` : ''}
            <div class="shein-cart-price-line">
                <input type="number" min="0" step="0.0001" inputmode="decimal" aria-label="سعر الوحدة بالريال السعودي" name="shein_items[${index}][unit_price_sar]" value="${Number(item.unit_price_sar || 0)}" class="shein-item-price-sar shein-cart-edit-price">
                <span class="shein-price-edited hidden shein-cart-price-edited">edited</span>
                <s class="shein-cart-original-price${original > Number(item.unit_price_sar) ? '' : ' hidden'}">${formatMoney(original)} SAR</s>
                <span class="shein-cart-discount shein-discount-badge${discountPercent > 0 ? '' : ' hidden'}">−${discountPercent}%</span>
            </div>
            <div class="mt-1 flex items-center gap-2 text-xs text-gray-600">
                <span>الإجمالي (SAR):</span>
                <input type="number" min="0" step="0.01" inputmode="decimal" aria-label="إجمالي السطر بالريال السعودي" value="${(Number(item.unit_price_sar) * Math.max(1, parseInt(item.quantity, 10) || 1)).toFixed(2)}" class="shein-item-total-sar shein-cart-edit-price">
            </div>
            <div class="shein-cart-yer-line">${formatMoney(Number(item.unit_price_yer) * Number(item.quantity))} YER</div>
            <div class="font-mono text-xs text-gray-500" dir="ltr">SKU: ${escapeHtml(item.goods_sn || '')}</div>
            <div class="shein-cart-quantity-selector">
                <button type="button" class="shein-quantity-step" data-delta="-1" aria-label="تقليل الكمية">−</button>
                <input type="number" min="1" max="10000" value="${Math.max(1, parseInt(item.quantity, 10) || 1)}" class="shein-item-quantity" name="shein_items[${index}][quantity]" aria-label="الكمية" inputmode="numeric">
                <button type="button" class="shein-quantity-step" data-delta="1" aria-label="زيادة الكمية">+</button>
            </div>
            ${item.quantity_available === false ? '<p class="text-xs text-amber-700">الكمية غير متاحة من الرابط، عدلها يدوي</p>' : ''}
            <span class="shein-line-sar hidden">${formatMoney(Number(item.unit_price_sar) * Number(item.quantity))}</span>
            <span class="shein-line-yer hidden">${formatMoney(Number(item.unit_price_yer) * Number(item.quantity))}</span>
        </div><button type="button" class="shein-remove-row rounded border border-red-200 px-2 py-1 text-sm text-red-700" aria-label="حذف السطر">حذف</button>`;
        rows.appendChild(card);
    }

    function renderManualRow(item, index) {
        const formIndex = (importedCart?.items.length || 0) + index;
        const card = document.createElement('article');
        card.className = 'shein-cart-card shein-cart-card-no-image shein-manual-row';
        card.dataset.sheinManualIndex = String(index);
        card.innerHTML = `<div class="shein-cart-content w-full">
            <span class="inline-block mb-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">يدوي</span>
            <label class="block text-sm font-semibold">اسم المنتج<input type="text" class="shein-item-name mt-1 w-full rounded border p-2" name="shein_items[${formIndex}][name]" value="${escapeHtml(item.name)}"></label>
            <label class="block text-sm font-semibold">سعر الوحدة (SAR)<input type="number" min="0" step="0.0001" inputmode="decimal" class="shein-item-price-sar mt-1 w-full rounded border p-2" name="shein_items[${formIndex}][unit_price_sar]" value="${escapeHtml(item.unit_price_sar)}"></label>
            <label class="block text-sm font-semibold">الكمية<input type="number" min="1" max="10000" class="shein-item-quantity mt-1 w-full rounded border p-2" name="shein_items[${formIndex}][quantity]" value="${escapeHtml(item.quantity)}"></label>
            <label class="block text-sm font-semibold">SKU<input type="text" class="shein-item-sku mt-1 w-full rounded border p-2 dir-ltr" name="shein_items[${formIndex}][sku]" value="${escapeHtml(item.sku)}"></label>
            <label class="block text-sm font-semibold">صورة المنتج<input type="file" accept="image/*" class="item-image-upload mt-1 w-full rounded border p-2" name="item_images[${formIndex}]"></label>
            <div class="shein-cart-price-line">إجمالي السطر: <strong class="shein-line-sar">0.00</strong> SAR</div>
            <div class="shein-cart-yer-line">0.00 YER</div><span class="shein-line-yer hidden">0.00</span>
        </div><button type="button" class="shein-remove-row rounded border border-red-200 px-2 py-1 text-sm text-red-700" aria-label="حذف السطر">حذف</button>`;
        rows.appendChild(card);
        const imageInput = card.querySelector('.item-image-upload');
        imageInput?.addEventListener('change', () => { item.imageFile = imageInput.files?.[0] || null; });
        if (item.imageFile && imageInput) {
            try { const transfer = new DataTransfer(); transfer.items.add(item.imageFile); imageInput.files = transfer.files; } catch (_) { item.imageFile = null; }
        }
    }

    function captureManualFiles() {
        rows.querySelectorAll('[data-shein-manual-index]').forEach(card => {
            const item = manualRows[Number(card.dataset.sheinManualIndex)];
            const file = card.querySelector('.item-image-upload')?.files?.[0];
            if (item && file) item.imageFile = file;
        });
    }

    function syncProductsToggleUi() {
        const hasAnyRows = Boolean(importedCart && importedCart.items.some(item => !item._removed)) || manualRows.length > 0;
        if (toggleProductsBtn) {
            toggleProductsBtn.classList.toggle('hidden', !hasAnyRows);
            toggleProductsBtn.setAttribute('aria-expanded', productsExpanded ? 'true' : 'false');
            const arrow = toggleProductsBtn.querySelector('[data-shein-toggle-arrow]');
            const label = toggleProductsBtn.querySelector('[data-shein-toggle-label]');
            if (arrow) arrow.classList.toggle('rotate-180', productsExpanded);
            if (label) label.textContent = productsExpanded ? 'إخفاء المنتجات' : 'عرض المنتجات';
        }
        rows.classList.toggle('hidden', !hasAnyRows || (collapsibleProducts && !productsExpanded));
    }

    function renderRows() {
        syncRequestedLineCount();
        captureManualFiles();
        rows.replaceChildren();
        if (importedCart) importedCart.items.forEach(renderImportedItem);
        manualRows.forEach(renderManualRow);
        summary.classList.toggle('hidden', hideSummary || !importedCart);
        syncProductsToggleUi();
        recalculate();
    }

    function addManualRow() {
        if (!canAddManualRows) return;
        manualRows.push({ name: '', sku: '', unit_price_sar: '', quantity: '' });
        if (collapsibleProducts) productsExpanded = true;
        requestedLineCount.value = String(importedCart ? importedCart.items.filter(item => !item._removed).length + manualRows.length : manualRows.length);
        renderRows();
        manualRows[manualRows.length - 1] && rows.querySelector(`[data-shein-manual-index="${manualRows.length - 1}"] .shein-item-name`)?.focus();
    }

    toggleProductsBtn?.addEventListener('click', () => {
        productsExpanded = !productsExpanded;
        syncProductsToggleUi();
    });

    rows.addEventListener('click', event => {
        const step = event.target.closest('.shein-quantity-step');
        if (step) {
            const card = step.closest('[data-shein-index], [data-shein-manual-index]');
            const input = card?.querySelector('.shein-item-quantity');
            if (input) {
                input.value = String(Math.max(1, (parseInt(input.value, 10) || 1) + Number(step.dataset.delta || 0)));
                recalculate();
            }
            return;
        }
        const remove = event.target.closest('.shein-remove-row');
        if (!remove) return;
        const importedCard = remove.closest('[data-shein-index]');
        if (importedCard && importedCart) importedCart.items[Number(importedCard.dataset.sheinIndex)]._removed = true;
        const manualCard = remove.closest('[data-shein-manual-index]');
        if (manualCard) manualRows.splice(Number(manualCard.dataset.sheinManualIndex), 1);
        // Keep the requested line count in step with live rows (never re-expand deleted lines)
        const liveImportedCount = importedCart ? importedCart.items.filter(item => !item._removed).length : 0;
        requestedLineCount.value = String(Math.max(1, liveImportedCount + manualRows.length));
        renderRows();
    });
    rows.addEventListener('input', event => {
        const manualCard = event.target.closest('[data-shein-manual-index]');
        if (manualCard) {
            const item = manualRows[Number(manualCard.dataset.sheinManualIndex)];
            if (item) {
                if (event.target.matches('.shein-item-name')) item.name = event.target.value;
                if (event.target.matches('.shein-item-sku')) item.sku = event.target.value;
                if (event.target.matches('.shein-item-price-sar')) item.unit_price_sar = event.target.value;
                if (event.target.matches('.shein-item-quantity')) item.quantity = event.target.value;
            }
        }
        if (event.target.matches('.shein-item-total-sar')) {
            const card = event.target.closest('[data-shein-index]');
            if (card) {
                const qty = Math.max(1, parseInt(card.querySelector('.shein-item-quantity')?.value, 10) || 1);
                const totalVal = Math.max(0, Number(event.target.value) || 0);
                const unitVal = Math.round(((totalVal / qty) + Number.EPSILON) * 100) / 100;
                const priceInput = card.querySelector('.shein-item-price-sar');
                if (priceInput) priceInput.value = unitVal.toFixed(2);
            }
            recalculate();
            return;
        }
        if (event.target.matches('.shein-item-quantity, .shein-item-price-sar, .shein-item-name, .shein-item-sku')) recalculate();
    });
    rows.addEventListener('change', event => {
        if (event.target.matches('.shein-item-price-sar') && event.target.value.trim() !== '') {
            const val = Math.max(0, Number(event.target.value) || 0);
            event.target.value = String(Math.round((val + Number.EPSILON) * 10000) / 10000);
            recalculate();
        } else if (event.target.matches('.shein-item-total-sar') && event.target.value.trim() !== '') {
            const val = Math.max(0, Number(event.target.value) || 0);
            event.target.value = (Math.round((val + Number.EPSILON) * 100) / 100).toFixed(2);
            recalculate();
        }
    });
    addRowButton.addEventListener('click', addManualRow);
    requestedLineCount.addEventListener('change', () => {
        if (!importedCart) return;
        syncRequestedLineCount();
        renderRows();
    });

    appTotalInput.addEventListener('input', () => { appTotalManuallyEdited = true; appTotalEditedCurrency.value = 'sar'; recalculate(); });
    appTotalYerInput.addEventListener('input', () => { appTotalManuallyEdited = true; appTotalEditedCurrency.value = 'yer'; recalculate(); });
    useComputedTotalButton.addEventListener('click', () => {
        appTotalManuallyEdited = false;
        appTotalEditedCurrency.value = 'sar';
        if (importedCart) recalculate();
    });

    function setManualFieldsEnabled(enabled) {
        const selector = panel.dataset.manualFieldsSelector;
        const manualFields = selector ? document.querySelector(selector) : null;
        if (!manualFields) return;
        manualFields.classList.toggle('hidden', !enabled);
        manualFields.querySelectorAll('input, select, textarea, button').forEach(input => { input.disabled = !enabled; });
    }

    function syncStructureMode() {
        const basketMode = urlInput.value.trim() !== '';
        const label = panel.querySelector('label[for="sheinBasketUrl"]');
        if (label) label.textContent = basketMode ? (label.dataset.sheinLabel || 'رابط سلة SHEIN') : (label.dataset.flatLabel || 'رابط السلة');
        setManualFieldsEnabled(!basketMode);
        panel.closest('form')?.querySelectorAll('[data-flat-mode-fields]').forEach(element => element.classList.toggle('hidden', basketMode));
        panel.querySelectorAll('[data-shein-only]').forEach(element => element.classList.toggle('hidden', !basketMode));
        summary.classList.toggle('hidden', hideSummary || !importedCart);
        lineCounter.closest('.flex')?.classList.toggle('hidden', !importedCart && !canAddManualRows);
        syncProductsToggleUi();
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
        const previousUrl = importedCart?.share_url || '';
        const hasManualEdits = !!importedCart && (
            importedCart.items.some(item => !item._removed && (
                Math.abs((Number(item.quantity) || 1) - (Number(item._fetched_quantity) || Number(item.quantity) || 1)) > 0
                || Math.abs((Number(item.unit_price_sar) || 0) - (Number(item.imported_unit_price_sar) || 0)) > 0.005
            )) || manualRows.some(item => String(item.name || '').trim() || String(item.sku || '').trim() || String(item.unit_price_sar || '').trim())
        );
        if (hasManualEdits && !window.confirm('سيؤدي جلب السلة مجددًا إلى استبدال التعديلات اليدوية على الكميات والأسعار. هل تريد المتابعة؟')) return;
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
            data.link_cart_total_sar = Number(data.cart_total_sar);
            data.items.forEach(item => { item._fetched_quantity = Number(item.quantity) || 1; });
            importedCart = data;
            if (collapsibleProducts) productsExpanded = false;
            requestedLineCount.value = String(data.items.filter(item => !item._removed).length + manualRows.length);
            renderRows();
            syncStructureMode();
            formWarning.classList.add('hidden');
            showMessage(`تم جلب ${data.product_count} منتجًا. تحقق من الكميات والأسعار قبل الإرسال.`, 'success');
        } catch (error) {
            urlInput.value = previousUrl || '';
            if (!previousUrl) {
                tokenInput.value = '';
                importedCart = null;
                requestedLineCount.value = manualRows.length > 0 ? String(manualRows.length) : '';
            }
            renderRows();
            syncStructureMode();
            showMessage(error.message || 'الرابط غير صالح أو منتهي', 'error');
        } finally {
            fetchButton.disabled = false;
            fetchButton.innerHTML = '<i class="fas fa-cloud-download-alt ml-1"></i> جلب سلة SHEIN';
        }
    });

    urlInput.addEventListener('input', () => {
        if (tokenInput.value) {
            tokenInput.value = '';
            importedCart = null;
            requestedLineCount.value = '';
            appTotalInput.value = '';
            appTotalYerInput.value = '';
            appTotalManuallyEdited = false;
            appTotalEditedCurrency.value = 'sar';
            priceDifferenceWarning.classList.add('hidden');
            renderRows();
            message.className = 'hidden';
            document.dispatchEvent(new CustomEvent('yaman:shein-cart-change', { detail: null }));
        }
        syncStructureMode();
    });

    if (window.yamanInitialSheinImport && window.yamanInitialSheinImport.cart) {
        const initData = window.yamanInitialSheinImport;
        urlInput.value = initData.url || initData.cart.share_url || '';
        tokenInput.value = initData.token || '';
        importedCart = initData.cart;
        if (Array.isArray(importedCart.items)) {
            importedCart.items.forEach(item => { item._fetched_quantity = Number(item.quantity) || 1; });
        }
        requestedLineCount.value = String(initData.requestedLineCount || importedCart.items?.length || 1);
    } else if (Array.isArray(window.yamanInitialManualSheinRows) && window.yamanInitialManualSheinRows.length > 0) {
        manualRows = window.yamanInitialManualSheinRows.map(r => ({
            name: String(r.name || ''),
            sku: String(r.sku || r.goods_sn || ''),
            unit_price_sar: r.unit_price_sar !== undefined ? String(r.unit_price_sar) : '',
            quantity: r.quantity !== undefined ? String(r.quantity) : '1',
        }));
    }

    renderRows();
    syncStructureMode();
})(window, document);
