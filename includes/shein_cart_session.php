<?php

const YAMAN_SHEIN_IMPORT_SESSION_KEY = 'shein_cart_imports';
const YAMAN_SHEIN_IMPORT_TTL_SECONDS = 3600;

function yaman_shein_store_import(string $token, array $cart, string $ownerType, int $ownerId): void
{
    if (!in_array($ownerType, ['portal', 'admin'], true) || $ownerId <= 0) {
        throw new InvalidArgumentException('Invalid SHEIN import owner');
    }
    if (empty($_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY]) || !is_array($_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY])) {
        $_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY] = [];
    }
    $now = time();
    foreach ($_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY] as $key => $entry) {
        if (!is_array($entry) || (int)($entry['created_at'] ?? 0) < $now - YAMAN_SHEIN_IMPORT_TTL_SECONDS) {
            unset($_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$key]);
        }
    }
    $_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$token] = [
        'created_at' => $now,
        'owner_type' => $ownerType,
        'owner_id' => $ownerId,
        'cart' => $cart,
    ];
}

function yaman_shein_get_import(string $token, string $ownerType, int $ownerId): ?array
{
    if ($token === '' || $ownerId <= 0 || !in_array($ownerType, ['portal', 'admin'], true)) {
        return null;
    }
    $entry = $_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$token] ?? null;
    if (!is_array($entry)) return null;

    $createdAt = (int)($entry['created_at'] ?? 0);
    if ($createdAt <= 0 || $createdAt > time() || $createdAt < time() - YAMAN_SHEIN_IMPORT_TTL_SECONDS) {
        unset($_SESSION[YAMAN_SHEIN_IMPORT_SESSION_KEY][$token]);
        return null;
    }

    // Accept the immediately previous snapshot shape during its one-hour TTL.
    $entryOwnerType = (string)($entry['owner_type'] ?? '');
    $entryOwnerId = (int)($entry['owner_id'] ?? 0);
    if ($entryOwnerType === '') {
        if ($ownerType === 'portal' && (int)($entry['portal_customer_id'] ?? 0) === $ownerId) {
            $entryOwnerType = 'portal';
            $entryOwnerId = $ownerId;
        } elseif ($ownerType === 'admin' && empty($entry['portal_customer_id'])) {
            $entryOwnerType = 'admin';
            $entryOwnerId = $ownerId;
        }
    }
    if ($entryOwnerType !== $ownerType || $entryOwnerId !== $ownerId || !is_array($entry['cart'] ?? null)) {
        return null;
    }
    return $entry;
}

