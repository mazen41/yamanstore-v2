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
    $clients = [];
    foreach ($orders as $o) {
        $cid = (int)$o['delegate_client_id'];
        $clients[$cid] ??= ['name'=>$o['client_name'],'link'=>$o['shein_link']??'','pieces'=>0,'sorted'=>0,'orders'=>[]];
        $clients[$cid]['pieces'] += (int)$o['pieces'];
        $clients[$cid]['sorted'] += (int)$o['sorted_pieces'];
        if (empty($clients[$cid]['link']) && !empty($o['shein_link'])) $clients[$cid]['link'] = $o['shein_link'];
        $clients[$cid]['orders'][] = $o;
    }
    $paged = ds_paginate(array_values($clients), $page, 20);
    $tq = 'token=' . rawurlencode($token);
    ds_page_start('طلبات المندوب', '../portal.php?' . $tq, '', 'orders', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<div class="ds-actions-bar">
    <a class="s-btn s-btn-primary" href="order_new.php?<?php echo $tq; ?>">طلب جديد</a>
    <a class="s-btn s-btn-muted" href="clients.php?<?php echo $tq; ?>&amp;new=1">عميل جديد</a>
</div>

<section class="s-card" aria-label="جدول الطلبات">
    <div class="sort-table-wrap">
        <table class="sort-table">
            <thead>
                <tr>
                    <th>العميل</th>
                    <th>رابط السلة</th>
                    <th>القطع</th>
                    <th>المفروز</th>
                    <th>غير المفروز</th>
                    <th>المتبقي</th>
                    <th>الإجراءات</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$paged['items']): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--sort-muted);">لا توجد طلبات بعد.</td></tr>
            <?php endif; ?>
            <?php foreach ($paged['items'] as $c):
                $pieces = (int)$c['pieces']; $sortedPieces = (int)$c['sorted'];
            ?>
                <tr>
                    <td><?php echo ds_h($c['name']); ?></td>
                    <td><?php if (!empty($c['link'])): ?><a href="<?php echo ds_h($c['link']); ?>" target="_blank" rel="noopener">رابط السلة</a><?php else: ?>—<?php endif; ?></td>
                    <td class="ds-num"><?php echo $pieces; ?></td>
                    <td class="ds-num"><?php echo $sortedPieces; ?></td>
                    <td class="ds-num"><?php echo max(0, $pieces - $sortedPieces); ?></td>
                    <td class="ds-num"><?php echo max(0, $pieces - $sortedPieces); ?></td>
                    <td><div style="display:flex;gap:6px;flex-wrap:wrap"><?php foreach ($c['orders'] as $o): ?><a class="s-btn s-btn-muted s-btn-sm" href="order.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$o['id']; ?>">عرض الطلب <?php echo ds_h($o['order_number']); ?></a><button class="s-btn s-btn-danger s-btn-sm" type="button" data-ds-delete-order data-order-id="<?php echo (int)$o['id']; ?>" data-redirect="index.php?<?php echo ds_h($tq); ?>">حذف الطلب</button><?php endforeach; ?></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php echo ds_pagination_html($paged['page'], $paged['total_pages'], 'index.php?' . $tq); ?>
<?php ds_page_end();
