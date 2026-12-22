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
    $search = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));

    $orders = ds_list_orders($db, $ownerId, $search);
    $totalOrders = count($orders);
    $totalPieces = 0;
    $sortedPieces = 0;
    foreach ($orders as $o) {
        $totalPieces += (int)$o['pieces'];
        $sortedPieces += (int)$o['sorted_pieces'];
    }
    $remainingPieces = max(0, $totalPieces - $sortedPieces);

    $paged = ds_paginate($orders, $page, 20);
    $tq = 'token=' . rawurlencode($token);
    $baseUrl = 'index.php?' . $tq . ($search !== '' ? '&q=' . rawurlencode($search) : '');
    ds_page_start('طلبات المندوب', '../portal.php?' . $tq, '', 'orders', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<section class="ds-card">
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between">
        <form method="get" style="display:flex;gap:8px;flex:1;min-width:220px" role="search">
            <input type="hidden" name="token" value="<?php echo ds_h($token); ?>">
            <label for="dsOrderSearch" class="sr-only">بحث عن طلب أو عميل</label>
            <input id="dsOrderSearch" class="ds-input" name="q" value="<?php echo ds_h($search); ?>" placeholder="بحث برقم الطلب أو اسم العميل أو الهاتف…">
            <button class="ds-btn ds-btn-ghost" type="submit">بحث</button>
        </form>
        <a class="ds-btn ds-btn-primary" href="order_new.php?<?php echo $tq; ?>">+ طلب جديد</a>
    </div>
</section>

<?php if (!$paged['items']): ?>
    <section class="ds-card ds-empty">
        <p style="margin:0 0 12px">لا توجد طلبات مطابقة.</p>
        <a class="ds-btn ds-btn-primary" href="order_new.php?<?php echo $tq; ?>">إنشاء أول طلب</a>
    </section>
<?php else: ?>
    <section class="ds-table-wrap ds-always-table" aria-label="جدول الطلبات">
        <table class="ds-table">
            <thead>
                <tr>
                    <th>رقم الطلب</th>
                    <th>العميل</th>
                    <th>القطع</th>
                    <th>المفروز</th>
                    <th>الحالة</th>
                    <th>الإجراءات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($paged['items'] as $o):
                    $linesCount = (int)$o['lines_count'];
                    $sortedLines = (int)$o['sorted_lines'];
                    $state = ds_order_state($linesCount, $sortedLines);
                    $canDelete = ($sortedLines === 0);
                ?>
                    <tr>
                        <td class="ds-num"><strong><?php echo ds_h($o['order_number']); ?></strong></td>
                        <td>
                            <a href="client.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$o['delegate_client_id']; ?>" style="color:inherit;font-weight:700;text-decoration:none">
                                <?php echo ds_h($o['client_name']); ?>
                            </a>
                        </td>
                        <td class="ds-num"><?php echo (int)$o['pieces']; ?></td>
                        <td class="ds-num"><?php echo (int)$o['sorted_pieces']; ?> / <?php echo (int)$o['pieces']; ?></td>
                        <td><?php echo ds_state_badge($state); ?></td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap">
                                <a class="ds-btn ds-btn-ghost ds-btn-sm" href="order.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$o['id']; ?>">معلومات الطلب</a>
                                <?php if ($canDelete): ?>
                                    <button class="ds-btn ds-btn-danger ds-btn-sm" type="button" data-ds-delete-order data-order-id="<?php echo (int)$o['id']; ?>" data-redirect="index.php?<?php echo ds_h($tq); ?>">حذف الطلب</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php echo ds_pagination_html($paged['page'], $paged['total_pages'], $baseUrl); ?>
<?php endif; ?>

<section class="ds-stats" aria-label="ملخص الطلبات">
    <div class="ds-stat"><div class="label">إجمالي الطلبات</div><div class="value ds-num"><?php echo $totalOrders; ?></div></div>
    <div class="ds-stat"><div class="label">إجمالي القطع</div><div class="value ds-num"><?php echo $totalPieces; ?></div></div>
    <div class="ds-stat"><div class="label">القطع المفروزة</div><div class="value ds-num"><?php echo $sortedPieces; ?></div></div>
    <div class="ds-stat"><div class="label">المتبقي للفرز</div><div class="value ds-num"><?php echo $remainingPieces; ?></div></div>
</section>
<?php ds_page_end();
