<?php
/** Cash flow statement from posted journal lines (cash 1000 + banks 12xx). Read-only. */
session_start();
require_once __DIR__ . '/../../includes/report_access.php';
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/reporting_movements.php';
if (!hasPermission($_SESSION['user_id'], 'financial', 'view')) {
    http_response_code(403);
    exit('ليس لديك صلاحية لعرض التدفقات النقدية.');
}
$page_title = 'التدفقات النقدية';
$date_from = $_GET['date_from'] ?? $_GET['from_date'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? $_GET['to_date'] ?? date('Y-m-d');
foreach (['date_from', 'date_to'] as $k) {
    $d = DateTime::createFromFormat('!Y-m-d', $$k);
    if (!$d || $d->format('Y-m-d') !== $$k) $$k = $k === 'date_from' ? date('Y-m-01') : date('Y-m-d');
}
if ($date_from > $date_to) [$date_from, $date_to] = [$date_to, $date_from];
$flow = yaman_cash_flow($db, $date_from, $date_to);
$inLabels = ['customer_payments' => 'مدفوعات العملاء', 'deposits' => 'إيداعات',
             'transfers_in' => 'تحويلات واردة', 'other_in' => 'واردات أخرى'];
$outLabels = ['basket_purchases' => 'مشتريات السلال', 'card_purchases' => 'مشتريات بطاقات الشراء',
              'expenses' => 'مصروفات', 'transfers_out' => 'تحويلات صادرة',
              'payouts' => 'مدفوعات للعملاء (مستحقات/استرداد)', 'other_out' => 'مدفوعات أخرى'];
$fmt = static fn($v) => number_format((float)$v, 2, '.', ',');
include '../../includes/header.php';
?>
<div class="min-h-screen bg-gray-50 py-8" dir="rtl">
  <div class="max-w-4xl mx-auto px-4 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold text-gray-900"><i class="fas fa-exchange-alt ml-2 text-purple-600"></i>التدفقات النقدية</h1>
        <p class="mt-1 text-gray-600">من دفتر اليومية: الصندوق 1000 وحسابات البنوك 12xx. التحويلات الداخلية بين الصندوق والبنوك لا تُحتسب.</p>
      </div>
      <a href="../financial/reports.php" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-gray-700">العودة للتقارير</a>
    </div>
    <form method="GET" class="flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
      <div><label class="mb-1 block text-xs font-bold text-gray-600">من تاريخ</label><input type="date" name="date_from" value="<?= htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-gray-300 px-3 py-2"></div>
      <div><label class="mb-1 block text-xs font-bold text-gray-600">إلى تاريخ</label><input type="date" name="date_to" value="<?= htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-gray-300 px-3 py-2"></div>
      <button type="submit" class="rounded-lg bg-purple-600 px-4 py-2 font-bold text-white hover:bg-purple-700">تصفية</button>
    </form>
    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
      <table class="min-w-full divide-y divide-gray-100 text-sm">
        <tbody class="divide-y divide-gray-100">
          <tr class="bg-gray-50 font-bold"><td class="px-5 py-3">الرصيد الافتتاحي (مرحّل من قبل الفترة)</td>
            <td class="px-5 py-3 text-left" dir="ltr"><?= $fmt($flow['opening_balance']) ?> ر.ي</td></tr>
          <tr><td class="px-5 py-3 font-bold text-emerald-700" colspan="2">النقد الداخل</td></tr>
          <?php foreach ($inLabels as $key => $label): ?>
          <tr><td class="px-5 py-2 pr-10 text-gray-700"><?= $label ?></td>
            <td class="px-5 py-2 text-left text-emerald-700" dir="ltr"><?= $fmt($flow['in'][$key] ?? 0) ?> ر.ي</td></tr>
          <?php endforeach; ?>
          <tr class="font-bold"><td class="px-5 py-3">إجمالي الداخل</td>
            <td class="px-5 py-3 text-left text-emerald-800" dir="ltr"><?= $fmt($flow['total_in']) ?> ر.ي</td></tr>
          <tr><td class="px-5 py-3 font-bold text-rose-700" colspan="2">النقد الخارج</td></tr>
          <?php foreach ($outLabels as $key => $label): ?>
          <tr><td class="px-5 py-2 pr-10 text-gray-700"><?= $label ?></td>
            <td class="px-5 py-2 text-left text-rose-700" dir="ltr"><?= $fmt($flow['out'][$key] ?? 0) ?> ر.ي</td></tr>
          <?php endforeach; ?>
          <tr class="font-bold"><td class="px-5 py-3">إجمالي الخارج</td>
            <td class="px-5 py-3 text-left text-rose-800" dir="ltr"><?= $fmt($flow['total_out']) ?> ر.ي</td></tr>
          <tr class="font-bold bg-gray-50"><td class="px-5 py-3">صافي التدفق التشغيلي (الداخل − الخارج)</td>
            <td class="px-5 py-3 text-left" dir="ltr"><?= $fmt($flow['total_in'] - $flow['total_out']) ?> ر.ي</td></tr>
          <tr><td class="px-5 py-3 font-bold text-blue-700" colspan="2">التمويل (رأس المال والأرصدة الافتتاحية)</td></tr>
          <tr><td class="px-5 py-2 pr-10 text-gray-700">إيداعات رأس المال / رصيد افتتاحي داخل الفترة</td>
            <td class="px-5 py-2 text-left text-blue-700" dir="ltr"><?= $fmt($flow['financing']['capital_in'] ?? 0) ?> ر.ي</td></tr>
          <tr><td class="px-5 py-2 pr-10 text-gray-700">سحوبات رأس المال</td>
            <td class="px-5 py-2 text-left text-blue-700" dir="ltr"><?= $fmt($flow['financing']['capital_out'] ?? 0) ?> ر.ي</td></tr>
          <tr class="font-bold"><td class="px-5 py-3">صافي التمويل</td>
            <td class="px-5 py-3 text-left text-blue-800" dir="ltr"><?= $fmt($flow['total_financing'] ?? 0) ?> ر.ي</td></tr>
          <tr class="bg-purple-50 text-base font-bold"><td class="px-5 py-4">الرصيد الختامي (الصندوق + البنوك)</td>
            <td class="px-5 py-4 text-left text-purple-900" dir="ltr"><?= $fmt($flow['closing_balance']) ?> ر.ي</td></tr>
        </tbody>
      </table>
    </section>
    <p class="text-xs text-gray-500">الحسابات المشمولة:
      <?php foreach ($flow['accounts'] as $acc): ?>[<?= htmlspecialchars($acc['code'], ENT_QUOTES, 'UTF-8') ?>] <?= htmlspecialchars($acc['name'], ENT_QUOTES, 'UTF-8') ?> · <?php endforeach; ?>
    </p>
  </div>
</div>
<?php include '../../includes/footer.php'; ?>
