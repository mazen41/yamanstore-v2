<?php
function yaman_log_sorting_activity(PDO $db, int $orderId, ?int $userId, string $action, string $sku, string $actorName = '', string $fallbackProductName = ''): void
{
    if ($orderId < 1 || !in_array($action, ['sorted', 'unsorted'], true)) return;
    $labels = ['sorted' => 'فرز', 'unsorted' => 'إلغاء الفرز'];
    $cleanSku = trim($sku);
    $cleanName = trim($fallbackProductName);
    if ($cleanSku !== '') {
        $notes = $labels[$action] . ' للرمز SKU: ' . $cleanSku;
    } elseif ($cleanName !== '') {
        $notes = $labels[$action] . ' للمنتج: ' . $cleanName;
    } else {
        $notes = $labels[$action];
    }
    if ($actorName !== '') {
        $notes .= ' (' . trim($actorName) . ')';
    }
    $createdBy = ($userId !== null && $userId > 0) ? $userId : null;
    $stmt = $db->prepare("INSERT INTO order_status_history (order_id, status, notes, created_by, created_at) VALUES (?, 'modified', ?, ?, NOW())");
    $stmt->execute([$orderId, $notes, $createdBy]);
}
