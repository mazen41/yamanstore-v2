<?php
/**
 * Staging-only HTTP regression test. Creates one clearly labelled pending
 * approval with a proof image marked TEST ONLY; it never approves or cleans it.
 * Run with YAMAN_E2E_CUSTOMER_ID and YAMAN_STAGING_BASE_URL set.
 */
require_once __DIR__ . '/../config/database.php';

function e2e_fail(string $message, int $exit = 1): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($exit);
}

$customerId = (int)(getenv('YAMAN_E2E_CUSTOMER_ID') ?: 0);
$base = rtrim((string)(getenv('YAMAN_STAGING_BASE_URL') ?: ''), '/');
if ($customerId <= 0 || !preg_match('#^https://[a-z0-9.-]+$#i', $base)) {
    e2e_fail('Set YAMAN_E2E_CUSTOMER_ID and an HTTPS YAMAN_STAGING_BASE_URL.', 2);
}
$customerStmt = $db->prepare("SELECT portal_token FROM customers WHERE id = ? AND is_active = 1 LIMIT 1");
$customerStmt->execute([$customerId]);
$portalToken = (string)$customerStmt->fetchColumn();
if ($portalToken === '') e2e_fail('Configured staging customer is not an active portal customer.', 2);

$cookieJar = tempnam(sys_get_temp_dir(), 'yaman-shein-cookie-');
$proofPath = tempnam(sys_get_temp_dir(), 'yaman-shein-proof-');
if (!$cookieJar || !$proofPath) e2e_fail('Could not create temporary HTTP test files.', 2);
chmod($cookieJar, 0600);
$proofSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="180"><rect width="100%" height="100%" fill="#fff2cc"/><text x="24" y="95" font-size="28" fill="#8a1c1c">TEST ONLY — NOT A PAYMENT</text></svg>';
file_put_contents($proofPath, $proofSvg);

$basePage = $base . '/customer_portal/create_order.php?token=' . rawurlencode($portalToken);
$ch = curl_init($basePage);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookieJar, CURLOPT_COOKIEFILE => $cookieJar, CURLOPT_TIMEOUT => 45]);
$html = curl_exec($ch);
$pageStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$pageCookies = curl_getinfo($ch, CURLINFO_COOKIELIST) ?: [];
$pageCookieNames = [];
foreach ($pageCookies as $cookieLine) {
    $cookieParts = explode("\t", preg_replace('/^#HttpOnly_/', '', $cookieLine));
    if (isset($cookieParts[5])) $pageCookieNames[] = $cookieParts[5];
}
$pageError = curl_error($ch);
if (!is_string($html) || $pageStatus !== 200 || !preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $html, $csrfMatch)) {
    curl_close($ch);
    @unlink($cookieJar); @unlink($proofPath);
    e2e_fail('Portal form fetch failed: HTTP ' . $pageStatus . ($pageError ? ' transport error' : ''), 3);
}
$csrf = $csrfMatch[1];
$basketUrl = 'https://onelink.shein.com/62/69zxcy09qagk?shc=2_RFQP3XvEcT3';
$fetch = $ch;
curl_setopt_array($fetch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_URL => $base . '/modules/orders/ajax/fetch_shein_cart.php',
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['url' => $basketUrl, 'portal_token' => $portalToken], JSON_UNESCAPED_SLASHES),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    CURLOPT_COOKIEJAR => $cookieJar,
    CURLOPT_COOKIEFILE => $cookieJar,
    CURLOPT_TIMEOUT => 90,
]);
$fetchBody = curl_exec($fetch);
$fetchStatus = (int)curl_getinfo($fetch, CURLINFO_HTTP_CODE);
$fetchError = curl_error($fetch);
$cart = json_decode((string)$fetchBody, true);
if ($fetchStatus !== 200 || !is_array($cart) || empty($cart['success']) || empty($cart['import_token'])) {
    curl_close($fetch);
    $cookieContents = @file_get_contents($cookieJar) ?: '';
    $cookieNames = [];
    foreach (preg_split('/\r?\n/', $cookieContents) as $cookieLine) {
        if ($cookieLine === '' || $cookieLine[0] === '#') continue;
        $cookieParts = explode("\t", $cookieLine);
        if (isset($cookieParts[5])) $cookieNames[] = $cookieParts[5];
    }
    @unlink($cookieJar); @unlink($proofPath);
    $fetchMessage = is_array($cart) ? (string)($cart['message'] ?? '') : '';
    e2e_fail('Portal basket fetch failed: HTTP ' . $fetchStatus . ($fetchError ? ' transport error' : '') . ($fetchMessage !== '' ? '; ' . $fetchMessage : '') . '; response_cookie_names=' . implode(',', array_unique($pageCookieNames)) . '; jar_cookie_names=' . implode(',', array_unique($cookieNames)) . '; csrf_fingerprint=' . substr(hash('sha256', $csrf), 0, 8), 4);
}

