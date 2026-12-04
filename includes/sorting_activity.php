<?php
function yaman_log_sorting_activity(PDO $db, int $orderId, int $userId, string $action, string $sku): void
{
    if ($orderId < 1 || $userId < 1 || !in_array($action, ['sorted', 'unsorted'], true)) return;
    $labels = ['sorted' => 'فرز', 'unsorted' => 'إلغاء الفرز'];
    $notes = $labels[$action] . ' للرمز SKU: ' . trim($sku);
    $stmt = $db->prepare("INSERT INTO order_status_history (order_id, status, notes, created_by, created_at) VALUES (?, 'modified', ?, ?, NOW())");
    $stmt->execute([$orderId, $notes, $userId]);
}
