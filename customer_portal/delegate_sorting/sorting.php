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
    $tq = 'token=' . rawurlencode($token);
    ds_page_start('فرز الأوردات', 'index.php?' . $tq, '', 'sorting', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<div id="sortApp">
  <div class="sort-layout" style="padding:0 0 22px;">
    <div style="display:flex;flex-direction:column;gap:16px;">
      <div class="s-card">
        <div class="s-card-head">
          <h3>إدخال SKU</h3>
          <span id="inputStatus" class="s-badge other" style="font-size:.7rem">جاهز</span>
        </div>
        <div class="s-card-body" style="display:flex;flex-direction:column;gap:12px;">
          <div class="scan-input-wrap">
            <input id="scanInput" type="text" class="scan-input" placeholder="أدخل SKU أو رقم الطلب..." autocomplete="off" autocorrect="off" spellcheck="false">
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px;">
            <label>من تاريخ<input id="sortDateFrom" type="date" class="scan-input" style="direction:ltr;padding:10px;"></label>
            <label>إلى تاريخ<input id="sortDateTo" type="date" class="scan-input" style="direction:ltr;padding:10px;"></label>
            <label>حالة الطلب<select id="sortOrderStatus" class="scan-input" style="direction:rtl;padding:10px;">
              <option value="">كل الحالات</option>
              <option value="none">لم يبدأ</option>
              <option value="partial">جزئي</option>
              <option value="complete">مكتمل</option>
            </select></label>
          </div>
          <div id="sortMsg" style="display:none"></div>
          <div style="display:flex;gap:8px;">
            <button id="btnScan" type="button" class="s-btn s-btn-primary" style="flex:1;">بحث</button>
            <button id="btnClear" type="button" class="s-btn s-btn-muted s-btn-sm">مسح</button>
          </div>
        </div>
      </div>

      <div class="s-card">
        <div class="s-card-head">
          <h3>الماسح بالكاميرا</h3>
          <span id="camStatus" class="s-badge other" style="font-size:.7rem">متوقف</span>
        </div>
        <div class="s-card-body" style="display:flex;flex-direction:column;gap:10px;">
          <video id="scannerVideo" playsinline muted></video>
          <div class="cam-btns">
            <button id="btnCamStart" type="button" class="s-btn s-btn-green" style="flex:1;font-size:.82rem;">تشغيل الكاميرا</button>
            <button id="btnCamStop" type="button" class="s-btn s-btn-muted" style="flex:1;font-size:.82rem;">إيقاف</button>
          </div>
          <p style="font-size:.72rem;color:var(--sort-muted);text-align:center;margin:0;">وجّه الكاميرا على ملصق SKU وسيظهر في خانة البحث</p>
        </div>
      </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:16px;">
      <div class="s-card">
        <div class="s-card-head" style="flex-wrap:wrap;">
          <h3>جميع المنتجات</h3>
          <div class="sort-filter-tabs" id="productsFilterTabs">
            <button type="button" class="sort-filter-tab active" data-filter="all">الكل <span class="cnt" id="cntAll">0</span></button>
            <button type="button" class="sort-filter-tab" data-filter="sorted">منتجات مفروزه <span class="cnt" id="cntSorted">0</span></button>
            <button type="button" class="sort-filter-tab" data-filter="unsorted">غير مفروزه <span class="cnt" id="cntUnsorted">0</span></button>
          </div>
        </div>
        <div class="s-card-body">
          <div class="sort-table-toolbar">
            <input id="tableSearchInput" type="text" class="sort-table-search" placeholder="ابحث باسم المنتج، SKU، رقم الطلب، أو العميل...">
            <button type="button" id="btnRefreshTable" class="s-btn s-btn-muted s-btn-sm">تحديث</button>
          </div>
          <div class="sort-table-wrap">
            <table class="sort-table">
              <thead>
                <tr>
                  <th>المنتج</th><th>SKU</th><th>رقم الطلب</th><th>العميل</th>
                  <th>الكمية</th><th>الحالة</th><th>تاريخ الإنشاء / الفرز</th><th>إجراء</th>
                </tr>
              </thead>
              <tbody id="productsTableBody">
                <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--sort-muted);">جاري تحميل المنتجات...</td></tr>
              </tbody>
            </table>
          </div>
          <div class="sort-pagination">
            <span id="tablePageInfo">—</span>
            <div style="display:flex;gap:8px;">
              <button type="button" id="tablePrevBtn" class="s-btn s-btn-muted s-btn-sm" disabled>السابق</button>
              <button type="button" id="tableNextBtn" class="s-btn s-btn-muted s-btn-sm" disabled>التالي</button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var DS = window.DelegateSorting;
  var state = { filter: 'all', page: 1, perPage: 20, items: [], knownSkus: [] };
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]; }); }
  function showMsg(text, type) {
    var el = $('sortMsg');
    el.className = 'sort-msg ' + (type || 'success');
    el.textContent = text;
    el.style.display = 'flex';
  }
  function fmtDate(d) { return d ? String(d).slice(0, 10) : '—'; }

  function loadTable() {
    return DS.postJson('ajax/list_items.php', {
      q: $('tableSearchInput').value.trim() || $('scanInput').value.trim(),
      state: 'all',
      from: $('sortDateFrom').value,
      to: $('sortDateTo').value,
      order_state: $('sortOrderStatus').value
    }).then(function (res) {
      if (!res.success) { showMsg(res.message || 'تعذر تحميل المنتجات', 'error'); return; }
      state.items = res.items || [];
      state.page = 1;
      renderTable();
    });
  }

  function filtered() {
    if (state.filter === 'sorted') return state.items.filter(function (i) { return Number(i.is_sorted) === 1; });
    if (state.filter === 'unsorted') return state.items.filter(function (i) { return Number(i.is_sorted) === 0; });
    return state.items;
  }

  function renderTable() {
    var sorted = state.items.filter(function (i) { return Number(i.is_sorted) === 1; }).length;
    $('cntAll').textContent = state.items.length;
    $('cntSorted').textContent = sorted;
    $('cntUnsorted').textContent = state.items.length - sorted;
    var rows = filtered();
    var pages = Math.max(1, Math.ceil(rows.length / state.perPage));
    if (state.page > pages) state.page = pages;
    var pageRows = rows.slice((state.page - 1) * state.perPage, state.page * state.perPage);
    $('productsTableBody').innerHTML = pageRows.length ? pageRows.map(function (i) {
      var isSorted = Number(i.is_sorted) === 1;
      var img = i.image_url ? '<img class="sort-prod-thumb" src="' + esc(i.image_url) + '" alt="" loading="lazy">' : '';
      return '<tr><td><div class="sort-prod-cell">' + img + '<span>' + esc(i.product_name) + '</span></div></td>'
        + '<td dir="ltr">' + esc(i.sku || '—') + '</td>'
        + '<td dir="ltr">' + esc(i.order_number) + '</td>'
        + '<td>' + esc(i.client_name) + '</td>'
        + '<td>' + Number(i.qty) + '</td>'
        + '<td><span class="sort-badge ' + (isSorted ? 'sorted' : 'unsorted') + '">' + (isSorted ? 'مفروز' : 'غير مفروز') + '</span></td>'
        + '<td>' + fmtDate(i.order_created_at) + (isSorted ? ' / ' + fmtDate(i.sorted_at) : '') + '</td>'
        + '<td><button type="button" class="s-btn ' + (isSorted ? 's-btn-muted' : 's-btn-green') + ' s-btn-sm" data-sort-line="' + Number(i.id) + '" data-sorted="' + (isSorted ? '0' : '1') + '">' + (isSorted ? 'إلغاء الفرز' : 'فرز') + '</button></td></tr>';
    }).join('') : '<tr><td colspan="8" style="text-align:center;padding:24px;color:var(--sort-muted);">لا توجد منتجات مطابقة.</td></tr>';
    $('tablePageInfo').textContent = 'صفحة ' + state.page + ' من ' + pages + ' (' + rows.length + ' منتج)';
    $('tablePrevBtn').disabled = state.page <= 1;
    $('tableNextBtn').disabled = state.page >= pages;
  }

  $('productsTableBody').addEventListener('click', function (event) {
    var btn = event.target.closest('[data-sort-line]');
    if (!btn) return;
    var sorted = btn.dataset.sorted === '1';
    if (!sorted && !window.confirm('إلغاء فرز هذا المنتج؟')) return;
    btn.disabled = true;
    DS.postJson('ajax/item_sort.php', { ids: [Number(btn.dataset.sortLine)], sorted: sorted }).then(function (res) {
      if (res.success) { showMsg(res.message || 'تم', 'success'); loadTable(); }
      else { btn.disabled = false; showMsg(res.message || 'تعذر الحفظ', 'error'); }
    });
  });
  $('productsFilterTabs').addEventListener('click', function (event) {
    var tab = event.target.closest('[data-filter]');
    if (!tab) return;
    state.filter = tab.dataset.filter;
    state.page = 1;
    Array.prototype.forEach.call(document.querySelectorAll('.sort-filter-tab'), function (t) { t.classList.toggle('active', t === tab); });
    renderTable();
  });
  $('tablePrevBtn').addEventListener('click', function () { if (state.page > 1) { state.page--; renderTable(); } });
  $('tableNextBtn').addEventListener('click', function () { state.page++; renderTable(); });
  $('btnRefreshTable').addEventListener('click', loadTable);
  $('btnScan').addEventListener('click', loadTable);
  $('btnClear').addEventListener('click', function () {
    $('scanInput').value = ''; $('tableSearchInput').value = '';
    $('sortDateFrom').value = ''; $('sortDateTo').value = ''; $('sortOrderStatus').value = '';
    loadTable();
  });
  $('scanInput').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); loadTable(); } });
  var searchTimer = null;
  $('tableSearchInput').addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(loadTable, 350); });
  ['sortDateFrom', 'sortDateTo', 'sortOrderStatus'].forEach(function (id) { $(id).addEventListener('change', loadTable); });

  // Camera: detection only fills the search box and searches. No flash, no
  // zoom controls, no auto-sort.
  var scanner = null;
  DS.postJson('ajax/list_skus.php', {}).then(function (res) {
    if (res && res.success && Array.isArray(res.skus)) state.knownSkus = res.skus;
  }).catch(function () {});
  $('btnCamStart').addEventListener('click', function () {
    if (!window.YamanSkuScanner) { showMsg('الماسح غير متاح', 'error'); return; }
    if (!scanner) {
      scanner = window.YamanSkuScanner.createScanner({
        video: $('scannerVideo'),
        vendorBase: '../../assets/vendor/scanner',
        getKnownSkus: function () { return state.knownSkus; },
        onState: function (st, msg) {
          $('camStatus').textContent = st === 'scanning' ? 'يعمل' : 'متوقف';
          if (msg && st !== 'scanning' && st !== 'idle') showMsg(msg, 'warning');
        },
        onDetected: function (sku) {
          $('scanInput').value = sku;
          loadTable();
        }
      });
    }
    scanner.start().catch(function () {});
  });
  $('btnCamStop').addEventListener('click', function () { if (scanner) scanner.stop(); });

  loadTable();
})();
</script>
<?php ds_page_end();
