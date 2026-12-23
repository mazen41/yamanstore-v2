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
    $orderId = (int)($_GET['id'] ?? 0);
    $order = ds_get_order($db, $ownerId, $orderId);
    if ($order === null) {
        ds_forbidden_and_exit('هذا الطلب ليس من طلباتك، ولا يمكن فتحه من حسابك.');
    }
    $itemsStmt = $db->prepare('SELECT * FROM delegate_order_items WHERE delegate_order_id = ? ORDER BY id');
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    $pieces = 0;
    $sorted = 0;
    $sortedLines = 0;
    foreach ($items as $it) {
        $pieces += (int)$it['qty'];
        if ((int)$it['is_sorted'] === 1) {
            $sorted += (int)$it['qty'];
            $sortedLines++;
        }
    }
    $state = ds_order_state(count($items), $sortedLines);
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pagedItems = ds_paginate($items, $page, 30);
    $baseUrl = 'order.php?' . $tq . '&id=' . $orderId;
    ds_page_start(ds_h((string)$order['order_number']), 'index.php?' . $tq, '', 'orders', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<section class="ds-card" id="dsOrderHead">
    <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:center">
        <div>
            <div class="name ds-num" style="font-weight:800"><?php echo ds_h($order['order_number']); ?></div>
            <div class="sub">العميل: <?php echo ds_h($order['client_name']); ?> · <span class="ds-num"><?php echo ds_h(substr((string)$order['created_at'], 0, 16)); ?></span></div>
        </div>
        <?php echo ds_state_badge($state); ?>
    </div>
    <div style="margin-top:12px"><?php echo ds_progress_html($sorted, $pieces); ?></div>
    <div class="ds-tabs" role="tablist" aria-label="تصفية المنتجات">
        <button class="ds-tab" role="tab" type="button" data-ds-tab="all" aria-selected="true">الكل <span class="ds-num">(<?php echo count($items); ?>)</span></button>
        <button class="ds-tab" role="tab" type="button" data-ds-tab="sorted" aria-selected="false">مفروز <span class="ds-num">(<?php echo $sortedLines; ?>)</span></button>
        <button class="ds-tab" role="tab" type="button" data-ds-tab="unsorted" aria-selected="false">غير مفروز <span class="ds-num">(<?php echo count($items) - $sortedLines; ?>)</span></button>
    </div>
</section>

<div class="ds-lines" id="dsOrderLines">
<?php foreach ($pagedItems['items'] as $it): $isSorted = (int)$it['is_sorted'] === 1; $lineId = (int)$it['id']; ?>
    <article class="ds-line<?php echo $isSorted ? ' is-sorted' : ''; ?>" data-ds-line="<?php echo $isSorted ? 'sorted' : 'unsorted'; ?>" data-line-id="<?php echo $lineId; ?>">
        <?php if (!empty($it['image_url'])): ?>
            <img src="<?php echo ds_h($it['image_url']); ?>" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'ds-img-fallback'}))">
        <?php else: ?>
            <div aria-hidden="true"></div>
        <?php endif; ?>
        <div>
            <div class="title"><?php echo ds_h($it['product_name']); ?></div>
            <div class="sub">SKU: <span class="ds-num"><?php echo ds_h($it['sku'] ?: '—'); ?></span><?php if ($it['variant']): ?> · <?php echo ds_h($it['variant']); ?><?php endif; ?></div>
            <div class="sub">الكمية: <span class="ds-num"><?php echo (int)$it['qty']; ?></span></div>
            <div style="margin-top:6px">
                <?php if ($isSorted): ?>
                    <span class="ds-badge ok"><i class="fas fa-check-circle" aria-hidden="true"></i> مفروز</span>
                <?php else: ?>
                    <span class="ds-badge"><i class="fas fa-clock" aria-hidden="true"></i> غير مفروز</span>
                <?php endif; ?>
            </div>
            <div style="margin-top:8px">
                <?php if ($isSorted): ?>
                    <button class="ds-btn ds-btn-ghost" type="button" data-ds-line-action="unsort" data-line-id="<?php echo $lineId; ?>">إلغاء الفرز</button>
                <?php else: ?>
                    <button class="ds-btn ds-btn-primary" type="button" data-ds-line-action="sort" data-line-id="<?php echo $lineId; ?>">فرز المنتج</button>
                <?php endif; ?>
            </div>
        </div>
    </article>
<?php endforeach; ?>
</div>
<?php echo ds_pagination_html($pagedItems['page'], $pagedItems['total_pages'], $baseUrl); ?>

<?php if ($sortedLines === 0): ?>
<div class="ds-card" id="dsOrderDelete" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
    <span class="sub">حذف الطلب نهائي ويشمل جميع منتجاته.</span>
    <button class="ds-btn ds-btn-danger" type="button" data-ds-delete-order data-order-id="<?php echo (int)$order['id']; ?>">حذف الطلب</button>
</div>
<?php endif; ?>
<?php ds_page_end();
