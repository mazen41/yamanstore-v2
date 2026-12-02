(function (window, document) {
    'use strict';

    window.yamanCalculateOrderTotals = function (subtotal, discount, shipping, taxRate) {
        const net = Math.max(0, (Number(subtotal) || 0) - (Number(discount) || 0));
        const shippingAmount = Math.max(0, Number(shipping) || 0);
        const taxable = Math.max(0, net + shippingAmount);
        const rate = Math.max(0, Number(taxRate) || 0);
        const tax = Math.round((taxable * rate / 100 + Number.EPSILON) * 100) / 100;
        return { subtotal: Number(subtotal) || 0, net, shipping: shippingAmount, taxable, tax, total: taxable + tax };
    };

    window.yamanCalculateMinimumDeposit = function (finalTotal) {
        const exactMinimum = Math.max(0, Number(finalTotal) || 0) / 4;
        return Math.ceil(exactMinimum - Number.EPSILON);
    };

    function syncManualItemDetails(row) {
        if (!row) return;
        const quantity = row.querySelector('.item-quantity');
        const total = row.querySelector('.item-total-input');
        const preview = row.querySelector('[data-unit-price-preview]');
        if (!quantity || !total || !preview) return;
        const qty = Math.max(1, parseInt(quantity.value, 10) || 1);
        const unit = (Number(total.value) || 0) / qty;
        preview.textContent = unit.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-quantity-step]');
        if (!button) return;
        const row = button.closest('.manual-order-item');
        if (!row) return;
        const quantity = row.querySelector('.item-quantity');
        const total = row.querySelector('.item-total-input');
        if (!quantity || !total) return;

        const oldQuantity = Math.max(1, parseInt(quantity.value, 10) || 1);
        const nextQuantity = Math.max(1, oldQuantity + Number(button.dataset.quantityStep || 0));
        const unitPrice = (Number(total.value) || 0) / oldQuantity;
        quantity.value = String(nextQuantity);
        total.value = (unitPrice * nextQuantity).toFixed(2);
        syncManualItemDetails(row);
        quantity.dispatchEvent(new Event('input', { bubbles: true }));
        total.dispatchEvent(new Event('input', { bubbles: true }));
    });

    document.addEventListener('input', function (event) {
        if (!event.target.matches('.item-quantity, .item-total-input')) return;
        syncManualItemDetails(event.target.closest('.manual-order-item'));
    });
})(window, document);
