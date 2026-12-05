<?php
declare(strict_types=1);

function yaman_delegate_auth(PDO $db, bool $requireCsrf = false, ?string $tokenOverride = null): array
{
    // Retired: legacy delegate sorting. Delegates use customer_portal/delegate_sorting/.
    http_response_code(403); exit('غير مصرح');
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    require_once __DIR__ . '/../includes/csrf.php';
    $token = trim((string)($tokenOverride ?? $_POST['portal_token'] ?? $_GET['token'] ?? ''));
    $stmt = $db->prepare('SELECT id, name, portal_token, is_sorting_delegate, is_active FROM customers WHERE portal_token = ? LIMIT 1');
    $stmt->execute([$token]);
    $delegate = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$delegate || (int)$delegate['is_active'] !== 1) { http_response_code(401); exit('رابط الدخول غير صالح'); }
    if ((int)$delegate['is_sorting_delegate'] !== 1) { http_response_code(403); exit('هذه الميزة غير مفعلة لهذا الحساب'); }
    if ($requireCsrf) yaman_csrf_require_post();
    return $delegate;
}

function yaman_delegate_owned_customer(PDO $db, int $delegateId, int $customerId): ?array
{
    $stmt = $db->prepare('SELECT id, name FROM delegate_customers WHERE id = ? AND delegate_customer_id = ? LIMIT 1');
    $stmt->execute([$customerId, $delegateId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function yaman_delegate_url_valid(string $url): bool
{
    if (strlen($url) > 4000 || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) && (string)parse_url($url, PHP_URL_HOST) !== '';
}

function yaman_delegate_counts(PDO $db, int $customerId): array
{
    $stmt = $db->prepare('SELECT COALESCE(SUM(qty),0) total, COALESCE(SUM(CASE WHEN is_sorted=1 THEN qty ELSE 0 END),0) sorted FROM delegate_sort_items WHERE delegate_customer_id=?');
    $stmt->execute([$customerId]);
    $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $total = (int)($counts['total'] ?? 0); $sorted = (int)($counts['sorted'] ?? 0);
    return ['total' => $total, 'sorted' => $sorted, 'remaining' => max(0, $total - $sorted)];
}

function yaman_delegate_cairo_datetime(?string $stored, ?string $updatedAt = null): string
{
    if ($stored === null || trim($stored) === '') return '';
    try {
        $utc = new DateTimeZone('UTC');
        $cairo = new DateTimeZone('Africa/Cairo');
        $timestamp = new DateTimeImmutable($stored, $utc);
        if ($updatedAt !== null && trim($updatedAt) !== '') {
            // Older deployed code wrote Cairo wall time while MySQL updated_at
            // remained UTC. Detect those mixed-era rows without shifting them twice.
            $updated = new DateTimeImmutable($updatedAt, $utc);
            $storedAheadOfUpdate = $timestamp->getTimestamp() - $updated->getTimestamp();
            if ($storedAheadOfUpdate > 1800 && $storedAheadOfUpdate < 50400) {
                return $timestamp->format('Y-m-d H:i');
            }
        }
        return $timestamp->setTimezone($cairo)->format('Y-m-d H:i');
    } catch (Throwable $e) {
        return '';
    }
}

function yaman_delegate_json(array $data, int $status = 200): never
{
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
