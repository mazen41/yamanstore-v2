(function (window, document) {
    'use strict';

    window.yamanCalculateOrderTotals = function (subtotal, discount, shipping, taxRate, addonsPrice) {
        const net = Math.max(0, (Number(subtotal) || 0) - (Number(discount) || 0));
        const shippingAmount = Math.max(0, Number(shipping) || 0);
        const addonsAmount = Math.round((Math.max(0, Number(addonsPrice) || 0) + Number.EPSILON) * 100) / 100;
        const taxable = Math.max(0, net + shippingAmount);
        const rate = Math.max(0, Number(taxRate) || 0);
        const tax = Math.round((taxable * rate / 100 + Number.EPSILON) * 100) / 100;
        return {
            subtotal: Number(subtotal) || 0,
            net,
            shipping: shippingAmount,
            taxable,
            tax,
            total: Math.round((taxable + tax + addonsAmount + Number.EPSILON) * 100) / 100,
        };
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

        const minQuantity = Math.max(1, parseInt(quantity.min, 10) || 1);
        const oldQuantity = Math.max(minQuantity, parseInt(quantity.value, 10) || minQuantity);
        const nextQuantity = Math.max(minQuantity, oldQuantity + Number(button.dataset.quantityStep || 0));
        const unitPrice = (Number(total.value) || 0) / oldQuantity;
        quantity.value = String(nextQuantity);
        if (quantity.dataset.preserveTotal !== '1') {
            total.value = (unitPrice * nextQuantity).toFixed(2);
        }
        syncManualItemDetails(row);
        quantity.dispatchEvent(new Event('input', { bubbles: true }));
        if (quantity.dataset.preserveTotal !== '1') {
            total.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });

    document.addEventListener('input', function (event) {
        if (!event.target.matches('.item-quantity, .item-total-input')) return;
        syncManualItemDetails(event.target.closest('.manual-order-item'));
    });
})(window, document);
