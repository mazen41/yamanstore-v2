<?php
/**
 * Panel for delegate order lines on the admin sorting scanner.
 * Included by modules/sorting/index.php after its main script block.
 * Every scan also searches delegate lines by SKU (ajax_delegate.php).
 */
require_once __DIR__ . '/../../includes/csrf.php';
$dsCsrf = yaman_csrf_token();
?>
<style>
  .ds-admin-panel { margin: 16px auto; max-width: 980px; padding: 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; font-family: 'Tajawal', system-ui, sans-serif; }
  .ds-admin-panel h2 { margin: 0 0 8px; font-size: 1.1rem; }
  .ds-admin-muted { color: #6b7280; font-size: .9rem; }
  .ds-admin-row { display: grid; grid-template-columns: 28px 56px 1fr auto; gap: 10px; align-items: center; padding: 10px; border: 1px solid #e5e7eb; border-radius: 12px; margin-top: 8px; }
  .ds-admin-row.is-sorted { border-color: #86efac; background: #f0fdf4; }
  .ds-admin-row img { width: 56px; height: 56px; object-fit: cover; border-radius: 10px; background: #f3f4f6; }
  .ds-admin-source { display: inline-block; font-size: .75rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; background: #ede9fe; color: #5b21b6; }
  .ds-admin-badge { font-size: .8rem; font-weight: 700; padding: 3px 9px; border-radius: 999px; }
  .ds-admin-badge.ok { background: #dcfce7; color: #166534; }
  .ds-admin-badge.pending { background: #e5e7eb; color: #374151; }
  .ds-admin-btn { min-height: 40px; padding: 8px 14px; border-radius: 10px; border: 0; font-weight: 700; cursor: pointer; }
  .ds-admin-btn.primary { background: #8f6b35; color: #fff; }
  .ds-admin-btn.ghost { background: #f3f4f6; color: #111827; }
  .ds-admin-btn[disabled] { opacity: .5; cursor: not-allowed; }
  .ds-admin-bar { position: sticky; bottom: 0; background: #fff; border-top: 1px solid #e5e7eb; margin: 12px -14px -14px; padding: 10px 14px; display: flex; gap: 10px; justify-content: space-between; align-items: center; flex-wrap: wrap; }
  @media (max-width: 560px) { .ds-admin-row { grid-template-columns: 24px 48px 1fr; } .ds-admin-row .ds-admin-action { grid-column: 2 / -1; } }
</style>
<section id="dsAdminPanel" class="ds-admin-panel" hidden aria-live="polite">
  <h2>طلبات المندوبين <span class="ds-admin-muted" id="dsAdminSku"></span></h2>
  <div class="ds-admin-muted" id="dsAdminSummary"></div>
  <div id="dsAdminList"></div>
  <div class="ds-admin-bar" id="dsAdminBar" hidden>
    <label><input type="checkbox" id="dsAdminSelectAll"> تحديد الكل</label>
    <button type="button" class="ds-admin-btn primary" id="dsAdminSortSelected" disabled>فرز المحدد</button>
  </div>
</section>
<script>
(function () {
  var CSRF = <?php echo json_encode($dsCsrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  var panel = document.getElementById('dsAdminPanel');
  var list = document.getElementById('dsAdminList');
  var summary = document.getElementById('dsAdminSummary');
  var skuLabel = document.getElementById('dsAdminSku');
  var bar = document.getElementById('dsAdminBar');
  var selectAll = document.getElementById('dsAdminSelectAll');
  var sortSelected = document.getElementById('dsAdminSortSelected');
  var currentSku = '';
  var busy = false;

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  function notify(text, type) {
    if (typeof showMsg === 'function') { showMsg(text, type); } else { alert(text); }
  }

  function post(action, payload) {
    return fetch('ajax_delegate.php?action=' + encodeURIComponent(action), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify({ ids: (payload && payload.ids) || [] })
    }).then(function (r) { return r.json().catch(function () { return { success: false, message: 'تعذر قراءة رد الخادم' }; }); });
  }

  function render(lines) {
    if (!lines.length) {
      list.innerHTML = '';
      summary.textContent = 'لا توجد طلبات مندوبين بهذا SKU';
      bar.hidden = true;
      return;
    }
    var sorted = lines.filter(function (l) { return l.is_sorted; }).length;
    summary.textContent = 'مفروز ' + sorted + ' من ' + lines.length + ' سطر';
    list.innerHTML = lines.map(function (l) {
      var badge = l.is_sorted
        ? '<span class="ds-admin-badge ok">مفروز</span>'
        : '<span class="ds-admin-badge pending">غير مفروز</span>';
      var action = l.is_sorted
        ? '<button type="button" class="ds-admin-btn ghost" data-ds-unsort="' + l.id + '">إلغاء الفرز</button>'
        : '<button type="button" class="ds-admin-btn primary" data-ds-sort="' + l.id + '">فرز</button>';
      var img = l.image_url ? '<img src="' + esc(l.image_url) + '" alt="" loading="lazy">' : '<div></div>';
      var check = l.is_sorted ? '<span></span>' : '<input type="checkbox" class="ds-admin-check" value="' + l.id + '" aria-label="تحديد">';
      return '<div class="ds-admin-row' + (l.is_sorted ? ' is-sorted' : '') + '">' + check + img +
        '<div><span class="ds-admin-source">طلب مندوب</span> <strong>' + esc(l.product_name) + '</strong>' +
        '<div class="ds-admin-muted">SKU: ' + esc(l.sku) + (l.variant ? ' · ' + esc(l.variant) : '') + ' · الكمية: ' + l.qty + '</div>' +
        '<div class="ds-admin-muted">' + esc(l.order_number) + ' · المندوب: ' + esc(l.delegate_name) + ' · العميل: ' + esc(l.client_name) + '</div>' +
        badge + '</div><div class="ds-admin-action">' + action + '</div></div>';
    }).join('');
    bar.hidden = false;
    selectAll.checked = false;
    refreshSortButton();
  }

  function selectedIds() {
    return Array.prototype.slice.call(list.querySelectorAll('.ds-admin-check:checked')).map(function (c) { return parseInt(c.value, 10); });
  }

  function refreshSortButton() {
    sortSelected.disabled = busy || selectedIds().length === 0;
  }

  function search(sku) {
    currentSku = sku;
    panel.hidden = false;
    skuLabel.textContent = '· SKU ' + sku;
    summary.textContent = 'جارٍ البحث…';
    list.innerHTML = '';
    return fetch('ajax_delegate.php?action=search&sku=' + encodeURIComponent(sku), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.success) { summary.textContent = data.message || 'تعذر البحث'; return; }
        render(data.lines || []);
      })
      .catch(function () { summary.textContent = 'تعذر الاتصال بالخادم'; });
  }

  function act(ids, action) {
    if (busy || !ids.length) return;
    if (action === 'unsort' && !confirm('إلغاء فرز ' + ids.length + ' منتج؟')) return;
    busy = true; refreshSortButton();
    post(action, { ids: ids }).then(function (res) {
      notify(res.message || (res.success ? 'تم' : 'فشل التنفيذ'), res.success ? 'success' : 'error');
      busy = false;
      if (res.success && currentSku) { search(currentSku); }
      refreshSortButton();
    });
  }

  list.addEventListener('click', function (event) {
    var sortBtn = event.target.closest('[data-ds-sort]');
    var unsortBtn = event.target.closest('[data-ds-unsort]');
    if (sortBtn) { act([parseInt(sortBtn.dataset.dsSort, 10)], 'sort'); }
    if (unsortBtn) { act([parseInt(unsortBtn.dataset.dsUnsort, 10)], 'unsort'); }
  });
  list.addEventListener('change', function (event) {
    if (event.target.classList.contains('ds-admin-check')) refreshSortButton();
  });
  selectAll.addEventListener('change', function () {
    list.querySelectorAll('.ds-admin-check').forEach(function (c) { c.checked = selectAll.checked; });
    refreshSortButton();
  });
  sortSelected.addEventListener('click', function () { act(selectedIds(), 'sort'); });

  // Every scan also searches delegate lines. The original scan keeps running.
  document.addEventListener('DOMContentLoaded', function () {
    if (typeof window.doScan !== 'function') return;
    var original = window.doScan;
    window.doScan = function (rawValue) {
      var sku = (typeof normalizeSku === 'function') ? normalizeSku(rawValue) : String(rawValue || '').trim();
      if (sku) { search(sku); }
      return original.apply(this, arguments);
    };
  });
})();
</script>