/** Rebuild a trusted YER subtotal from saved SAR unit prices and an explicit rate. */
function yaman_shein_recalculate_items(array $products, float $exchangeRate, array $submittedRows = []): array
{
    if (!is_finite($exchangeRate) || $exchangeRate <= 0) {
        throw new InvalidArgumentException('Invalid SHEIN exchange rate');
    }
    $items = [];
    $subtotalSar = 0.0;
    $subtotalYer = 0.0;
    $quantityTotal = 0;
    foreach (array_values($products) as $index => $product) {
        if (!is_array($product)) throw new InvalidArgumentException('Invalid SHEIN product row');
        $rawQuantity = $submittedRows[$index]['quantity'] ?? $product['quantity'] ?? 1;
        $quantity = filter_var($rawQuantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($quantity === false) throw new InvalidArgumentException('Invalid SHEIN item quantity');

        $importedPriceSar = round((float)($product['unit_price_sar'] ?? 0), 2);
        $rawPriceSar = $submittedRows[$index]['unit_price_sar'] ?? $importedPriceSar;
        if (!is_numeric($rawPriceSar) || !is_finite((float)$rawPriceSar) || (float)$rawPriceSar < 0) {
            throw new InvalidArgumentException('Invalid SHEIN item price');
        }
        $priceSar = round((float)$rawPriceSar, 2);
        $priceYer = round($priceSar * $exchangeRate, 2);
        $lineYer = round($priceYer * $quantity, 2);
        $subtotalSar += $priceSar * $quantity;
        $subtotalYer += $lineYer;
        $quantityTotal += $quantity;
        $product['imported_unit_price_sar'] = $importedPriceSar;
        $product['unit_price_sar'] = $priceSar;
        $product['unit_price_yer'] = $priceYer;
        $product['quantity'] = $quantity;
        $product['line_total_yer'] = $lineYer;
        $items[] = $product;
    }
    return [
        'items' => $items,
        'item_count' => $quantityTotal,
        'cart_total_sar' => round($subtotalSar, 2),
        'cart_total_yer' => round($subtotalYer, 2),
    ];
}

/** Expand imported SKU rows to the user's requested order-line count without multiplying by quantity. */
function yaman_shein_expand_order_lines(array $products, int $requestedLineCount): array
{
    $lines = array_values($products);
    $target = max(count($lines), max(0, $requestedLineCount));
    while (count($lines) < $target) {
        $lines[] = [
            'sku' => '', 'goods_sn' => '', 'sku_code' => '', 'name' => '', 'image' => '', 'link' => '',
            'quantity' => 1, 'price' => 0.0, 'price_sar' => null, 'imported_price_sar' => null,
            'original_price_sar' => null, 'color' => '', 'size' => '', 'details' => '',
            'seller_name' => '', 'short_note' => '', 'is_placeholder' => true,
        ];
    }
    return $lines;
}

function yaman_portal_order_total_and_deposit(float $subtotal, float $automaticDiscount = 0, float $couponDiscount = 0): array
{
    $discount = max(0, $automaticDiscount) + max(0, $couponDiscount);
    $final = round(max(0, $subtotal - $discount), 2);
    return [
        'subtotal' => round(max(0, $subtotal), 2),
        'automatic_discount' => round(max(0, $automaticDiscount), 2),
        'coupon_discount' => round(max(0, $couponDiscount), 2),
        'final_total' => $final,
        'minimum_deposit_exact' => round($final / 4, 2),
        'minimum_deposit' => (int)ceil($final / 4),
    ];
}

function yaman_shein_app_total_adjustment(float $itemsSar, float $itemsYer, ?float $appTotalSar, float $exchangeRate, bool $automatic = false): array
{
    if (!is_finite($itemsSar) || !is_finite($itemsYer) || !is_finite($exchangeRate) || $exchangeRate <= 0) {
        throw new InvalidArgumentException('Invalid SHEIN app-total calculation input');
    }
    if ($appTotalSar === null) {
        return [
            'app_total_sar' => $automatic ? round($itemsSar, 2) : null,
            'account_discount_sar' => $automatic ? 0.0 : null,
            'account_discount_yer' => $automatic ? 0.0 : null,
            'effective_total_yer' => round($itemsYer, 2),
        ];
    }
    if (!is_finite($appTotalSar) || $appTotalSar < 0) {
        throw new InvalidArgumentException('Invalid SHEIN app checkout total');
    }
    $discountSar = round($appTotalSar - $itemsSar, 2);
    $effectiveTotalYer = round($appTotalSar * $exchangeRate, 2);
    return [
        'app_total_sar' => round($appTotalSar, 2),
        'account_discount_sar' => $discountSar,
        'account_discount_yer' => round($discountSar * $exchangeRate, 2),
        'effective_total_yer' => $effectiveTotalYer,
    ];
}

function yaman_shein_checkout_total_pair(float $itemsSar, float $itemsYer, ?float $amount, string $currency, float $exchangeRate, bool $automatic = false): array
{
    if (!is_finite($itemsSar) || !is_finite($itemsYer) || !is_finite($exchangeRate) || $exchangeRate <= 0) {
        throw new InvalidArgumentException('Invalid SHEIN checkout totals');
    }
    if ($amount === null) {
        return [
            'app_total_sar' => $automatic ? round($itemsSar, 2) : null,
            'app_total_yer' => $automatic ? round($itemsYer, 2) : null,
            'account_discount_sar' => $automatic ? 0.0 : null,
            'account_discount_yer' => $automatic ? 0.0 : null,
            'effective_total_yer' => round($itemsYer, 2),
        ];
    }
    if (!is_finite($amount) || $amount < 0) throw new InvalidArgumentException('Invalid SHEIN checkout total');
    $currency = strtoupper($currency);
    if ($currency === 'SAR') {
        $sar = round($amount, 2);
        $yer = round($sar * $exchangeRate, 2);
    } elseif ($currency === 'YER') {
        $yer = round($amount, 2);
        $sar = round($yer / $exchangeRate, 2);
    } else {
        throw new InvalidArgumentException('Unsupported SHEIN checkout currency');
    }
    return [
        'app_total_sar' => $sar,
        'app_total_yer' => $yer,
        'account_discount_sar' => round($sar - $itemsSar, 2),
        'account_discount_yer' => round($yer - $itemsYer, 2),
        'effective_total_yer' => $yer,
    ];
}
