<?php
$sheinImportEndpoint = $sheinImportEndpoint ?? '';
$sheinImportUrlName = $sheinImportUrlName ?? '';
$sheinManualFieldsSelector = $sheinManualFieldsSelector ?? '';
$sheinOrderLinkSelector = $sheinOrderLinkSelector ?? '';
$sheinAllowManualRows = !empty($sheinAllowManualRows);
$sheinHideSummary = !empty($sheinHideSummary);
$sheinCollapsibleProducts = !empty($sheinCollapsibleProducts);
$sheinBasketLabel = $sheinBasketLabel ?? 'رابط سلة SHEIN';
$sheinFlatBasketLabel = $sheinFlatBasketLabel ?? $sheinBasketLabel;
?>
<section id="sheinImportPanel" data-allow-manual-rows="<?php echo $sheinAllowManualRows ? '1' : '0'; ?>" data-hide-summary="<?php echo $sheinHideSummary ? '1' : '0'; ?>" data-collapsible-products="<?php echo $sheinCollapsibleProducts ? '1' : '0'; ?>" data-endpoint="<?php echo htmlspecialchars($sheinImportEndpoint, ENT_QUOTES, 'UTF-8'); ?>" data-manual-fields-selector="<?php echo htmlspecialchars($sheinManualFieldsSelector, ENT_QUOTES, 'UTF-8'); ?>" data-order-link-selector="<?php echo htmlspecialchars($sheinOrderLinkSelector, ENT_QUOTES, 'UTF-8'); ?>" class="rounded-xl border border-purple-200 bg-purple-50 p-4 space-y-3" dir="rtl">
    <label for="sheinBasketUrl" class="block text-sm font-semibold text-gray-700" data-flat-label="<?php echo htmlspecialchars($sheinFlatBasketLabel, ENT_QUOTES, 'UTF-8'); ?>" data-shein-label="<?php echo htmlspecialchars($sheinBasketLabel, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($sheinFlatBasketLabel, ENT_QUOTES, 'UTF-8'); ?></label>
    <div class="flex gap-2">
        <input type="url" id="sheinBasketUrl" <?php if ($sheinImportUrlName !== ''): ?>name="<?php echo htmlspecialchars($sheinImportUrlName, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?> class="form-input flex-1 dir-ltr" placeholder="https://onelink.shein.com/...">
        <button type="button" id="fetchSheinCartBtn" data-shein-only class="shrink-0 rounded-lg bg-purple-600 px-4 py-2 font-semibold text-white hover:bg-purple-700">
            <i class="fas fa-cloud-download-alt ml-1"></i> جلب سلة SHEIN
        </button>
    </div>
    <input type="hidden" id="sheinCartImportToken" name="shein_cart_import_token" value="">
    <div id="sheinCartImportMessage" class="hidden rounded-lg p-3 text-sm" role="status"></div>
    <p id="sheinPriceDifferenceWarning" class="hidden rounded-lg bg-amber-100 p-3 text-sm font-semibold text-amber-900" role="alert">إجمالي التطبيق يختلف عن الإجمالي المحسوب للمنتجات.</p>
    <div id="sheinFormValidationMessage" class="hidden rounded-lg bg-red-100 p-3 text-sm text-red-800" role="alert"></div>
    <div id="sheinImportSummary" <?php echo $sheinHideSummary ? '' : 'data-shein-only '; ?>class="hidden grid grid-cols-1 gap-2 rounded-lg bg-white p-3 text-sm sm:grid-cols-3">
        <div>إجمالي أسعار السطور: <strong id="sheinTotalSar">0.00</strong> SAR</div>
        <div>سعر الصرف المستخدم: <strong id="sheinExchangeRate">0.00</strong> YER/SAR</div>
        <div>إجمالي السطور المحول: <strong id="sheinTotalYer">0.00</strong> YER</div>
        <div>الإجمالي قبل خصومات المنتجات: <strong id="sheinOriginalTotalSar">0.00</strong> SAR</div>
        <div>خصم أسعار المنتجات: <strong id="sheinProductDiscountSar">0.00</strong> SAR</div>
        <label class="block font-semibold" for="sheinRequestedLineCount">عدد سطور المنتجات
            <input type="number" id="sheinRequestedLineCount" name="shein_requested_line_count" min="1" step="1" value="" class="mt-1 w-full rounded border p-2 text-left font-normal" inputmode="numeric">
        </label>
        <label class="block font-semibold" for="sheinAppCheckoutTotalSar">إجمالي SHEIN app checkout (SAR)
            <input type="number" id="sheinAppCheckoutTotalSar" name="shein_app_checkout_total_sar" min="0" step="0.01" class="mt-1 w-full rounded border p-2 text-left font-normal" inputmode="decimal" placeholder="الإجمالي المحسوب تلقائياً">
        </label>
        <label class="block font-semibold" for="sheinAppCheckoutTotalYer">الإجمالي بعملة الطلب (YER)
            <input type="number" id="sheinAppCheckoutTotalYer" name="shein_app_checkout_total_yer" min="0" step="0.01" class="mt-1 w-full rounded border p-2 text-left font-normal" inputmode="decimal" placeholder="الإجمالي المحسوب تلقائياً">
        </label>
        <input type="hidden" id="sheinAppCheckoutTotalMode" name="shein_app_checkout_total_mode" value="auto">
        <input type="hidden" id="sheinAppCheckoutTotalEditedCurrency" name="shein_app_checkout_total_edited_currency" value="sar">
        <button type="button" id="sheinUseComputedTotal" class="hidden text-sm font-semibold text-purple-700 underline" data-computed-shein-total>استخدام الإجمالي المحسوب</button>
        <div>SHEIN account discount / adjustment: <strong id="sheinAccountDiscountSar">—</strong> SAR · <strong id="sheinAccountDiscountYer">—</strong> YER</div>
        <div>الإجمالي الأساسي المستخدم للطلب: <strong id="sheinEffectiveTotalYer">0.00</strong> YER</div>
        <p class="sm:col-span-3 text-xs text-gray-500">قد لا يتضمن رابط المشاركة كميات المنتجات؛ راجع الكمية لكل سطر قبل الحفظ.</p>
    </div>
    <div <?php echo $sheinAllowManualRows ? '' : 'data-shein-only '; ?>class="flex flex-wrap items-center justify-between gap-2">
        <span id="sheinLineCounter" class="text-sm font-semibold text-gray-700" aria-live="polite"></span>
        <div class="flex items-center gap-2">
            <?php if ($sheinCollapsibleProducts): ?>
            <button type="button" id="sheinToggleProductsBtn" class="hidden inline-flex items-center gap-2 rounded-lg border border-purple-300 bg-white px-3 py-1.5 text-sm font-semibold text-purple-700 hover:bg-purple-50" aria-expanded="false">
                <i class="fas fa-chevron-down transition-transform duration-200" data-shein-toggle-arrow></i>
                <span data-shein-toggle-label>عرض المنتجات</span>
            </button>
            <?php endif; ?>
            <button type="button" id="sheinAddManualRow" class="<?php echo $sheinAllowManualRows ? '' : 'hidden '; ?>rounded-lg border border-purple-300 bg-white px-3 py-1.5 text-sm font-semibold text-purple-700 hover:bg-purple-50 disabled:cursor-not-allowed disabled:opacity-50" title="إضافة سطر منتج">
                <i class="fas fa-plus ml-1"></i> إضافة منتج
            </button>
        </div>
    </div>
    <div id="sheinProductGroups" <?php echo $sheinAllowManualRows ? '' : 'data-shein-only '; ?>class="space-y-3"></div>
</section>