$rows = [];
$expectedLineTotals = [];
$expectedQuantity = 0;
$expectedYER = 0.0;
if (count($cart['items'] ?? []) < 2) {
    @unlink($cookieJar); @unlink($proofPath);
    e2e_fail('The fetched basket must contain at least two products for the quantity regression.', 4);
}
foreach ($cart['items'] as $index => $item) {
    $quantity = (int)($item['quantity'] ?? 1);
    if ($index === 0) $quantity = 3;
    if ($index === 1) $quantity = 2;
    $rows['shein_items[' . $index . '][quantity]'] = (string)$quantity;
    $rows['shein_items[' . $index . '][unit_price_sar]'] = number_format((float)$item['unit_price_sar'], 2, '.', '');
    $expectedQuantity += $quantity;
    $lineTotalYer = round((float)$item['unit_price_yer'] * $quantity, 2);
    $expectedLineTotals[] = $lineTotalYer;
    $expectedYER += $lineTotalYer;
}
$expectedYER = round($expectedYER, 2);
$minimumDeposit = (int)ceil($expectedYER / 4);
$form = array_merge($rows, [
    'csrf_token' => $csrf,
    'shein_cart_import_token' => (string)$cart['import_token'],
    'shein_app_checkout_total_sar' => '',
    'coupon_code' => '',
    'paid_amount' => (string)$minimumDeposit,
    'notes' => '[STAGING TEST ONLY] SHEIN portal import HTTP regression, quantities first two items 3 and 2.',
    // Deliberately wrong browser totals: the server must rebuild these from its session snapshot.
    'items[0][product_link]' => $basketUrl,
    'items[0][item_count]' => '1',
    'items[0][total]' => '1.00',
]);
if (!empty($cart['items'][0]['quantity'])) $form['shein_items[0][quantity]'] = '3';
if (!empty($cart['items'][1]['quantity'])) $form['shein_items[1][quantity]'] = '2';
$form['payment_proof'] = new CURLFile($proofPath, 'image/svg+xml', 'YAMAN_TEST_ONLY_NOT_A_PAYMENT.svg');

$submit = $fetch;
curl_setopt_array($submit, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_URL => $basePage,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $form,
    CURLOPT_HTTPHEADER => [],
    CURLOPT_COOKIEJAR => $cookieJar,
    CURLOPT_COOKIEFILE => $cookieJar,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT => 90,
]);
$submitBody = curl_exec($submit);
$submitStatus = (int)curl_getinfo($submit, CURLINFO_HTTP_CODE);
$submitError = curl_error($submit);
curl_close($submit);
@unlink($cookieJar); @unlink($proofPath);
if (!is_string($submitBody) || $submitStatus !== 200 || !preg_match('/const orderSuccessData = (\{.*?\});/s', $submitBody, $successMatch)) {
    $visibleError = preg_match('/بيانات استيراد سلة SHEIN[^<]*/u', (string)$submitBody, $errorMatch) ? trim($errorMatch[0]) : 'submission did not reach success page';
    e2e_fail('Portal submit failed: HTTP ' . $submitStatus . ($submitError ? ' transport error' : '') . '; ' . $visibleError, 5);
}
$success = json_decode($successMatch[1], true);
$approvalId = (int)($success['approval_id'] ?? 0);
if ($approvalId <= 0) e2e_fail('Portal submission returned no approval ID.', 6);

$approvalStmt = $db->prepare('SELECT subtotal_amount, shein_exchange_rate_sar_yer, status FROM order_approvals WHERE id = ? AND customer_id = ?');
$approvalStmt->execute([$approvalId, $customerId]);
$approval = $approvalStmt->fetch(PDO::FETCH_ASSOC);
$itemsStmt = $db->prepare('SELECT item_count, total FROM order_approval_items WHERE approval_id = ? ORDER BY id LIMIT 2');
$itemsStmt->execute([$approvalId]);
$savedRows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
if (!$approval || count($savedRows) !== 2 || (int)$savedRows[0]['item_count'] !== 3 || (int)$savedRows[1]['item_count'] !== 2
    || abs((float)$savedRows[0]['total'] - $expectedLineTotals[0]) > 0.01 || abs((float)$savedRows[1]['total'] - $expectedLineTotals[1]) > 0.01
    || abs((float)$approval['subtotal_amount'] - $expectedYER) > 0.01
    || abs((float)$approval['shein_exchange_rate_sar_yer'] - (float)$cart['exchange_rate_sar_yer']) > 0.000001
    || ($approval['status'] ?? '') !== 'pending') {
    e2e_fail('Saved approval did not preserve session prices, quantities, subtotal, and saved rate. Approval ID: ' . $approvalId, 7);
}

echo 'portal_page_http=' . $pageStatus . PHP_EOL;
echo 'fetch_http=' . $fetchStatus . ' products=' . (int)$cart['product_count'] . ' items=' . (int)$cart['item_count'] . PHP_EOL;
echo 'submit_http=' . $submitStatus . ' approval_id=' . $approvalId . ' status=' . $approval['status'] . PHP_EOL;
echo 'saved_first_two_quantities=' . (int)$savedRows[0]['item_count'] . ',' . (int)$savedRows[1]['item_count'] . PHP_EOL;
echo 'saved_first_two_yer=' . number_format((float)$savedRows[0]['total'], 2, '.', ',') . ',' . number_format((float)$savedRows[1]['total'], 2, '.', ',') . PHP_EOL;
echo 'saved_subtotal_yer=' . number_format((float)$approval['subtotal_amount'], 2, '.', ',') . ' rate=' . number_format((float)$approval['shein_exchange_rate_sar_yer'], 2, '.', ',') . ' minimum_paid=' . $minimumDeposit . PHP_EOL;
