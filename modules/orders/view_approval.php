<?php
// modules/orders/view_approval.php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/auto_generate_helpers.php';
require_once '../../includes/status_helpers.php'; // Added for getOrderStatusBadge
require_once '../../includes/approval_shein_basket.php';

if (!canOpenOrderApprovalDetail($_SESSION['user_id'])) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لتعديل/الموافقة على الطلبات.';
    header('Location: index.php');
    exit();
}

$can_approve_sa = canApproveOrderApprovals($_SESSION['user_id']);
$can_reject_sa = canRejectOrderApprovals($_SESSION['user_id']);

$approval_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$approval_id) {
    header('Location: approvals.php');
    exit();
}

// --- Fetch Approval Details ---
$app_stmt = $db->prepare("
    SELECT oa.*, c.name as customer_name_from_customer_table, c.customer_code, c.mobile_number as customer_mobile_number, c.whatsapp_number as customer_whatsapp_number, ct.name as customer_type_name_from_db, c.customer_type_id as customer_type_id_for_discount
    FROM order_approvals oa
    LEFT JOIN customers c ON oa.customer_id = c.id
    LEFT JOIN customer_types ct ON c.customer_type_id = ct.id
    WHERE oa.id = ?
");
$app_stmt->execute([$approval_id]);
$approval = $app_stmt->fetch(PDO::FETCH_ASSOC);

if (!$approval || $approval['status'] !== 'pending') {
    $_SESSION['error_message'] = 'الطلب غير موجود أو تمت معالجته بالفعل.';
    header('Location: approvals.php');
    exit();
}

// --- Fetch Items ---
$items_stmt = $db->prepare("SELECT * FROM order_approval_items WHERE approval_id = ?");
$items_stmt->execute([$approval_id]);
$items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);
// Same configured rate create.php reads. SHEIN row YER totals derive from
// it (SAR x qty x rate); a stored total priced any other way (the old
// entered-total allocation) must not reach the approver or the save.
$configured_exchange_rate = 140.0;
try {
    $rate_stmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $loaded_rate = (float)$rate_stmt->fetchColumn();
    if ($loaded_rate > 0) $configured_exchange_rate = $loaded_rate;
} catch (PDOException $rateSettingError) {
    error_log('Could not load exchange rate for approval preview: ' . $rateSettingError->getMessage());
}
foreach ($items as &$approvalItemRow) {
    if (!empty($approvalItemRow['shein_sku']) && isset($approvalItemRow['unit_price_sar']) && (float)$approvalItemRow['unit_price_sar'] > 0) {
        $approvalItemRow['total'] = round((float)$approvalItemRow['unit_price_sar'] * max(1, (int)($approvalItemRow['item_count'] ?? 1)) * $configured_exchange_rate, 2);
        $approvalItemRow['unit_price_yer'] = round((float)$approvalItemRow['unit_price_sar'] * $configured_exchange_rate, 2);
    }
}
unset($approvalItemRow);
$approvalBasketLink = yaman_approval_basket_link($items);
$approvalSheinFetchedCount = count(array_filter($items, static fn($item) => !empty($item['shein_sku'])));

if (empty($items)) {
    $items[] = ['product_link' => '', 'additional_link' => '', 'item_count' => 1, 'total' => 0, 'notes' => ''];
}

// --- Fetch Approval Images ---
$images_stmt = $db->prepare("SELECT * FROM order_approvals_images WHERE approval_id = ? ORDER BY display_order ASC");
$images_stmt->execute([$approval_id]);
$approval_images = $images_stmt->fetchAll(PDO::FETCH_ASSOC);


// --- Data Prep ---
$customer_currency = in_array(strtoupper((string)($approval['currency'] ?? 'YER')), ['YER', 'SAR'], true)
    ? strtoupper((string)($approval['currency'] ?? 'YER'))
    : 'YER';
$customer_type_name = $approval['customer_type_name_from_db'] ?? 'عام';
$customer_type_id_for_discount = $approval['customer_type_id_for_discount'] ?? null;
$customer_name = $approval['customer_name_from_customer_table'] ?? $approval['customer_name'];
$customer_code = $approval['customer_code'] ?? 'N/A';
$payment_proof_path = $approval['payment_proof_path'] ?? ''; 
$configured_tax_rate = 0.0;
try {
    $tax_rate_stmt = $db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tax_rate' LIMIT 1");
    $configured_tax_rate = max(0.0, min(100.0, (float)$tax_rate_stmt->fetchColumn()));
} catch (PDOException $taxSettingError) {
    error_log('Could not load tax rate for approval preview: ' . $taxSettingError->getMessage());
}

// --- Fetch Active Bank Accounts for selection ---
try {
    $bank_stmt = $db->query("SELECT id, bank_name, account_number, account_holder_name, currency FROM bank_accounts WHERE is_active = 1 ORDER BY bank_name");
    $bank_accounts = $bank_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $bank_accounts = [];
    $_SESSION['error_message'] = 'فشل في تحميل الحسابات البنكية.';
}


// Summary figures rendered server-side so the approver never sees 0.00
// while updateTotals() (async discount fetch) is still in flight; the JS
// recomputes the same values on load and on every edit.
$summarySubtotal = max(0.0, array_sum(array_map(static fn($it) => (float)($it['total'] ?? 0), $items)));
$summaryShipping = (float)($approval['shipping_cost'] ?? 0);
$summaryPaid = (float)($approval['paid_amount'] ?? 0);
$summaryCoupon = (float)($approval['coupon_discount_amount'] ?? 0);
$summaryAutoDiscount = $summaryCoupon > 0 ? 0.0 : (float)($approval['automatic_discount_amount'] ?? 0);
$summaryDiscount = $summaryAutoDiscount + $summaryCoupon;
$summaryTaxable = max(0.0, $summarySubtotal - $summaryDiscount + $summaryShipping);
$summaryTax = round($summaryTaxable * $configured_tax_rate) / 100;
$summaryFinal = $summaryTaxable + $summaryTax - $summaryPaid;

$page_title = "مراجعة وتعديل الطلب #{$approval['id']}";
include '../../includes/header.php';
?>

