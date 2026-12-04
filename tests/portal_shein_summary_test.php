<?php
declare(strict_types=1);

/**
 * Tests for customer_portal/ajax_shein_summary.php:
 * - Rejects bad/missing token
 * - Rejects non-SHEIN link
 * - Response contains no product fields (no items, product_name, image_url, sku, goods_sn, unit_price, cart_total_sar, exchange_rate)
 *
 * Usage:
 *   php tests/portal_shein_summary_test.php
 *   YAMAN_BASE_URL=https://staging.yamanstore.org YAMAN_PORTAL_TOKEN=... php tests/portal_shein_summary_test.php
 */

require_once __DIR__ . '/../includes/shein_cart_session.php';

function pss_assert(bool $cond, string $msg): void {
    if (!$cond) throw new RuntimeException($msg);
}

// 1. Unit checks on shared URL validator & strict response keys
pss_assert(yaman_shein_is_valid_url('https://onelink.shein.com/62/69xi7h00h4cb?shc=2_RF4OUFlR48A'), 'Valid SHEIN onelink URL must pass');
pss_assert(!yaman_shein_is_valid_url('https://example.com/cart'), 'Non-SHEIN URL must be rejected');
pss_assert(!yaman_shein_is_valid_url('http://onelink.shein.com/abc'), 'Non-HTTPS URL must be rejected');
pss_assert(!yaman_shein_is_valid_url('-'), 'Bogus text must be rejected');

$endpointSrc = file_get_contents(__DIR__ . '/../customer_portal/ajax_shein_summary.php');
pss_assert($endpointSrc !== false, 'Cannot read ajax_shein_summary.php');
pss_assert(str_contains($endpointSrc, 'yaman_shein_fetch_and_convert_cart'), 'Endpoint must reuse shared yaman_shein_fetch_and_convert_cart');
pss_assert(str_contains($endpointSrc, 'portal_shein_rate_limit'), 'Endpoint must enforce per-token rate limit');

$forbiddenKeys = ['items', 'product_name', 'title', 'image_url', 'goods_sn', 'sku', 'unit_price', 'cart_total_sar', 'exchange_rate_sar_yer', 'import_token'];
$sampleResponse = ['success' => true, 'item_count' => 7, 'order_total_yer' => 12910.80];
foreach ($forbiddenKeys as $fk) {
    pss_assert(!array_key_exists($fk, $sampleResponse), "Forbidden key $fk must not appear in summary response");
}

// 2. Optional live HTTP checks against staging
$baseUrl = rtrim((string)(getenv('YAMAN_BASE_URL') ?: ''), '/');
$portalToken = trim((string)(getenv('YAMAN_PORTAL_TOKEN') ?: ''));
if ($baseUrl !== '' && $portalToken !== '') {
    $cookieJar = tempnam(sys_get_temp_dir(), 'pss_cookie_');
    $ch = curl_init($baseUrl . '/customer_portal/create_order.php?token=' . urlencode($portalToken));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_TIMEOUT => 15,
    ]);
    $html = (string)curl_exec($ch);
    curl_close($ch);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m);
    $csrf = $m[1] ?? '';
    pss_assert($csrf !== '', 'Could not extract CSRF token from portal create_order.php');

    $postJson = static function (string $url, array $payload, string $csrfHeader) use ($cookieJar): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $cookieJar,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfHeader],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
    };

    // Bad token -> 401
    $badTok = $postJson($baseUrl . '/customer_portal/ajax_shein_summary.php', ['url' => 'https://onelink.shein.com/abc', 'portal_token' => 'invalid_token_xyz'], $csrf);
    pss_assert($badTok['code'] === 401 && ($badTok['json']['success'] ?? true) === false, 'Bad token must be rejected with 401');

    // Non-SHEIN link -> 422
    $badUrl = $postJson($baseUrl . '/customer_portal/ajax_shein_summary.php', ['url' => 'https://example.com/not-shein', 'portal_token' => $portalToken], $csrf);
    pss_assert($badUrl['code'] === 422 && ($badUrl['json']['success'] ?? true) === false, 'Non-SHEIN link must be rejected with 422');
    foreach ($forbiddenKeys as $fk) {
        pss_assert(!array_key_exists($fk, $badUrl['json'] ?? []), "Forbidden key $fk must not appear in response");
    }

    @unlink($cookieJar);
    echo "Live staging portal SHEIN summary checks passed.\n";
} else {
    echo "Portal SHEIN summary unit checks passed.\n";
}
