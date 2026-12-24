<?php
// Shared enhanced sorting report view. Expects $db, $delegate (bool), $page_title.
require_once __DIR__ . '/../../includes/sorting_report_lib.php';
$f = sr_filters($_GET, $delegate);
[$where, $params] = sr_where($f, $delegate);
$from = sr_from($delegate);
$se = sr_sorted_expr($delegate);
$q = function ($sql, $p = null) use ($db, $params) {
    $s = $db->prepare($sql); $s->execute($p ?? $params); return $s->fetchAll(PDO::FETCH_ASSOC);
};
$agg = "COUNT(*) total, COALESCE(SUM($se),0) sorted, COUNT(DISTINCT o.id) orders, COUNT(DISTINCT " . ($delegate ? 'o.delegate_client_id' : 'o.customer_id') . ") customers";
$tot = $q("SELECT $agg FROM $from WHERE $where")[0];
$tot['total'] = (int)$tot['total']; $tot['sorted'] = (int)$tot['sorted'];
$tot['unsorted'] = $tot['total'] - $tot['sorted'];
$pct = $tot['total'] ? round($tot['sorted'] * 100 / $tot['total'], 1) : 0;

$orderCols = $delegate
    ? "o.id, o.order_number, o.created_at, c.name customer_name, d.name delegate_name"
    : "o.id, o.order_number, o.created_at, o.status order_status, c.name customer_name, pg.group_name, b.basket_code";
$sortMap = ['date' => 'o.created_at', 'total' => 'total', 'sorted' => 'sorted',
            'pct' => 'CASE WHEN total=0 THEN 0 ELSE sorted/total END', 'order' => 'o.id'];
$orderSql = "SELECT $orderCols, COUNT(*) total, COALESCE(SUM($se),0) sorted
             FROM $from WHERE $where GROUP BY o.id ORDER BY {$sortMap[$f['sort']]} {$f['dir']}, o.id DESC";
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="sorting_report.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['الطلب','التاريخ','العميل','المندوب/الحالة','الكل','مفروز','غير مفروز','نسبة الفرز %']);
    foreach ($q($orderSql) as $r) fputcsv($out, [$r['order_number'], $r['created_at'], $r['customer_name'] ?? '',
        $delegate ? ($r['delegate_name'] ?? '') : ($r['order_status'] ?? ''), $r['total'], $r['sorted'],
        (int)$r['total'] - (int)$r['sorted'], $r['total'] ? round($r['sorted'] * 100 / $r['total'], 1) : 0]);
    fclose($out); exit();
}
$countOrders = (int)$q("SELECT COUNT(DISTINCT o.id) n FROM $from WHERE $where")[0]['n'];
$pages = max(1, (int)ceil($countOrders / $f['per_page']));
$f['page'] = min($f['page'], $pages);
$perOrder = $q($orderSql . ' LIMIT ' . $f['per_page'] . ' OFFSET ' . (($f['page'] - 1) * $f['per_page']));
$perCustomer = $q("SELECT c.name label, $agg FROM $from WHERE $where GROUP BY c.id ORDER BY total DESC LIMIT 50");
$perDelegate = $q("SELECT " . ($delegate ? 'd.name' : "COALESCE(d.full_name, d.username)") . " label, $agg FROM $from WHERE $where GROUP BY " . ($delegate ? 'o.delegate_customer_id, d.id' : 'oi.sorted_by, d.id') . " ORDER BY total DESC LIMIT 50");
$perDay = $q("SELECT DATE(o.created_at) label, $agg FROM $from WHERE $where GROUP BY DATE(o.created_at) ORDER BY label DESC LIMIT 31");

// Filter option lists
$opt = fn($sql) => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$delegates = $delegate
    ? $opt("SELECT DISTINCT cu.id, cu.name FROM delegate_orders o JOIN customers cu ON cu.id=o.delegate_customer_id ORDER BY cu.name")
    : $opt("SELECT DISTINCT u.id, COALESCE(u.full_name, u.username) name FROM order_items oi JOIN users u ON u.id=oi.sorted_by ORDER BY name");
$customers = $delegate
    ? $opt("SELECT id, name FROM delegate_clients ORDER BY name LIMIT 500")
    : $opt("SELECT id, name FROM customers ORDER BY name LIMIT 500");
