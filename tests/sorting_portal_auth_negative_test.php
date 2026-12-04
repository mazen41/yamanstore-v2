<?php
declare(strict_types=1);

/**
 * Negative authorization test for customer_portal/sorting_portal.php.
 * Usage:
 *   php tests/sorting_portal_auth_negative_test.php
 *   YAMAN_BASE_URL=https://staging.yamanstore.org YAMAN_NORMAL_TOKEN=... php tests/sorting_portal_auth_negative_test.php
 */

function sp_assert(bool $cond, string $msg): void {
    if (!$cond) throw new RuntimeException($msg);
}

$portalSrc = file_get_contents(__DIR__ . '/../customer_portal/sorting_portal.php');
sp_assert($portalSrc !== false, 'Cannot read customer_portal/sorting_portal.php');
sp_assert(str_contains($portalSrc, "(int)\$delegate['is_sorting_delegate'] !== 1"), 'sorting_portal.php must enforce is_sorting_delegate === 1');
sp_assert(str_contains($portalSrc, "require __DIR__ . '/sorting_error_card.php'"), 'sorting_portal.php must render styled denied page on unauthorized GET');
sp_assert(str_contains($portalSrc, 'if (!$canDeleteOrders)'), 'delete_order must enforce delete permission server-side');

$baseUrl = rtrim((string)(getenv('YAMAN_BASE_URL') ?: ''), '/');
$normalToken = trim((string)(getenv('YAMAN_NORMAL_TOKEN') ?: ''));

if ($baseUrl !== '' && $normalToken !== '') {
    $httpCall = static function (string $method, string $url, ?array $jsonBody = null): array {
        $ch = curl_init($url);
        $headers = ['Accept: application/json, text/html'];
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $body];
    };

    // 1. GET sorting_portal.php with ordinary customer token -> 403 styled denied page, no orders table
    $getRes = $httpCall('GET', $baseUrl . '/customer_portal/sorting_portal.php?token=' . urlencode($normalToken));
    sp_assert($getRes['code'] === 403, 'Expected 403 for ordinary customer GET, got ' . $getRes['code']);
    sp_assert(str_contains($getRes['body'], 'هذه الميزة غير مفعلة لهذا الحساب'), 'Expected styled denied message');
    sp_assert(!str_contains($getRes['body'], 'ordersTableBody'), 'Denied GET must not render orders table');

    // 2. POST search, preview, delete, sort, unsort with ordinary customer token -> 403, no data
    foreach ([
        ['action' => 'search_sku', 'sku' => 's'],
        ['action' => 'order_items', 'order_id' => 1],
        ['action' => 'delete_order', 'order_id' => 1],
        ['action' => 'sort_item', 'item_id' => 1],
        ['action' => 'unsort_item', 'item_id' => 1],
    ] as $payload) {
        $postRes = $httpCall('POST', $baseUrl . '/customer_portal/sorting_portal.php?token=' . urlencode($normalToken), $payload);
        sp_assert($postRes['code'] === 403, 'Expected 403 for ' . $payload['action'] . ', got ' . $postRes['code']);
        $decoded = json_decode($postRes['body'], true);
        sp_assert(is_array($decoded) && ($decoded['success'] ?? true) === false, 'Action ' . $payload['action'] . ' must return success=false');
        sp_assert(empty($decoded['matches']) && empty($decoded['items']) && empty($decoded['order']), 'Action ' . $payload['action'] . ' must return no data');
    }

    // 3. Edit endpoint without admin session -> redirect to login (302) or 403
    $editRes = $httpCall('GET', $baseUrl . '/modules/orders/edit.php?id=1&token=' . urlencode($normalToken));
    sp_assert(in_array($editRes['code'], [302, 401, 403], true), 'Expected redirect/denied on edit.php without admin session, got ' . $editRes['code']);

    echo "Live staging negative authorization checks passed (GET, search, preview, edit, delete, sort, unsort).\n";
} else {
    echo "Static negative authorization checks passed.\n";
}
