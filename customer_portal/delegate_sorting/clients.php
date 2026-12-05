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
    $editId = (int)($_GET['edit'] ?? 0);
    $isNew = isset($_GET['new']);
    $editing = $editId > 0 ? ds_get_client($db, $ownerId, $editId) : null;
    if ($editId > 0 && $editing === null) {
        ds_forbidden_and_exit();
    }
    $clients = ds_list_clients($db, $ownerId, '');
    ds_page_start('العملاء', 'index.php?' . $tq);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<?php if ($isNew || $editing): $v = $editing ?: ['id' => '', 'name' => '', 'phone' => '', 'notes' => '']; ?>
<section class="ds-card" aria-labelledby="clientFormTitle">
    <h2 id="clientFormTitle" style="margin:0 0 12px;font-size:1.1rem"><?php echo $editing ? 'تعديل بيانات العميل' : 'عميل جديد'; ?></h2>
    <form data-ds-client-form data-ds-redirect="clients.php?<?php echo ds_h($tq); ?>" novalidate>
        <input type="hidden" name="client_id" value="<?php echo ds_h((string)$v['id']); ?>">
        <div class="ds-field">
            <label for="cName">اسم العميل <span aria-hidden="true">*</span></label>
            <input class="ds-input" id="cName" name="name" required maxlength="150" value="<?php echo ds_h($v['name']); ?>" autocomplete="off">
        </div>
        <div class="ds-field">
            <label for="cPhone">رقم الهاتف <span class="sub">(اختياري)</span></label>
            <input class="ds-input ds-num" id="cPhone" name="phone" inputmode="tel" maxlength="30" value="<?php echo ds_h((string)($v['phone'] ?? '')); ?>" placeholder="+967…">
        </div>
        <div class="ds-field">
            <label for="cNotes">ملاحظات <span class="sub">(اختياري)</span></label>
            <textarea class="ds-textarea" id="cNotes" name="notes"><?php echo ds_h((string)($v['notes'] ?? '')); ?></textarea>
        </div>
        <p class="ds-error" data-ds-form-error hidden></p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button class="ds-btn ds-btn-primary" type="submit"><?php echo $editing ? 'حفظ التعديلات' : 'إضافة العميل'; ?></button>
            <a class="ds-btn ds-btn-ghost" href="clients.php?token=<?php echo rawurlencode($token); ?>">إلغاء</a>
        </div>
    </form>
</section>
<?php endif; ?>

<section class="ds-clients" style="display:grid">
<?php if (!$clients): ?>
    <div class="ds-card ds-empty"><p style="margin:0">لا يوجد عملاء. اضغط "عميل جديد" للبدء.</p></div>
<?php endif; ?>
<?php foreach ($clients as $c): ?>
    <article class="ds-client-card">
        <div class="name"><?php echo ds_h($c['name']); ?>
            <?php if ((int)$c['is_active'] !== 1): ?><span class="ds-badge danger">موقوف</span><?php endif; ?></div>
        <div class="meta">الهاتف: <span class="ds-num"><?php echo ds_h($c['phone'] ?: '—'); ?></span> · الطلبات: <span class="ds-num"><?php echo (int)$c['orders_count']; ?></span></div>
        <div class="actions">
            <a class="ds-btn ds-btn-ghost" href="clients.php?<?php echo $tq; ?>&amp;edit=<?php echo (int)$c['id']; ?>">تعديل</a>
            <button class="ds-btn <?php echo (int)$c['is_active'] === 1 ? 'ds-btn-danger' : 'ds-btn-ghost'; ?>" type="button"
                    data-ds-toggle-client data-client-id="<?php echo (int)$c['id']; ?>" data-active="<?php echo (int)$c['is_active']; ?>">
                <?php echo (int)$c['is_active'] === 1 ? 'إيقاف' : 'تفعيل'; ?>
            </button>
        </div>
    </article>
<?php endforeach; ?>
</section>
<?php ds_page_end();
