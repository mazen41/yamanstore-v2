/*
 * Arabic validation messages for native form validation.
 * Replaces English browser tooltips with Arabic text and shows an inline
 * Arabic error under the field. Clears the error when the field changes.
 */
(function () {
    'use strict';

    var MESSAGES = {
        valueMissing: 'هذا الحقل مطلوب.',
        rangeUnderflow: 'القيمة أقل من الحد المسموح.',
        rangeOverflow: 'القيمة أكبر من الحد المسموح.',
        stepMismatch: 'أدخل رقماً صحيحاً متوافقاً مع الخطوة المطلوبة.',
        typeMismatch: 'أدخل قيمة بصيغة صحيحة.',
        patternMismatch: 'صيغة القيمة غير صحيحة.',
        tooShort: 'النص قصير جداً.',
        tooLong: 'النص طويل جداً.',
        badInput: 'أدخل قيمة صحيحة.',
        customError: 'القيمة غير صحيحة.'
    };

    function messageFor(field) {
        var v = field.validity;
        if (!v) return '';
        if (v.valueMissing) return MESSAGES.valueMissing;
        if (v.rangeUnderflow) return MESSAGES.rangeUnderflow;
        if (v.rangeOverflow) return MESSAGES.rangeOverflow;
        if (v.stepMismatch) return MESSAGES.stepMismatch;
        if (v.typeMismatch) return MESSAGES.typeMismatch;
        if (v.patternMismatch) return MESSAGES.patternMismatch;
        if (v.tooShort) return MESSAGES.tooShort;
        if (v.tooLong) return MESSAGES.tooLong;
        if (v.badInput) return MESSAGES.badInput;
        if (v.customError) return field.validationMessage && !/[A-Za-z]{3,}/.test(field.validationMessage)
            ? field.validationMessage
            : MESSAGES.customError;
        return MESSAGES.customError;
    }

    function errorElFor(field) {
        var id = (field.name || field.id || 'field').replace(/[^A-Za-z0-9_-]/g, '_') + '_ar_error';
        var el = document.getElementById(id);
        if (!el) {
            el = document.createElement('p');
            el.id = id;
            el.className = 'ar-field-error';
            el.setAttribute('role', 'alert');
            el.style.color = '#dc2626';
            el.style.fontSize = '0.8125rem';
            el.style.marginTop = '0.25rem';
            el.style.display = 'none';
            if (field.parentNode) {
                field.parentNode.insertBefore(el, field.nextSibling);
            }
        }
        return el;
    }

    function showError(field, msg) {
        var el = errorElFor(field);
        el.textContent = msg;
        el.style.display = msg ? 'block' : 'none';
        field.setAttribute('aria-invalid', msg ? 'true' : 'false');
    }

    function clearError(field) {
        // Remove any custom validity we set, so the field re-validates on change.
        field.setCustomValidity('');
        showError(field, '');
    }

    function onInvalid(event) {
        var field = event.target;
        event.preventDefault();
        var msg = messageFor(field);
        showError(field, msg);
    }

    function onInput(event) {
        var field = event.target;
        if (!field.willValidate) return;
        if (field.validity && field.validity.valid) {
            clearError(field);
        } else {
            var msg = messageFor(field);
            if (msg) showError(field, msg);
        }
    }

    // Validates every enabled field of a form and shows Arabic errors.
    // Returns true when the whole form is valid. Focuses the first invalid field.
    function validateForm(form) {
        var fields = form.querySelectorAll('input, select, textarea');
        var first = null;
        for (var i = 0; i < fields.length; i++) {
            var f = fields[i];
            if (!f.willValidate) continue;
            if (!f.checkValidity()) {
                showError(f, messageFor(f));
                if (!first) first = f;
            } else {
                showError(f, '');
            }
        }
        if (first && typeof first.focus === 'function') first.focus();
        return !first;
    }

    // Browser tooltips stay off: forms are novalidate and checked here instead.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.tagName !== 'FORM' || form.hasAttribute('data-ar-skip-validation')) return;
        if (!validateForm(form)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    function bind(root) {
        var forms = root.querySelectorAll('form');
        for (var k = 0; k < forms.length; k++) {
            forms[k].noValidate = true;
        }
        var fields = root.querySelectorAll('input, select, textarea');
        for (var i = 0; i < fields.length; i++) {
            var f = fields[i];
            if (f.dataset.arValidationBound === '1') continue;
            f.dataset.arValidationBound = '1';
            f.addEventListener('invalid', onInvalid);
            f.addEventListener('input', onInput);
            f.addEventListener('change', onInput);
        }
    }

    // Public helper so page scripts can show an Arabic message for custom checks.
    window.arShowFieldError = function (field, msg) {
        if (!field) return;
        field.setCustomValidity(msg || '');
        showError(field, msg || '');
    };

    window.arClearFieldError = function (field) {
        if (!field) return;
        clearError(field);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { bind(document); });
    } else {
        bind(document);
    }
})();
