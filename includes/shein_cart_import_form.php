<?php
$sheinImportEndpoint = $sheinImportEndpoint ?? '';
$sheinImportUrlName = $sheinImportUrlName ?? '';
$sheinManualFieldsSelector = $sheinManualFieldsSelector ?? '';
$sheinOrderLinkSelector = $sheinOrderLinkSelector ?? '';
?>
<section id="sheinImportPanel" data-endpoint="<?php echo htmlspecialchars($sheinImportEndpoint, ENT_QUOTES, 'UTF-8'); ?>" data-manual-fields-selector="<?php echo htmlspecialchars($sheinManualFieldsSelector, ENT_QUOTES, 'UTF-8'); ?>" data-order-link-selector="<?php echo htmlspecialchars($sheinOrderLinkSelector, ENT_QUOTES, 'UTF-8'); ?>" class="rounded-xl border border-purple-200 bg-purple-50 p-4 space-y-3" dir="rtl">
    <label for="sheinBasketUrl" class="block text-sm font-semibold text-gray-700">رابط سلة SHEIN</label>
    <div class="flex gap-2">
        <input type="url" id="sheinBasketUrl" <?php if ($sheinImportUrlName !== ''): ?>name="<?php echo htmlspecialchars($sheinImportUrlName, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?> class="form-input flex-1 dir-ltr" placeholder="https://onelink.shein.com/...">
        <button type="button" id="fetchSheinCartBtn" class="shrink-0 rounded-lg bg-purple-600 px-4 py-2 font-semibold text-white hover:bg-purple-700">
            <i class="fas fa-cloud-download-alt ml-1"></i> جلب سلة SHEIN
        </button>
    </div>
    <input type="hidden" id="sheinCartImportToken" name="shein_cart_import_token" value="">
    <div id="sheinCartImportMessage" class="hidden rounded-lg p-3 text-sm" role="status"></div>
    <div id="sheinImportSummary" class="hidden grid grid-cols-1 gap-2 rounded-lg bg-white p-3 text-sm sm:grid-cols-3">
        <div>الإجمالي بالريال السعودي: <strong id="sheinTotalSar">0.00</strong> SAR</div>
        <div>سعر الصرف المستخدم: <strong id="sheinExchangeRate">0.00</strong> YER/SAR</div>
        <div>الإجمالي بالريال اليمني: <strong id="sheinTotalYer">0.00</strong> YER</div>
        <div>الإجمالي قبل خصومات المنتجات: <strong id="sheinOriginalTotalSar">0.00</strong> SAR</div>
        <div>خصم أسعار المنتجات: <strong id="sheinProductDiscountSar">0.00</strong> SAR</div>
        <p class="sm:col-span-3 text-xs text-gray-500">قد لا يتضمن رابط المشاركة كميات المنتجات؛ راجع الكمية لكل سطر قبل الحفظ.</p>
    </div>
    <div id="sheinProductGroups" class="space-y-3"></div>
</section>