$statuses = $delegate ? [] : $opt("SELECT DISTINCT status v FROM customer_orders WHERE status IS NOT NULL AND status<>'' ORDER BY status");
$groups = $delegate ? [] : $opt("SELECT id, group_name name FROM purchase_groups ORDER BY id DESC LIMIT 200");
$baskets = $delegate ? [] : $opt("SELECT id, basket_code name FROM purchase_baskets ORDER BY id DESC LIMIT 200");

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$qs = function (array $over) use ($f) {
    $base = array_filter($f, fn($v) => $v !== '' && $v !== 0);
    return '?' . http_build_query(array_merge($base, $over));
};
include '../../includes/header.php';
?>
<style>
.sr-wrap{max-width:1200px;margin:auto;padding:16px} .sr-card{background:#fff;border-radius:14px;box-shadow:0 1px 4px #0001;padding:16px;margin-bottom:16px}
.sr-filters{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px} .sr-filters label{font-size:13px;font-weight:600;color:#374151}
.sr-filters input,.sr-filters select{width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;margin-top:4px;min-height:40px}
.sr-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}
.sr-kpi{background:#fff;border-radius:14px;box-shadow:0 1px 4px #0001;padding:16px} .sr-kpi b{font-size:26px;display:block}
.sr-bar{height:14px;background:#e5e7eb;border-radius:99px;overflow:hidden} .sr-bar i{display:block;height:100%;background:#059669}
.sr-tablewrap{overflow-x:auto;-webkit-overflow-scrolling:touch} .sr-tablewrap table{width:100%;min-width:640px;border-collapse:collapse;font-size:14px}
.sr-tablewrap th,.sr-tablewrap td{padding:8px;text-align:right;border-top:1px solid #f3f4f6;white-space:nowrap}
.sr-btn{background:#4f46e5;color:#fff;border-radius:8px;padding:9px 18px;font-weight:700} .sr-btn2{background:#e5e7eb;color:#111;border-radius:8px;padding:9px 14px;font-weight:600}
.sr-daybar{display:flex;align-items:center;gap:8px;font-size:12px;margin:3px 0} .sr-daybar .sr-bar{flex:1;height:10px}
@media(max-width:640px){.sr-filters{grid-template-columns:1fr 1fr}.sr-wrap{padding:8px}}
@media print{.sr-noprint{display:none!important}}
</style>
<main class="sr-wrap" dir="rtl">
<h1 style="font-size:24px;font-weight:800;margin-bottom:14px"><?= $h($page_title) ?></h1>

<form method="GET" class="sr-card sr-noprint">
<div class="sr-filters">
<label>الفترة<select name="preset" onchange="this.form.submit()">
<?php foreach (['today'=>'اليوم','week'=>'آخر ٧ أيام','month'=>'هذا الشهر','last_month'=>'الشهر الماضي','year'=>'هذا العام','all'=>'الكل','custom'=>'مخصص'] as $v=>$l): ?>
<option value="<?= $v ?>" <?= $f['preset']===$v?'selected':'' ?>><?= $l ?></option><?php endforeach; ?></select></label>
<label>من تاريخ<input type="date" name="date_from" onchange="this.form.preset.value='custom'" value="<?= $h($f['date_from']) ?>"></label>
<label>إلى تاريخ<input type="date" name="date_to" onchange="this.form.preset.value='custom'" value="<?= $h($f['date_to']) ?>"></label>
<label>التاريخ حسب<select name="date_type">
<option value="order" <?= $f['date_type']==='order'?'selected':'' ?>>تاريخ الطلب</option>
<option value="sorted" <?= $f['date_type']==='sorted'?'selected':'' ?>>تاريخ الفرز</option></select></label>
<label><?= $delegate ? 'المندوب' : 'فرز بواسطة' ?><select name="delegate_id"><option value="0">الكل</option>
<?php foreach ($delegates as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $f['delegate_id']==(int)$d['id']?'selected':'' ?>><?= $h($d['name']) ?></option><?php endforeach; ?></select></label>
<label>العميل<select name="customer_id"><option value="0">الكل</option>
<?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $f['customer_id']==(int)$c['id']?'selected':'' ?>><?= $h($c['name']) ?></option><?php endforeach; ?></select></label>
<?php if (!$delegate): ?>
<label>حالة الطلب<select name="order_status"><option value="">الكل</option>
<?php foreach ($statuses as $s): ?><option value="<?= $h($s['v']) ?>" <?= $f['order_status']===$s['v']?'selected':'' ?>><?= $h($s['v']) ?></option><?php endforeach; ?></select></label>
<label>مجموعة الشراء<select name="purchase_group_id"><option value="0">الكل</option>
<?php foreach ($groups as $g): ?><option value="<?= (int)$g['id'] ?>" <?= $f['purchase_group_id']==(int)$g['id']?'selected':'' ?>><?= $h($g['name']) ?></option><?php endforeach; ?></select></label>
<label>السلة<select name="basket_id"><option value="0">الكل</option>
<?php foreach ($baskets as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $f['basket_id']==(int)$b['id']?'selected':'' ?>><?= $h($b['name']) ?></option><?php endforeach; ?></select></label>
<?php endif; ?>
<label>حالة الفرز<select name="sort_state">
<option value="">الكل</option>
<option value="sorted" <?= $f['sort_state']==='sorted'?'selected':'' ?>>مفروز بالكامل</option>
<option value="partial" <?= $f['sort_state']==='partial'?'selected':'' ?>>مفروز جزئياً</option>
<option value="unsorted" <?= $f['sort_state']==='unsorted'?'selected':'' ?>>غير مفروز</option></select></label>
<label>SKU يبدأ بـ<input name="sku" value="<?= $h($f['sku']) ?>" dir="ltr"></label>
<label>اسم المنتج<input name="product" value="<?= $h($f['product']) ?>"></label>
<label>رقم الطلب<input name="order_number" value="<?= $h($f['order_number']) ?>" dir="ltr"></label>
<label>رقم الهاتف<input name="phone" value="<?= $h($f['phone']) ?>" dir="ltr"></label>
<label>أقل قطع بالطلب<input type="number" min="0" name="min_pieces" value="<?= $f['min_pieces'] ?: '' ?>"></label>
<label>أكثر قطع بالطلب<input type="number" min="0" name="max_pieces" value="<?= $f['max_pieces'] ?: '' ?>"></label>
<?php if (!$delegate): ?><label>فيه تالف<select name="has_damaged">
<option value="0">الكل</option><option value="1" <?= $f['has_damaged']?'selected':'' ?>>نعم فقط</option></select></label><?php endif; ?>
<label>عدد الصفوف<select name="per_page"><?php foreach ([25,50,100] as $n): ?>
<option value="<?= $n ?>" <?= $f['per_page']===$n?'selected':'' ?>><?= $n ?></option><?php endforeach; ?></select></label>
</div>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
<button class="sr-btn">عرض</button>
<a class="sr-btn2" href="?">إعادة تعيين</a>
<a class="sr-btn2" href="<?= $h($qs(['export'=>'csv'])) ?>">تصدير CSV</a>
<button type="button" class="sr-btn2" onclick="window.print()">طباعة</button>
</div>
</form>

<div class="sr-kpis" style="margin-bottom:16px">
<?php foreach ([['إجمالي السطور',$tot['total']],['مفروز',$tot['sorted']],['غير مفروز',$tot['unsorted']],
                ['نسبة الفرز',$pct.'%'],['عدد الطلبات',(int)$tot['orders']],['عدد العملاء',(int)$tot['customers']]] as [$l,$v]): ?>
<div class="sr-kpi"><span style="color:#6b7280;font-size:13px"><?= $l ?></span><b><?= is_numeric($v) ? number_format($v) : $h($v) ?></b></div>
<?php endforeach; ?>
</div>
<div class="sr-card"><div class="sr-bar"><i style="width:<?= $pct ?>%"></i></div>
<div style="font-size:13px;color:#6b7280;margin-top:6px">تقدم الفرز: <?= $pct ?>% (<?= number_format($tot['sorted']) ?> من <?= number_format($tot['total']) ?>)</div></div>

<section class="sr-card"><h2 style="font-weight:800;margin-bottom:10px">حسب الطلب (<?= number_format($countOrders) ?>)</h2>
<div class="sr-tablewrap"><table><thead><tr>
<?php foreach ([['order','الطلب'],['date','التاريخ']] as [$col,$l]): ?>
<th><a href="<?= $h($qs(['sort'=>$col,'dir'=>($f['sort']===$col && $f['dir']==='DESC')?'asc':'desc','page'=>1])) ?>"><?= $l ?> ↕</a></th><?php endforeach; ?>
<th>العميل</th><th><?= $delegate ? 'المندوب' : 'الحالة / المجموعة / السلة' ?></th>
<?php foreach ([['total','الكل'],['sorted','مفروز'],['pct','النسبة']] as [$col,$l]): ?>
<th><a href="<?= $h($qs(['sort'=>$col,'dir'=>($f['sort']===$col && $f['dir']==='DESC')?'asc':'desc','page'=>1])) ?>"><?= $l ?> ↕</a></th><?php endforeach; ?>
<th>غير مفروز</th></tr></thead><tbody>
<?php foreach ($perOrder as $r): $rp = $r['total'] ? round($r['sorted']*100/$r['total'],1) : 0; ?>
<tr><td dir="ltr"><?= $h($r['order_number']) ?></td><td><?= $h(substr($r['created_at'],0,10)) ?></td>
<td><?= $h($r['customer_name'] ?? '—') ?></td>
<td><?= $delegate ? $h($r['delegate_name'] ?? '—') : $h(trim(($r['order_status']??'').' '.($r['group_name']??'').' '.($r['basket_code']??'')) ?: '—') ?></td>
<td><?= (int)$r['total'] ?></td><td><?= (int)$r['sorted'] ?></td><td><?= $rp ?>%</td><td><?= (int)$r['total']-(int)$r['sorted'] ?></td></tr>
<?php endforeach; if (!$perOrder): ?><tr><td colspan="8" style="text-align:center;color:#6b7280">لا توجد نتائج مطابقة</td></tr><?php endif; ?>
</tbody></table></div>
<div class="sr-noprint" style="display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap">
<?php if ($f['page'] > 1): ?><a class="sr-btn2" href="<?= $h($qs(['page'=>$f['page']-1])) ?>">السابق</a><?php endif; ?>
<span>صفحة <?= $f['page'] ?> من <?= $pages ?></span>
<?php if ($f['page'] < $pages): ?><a class="sr-btn2" href="<?= $h($qs(['page'=>$f['page']+1])) ?>">التالي</a><?php endif; ?>
</div></section>

<?php foreach ([['حسب العميل',$perCustomer],['حسب المندوب',$perDelegate]] as [$title,$rows]): ?>
<section class="sr-card"><h2 style="font-weight:800;margin-bottom:10px"><?= $title ?></h2>
<div class="sr-tablewrap"><table><thead><tr><th><?= $title ?></th><th>الكل</th><th>مفروز</th><th>غير مفروز</th><th>النسبة</th><th>طلبات</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><?= $h($r['label'] ?? '—') ?></td><td><?= (int)$r['total'] ?></td><td><?= (int)$r['sorted'] ?></td>
<td><?= (int)$r['total']-(int)$r['sorted'] ?></td><td><?= $r['total'] ? round($r['sorted']*100/$r['total'],1) : 0 ?>%</td><td><?= (int)$r['orders'] ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="6" style="text-align:center;color:#6b7280">لا توجد نتائج</td></tr><?php endif; ?>
</tbody></table></div></section>
<?php endforeach; ?>

<section class="sr-card"><h2 style="font-weight:800;margin-bottom:10px">حسب اليوم</h2>
<?php foreach ($perDay as $r): $rp = $r['total'] ? round($r['sorted']*100/$r['total'],1) : 0; ?>
<div class="sr-daybar"><span dir="ltr" style="min-width:82px"><?= $h($r['label']) ?></span>
<div class="sr-bar"><i style="width:<?= $rp ?>%"></i></div>
<span><?= (int)$r['sorted'] ?>/<?= (int)$r['total'] ?> (<?= $rp ?>%)</span></div>
<?php endforeach; if (!$perDay): ?><p style="color:#6b7280">لا توجد نتائج</p><?php endif; ?>
</section>
</main>
<?php include '../../includes/footer.php'; ?>
