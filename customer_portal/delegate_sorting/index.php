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
    $page = max(1, (int)($_GET['page'] ?? 1));
    $orders = ds_list_orders($db, $ownerId, '');
    $paged = ds_paginate($orders, $page, 20);
    $tq = 'token=' . rawurlencode($token);
    ds_page_start('طلبات المندوب', '../portal.php?' . $tq, '', 'orders', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<div class="ds-actions-bar">
    <a class="s-btn s-btn-primary" href="order_new.php?<?php echo $tq; ?>">طلب جديد</a>
    <a class="s-btn s-btn-green" href="sorting.php?<?php echo $tq; ?>">فرز الأوردات</a>
    <a class="s-btn s-btn-muted" href="clients.php?<?php echo $tq; ?>&amp;new=1">عميل جديد</a>
</div>

<section class="s-card" aria-label="جدول الطلبات">
    <div class="sort-table-wrap">
        <table class="sort-table">
            <thead>
                <tr>
                    <th>رقم الطلب</th>
                    <th>العميل</th>
                    <th>القطع</th>
                    <th>المفروز</th>
                    <th>غير المفروز</th>
                    <th>الحالة</th>
                    <th>الإجراءات</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$paged['items']): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--sort-muted);">لا توجد طلبات بعد.</td></tr>
            <?php endif; ?>
            <?php foreach ($paged['items'] as $o):
                $pieces = (int)$o['pieces'];
                $sortedPieces = (int)$o['sorted_pieces'];
                $state = ds_order_state((int)$o['lines_count'], (int)$o['sorted_lines']);
            ?>
                <tr>
                    <td class="ds-num"><strong><?php echo ds_h($o['order_number']); ?></strong></td>
                    <td><?php echo ds_h($o['client_name']); ?></td>
                    <td class="ds-num"><?php echo $pieces; ?></td>
                    <td class="ds-num"><?php echo $sortedPieces; ?></td>
                    <td class="ds-num"><?php echo max(0, $pieces - $sortedPieces); ?></td>
                    <td><?php echo ds_state_badge($state); ?></td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                            <a class="s-btn s-btn-muted s-btn-sm" href="order.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$o['id']; ?>">عرض الطلب</a>
                            <button class="s-btn s-btn-danger s-btn-sm" type="button" data-ds-delete-order data-order-id="<?php echo (int)$o['id']; ?>" data-redirect="index.php?<?php echo ds_h($tq); ?>">حذف الطلب</button>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php echo ds_pagination_html($paged['page'], $paged['total_pages'], 'index.php?' . $tq); ?>
<?php ds_page_end();
