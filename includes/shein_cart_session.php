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
        $submittedIndex = (int)($product['_submitted_index'] ?? $index);
        if (($submittedRows[$submittedIndex]['removed'] ?? '') === '1') continue;
        $rawQuantity = $submittedRows[$submittedIndex]['quantity'] ?? $product['quantity'] ?? 1;
        if (!is_scalar($rawQuantity) || trim((string)$rawQuantity) === '') $rawQuantity = $product['quantity'] ?? 1;
        $quantity = filter_var($rawQuantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($quantity === false) throw new InvalidArgumentException('Invalid SHEIN item quantity');

        $importedPriceSar = round((float)($product['unit_price_sar'] ?? 0), 2);
        $rawPriceSar = $submittedRows[$submittedIndex]['unit_price_sar'] ?? $importedPriceSar;
        if (!is_scalar($rawPriceSar) || trim((string)$rawPriceSar) === '') $rawPriceSar = $importedPriceSar;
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
        if (empty($product['is_manual'])) unset($product['_submitted_index']);
        $items[] = $product;
    }
    return [
        'items' => $items,
        'item_count' => $quantityTotal,
        'cart_total_sar' => round($subtotalSar, 2),
        'cart_total_yer' => round($subtotalYer, 2),
    ];
}

/**
 * Rows the admin added by hand after a basket fetch. Submitted rows at positions past the
 * saved basket are appended as order lines; the saved basket rows keep their order.
 * Blank manual rows are kept too, so the line count matches what the admin sees.
 */
function yaman_shein_append_manual_rows(array $savedItems, array $submittedRows, float $exchangeRate): array
{
    $items = array_values($savedItems);
    $savedCount = count($items);
    $manual = [];
    foreach ($submittedRows as $key => $row) {
        $index = (int)$key;
        if ($index < $savedCount || !is_array($row)) continue;
        $manual[$index] = $row;
    }
    ksort($manual);
    foreach ($manual as $index => $row) {
        $priceSar = round(max(0, (float)($row['unit_price_sar'] ?? 0)), 2);
        $items[] = [
            'title' => trim((string)($row['name'] ?? '')),
            'goods_sn' => trim((string)($row['sku'] ?? '')),
            'sku_code' => '',
            'image_url' => '',
            'product_url' => '',
            'quantity' => max(1, (int)($row['quantity'] ?? 1)),
            'unit_price_sar' => $priceSar,
            'imported_unit_price_sar' => $priceSar,
            'original_unit_price_sar' => $priceSar,
            'unit_price_yer' => round($priceSar * $exchangeRate, 2),
            'color' => '',
            'size' => '',
            'attributes' => '',
            'seller_name' => '',
            'short_note' => '',
            'availability' => 'available',
            'is_manual' => true,
            '_submitted_index' => $index,
        ];
    }
    return $items;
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

/** Keep only meaningful product rows and report partially entered invalid rows. */
function yaman_shein_filter_valid_order_items(array $items): array
{
    $valid = [];
    $errors = [];
    foreach ($items as $index => $item) {
        if (!is_array($item)) continue;
        $name = trim((string)($item['name'] ?? $item['title'] ?? $item['product_name'] ?? ''));
        $sku = trim((string)($item['goods_sn'] ?? $item['sku'] ?? $item['shein_sku'] ?? ''));
        $price = 0.0;
        foreach (['unit_price_sar', 'unit_price_yer', 'unit_price', 'price_sar', 'price_yer', 'price', 'line_total_yer', 'total'] as $key) {
            if (isset($item[$key]) && is_numeric($item[$key]) && is_finite((float)$item[$key])) {
                $price = max($price, (float)$item[$key]);
            }
        }
        $hasOtherInput = trim((string)($item['notes'] ?? '')) !== ''
            || trim((string)($item['link'] ?? $item['product_url'] ?? '')) !== ''
            || (isset($item['quantity']) && is_numeric($item['quantity']) && (int)$item['quantity'] > 1);
        if ($name === '' && $sku === '' && $price <= 0 && !$hasOtherInput) continue;
        if ($name === '' || ($sku === '' && $price <= 0)) {
            $errors[] = 'السطر ' . ((int)$index + 1) . ': أدخل اسم المنتج ورمز SKU أو سعراً أكبر من صفر.';
            continue;
        }
        $valid[] = $item;
    }
    return ['items' => $valid, 'errors' => $errors];
}

/** Line-based SHEIN SKU progress: quantity does not multiply the denominator. */
function yaman_shein_sku_line_counts(array $items): array
{
    $filled = 0;
    foreach ($items as $item) {
        $sku = is_array($item) ? trim((string)($item['goods_sn'] ?? $item['sku'] ?? '')) : '';
        if ($sku !== '') $filled++;
    }
    return ['filled' => $filled, 'total' => count($items)];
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

function yaman_shein_is_valid_url(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!$parts || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    return in_array($host, ['onelink.shein.com', 'm.shein.com', 'ar.shein.com', 'shein.com'], true)
        || str_ends_with($host, '.shein.com');
}

/** Shared SHEIN cart fetch + YER conversion used by admin and portal endpoints. */
function yaman_shein_fetch_and_convert_cart(PDO $db, string $url): array
{
    $url = trim($url);
    if (!yaman_shein_is_valid_url($url)) {
        throw new InvalidArgumentException('أدخل رابط سلة SHEIN صالحًا');
    }

    $rateStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'exchange_rate_sar_yer' LIMIT 1");
    $rateStmt->execute();
    $exchangeRate = (float)$rateStmt->fetchColumn();
    if (!is_finite($exchangeRate) || $exchangeRate <= 0) {
        throw new RuntimeException('سعر صرف الريال السعودي إلى اليمني غير مضبوط في إعدادات النظام');
    }

    $python = getenv('YAMAN_PYTHON_BIN') ?: 'python';
    $script = realpath(__DIR__ . '/../tools/shein_cart_extract.py');
    if (!$script || !is_file($script)) {
        throw new RuntimeException('ملف مستخرج سلة SHEIN غير موجود');
    }

    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([$python, $script], $descriptor, $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('تعذر تشغيل Python');
    }
    fwrite($pipes[0], json_encode(['url' => $url], JSON_UNESCAPED_SLASHES));
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + 60;
    $childExitCode = null;
    do {
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        $processStatus = proc_get_status($process);
        if (!$processStatus['running']) {
            $childExitCode = (int)$processStatus['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            throw new RuntimeException('انتهت مهلة جلب سلة SHEIN بعد 60 ثانية؛ حاول مرة أخرى');
        }
        usleep(100000);
    } while (true);
    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closedExitCode = proc_close($process);
    $exitCode = is_int($childExitCode) && $childExitCode >= 0 ? $childExitCode : $closedExitCode;
    $result = json_decode($stdout, true);
    if ($exitCode !== 0 || !is_array($result)) {
        error_log('SHEIN cart Python extraction failed: ' . substr((string)$stderr, 0, 1000));
        throw new RuntimeException('تعذر تشغيل مستخرج سلة SHEIN؛ تأكد من تثبيت Playwright وChromium في Python الخاص بالخادم');
    }
    if (empty($result['success'])) {
        return $result;
    }

    $result['exchange_rate_sar_yer'] = $exchangeRate;
    $result['share_url'] = $url;
    $totals = yaman_shein_recalculate_items($result['items'] ?? [], $exchangeRate);
    $result['items'] = $totals['items'];
    $result['item_count'] = $totals['item_count'];
    $result['cart_total_sar'] = $totals['cart_total_sar'];
    $result['cart_total_yer'] = $totals['cart_total_yer'];
    return $result;
}