<!-- Custom Styles & Animations -->
<style>
    :root {
        --primary-gold: #C7A46D;
        --dark-gold: #B8956A;
        --light-gold: #FDF7EC; /* For backgrounds/borders */
        --primary-color: #2563eb; 
        --secondary-color: #1e40af; 
        --success-grad: linear-gradient(135deg, #059669 0%, #10b981 100%); 
        --danger-grad: linear-gradient(135deg, #dc2626 0%, #ef4444 100%); 
        --card-bg: #ffffff; 
        --bg-body: #f3f4f6; 
        --custom-text-color: #C7A46D; /* This is primary-gold */
        --custom-light-gray: #e0e0e0; 
        --text-on-light: #333333;
    }
    body { background-color: var(--bg-body); font-family: 'Tajawal', sans-serif; color: var(--text-on-light); }
    @keyframes fadeInUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
    .animate-entry { animation: fadeInUp 0.5s ease-out forwards; }
    .delay-1 { animation-delay: 0.1s; } .delay-2 { animation-delay: 0.2s; } .delay-3 { animation-delay: 0.3s; }
    .glass-card { background: rgba(255, 255, 255, 0.95); border: 1px solid rgba(255, 255, 255, 0.3); box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.05); border-radius: 16px; backdrop-filter: blur(10px); transition: transform 0.3s ease, box-shadow 0.3s ease; }
    .glass-card:hover { transform: translateY(-2px); box-shadow: 0 15px 35px -5px rgba(0, 0, 0, 0.1); }
    .modern-input { width: 100%; padding: 0.75rem 1rem; border: 2px solid var(--custom-light-gray); border-radius: 10px; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); background: #f9fafb; color: var(--text-on-light); }
    .modern-input:focus { border-color: var(--primary-gold); background: #fff; box-shadow: 0 0 0 4px rgba(199, 164, 109, 0.2); outline: none; }
    .image-thumbnail-container { position: relative; overflow: hidden; border-radius: 12px; border: 2px dashed var(--custom-light-gray); background: #f8fafc; transition: all 0.3s; }
    .image-thumbnail-container:hover { border-color: var(--primary-gold); background: #fdfae7; }
    .image-thumbnail-img { width: 100%; height: 100%; display: block; object-fit: cover; }
    .zoom-overlay { position: absolute; inset: 0; background: rgba(0,0,0,0.4); display: flex; align-items: center; justify-content: center; opacity: 0; transition: opacity 0.3s; cursor: pointer; }
    .image-thumbnail-container:hover .zoom-overlay { opacity: 1; }
    #lightbox { display: none; position: fixed; z-index: 9999; padding-top: 50px; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.9); }
    #lightbox-content { margin: auto; display: block; width: 80%; max-width: 900px; animation: zoom 0.6s; border-radius: 8px; }
    @keyframes zoom { from {transform:scale(0)} to {transform:scale(1)} }
    .btn-grad-primary { background: linear-gradient(135deg, var(--dark-gold) 0%, var(--primary-gold) 100%); color: white; border: none; }
    .btn-grad-danger { background: var(--danger-grad); color: white; border: none; }
    .custom-modal { display: none; position: fixed; z-index: 50; inset: 0; overflow-y: auto; background-color: rgba(0, 0, 0, 0.6); backdrop-filter: blur(4px); }
    .custom-modal.show { display: flex; align-items: center; justify-content: center; }
    .item-card { background-color: #fff; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 1.5rem; margin-bottom: 1rem; position: relative; }
    .item-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; padding-bottom: 0.5rem; border-bottom: 1px solid #e2e8f0; }
    .item-card-header h4 { font-size: 1rem; font-weight: 600; color: #333; }
    .item-card-body > div { margin-bottom: 1rem; }
    .image-delete-label { position: absolute; top: 8px; right: 8px; z-index: 10; cursor: pointer; background-color: rgba(255, 255, 255, 0.8); border-radius: 50%; padding: 4px; display: flex; align-items: center; justify-content: center; }
    .image-delete-label input { opacity: 0; width: 0; height: 0; }
    .image-delete-label .fa-trash-alt { color: #ef4444; }
    .image-delete-label input:checked + .fa-trash-alt { color: #b91c1c; }

    /* Custom styles for non-editable discount fields */
    .non-editable-field {
        background-color: #e0e0e0; /* A light gray background to indicate non-editability */
        opacity: 0.8; /* Slightly faded */
        cursor: not-allowed; /* Change cursor to "not-allowed" */
    }
</style>

<div class="min-h-screen py-8 px-4 sm:px-6 lg:px-8" dir="rtl">
    <div class="max-w-7xl mx-auto">
        <div class="glass-card mb-8 p-6 bg-gray-900/90 border-none animate-entry" style="background: linear-gradient(to left, var(--primary-gold), var(--dark-gold));">
            <div class="flex flex-col md:flex-row justify-between items-center text-white">
                <div>
                    <h1 class="text-2xl font-bold">مراجعة الطلب #<?php echo $approval_id; ?></h1>
                    <p class="text-gray-100 text-sm">يرجى التحقق من البيانات قبل الموافقة.</p>
                </div>
                <a href="pending.php" class="px-5 py-2.5 rounded-xl bg-white/20 hover:bg-white/30 transition text-white text-sm font-semibold">
                    <i class="fas fa-arrow-left"></i> عودة
                </a>
            </div>
        </div>

        <?php if (isset($_SESSION['error_message'])): ?>
            <div class="bg-red-100 border-r-4 border-red-500 text-red-700 px-4 py-3 rounded-lg mb-6 shadow-sm">
                <p class="font-bold">خطأ!</p>
                <p><?php echo $_SESSION['error_message']; unset($_SESSION['error_message']); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($approvalBasketLink !== ''): ?>
            <div id="approvalSheinFetchPanel" class="mb-6 rounded-xl border p-4 shadow-sm <?php echo $approvalSheinFetchedCount === 0 ? 'border-amber-300 bg-amber-50' : 'border-emerald-200 bg-emerald-50'; ?>">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <div class="font-bold text-gray-800">تفاصيل المنتجات من الرابط</div>
                        <div id="approvalSheinFetchStatus" class="text-sm text-gray-700"><?php echo $approvalSheinFetchedCount === 0 ? 'يمكنك جلب تفاصيل المنتجات من الرابط دون تغيير الأسعار أو الإجمالي.' : 'تم جلب وحفظ تفاصيل ' . $approvalSheinFetchedCount . ' منتج في هذا الطلب.'; ?></div>
                        <div class="mt-1 max-w-xl truncate text-xs text-gray-500" dir="ltr"><?php echo htmlspecialchars($approvalBasketLink, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                    <button type="button" id="approvalSheinFetchBtn" class="rounded-lg bg-amber-500 px-4 py-2 font-semibold text-white hover:bg-amber-600 disabled:cursor-not-allowed disabled:opacity-60"><i class="fas fa-cloud-download-alt ml-1"></i> جلب التفاصيل</button>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="api/approve_order.php" id="approvalForm" enctype="multipart/form-data">
            <?php echo yaman_csrf_field(); ?>
            <input type="hidden" name="approval_id" value="<?php echo $approval_id; ?>">

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
                
                <div class="lg:col-span-8 space-y-6">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div class="glass-card p-6 animate-entry delay-1">
                            <h3 class="text-lg font-bold text-gray-800 mb-4 border-b pb-2"><i class="fas fa-user-circle mr-2 text-primary-gold"></i> بيانات العميل</h3>
                            <div class="space-y-3 text-sm">
                                <div class="flex justify-between p-2 bg-gray-50 rounded"><span>الاسم:</span><span class="font-bold"><?php echo htmlspecialchars($customer_name); ?></span></div>
                                <div class="flex justify-between p-2 bg-gray-50 rounded"><span>الكود:</span><span class="font-mono"><?php echo htmlspecialchars($customer_code); ?></span></div>
                                <div class="flex justify-between p-2 bg-gray-50 rounded"><span>التصنيف:</span><span class="font-semibold text-purple-600"><?php echo htmlspecialchars($customer_type_name); ?></span></div>
                            </div>
                        </div>
                        
                        <!-- PAYMENT PROOF - NOW EDITABLE -->
                        <div class="glass-card p-6 animate-entry delay-1">
                            <h3 class="text-lg font-bold text-gray-800 mb-4 border-b pb-2"><i class="fas fa-receipt mr-2 text-green-600"></i> إيصال الدفع</h3>
                            <div id="paymentProofContainer">
                                <?php if (!empty($payment_proof_path)): $img_path = "../../" . htmlspecialchars($payment_proof_path); ?>
                                    <div class="image-thumbnail-container h-40 mb-2">
                                        <img src="<?php echo $img_path; ?>" class="image-thumbnail-img">
                                        <div class="zoom-overlay" onclick="openLightbox('<?php echo $img_path; ?>')"><i class="fas fa-search-plus text-white text-3xl"></i></div>
                                        <label class="image-delete-label" title="حذف الإيصال الحالي">
                                            <input type="checkbox" name="delete_payment_proof" onchange="this.closest('.image-thumbnail-container').classList.toggle('opacity-50', this.checked)">
                                            <i class="fas fa-trash-alt"></i>
                                        </label>
                                    </div>
                                <?php else: ?>
                                    <div class="h-40 flex items-center justify-center border-2 border-dashed rounded text-gray-400 mb-2"><span>لم يتم إرفاق صورة</span></div>
                                <?php endif; ?>
                            </div>
                             <div id="paymentProofPreviewContainer"></div>
                            <div class="mt-2">
                                <label for="new_payment_proof_image" class="text-sm font-medium text-gray-700"><?php echo !empty($payment_proof_path) ? 'تغيير الإيصال' : 'رفع إيصال جديد'; ?></label>
                                <input type="file" name="new_payment_proof_image" id="new_payment_proof_image" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-green-50 file:text-green-700 hover:file:bg-green-100" onchange="previewPaymentProof(this)">
                            </div>
                        </div>
                        <!-- END EDITABLE PAYMENT PROOF -->
                    </div>

                    <!-- Order Approval Images Card - Editable -->
                    <div class="glass-card p-6 animate-entry delay-2">
                        <h3 class="text-lg font-bold text-gray-800 mb-4 border-b pb-2">
                            <i class="fas fa-images mr-2 text-primary-gold"></i> الصور المرفقة بالطلب
                        </h3>
                        <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-4 mb-4" id="existingImagesContainer">
                            <?php if (!empty($approval_images)): ?>
                                <?php foreach ($approval_images as $image): ?>
                                    <?php $image_path_full = "../../" . htmlspecialchars($image['image_path']); ?>
                                    <div class="image-thumbnail-container h-24">
                                        <img src="<?php echo $image_path_full; ?>" alt="<?php echo htmlspecialchars($image['image_name']); ?>" class="image-thumbnail-img">
                                        <div class="zoom-overlay" onclick="openLightbox('<?php echo $image_path_full; ?>')"><i class="fas fa-search-plus text-white text-xl"></i></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div id="noExistingImages" class="col-span-full h-24 flex items-center justify-center border-2 border-dashed rounded text-gray-400">
                                    <span>لم يتم إرفاق صور إضافية</span>
                                </div>
                            <?php endif; ?>
                        </div>

                    </div>
                    <!-- END Order Approval Images Card -->

                    <div class="glass-card p-6 animate-entry delay-2">
                         <div class="flex flex-wrap justify-between items-center gap-3 mb-4">
                            <h3 class="text-lg font-bold text-gray-800"><i class="fas fa-box-open mr-2 text-primary-gold"></i> المنتجات المطلوبة</h3>
                            <button type="button" id="toggleApprovalItemsBtn" class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50" aria-expanded="false">
                                <i class="fas fa-chevron-down transition-transform duration-200" data-approval-toggle-arrow></i>
                                <span data-approval-toggle-label>عرض المنتجات (<?php echo count($items); ?>)</span>
                            </button>
                        </div>
                        <?php $totalEnteredPieces = array_sum(array_map(static fn($it) => max(1, (int)($it['item_count'] ?? 1)), $items)); ?>
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3">
                            <label for="declaredTotalPieces" class="text-sm font-bold text-gray-800">عدد القطع المطلوب (المدخل):</label>
                            <input type="number" id="declaredTotalPieces" name="declared_total_pieces" value="<?php echo (int)$totalEnteredPieces; ?>" min="1" max="10000" class="modern-input w-32 text-center font-bold" required>
                        </div>
                        <div id="itemsContainer" class="space-y-4 hidden">
                            <?php foreach($items as $i => $item): ?>
                            <?php
                                $approvalItemQty = max(1, (int)($item['item_count'] ?? 1));
                                $approvalItemTotal = (float)($item['total'] ?? 0);
                                $approvalIsSheinCard = !empty($item['shein_sku']);
                                $approvalUnitSar = isset($item['unit_price_sar']) && $item['unit_price_sar'] !== null ? (float)$item['unit_price_sar'] : null;
                                $approvalImportedSar = isset($item['shein_imported_unit_price_sar']) && $item['shein_imported_unit_price_sar'] !== null ? (float)$item['shein_imported_unit_price_sar'] : $approvalUnitSar;
                                $approvalOriginalSar = isset($item['shein_original_unit_price_sar']) && $item['shein_original_unit_price_sar'] !== null ? (float)$item['shein_original_unit_price_sar'] : $approvalUnitSar;
                                $approvalDiscountPercent = ($approvalUnitSar !== null && $approvalOriginalSar !== null && $approvalOriginalSar > $approvalUnitSar && $approvalOriginalSar > 0)
                                    ? (int)round((1 - $approvalUnitSar / $approvalOriginalSar) * 100) : 0;
                                // Configured rate, same as create.php. Never derive a
                                // per-row effective rate from the stored total: that
                                // preserved the old allocated pricing (~92.27 vs 140).
                                $approvalRowRate = $configured_exchange_rate;
                                $approvalVariant = trim(trim((string)($item['shein_color'] ?? '')) . ' / ' . trim((string)($item['shein_size'] ?? '')), ' /');
                                $approvalSheinImage = (string)($item['shein_image_url'] ?? '');
                                $approvalSheinHost = strtolower((string)parse_url($approvalSheinImage, PHP_URL_HOST));
                                $approvalSheinImageOk = parse_url($approvalSheinImage, PHP_URL_SCHEME) === 'https' && in_array($approvalSheinHost, ['img.ltwebstatic.com', 'img.shein.com'], true);
                                $approvalQtyMissing = isset($item['shein_quantity_available']) && (int)$item['shein_quantity_available'] === 0;
                            ?>
                            <div class="item-card item-row" data-index="<?php echo $i; ?>">
                                <div class="item-card-header">
                                    <h4 class="item-number">المنتج #<span><?php echo $i + 1; ?></span></h4>
                                    <button type="button" class="shein-remove-row rounded border border-red-200 px-2 py-1 text-sm text-red-700" aria-label="حذف السطر" onclick="removeItem(this)">حذف</button>
                                </div>
                                <div class="item-card-body">
                                    <?php if ($approvalIsSheinCard): ?>
                                    <article class="shein-cart-card<?php echo $approvalSheinImageOk ? '' : ' shein-cart-card-no-image'; ?>" dir="rtl" data-rate="<?php echo htmlspecialchars((string)$approvalRowRate, ENT_QUOTES, 'UTF-8'); ?>" data-original-sar="<?php echo htmlspecialchars((string)($approvalOriginalSar ?? 0), ENT_QUOTES, 'UTF-8'); ?>" data-imported-sar="<?php echo htmlspecialchars((string)($approvalImportedSar ?? 0), ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php if ($approvalSheinImageOk): ?><img class="shein-cart-image" src="<?php echo htmlspecialchars($approvalSheinImage, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($item['shein_product_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" loading="eager"><?php endif; ?>
                                        <div class="shein-cart-content">
                                            <h4 class="shein-cart-title" title="<?php echo htmlspecialchars($item['shein_product_name'] ?? 'منتج SHEIN', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($item['shein_product_name'] ?? 'منتج SHEIN'); ?></h4>
                                            <?php if (!empty($item['shein_store_name'])): ?><div class="shein-cart-seller"><i class="fas fa-store shein-cart-store-icon" aria-hidden="true"></i><?php echo htmlspecialchars($item['shein_store_name']); ?></div><?php endif; ?>
                                            <?php if ($approvalVariant !== ''): ?><div class="shein-cart-variant"><?php echo htmlspecialchars($approvalVariant); ?></div><?php endif; ?>
                                            <?php if (!empty($item['shein_details'])): ?><div class="shein-cart-variant">تفاصيل: <?php echo htmlspecialchars($item['shein_details']); ?></div><?php endif; ?>
                                            <?php if (!empty($item['shein_short_note'])): ?><div class="shein-cart-note"><?php echo htmlspecialchars($item['shein_short_note']); ?></div><?php endif; ?>
                                            <?php if ($approvalUnitSar !== null): ?>
                                            <div class="shein-cart-price-line">
                                                <input type="number" min="0" step="0.0001" inputmode="decimal" aria-label="سعر الوحدة بالريال السعودي" name="items[<?php echo $i; ?>][unit_price_sar]" value="<?php echo htmlspecialchars((string)$approvalUnitSar, ENT_QUOTES, 'UTF-8'); ?>" class="shein-item-price-sar shein-cart-edit-price approval-sar-unit" oninput="approvalCardRecalc(this, 'unit')">
                                                <span class="shein-price-edited shein-cart-price-edited<?php echo ($approvalImportedSar !== null && abs($approvalUnitSar - $approvalImportedSar) >= 0.005) ? '' : ' hidden'; ?>">edited</span>
                                                <s class="shein-cart-original-price<?php echo ($approvalOriginalSar !== null && $approvalOriginalSar > $approvalUnitSar) ? '' : ' hidden'; ?>"><?php echo number_format((float)$approvalOriginalSar, 2, '.', ','); ?> SAR</s>
                                                <span class="shein-cart-discount shein-discount-badge<?php echo $approvalDiscountPercent > 0 ? '' : ' hidden'; ?>">−<?php echo $approvalDiscountPercent; ?>%</span>
                                            </div>
                                            <div class="mt-1 flex items-center gap-2 text-xs text-gray-600">
                                                <span>الإجمالي (SAR):</span>
                                                <input type="number" min="0" step="0.01" inputmode="decimal" aria-label="إجمالي السطر بالريال السعودي" value="<?php echo number_format(round($approvalUnitSar * $approvalItemQty, 2), 2, '.', ''); ?>" class="shein-item-total-sar shein-cart-edit-price approval-sar-total" oninput="approvalCardRecalc(this, 'totalSar')">
                                            </div>
                                            <div class="shein-cart-yer-line"><input type="number" name="items[<?php echo $i; ?>][total]" value="<?php echo number_format($approvalItemTotal, 2, '.', ''); ?>" min="0" step="0.01" readonly aria-label="إجمالي السطر بالريال اليمني" class="item-total-input approval-yer-total"> YER</div>
                                            <?php else: ?>
                                            <div class="mt-2">
                                                <label class="block text-sm font-medium text-gray-700 mb-1">السعر (<?php echo $customer_currency; ?>)</label>
                                                <input type="number" name="items[<?php echo $i; ?>][total]" value="<?php echo number_format($approvalItemTotal, 2, '.', ''); ?>" min="0" step="0.01" class="modern-input item-total-input" oninput="updateTotals()">
                                            </div>
                                            <?php endif; ?>
                                            <div class="font-mono text-xs text-gray-500" dir="ltr">SKU: <?php echo htmlspecialchars($item['shein_sku']); ?></div>
                                            <div class="shein-cart-quantity-selector">
                                                <button type="button" class="shein-quantity-step" data-delta="-1" aria-label="تقليل الكمية" onclick="approvalStepQuantity(this)">−</button>
                                                <input type="number" min="1" max="10000" name="items[<?php echo $i; ?>][item_count]" value="<?php echo $approvalItemQty; ?>" class="shein-item-quantity item-quantity" aria-label="الكمية" inputmode="numeric" oninput="approvalCardRecalc(this, 'qty')" onchange="approvalCardRecalc(this, 'qtyClamp')">
                                                <button type="button" class="shein-quantity-step" data-delta="1" aria-label="زيادة الكمية" onclick="approvalStepQuantity(this)">+</button>
                                            </div>
                                            <?php if ($approvalQtyMissing): ?><p class="text-xs text-amber-700">الكمية غير متاحة من الرابط، عدلها يدوي</p><?php endif; ?>
                                        </div>
                                    </article>
                                    <?php endif; ?>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">المنتج / الرابط الأول</label>
                                        <input type="text" name="items[<?php echo $i; ?>][product_link]" value="<?php echo htmlspecialchars($item['product_link'] ?? ''); ?>" class="modern-input" placeholder="رابط المنتج أو وصف">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">الرابط الإضافي</label>
                                        <input type="text" name="items[<?php echo $i; ?>][additional_link]" value="<?php echo htmlspecialchars($item['additional_link'] ?? ''); ?>" class="modern-input" placeholder="رابط إضافي للمنتج">
                                    </div>
                                    <?php if (!$approvalIsSheinCard): ?>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">الكمية</label>
                                            <div class="shein-cart-quantity-selector" style="position:static;">
                                                <button type="button" class="shein-quantity-step" data-delta="-1" aria-label="تقليل الكمية" onclick="approvalStepQuantity(this)">−</button>
                                                <input type="number" name="items[<?php echo $i; ?>][item_count]" value="<?php echo $approvalItemQty; ?>" min="1" max="10000" class="shein-item-quantity item-quantity" aria-label="الكمية" inputmode="numeric" oninput="updateTotals()">
                                                <button type="button" class="shein-quantity-step" data-delta="1" aria-label="زيادة الكمية" onclick="approvalStepQuantity(this)">+</button>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">السعر (<?php echo $customer_currency; ?>)</label>
                                            <input type="number" name="items[<?php echo $i; ?>][total]" value="<?php echo $item['total'] ?? 0; ?>" min="0" step="0.01" class="modern-input item-total-input" oninput="updateTotals()">
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">ملاحظات</label>
                                        <textarea name="items[<?php echo $i; ?>][notes]" rows="2" class="modern-input" placeholder="ملاحظات خاصة بالمنتج"><?php echo htmlspecialchars($item['notes'] ?? ''); ?></textarea>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="mt-6 pt-6 border-t">
                            <label class="block text-sm font-medium">ملاحظات عامة على الطلب (تظهر للعميل)</label>
                            <textarea name="notes" class="modern-input" rows="2"><?php echo htmlspecialchars($approval['notes']); ?></textarea>
                        </div>
                        
                        <!-- اضافة حقل ملاحظات الادارة -->
                        <div class="mt-4 pt-4 border-t border-gray-100">
                            <label class="block text-sm font-bold text-gray-700 mb-1"><i class="fas fa-user-tie text-primary-gold mr-1"></i> ملاحظات الإدارة - اختياري)</label>
                            <textarea name="admin_notes" id="main_admin_notes" class="modern-input" rows="3" placeholder="أضف أي ملاحظات إدارية هنا..."><?php echo htmlspecialchars($approval['admin_notes'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-4 space-y-6">
                    <div class="glass-card p-6 animate-entry delay-3 sticky top-6">
                        <h3 class="text-lg font-bold text-gray-800 mb-6"><i class="fas fa-calculator mr-2 text-primary-gold"></i> الحسابات المالية</h3>
                        <div class="space-y-4">
                             <div><label>تاريخ التسليم المتوقع</label><input type="date" name="expected_delivery_date" value="<?php echo htmlspecialchars($approval['expected_delivery_date']); ?>" class="modern-input"></div>
                            <div><label>الشحن</label><input type="number" name="shipping_cost" id="shipping_cost_admin" value="<?php echo $approval['shipping_cost']; ?>" class="modern-input" oninput="updateTotals()"></div>
                            <div><label>ضريبة القيمة المضافة (<?php echo number_format($configured_tax_rate, 2); ?>%)</label><div class="modern-input bg-gray-50" id="taxAmountDisplay"><?php echo number_format($summaryTax, 2, '.', ''); ?></div></div>
                            <div class="grid grid-cols-2 gap-3">
                                <div><label>خصم تلقائي (%)</label>
                                <input type="number" name="automatic_discount_percentage" id="automatic_discount_percentage" value="<?php echo $approval['automatic_discount_percentage']; ?>" class="modern-input non-editable-field" readonly></div>
                                <div><label>خصم تلقائي (مبلغ)</label>
                                <input type="number" name="automatic_discount_amount" id="automatic_discount_amount" value="<?php echo $approval['automatic_discount_amount']; ?>" class="modern-input non-editable-field" readonly></div>
                            </div>
                            <div><label>كود الكوبون</label>
                            <input type="text" name="coupon_code" value="<?php echo $approval['coupon_code']; ?>" class="modern-input non-editable-field" readonly></div>
                            <div><label>قيمة خصم الكوبون</label>
                            <input type="number" name="coupon_discount_amount" id="coupon_discount_amount" value="<?php echo $approval['coupon_discount_amount'] ?? 0; ?>" class="modern-input non-editable-field" readonly></div>
                            
                            <!-- Display paid amount before buttons, remove it from here -->
                            
                            <!-- NEW: Payment Method Selection -->
                            <div class="mt-4">
                                <label for="payment_method" class="block text-sm font-bold text-gray-700 mb-2">طريقة الدفع <span class="text-red-500">*</span></label>
                                <select id="payment_method" name="payment_method" class="modern-input" required>
                                    <option value="" selected disabled>-- اختر طريقة الدفع --</option>
                                    <option value="cash">نقدي (الصندوق)</option>
                                    <option value="transfer">تحويل بنكي / إيداع</option>
                                    <option value="customer_card">بطاقة العميل</option>
                                </select>
                            </div>

                            <!-- NEW: Bank Account Selection (Initially hidden) -->
                            <div id="bankAccountDiv" class="mt-2 p-3 bg-gray-50 rounded-lg border border-gray-200" style="display: none;">
                                <label for="bank_account_id" class="block text-sm font-bold text-gray-700 mb-2">الحساب البنكي المستلم <span class="text-red-500">*</span></label>
                                <select id="bank_account_id" name="bank_account_id" class="modern-input">
                                    <option value="">-- اختر الحساب البنكي --</option>
                                    <?php foreach ($bank_accounts as $account): ?>
                                        <option value="<?php echo $account['id']; ?>">
                                            <?php echo htmlspecialchars($account['bank_name'] . ' - ' . $account['account_holder_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- NEW: Customer Card Number Input (Initially hidden) -->
                            <div id="customerCardDiv" class="mt-2 p-3 bg-gray-50 rounded-lg border border-gray-200" style="display: none;">
                                <label for="customer_card_number" class="block text-sm font-bold text-gray-700 mb-2">رقم بطاقة العميل <span class="text-red-500">*</span></label>
                                <input type="text" id="customer_card_number" name="customer_card_number" 
                                       class="modern-input" 
                                       placeholder="أدخل رقم البطاقة هنا" pattern="[0-9]*" inputmode="numeric">
                                <p id="cardBalanceInfo" class="text-sm text-gray-600 mt-2" style="display: none;">الرصيد المتاح: <span class="font-bold text-blue-700"></span></p>
                            </div>

                            <!-- NEW: Reference Number -->
                            <div class="mt-4">
                                <label for="reference_number" class="block text-sm font-bold text-gray-700 mb-2">رقم المرجع (اختياري)</label>
                                <input type="text" id="reference_number" name="reference_number" class="modern-input" placeholder="مثال: رقم الحوالة، رقم الشيك...">
                            </div>


                            <hr class="my-6">
                            <div class="space-y-2 text-sm">
                                <div class="flex justify-between"><span>المجموع الفرعي:</span><span id="subtotalDisplay"><?php echo number_format($summarySubtotal, 2, '.', ''); ?></span></div>
                                <div class="flex justify-between text-red-500"><span>إجمالي الخصم:</span><span>-<span id="totalDiscountDisplay"><?php echo number_format($summaryDiscount, 2, '.', ''); ?></span></span></div>
                                <div class="flex justify-between"><span>الشحن:</span><span>+<span id="shippingDisplay"><?php echo number_format($summaryShipping, 2, '.', ''); ?></span></span></div>
                                <div class="flex justify-between"><span>المبلغ المدفوع:</span><span id="paidAmountDisplay" class="font-bold text-green-600"><?php echo number_format($summaryPaid, 2, '.', ''); ?></span></div>
                                <div class="flex justify-between bg-gray-800 text-white p-4 rounded-xl mt-4" style="background: linear-gradient(135deg, var(--dark-gold) 0%, var(--primary-gold) 100%);">
                                    <span class="font-bold text-lg">الصافي النهائي:</span>
                                    <span class="font-mono text-2xl font-bold" id="finalTotalDisplay"><?php echo number_format($summaryFinal, 2, '.', ''); ?></span>
                                </div>
                            </div>
                            <!-- Paid amount moved here, before approve/reject buttons -->
                            <div class="mt-4">
                                <label>المبلغ المدفوع</label>
                                <input type="number" name="paid_amount" id="paid_amount_admin" value="<?php echo $approval['paid_amount']; ?>" class="modern-input" required oninput="updateTotals()">
                            </div>

                            <div class="grid grid-cols-1 gap-3 pt-4">
                                <?php if ($can_approve_sa): ?>
                                <button type="button" id="approveOrderBtn" onclick="openApproveModal()" class="btn-grad-primary py-3.5 rounded-xl font-bold">اعتماد وموافقة</button>
                                <?php endif; ?>
                                <?php if ($can_reject_sa): ?>
                                <button type="button" onclick="openModal()" class="btn-grad-danger py-3 rounded-xl font-bold">رفض الطلب</button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<template id="itemCardTemplate">
    <div class="item-card item-row" data-index="_INDEX_">
        <div class="item-card-header">
            <h4 class="item-number">المنتج #<span></span></h4>
            <button type="button" class="shein-remove-row rounded border border-red-200 px-2 py-1 text-sm text-red-700" aria-label="حذف السطر" onclick="removeItem(this)">حذف</button>
        </div>
        <div class="item-card-body">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">المنتج / الرابط الأول</label>
                <input type="text" name="items[_INDEX_][product_link]" class="modern-input" placeholder="رابط المنتج أو وصف">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">الرابط الإضافي</label>
                <input type="text" name="items[_INDEX_][additional_link]" class="modern-input" placeholder="رابط إضافي للمنتج">
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">الكمية</label>
                    <div class="shein-cart-quantity-selector" style="position:static;">
                        <button type="button" class="shein-quantity-step" data-delta="-1" aria-label="تقليل الكمية" onclick="approvalStepQuantity(this)">−</button>
                        <input type="number" name="items[_INDEX_][item_count]" value="1" min="1" max="10000" class="shein-item-quantity item-quantity" aria-label="الكمية" inputmode="numeric" oninput="updateTotals()">
                        <button type="button" class="shein-quantity-step" data-delta="1" aria-label="زيادة الكمية" onclick="approvalStepQuantity(this)">+</button>
                    </div>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">السعر (<?php echo $customer_currency; ?>)</label>
                    <input type="number" name="items[_INDEX_][total]" value="0" min="0" step="0.01" class="modern-input item-total-input" oninput="updateTotals()">
                </div>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">ملاحظات</label>
                <textarea name="items[_INDEX_][notes]" rows="2" class="modern-input" placeholder="ملاحظات خاصة بالمنتج"></textarea>
            </div>
        </div>
    </div>
</template>

<script src="../../assets/js/arabic_validation.js"></script>
<div id="rejectModal" class="custom-modal">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md m-4" id="modalContent">
        <h5 class="text-red-700 font-bold p-4 border-b">رفض الطلب</h5>
        <form action="api/reject_order.php" method="POST">
            <?php echo yaman_csrf_field(); ?>
            <input type="hidden" name="whatsapp_contacts_form" value="1">
            <input type="hidden" name="approval_id" value="<?php echo $approval_id; ?>">
            <div class="p-6">
                <p class="mb-3 text-sm font-bold">يرجى توضيح سبب الرفض (إلزامي - سيظهر للعميل):</p>
                <textarea name="rejection_reason" class="modern-input w-full h-24 mb-4" required></textarea>
                
                <p class="mb-3 text-sm font-bold text-gray-600">ملاحظات الإدارة (داخلية فقط - اختياري):</p>
                <textarea name="admin_notes" id="modal_admin_notes" class="modern-input w-full h-20 placeholder-gray-400" placeholder="احتفظ بملاحظاتك حول سبب الرفض هنا..."></textarea>

                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 mt-4 text-xs font-semibold text-amber-900">
                    تنبيه: إشعار العميل برفض الطلب يتم يدوياً بعد تأكيد الرفض.
                </div>
            </div>
            <div class="bg-gray-50 p-4 flex justify-end gap-3 rounded-b-2xl">
                <button type="button" onclick="closeModal()" class="px-4 py-2 bg-white border rounded">إلغاء</button>
                <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 transition text-white rounded">تأكيد الرفض</button>
            </div>
        </form>
    </div>
</div>

<div id="approveModal" class="custom-modal">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md m-4" id="approveModalContent">
        <h5 class="text-green-700 font-bold p-4 border-b flex items-center gap-2">
            <i class="fas fa-check-circle text-green-600"></i> اعتماد وموافقة على الطلب
        </h5>
        <div class="p-6">
            <p class="mb-3 text-sm font-bold text-gray-800">هل أنت متأكد من الموافقة على هذا الطلب وإنشاء فاتورة رسمية؟</p>

            <p class="mb-2 mt-4 text-sm font-bold text-gray-800">إرسال إشعار واتساب بالموافقة إلى:</p>
            <div class="space-y-2 text-right border border-gray-100 rounded-lg p-3 bg-gray-50">
                <?php
                $mob = trim($approval['customer_mobile_number'] ?? '');
                $wa = trim($approval['customer_whatsapp_number'] ?? '');
                $has_any = ($mob !== '' || $wa !== '');
                if (!$has_any): ?>
                    <p class="text-xs text-gray-500">لا توجد أرقام مسجلة للعميل.</p>
                <?php else: ?>
                    <?php if ($mob !== ''): ?>
                    <label class="flex items-center gap-2 cursor-pointer text-sm">
                        <input type="checkbox" id="approve_whatsapp_mobile" value="mobile" class="rounded">
                        <span>الجوال: <?php echo htmlspecialchars($mob); ?></span>
                    </label>
                    <?php endif; ?>
                    <?php if ($wa !== ''): ?>
                    <label class="flex items-center gap-2 cursor-pointer text-sm">
                        <input type="checkbox" id="approve_whatsapp_wa" value="whatsapp" class="rounded">
                        <span>واتساب: <?php echo htmlspecialchars($wa); ?></span>
                    </label>
                    <?php endif; ?>
                    <p class="text-xs text-gray-500 mt-2">اترك كل الخيارات غير محددة لعدم إرسال إشعار واتساب.</p>
                <?php endif; ?>
            </div>
        </div>
        <div class="bg-gray-50 p-4 flex justify-end gap-3 rounded-b-2xl">
            <button type="button" onclick="closeApproveModal()" class="px-4 py-2 bg-white border rounded hover:bg-gray-50 transition">إلغاء</button>
            <button type="button" id="confirmApproveBtn" onclick="confirmAndSubmitApproval()" class="px-5 py-2 bg-green-600 hover:bg-green-700 transition text-white rounded font-bold">تأكيد الموافقة</button>
        </div>
    </div>
</div>

<div id="lightbox" onclick="closeLightbox()"><img id="lightbox-content"></div>

<script>
    function openLightbox(src) { document.getElementById('lightbox').style.display = "flex"; document.getElementById('lightbox-content').src = src; }
    function closeLightbox() { document.getElementById('lightbox').style.display = "none"; }
    
    function openModal() { 
        document.getElementById('rejectModal').classList.add('show'); 
        // Sync the admin notes to the modal if user already typed something
        document.getElementById('modal_admin_notes').value = document.getElementById('main_admin_notes').value;
    }
    
    function closeModal() { document.getElementById('rejectModal').classList.remove('show'); }

    let itemIndex = <?php echo count($items); ?>;
    function removeItem(button) {
        const row = button.closest('.item-row');
        if (!row) return;
        // Keep the declared piece count in step with the rows that remain,
        // so approval does not backfill the deleted row as zero-price pieces.
        const qty = Math.max(1, parseInt(row.querySelector('.item-quantity')?.value, 10) || 1);
        const declared = document.getElementById('declaredTotalPieces');
        if (declared) declared.value = String(Math.max(1, (parseInt(declared.value, 10) || 1) - qty));
        row.remove();
        updateItemCardNumbers();
        updateTotals();
    }

    function updateItemCardNumbers() {
        // Only the visible numbering follows row order. Input names keep
        // their original index: approve_order.php maps items[key] back to
        // the stored approval row at that key (SKU, name, prices), so
        // renumbering names after a delete would shift every later row
        // onto the wrong stored product.
        const rows = document.querySelectorAll('#itemsContainer .item-row');
        rows.forEach((card, index) => {
            const numberEl = card.querySelector('.item-number span');
            if (numberEl) numberEl.textContent = index + 1;
        });
        const label = document.querySelector('[data-approval-toggle-label]');
        const container = document.getElementById('itemsContainer');
        if (label && container) {
            label.textContent = (container.classList.contains('hidden') ? 'عرض المنتجات' : 'إخفاء المنتجات') + ' (' + rows.length + ')';
        }
    }

    function approvalStepQuantity(button) {
        const row = button.closest('.item-row');
        const input = row?.querySelector('.item-quantity');
        if (!input) return;
        input.value = String(Math.max(1, Math.min(10000, (parseInt(input.value, 10) || 1) + Number(button.dataset.delta || 0))));
        approvalCardRecalc(input, 'qtyClamp');
    }

    // Same arithmetic as the create.php basket card: SAR unit x qty = SAR
    // line total, YER line total = SAR total x rate. The YER input keeps
    // the posted items[i][total] name, so the side-card subtotal (sum of
    // .item-total-input) always equals the sum of the rows.
    function approvalCardRecalc(el, source) {
        const card = el.closest('.shein-cart-card');
        if (!card) { updateTotals(); return; }
        const qtyInput = card.querySelector('.item-quantity');
        const unitInput = card.querySelector('.approval-sar-unit');
        const totalSarInput = card.querySelector('.approval-sar-total');
        const yerInput = card.querySelector('.approval-yer-total');
        if (!qtyInput || !unitInput || !totalSarInput || !yerInput) { updateTotals(); return; }
        let qty = parseInt(qtyInput.value, 10) || 1;
        qty = Math.max(1, Math.min(10000, qty));
        if (source === 'qtyClamp') qtyInput.value = String(qty);
        let unit = Math.max(0, Number(unitInput.value) || 0);
        if (source === 'totalSar') {
            unit = Math.round(((Math.max(0, Number(totalSarInput.value) || 0) / qty) + Number.EPSILON) * 100) / 100;
            unitInput.value = unit.toFixed(2);
        }
        const lineSar = Math.round((unit * qty + Number.EPSILON) * 100) / 100;
        if (source !== 'totalSar') totalSarInput.value = lineSar.toFixed(2);
        const rate = Number(card.dataset.rate) || 0;
        if (rate > 0) {
            yerInput.value = (Math.round((lineSar * rate + Number.EPSILON) * 100) / 100).toFixed(2);
        }
        const original = Number(card.dataset.originalSar) || unit;
        const imported = Number(card.dataset.importedSar) || unit;
        const discountPercent = original > unit && original > 0 ? Math.round((1 - unit / original) * 100) : 0;
        const badge = card.querySelector('.shein-discount-badge');
        if (badge) { badge.textContent = '−' + discountPercent + '%'; badge.classList.toggle('hidden', discountPercent <= 0); }
        const originalEl = card.querySelector('.shein-cart-original-price');
        if (originalEl) originalEl.classList.toggle('hidden', original <= unit);
        const editedEl = card.querySelector('.shein-price-edited');
        if (editedEl) editedEl.classList.toggle('hidden', Math.abs(unit - imported) < 0.005);
        updateTotals();
    }

    function addItem() {
        const container = document.getElementById('itemsContainer');
        const template = document.getElementById('itemCardTemplate').innerHTML.replace(/_INDEX_/g, itemIndex++);
        container.insertAdjacentHTML('beforeend', template);
        updateItemCardNumbers();
        updateTotals();
    }
    
    const customerTypeIdForDiscount = <?php echo json_encode($customer_type_id_for_discount); ?>;

    async function updateTotals() {
        let subtotal = Array.from(document.querySelectorAll('.item-total-input')).reduce((sum, input) => sum + (parseFloat(input.value) || 0), 0);
        subtotal = Math.max(0, subtotal);
        const shippingCost = parseFloat(document.getElementById('shipping_cost_admin').value) || 0;
        const paidAmount = parseFloat(document.getElementById('paid_amount_admin').value) || 0;
        const couponDiscountAmt = parseFloat(document.getElementById('coupon_discount_amount').value) || 0;

        // Re-fetch automatic discount based on customer type + current subtotal (same logic as create_order.php)
        // A valid coupon cancels the customer-type automatic discount (they do not stack).
        let autoDiscountPercent = 0;
        let autoDiscountAmt = 0;
        if (customerTypeIdForDiscount && subtotal > 0 && couponDiscountAmt <= 0) {
            try {
                const response = await fetch(`get_customer_discount.php?customer_type_id=${customerTypeIdForDiscount}&amount=${subtotal}`);
                const data = await response.json();
                if (data.success && data.discount_percentage > 0) {
                    autoDiscountPercent = data.discount_percentage;
                    autoDiscountAmt = subtotal * (autoDiscountPercent / 100);
                }
            } catch (e) {
                console.error('Error fetching customer discount:', e);
            }
        }

        document.getElementById('automatic_discount_percentage').value = autoDiscountPercent.toFixed(2);
        document.getElementById('automatic_discount_amount').value = autoDiscountAmt.toFixed(2);

        let totalDiscount = autoDiscountAmt + couponDiscountAmt;
        const taxableAmount = Math.max(0, subtotal - totalDiscount + shippingCost);
        const taxRate = <?php echo json_encode($configured_tax_rate); ?>;
        const taxAmount = Math.round(taxableAmount * taxRate) / 100;
        let finalAmount = taxableAmount + taxAmount;
        let finalAmountAfterPaid = finalAmount - paidAmount;

        const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
        setText('subtotalDisplay', subtotal.toFixed(2));
        setText('totalDiscountDisplay', totalDiscount.toFixed(2));
        setText('shippingDisplay', shippingCost.toFixed(2));
        setText('taxAmountDisplay', taxAmount.toFixed(2));
        setText('paidAmountDisplay', paidAmount.toFixed(2));
        setText('finalTotalDisplay', finalAmountAfterPaid.toFixed(2));
    }

    function previewPaymentProof(input) {
        const previewContainer = document.getElementById('paymentProofPreviewContainer');
        const existingContainer = document.getElementById('paymentProofContainer');
        previewContainer.innerHTML = ''; 
        if (input.files && input.files[0]) {
            existingContainer.style.display = 'none'; // Hide the old proof if a new one is selected
            const reader = new FileReader();
            reader.onload = e => {
                previewContainer.innerHTML = `<div class="image-thumbnail-container h-40 mb-2"><img src="${e.target.result}" class="image-thumbnail-img"><div class="absolute inset-0 bg-black bg-opacity-25 flex items-center justify-center"><span class="text-white font-bold">إيصال جديد</span></div></div>`;
            };
            reader.readAsDataURL(input.files[0]);
        } else {
            existingContainer.style.display = 'block'; // Show the old one again if user cancels
        }
    }

    // NEW: Payment Method Logic
    const paymentMethodSelect = document.getElementById('payment_method');
    const bankAccountContainer = document.getElementById('bankAccountDiv');
    const bankAccountSelect = document.getElementById('bank_account_id');
    const customerCardContainer = document.getElementById('customerCardDiv');
    const customerCardNumberInput = document.getElementById('customer_card_number');
    const cardBalanceInfo = document.getElementById('cardBalanceInfo');
    const cardBalanceSpan = cardBalanceInfo ? cardBalanceInfo.querySelector('span') : null;

    function togglePaymentMethodFields() {
        bankAccountContainer.style.display = 'none';
        bankAccountSelect.required = false;
        bankAccountSelect.value = '';

        customerCardContainer.style.display = 'none';
        customerCardNumberInput.required = false;
        customerCardNumberInput.value = '';
        if (cardBalanceInfo) cardBalanceInfo.style.display = 'none';

        if (paymentMethodSelect.value === 'transfer') {
            bankAccountContainer.style.display = 'block';
            bankAccountSelect.required = true;
        } else if (paymentMethodSelect.value === 'customer_card') {
            customerCardContainer.style.display = 'block';
            customerCardNumberInput.required = true;
            if (cardBalanceInfo) cardBalanceInfo.style.display = 'block'; 
            if (cardBalanceSpan) cardBalanceSpan.textContent = '...جار التحقق';
            // Trigger balance check if a number is already present
            if (customerCardNumberInput.value.trim().length >= 6) {
                triggerCardBalanceCheck();
            }
        }
    }

    let balanceCheckTimeout;
    customerCardNumberInput.addEventListener('input', function() {
        clearTimeout(balanceCheckTimeout);
        if (this.value.trim().length >= 6) {
            if (cardBalanceSpan) cardBalanceSpan.textContent = '...جاري التحقق';
            balanceCheckTimeout = setTimeout(triggerCardBalanceCheck, 500);
        } else {
            if (cardBalanceSpan) cardBalanceSpan.textContent = 'أدخل رقم البطاقة للتحقق من الرصيد.';
            customerCardNumberInput.removeAttribute('data-balance');
        }
    });

    function triggerCardBalanceCheck() {
        const cardNumber = customerCardNumberInput.value.trim();
        fetch(`api/check_card_balance.php?card_number=${encodeURIComponent(cardNumber)}`)
            .then(response => response.json())
            .then(data => {
                if (cardBalanceSpan) {
                    if (data.success && data.card) {
                        cardBalanceSpan.textContent = `${parseFloat(data.card.current_balance).toFixed(2)} ريال`;
                        customerCardNumberInput.setAttribute('data-balance', data.card.current_balance);
                    } else {
                        cardBalanceSpan.textContent = data.message || 'البطاقة غير موجودة أو غير نشطة.';
                        customerCardNumberInput.removeAttribute('data-balance');
                    }
                }
            })
            .catch(error => {
                console.error('Error fetching card balance:', error);
                if (cardBalanceSpan) cardBalanceSpan.textContent = 'خطأ في الاتصال بالخادم.';
                customerCardNumberInput.removeAttribute('data-balance');
            });
    }

    function openApproveModal() {
        const paidAmount = parseFloat(document.getElementById('paid_amount_admin').value);
        const paymentMethod = paymentMethodSelect.value;

        if (!paymentMethod) {
            alert('يرجى اختيار طريقة الدفع قبل الموافقة.');
            paymentMethodSelect.focus();
            return false;
        }

        if (paidAmount > 0) {
            if (paymentMethod === 'transfer' && bankAccountSelect.value === '') {
                alert('يرجى اختيار الحساب البنكي المستلم عند دفع مبلغ.');
                return false;
            } else if (paymentMethod === 'customer_card') {
                const cardNumber = customerCardNumberInput.value.trim();
                const cardBalanceAttr = customerCardNumberInput.getAttribute('data-balance');

                if (cardNumber === '') {
                    alert('يرجى إدخال رقم بطاقة العميل عند استخدام طريقة "بطاقة العميل".');
                    return false;
                }
                if (!cardBalanceAttr || isNaN(parseFloat(cardBalanceAttr))) {
                    alert('يرجى التحقق من رقم بطاقة العميل والتأكد من صحتها ورصيدها قبل الموافقة.');
                    return false;
                }
                const cardBalance = parseFloat(cardBalanceAttr);
                if (paidAmount > cardBalance) {
                    alert(`خطأ: المبلغ المدفوع (${paidAmount.toFixed(2)} ريال) يتجاوز الرصيد المتاح في البطاقة (${cardBalance.toFixed(2)} ريال).`);
                    return false;
                }
            }
        }

        const approveEl = document.getElementById('approveModal');
        approveEl.classList.add('show');
        approveEl.style.display = 'flex';
    }

    function closeApproveModal() {
        const approveEl = document.getElementById('approveModal');
        approveEl.classList.remove('show');
        approveEl.style.display = 'none';
    }

    function confirmAndSubmitApproval() {
        const paymentSelectAtSubmit = document.getElementById('payment_method');
        if (!paymentSelectAtSubmit || !paymentSelectAtSubmit.value) {
            alert('يرجى اختيار طريقة الدفع قبل الموافقة.');
            paymentSelectAtSubmit?.focus();
            return;
        }

        const form = document.getElementById('approvalForm');
        
        // Remove existing injected whatsapp inputs if any
        form.querySelectorAll('.injected-wa-input').forEach(el => el.remove());

        // WhatsApp contacts form flag
        const flagInput = document.createElement('input');
        flagInput.type = 'hidden';
        flagInput.name = 'whatsapp_contacts_form';
        flagInput.value = '1';
        flagInput.classList.add('injected-wa-input');
        form.appendChild(flagInput);

        const mobCb = document.getElementById('approve_whatsapp_mobile');
        if (mobCb && mobCb.checked) {
            const mobInput = document.createElement('input');
            mobInput.type = 'hidden';
            mobInput.name = 'whatsapp_contacts[]';
            mobInput.value = 'mobile';
            mobInput.classList.add('injected-wa-input');
            form.appendChild(mobInput);
        }

        const waCb = document.getElementById('approve_whatsapp_wa');
        if (waCb && waCb.checked) {
            const waInput = document.createElement('input');
            waInput.type = 'hidden';
            waInput.name = 'whatsapp_contacts[]';
            waInput.value = 'whatsapp';
            waInput.classList.add('injected-wa-input');
            form.appendChild(waInput);
        }

        // Action input for approve
        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'action';
        actionInput.value = 'approve';
        actionInput.classList.add('injected-wa-input');
        form.appendChild(actionInput);

        const btn = document.getElementById('confirmApproveBtn');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin ml-1"></i> جاري الاعتماد...';
        }

        form.submit();
    }

    const approvalSheinCsrf = <?php echo json_encode(yaman_csrf_token()); ?>;
    const approvalSheinBasketUrl = <?php echo json_encode($approvalBasketLink); ?>;
    const approvalSheinId = <?php echo (int)$approval_id; ?>;
    const approvalSheinAlreadyFetched = <?php echo (int)$approvalSheinFetchedCount; ?>;
    document.getElementById('approvalSheinFetchBtn')?.addEventListener('click', async (event) => {
        const btn = event.currentTarget;
        const status = document.getElementById('approvalSheinFetchStatus');
        if (approvalSheinAlreadyFetched > 0 && !confirm('تم جلب تفاصيل المنتجات مسبقاً. هل تريد إعادة الجلب؟')) {
            return;
        }
        btn.disabled = true;
        status.textContent = 'جارٍ جلب تفاصيل المنتجات من الرابط…';
        try {
            const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': approvalSheinCsrf };
            const fetched = await fetch('ajax/fetch_shein_cart.php', { method: 'POST', headers, body: JSON.stringify({ url: approvalSheinBasketUrl }) });
            const data = await fetched.json();
            if (!fetched.ok || !data.success) throw new Error(data.message || 'تعذر جلب التفاصيل');
            const saved = await fetch('ajax/save_approval_shein.php', { method: 'POST', headers, body: JSON.stringify({ approval_id: approvalSheinId, import_token: data.import_token }) });
            const savedData = await saved.json();
            if (!saved.ok || !savedData.success) throw new Error(savedData.message || 'تعذر حفظ تفاصيل المنتجات');
            window.location.reload();
        } catch (error) {
            status.textContent = error.message || 'حدث خطأ أثناء الجلب';
            btn.disabled = false;
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        const toggleItemsBtn = document.getElementById('toggleApprovalItemsBtn');
        const itemsContainer = document.getElementById('itemsContainer');
        if (toggleItemsBtn && itemsContainer) {
            toggleItemsBtn.addEventListener('click', () => {
                const isHidden = itemsContainer.classList.toggle('hidden');
                const expanded = !isHidden;
                toggleItemsBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                const arrow = toggleItemsBtn.querySelector('[data-approval-toggle-arrow]');
                const label = toggleItemsBtn.querySelector('[data-approval-toggle-label]');
                if (arrow) arrow.classList.toggle('rotate-180', expanded);
                if (label) label.textContent = (expanded ? 'إخفاء المنتجات' : 'عرض المنتجات') + ' (<?php echo count($items); ?>)';
            });
        }
        // Move the modals to <body>: inside the approval card a fixed overlay can be clipped or mispositioned.
        ['approveModal', 'rejectModal'].forEach(id => {
            const modalEl = document.getElementById(id);
            if (modalEl && modalEl.parentElement !== document.body) document.body.appendChild(modalEl);
        });
        updateTotals();
        updateItemCardNumbers();
        togglePaymentMethodFields(); // Initialize payment method fields on load
        paymentMethodSelect.addEventListener('change', togglePaymentMethodFields); // Add event listener
    });
</script>

<?php include '../../includes/footer.php'; ?>
