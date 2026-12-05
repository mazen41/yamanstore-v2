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
    $stats = $db->prepare("
        SELECT
            (SELECT COUNT(*) FROM delegate_clients WHERE delegate_customer_id = ? AND is_active = 1) AS clients,
            (SELECT COUNT(*) FROM delegate_orders WHERE delegate_customer_id = ?) AS orders,
            (SELECT COALESCE(SUM(qty),0) FROM delegate_order_items i JOIN delegate_orders o ON o.id = i.delegate_order_id WHERE o.delegate_customer_id = ?) AS pieces,
            (SELECT COALESCE(SUM(qty),0) FROM delegate_order_items i JOIN delegate_orders o ON o.id = i.delegate_order_id WHERE o.delegate_customer_id = ? AND i.is_sorted = 1) AS sorted
    ");
    $stats->execute([$ownerId, $ownerId, $ownerId, $ownerId]);
    $s = $stats->fetch(PDO::FETCH_ASSOC) ?: ['clients' => 0, 'orders' => 0, 'pieces' => 0, 'sorted' => 0];
    $pieces = (int)$s['pieces'];
    $sorted = (int)$s['sorted'];
    $remaining = max(0, $pieces - $sorted);
    $search = trim((string)($_GET['q'] ?? ''));
    $clients = ds_list_clients($db, $ownerId, $search);
    ds_page_start('العملاء', '../portal.php?' . $tq);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<section class="ds-card" aria-label="ملخص">
    <?php echo ds_progress_html($sorted, $pieces); ?>
    <div class="ds-stats">
        <div class="ds-stat"><div class="label">العملاء</div><div class="value ds-num"><?php echo (int)$s['clients']; ?></div></div>
        <div class="ds-stat"><div class="label">الطلبات</div><div class="value ds-num"><?php echo (int)$s['orders']; ?></div></div>
        <div class="ds-stat"><div class="label">القطع</div><div class="value ds-num"><?php echo $pieces; ?></div></div>
        <div class="ds-stat"><div class="label">مفروز</div><div class="value ds-num"><?php echo $sorted; ?></div></div>
        <div class="ds-stat"><div class="label">متبقي</div><div class="value ds-num"><?php echo $remaining; ?></div></div>
    </div>
</section>

<div class="ds-card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <form method="get" style="flex:1;min-width:200px;display:flex;gap:8px">
        <input type="hidden" name="token" value="<?php echo ds_h($token); ?>">
        <label class="ds-stat" style="flex:1;padding:0;border:0;background:none">
            <span class="sr-only">بحث عن عميل</span>
            <input class="ds-input" type="search" name="q" value="<?php echo ds_h($search); ?>" placeholder="ابحث باسم العميل أو الهاتف">
        </label>
        <button class="ds-btn ds-btn-ghost" type="submit">بحث</button>
    </form>
    <a class="ds-btn ds-btn-primary" href="clients.php?<?php echo $tq; ?>&amp;new=1">عميل جديد</a>
    <a class="ds-btn ds-btn-primary" href="order_new.php?<?php echo $tq; ?>">طلب جديد</a>
    <a class="ds-btn ds-btn-ghost" href="scan.php?<?php echo $tq; ?>">فحص المنتجات</a>
</div>

<?php if (!$clients): ?>
<section class="ds-card ds-empty">
    <div class="icon"><i class="fas fa-user-plus" aria-hidden="true"></i></div>
    <p style="font-weight:800;color:var(--ds-text);font-size:1.05rem;margin:0 0 6px">لا يوجد عملاء بعد</p>
    <p style="margin:0 0 14px">أضف أول عميل، ثم أنشئ له طلبًا من رابط سلة SHEIN.</p>
    <a class="ds-btn ds-btn-primary" href="clients.php?<?php echo $tq; ?>&amp;new=1">إضافة عميل</a>
</section>
<?php else: ?>
<div class="ds-clients">
    <?php foreach ($clients as $c): $cs = (int)$c['sorted_pieces']; $cp = (int)$c['pieces']; ?>
    <article class="ds-client-card">
        <div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
            <div>
                <div class="name"><?php echo ds_h($c['name']); ?></div>
                <div class="meta"><?php echo $c['phone'] ? '<span class="ds-num">' . ds_h($c['phone']) . '</span>' : 'بدون هاتف'; ?></div>
            </div>
            <?php if ((int)$c['is_active'] !== 1): ?><span class="ds-badge danger">موقوف</span><?php endif; ?>
        </div>
        <div class="meta" style="margin-top:8px">الطلبات: <span class="ds-num"><?php echo (int)$c['orders_count']; ?></span> · القطع: <span class="ds-num"><?php echo $cp; ?></span></div>
        <div style="margin-top:8px"><?php echo ds_progress_html($cs, $cp); ?></div>
        <div class="actions">
            <a class="ds-btn ds-btn-ghost" href="client.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$c['id']; ?>">فتح</a>
            <a class="ds-btn ds-btn-primary" href="order_new.php?<?php echo $tq; ?>&amp;client_id=<?php echo (int)$c['id']; ?>">طلب جديد</a>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<div class="ds-table-wrap">
    <table class="ds-table">
        <thead><tr><th>الاسم</th><th>الهاتف</th><th>الطلبات</th><th>القطع</th><th>مفروز</th><th>آخر طلب</th><th>إجراءات</th></tr></thead>
        <tbody>
        <?php foreach ($clients as $c): $cs = (int)$c['sorted_pieces']; $cp = (int)$c['pieces']; ?>
            <tr>
                <td><?php echo ds_h($c['name']); ?><?php if ((int)$c['is_active'] !== 1): ?> <span class="ds-badge danger">موقوف</span><?php endif; ?></td>
                <td class="ds-num"><?php echo ds_h($c['phone'] ?? '—'); ?></td>
                <td class="ds-num"><?php echo (int)$c['orders_count']; ?></td>
                <td class="ds-num"><?php echo $cp; ?></td>
                <td style="min-width:160px"><span class="ds-num"><?php echo $cs; ?>/<?php echo $cp; ?></span><div class="ds-progress"><span style="width:<?php echo $cp > 0 ? (int)round($cs * 100 / $cp) : 0; ?>%"></span></div></td>
                <td class="ds-num"><?php echo ds_h($c['last_order_at'] ? substr((string)$c['last_order_at'], 0, 16) : '—'); ?></td>
                <td><a href="client.php?<?php echo $tq; ?>&amp;id=<?php echo (int)$c['id']; ?>">فتح</a> · <a href="order_new.php?<?php echo $tq; ?>&amp;client_id=<?php echo (int)$c['id']; ?>">طلب جديد</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php ds_page_end();
