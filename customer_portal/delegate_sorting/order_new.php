<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/delegate_sorting.php';
require_once __DIR__ . '/_layout.php';
try {
    $token = (string)($_GET['token'] ?? '');
    $delegate = ds_auth_delegate($db, $token);
    if ($delegate === null) { ds_forbidden_and_exit(); }
    $ownerId = (int)$delegate['id'];
    $tq = 'token=' . rawurlencode($token);
    $clients = ds_list_clients($db, $ownerId, '');
    $activeClients = array_values(array_filter($clients, static fn($c) => (int)$c['is_active'] === 1));
    $preselect = (int)($_GET['client_id'] ?? 0);
    if (!$activeClients) {
        ds_page_start('طلب جديد', 'index.php?' . $tq, '', 'orders', $token);
        echo '<section class="ds-card ds-empty"><p style="margin:0 0 12px">أضف عميلًا نشطًا أولًا لإنشاء طلب.</p><a class="ds-btn ds-btn-primary" href="clients.php?' . $tq . '&amp;new=1">إضافة عميل</a></section>';
        ds_page_end();
        exit;
    }
    ds_page_start('طلب جديد', 'index.php?' . $tq, '', 'orders', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<form id="dsOrderForm" class="ds-card" novalidate>
    <input type="hidden" id="dsImportToken" name="import_token" value="">
    <div class="ds-field">
        <label for="dsClient">العميل <span aria-hidden="true">*</span></label>
        <select class="ds-input" id="dsClient" name="client_id" required>
            <option value="">-- اختر العميل --</option>
            <?php foreach ($activeClients as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>" <?php echo $preselect === (int)$c['id'] ? 'selected' : ''; ?>><?php echo ds_h($c['name']); ?><?php echo $c['phone'] ? ' (' . ds_h($c['phone']) . ')' : ''; ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="ds-field">
        <label for="dsSheinLink">رابط سلة SHEIN <span aria-hidden="true">*</span></label>
        <input class="ds-input" id="dsSheinLink" name="shein_link" type="url" inputmode="url" dir="ltr" placeholder="https://…" autocomplete="off">
    </div>
    <div class="ds-field">
        <label for="dsExtraLink">رابط إضافي <span class="sub">(اختياري)</span></label>
        <input class="ds-input" id="dsExtraLink" name="extra_link" type="url" inputmode="url" dir="ltr" placeholder="https://…" autocomplete="off">
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <button class="ds-btn ds-btn-ghost" id="dsFetchBtn" type="button" data-token="<?php echo ds_h($token); ?>">
            <i class="fas fa-cloud-download-alt" aria-hidden="true"></i> جلب السلة
        </button>
        <span id="dsFetchStatus" class="sub" role="status" aria-live="polite"></span>
    </div>
    <div id="dsReview" hidden style="margin-top:14px"></div>

    <div class="ds-sticky-bar">
        <a class="ds-btn ds-btn-ghost" href="index.php?<?php echo $tq; ?>">إلغاء</a>
        <button class="ds-btn ds-btn-primary" id="dsSaveBtn" type="submit" disabled>حفظ الطلب</button>
    </div>
</form>
<?php ds_page_end();