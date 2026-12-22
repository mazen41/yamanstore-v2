<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/delegate_sorting.php';
require_once __DIR__ . '/_layout.php';

try {
    $token = (string)($_GET['token'] ?? '');
    $delegate = ds_auth_delegate($db, $token);
    if ($delegate === null) {
        ds_forbidden_and_exit();
    }
    $ownerId = (int)$delegate['id'];
    $tq = 'token=' . rawurlencode($token);
    $clientId = (int)($_GET['id'] ?? 0);
    $client = ds_get_client($db, $ownerId, $clientId);
    if ($client === null) {
        ds_forbidden_and_exit('هذا العميل ليس ضمن عملائك، ولا يمكن فتحه من حسابك.');
    }
    $ordersStmt = $db->prepare("
        SELECT o.id, o.order_number, o.created_at, o.pieces,
               COALESCE(SUM(CASE WHEN i.is_sorted = 1 THEN i.qty ELSE 0 END), 0) AS sorted_pieces,
               COALESCE(SUM(CASE WHEN i.is_sorted = 1 THEN 1 ELSE 0 END), 0) AS sorted_lines,
               COUNT(i.id) AS lines_count
        FROM delegate_orders o
        LEFT JOIN delegate_order_items i ON i.delegate_order_id = o.id
        WHERE o.delegate_customer_id = ? AND o.delegate_client_id = ?
        GROUP BY o.id
        ORDER BY o.id DESC
    ");
    $ordersStmt->execute([$ownerId, $clientId]);
    $orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);
    $pieces = 0;
    $sorted = 0;
    foreach ($orders as $o) {
        $pieces += (int)$o['pieces'];
        $sorted += (int)$o['sorted_pieces'];
    }
    $page = max(1, (int)($_GET['page'] ?? 1));
    $paged = ds_paginate($orders, $page, 20);
    $baseUrl = 'client.php?' . $tq . '&id=' . $clientId;
    ds_page_start(ds_h((string)$client['name']), 'clients.php?' . $tq, '', 'clients', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<section class="ds-card">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-start">
        <div>
            <div style="font-weight:800;font-size:1.15rem"><?php echo ds_h($client['name']); ?></div>
            <div class="sub">الهاتف: <span class="ds-num"><?php echo ds_h($client['phone'] ?: '—'); ?></span></div>
            <?php if ($client['notes']): ?><div class="sub" style="margin-top:6px"><?php echo nl2br(ds_h($client['notes'])); ?></div><?php endif; ?>
            <?php if ((int)$client['is_active'] !== 1): ?><span class="ds-badge danger" style="margin-top:6px">موقوف</span><?php endif; ?>
        </div>
        <a class="ds-btn ds-btn-ghost" href="clients.php?<?php echo $tq; ?>&amp;edit=<?php echo $clientId; ?>">تعديل البيانات</a>
    </div>
    <div style="margin-top:12px"><?php echo ds_progress_html($sorted, $pieces); ?></div>
</section>

<?php if ((int)$client['is_active'] === 1): ?>
<div style="margin-top:14px"><a class="ds-btn ds-btn-primary ds-btn-block" href="order_new.php?<?php echo $tq; ?>&amp;client_id=<?php echo $clientId; ?>">طلب جديد لهذا العميل</a></div>
<?php endif; ?>

<?php if (!$orders): ?>
<section class="ds-card ds-empty"><p style="margin:0">لا توجد طلبات لهذا العميل بعد.</p></section>
<?php endif; ?>

<div class="ds-clients" style="display:grid">
<?php foreach ($paged['items'] as $o):
    $state = ds_order_state((int)$o['lines_count'], (int)$o['sorted_lines']);
    $op = (int)$o['pieces'];
    $os = (int)$o['sorted_pieces'];
?>
    <a class="ds-client-card" style="text-decoration:none;color:inherit;display:block" href="order.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$o['id']; ?>">
        <div style="display:flex;justify-content:space-between;gap:8px;align-items:center">
            <span class="name ds-num"><?php echo ds_h($o['order_number']); ?></span>
            <?php echo ds_state_badge($state); ?>
        </div>
        <div class="meta"><span class="ds-num"><?php echo ds_h(substr((string)$o['created_at'], 0, 16)); ?></span> · القطع: <span class="ds-num"><?php echo $op; ?></span></div>
        <div style="margin-top:8px"><?php echo ds_progress_html($os, $op); ?></div>
    </a>
<?php endforeach; ?>
</div>
<?php echo ds_pagination_html($paged['page'], $paged['total_pages'], $baseUrl); ?>
<?php ds_page_end();
