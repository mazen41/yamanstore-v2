<?php
/**
 * Customer Portal Shared Helpers
 */

/**
 * Format price for customer portal — comma thousands separator, no decimals.
 */
function formatPrice($amount) {
    return number_format(round((float)$amount), 0, '.', ',');
}

/**
 * Get effective product stock - prioritize total_quantity, fallback to product_quantity
 * Matches the JavaScript effectiveProductStock logic
 */
function getEffectiveStock($product) {
    $total_qty = (int)($product['total_quantity'] ?? 0);
    $product_qty = (int)($product['product_quantity'] ?? 0);
    if ($total_qty > 0) return $total_qty;
    if ($product_qty > 0) return $product_qty;
    return 0;
}

/**
 * Translate order/approval status to Arabic
 */
function translateOrderStatus($status) {
    $map = [
        'pending'           => 'قيد المراجعة',
        'pending_review'    => 'قيد المراجعة',
        'approved'          => 'تمت الموافقة',
        'rejected'          => 'مرفوض',
        'new'               => 'جديد',
        'processing'        => 'قيد المعالجة',
        'shipped'           => 'تم الشحن',
        'delivered'         => 'تم التسليم',
        'cancelled'         => 'ملغي',
        'returned'          => 'مُرتجع',
        'scanned'           => 'تم الفرز',
        'ready'             => 'جاهز للتسليم',
        'available'         => 'متاح',
    ];
    return $map[$status] ?? $status;
}

if (!function_exists('getTieredCustomerDiscount')) {
    function getTieredCustomerDiscount(PDO $db, $customer_type_id, $amount, $currency = 'YER'): array
    {
        $discount_percentage = 0;
        $tier_info = 'لا يوجد خصم';

        if (empty($customer_type_id) || $amount <= 0) {
            return ['discount_percentage' => 0, 'tier_info' => $tier_info];
        }

        $typeStmt = $db->prepare("SELECT is_active FROM customer_types WHERE id = ?");
        $typeStmt->execute([$customer_type_id]);
        $type = $typeStmt->fetch(PDO::FETCH_ASSOC);

        if (!$type || (isset($type['is_active']) && (int)$type['is_active'] === 0)) {
            return ['discount_percentage' => 0, 'tier_info' => 'نوع العميل غير نشط'];
        }

        $stmt = $db->prepare("
            SELECT min_amount, max_amount, discount_percentage
            FROM customer_type_discount_tiers
            WHERE customer_type_id = ?
            ORDER BY min_amount ASC
        ");
        $stmt->execute([$customer_type_id]);
        $tiers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($tiers)) {
            return ['discount_percentage' => 0, 'tier_info' => 'لا توجد مستويات خصم لهذا النوع'];
        }

        $applicable_tier = null;
        usort($tiers, static fn($a, $b) => floatval($b['min_amount']) <=> floatval($a['min_amount']));

        foreach ($tiers as $tier) {
            $min = floatval($tier['min_amount']);
            $max = $tier['max_amount'];
            if ($amount >= $min) {
                if ($max === null || $max === '' || floatval($max) == 0 || $amount <= floatval($max)) {
                    $applicable_tier = $tier;
                    break;
                }
            }
        }

        if ($applicable_tier) {
            $discount_percentage = floatval($applicable_tier['discount_percentage']);
            $min_display = number_format(round($applicable_tier['min_amount']), 0);
            $max_val_display = $applicable_tier['max_amount'];
            $max_display = ($max_val_display !== null && $max_val_display !== '' && floatval($max_val_display) > 0)
                ? number_format(round($max_val_display), 0)
                : 'غير محدود';
            $tier_info = "خصم {$discount_percentage}% (الطلب بين {$min_display} و {$max_display} {$currency})";
        }

        return ['discount_percentage' => $discount_percentage, 'tier_info' => $tier_info];
    }
}
