<?php
session_start();
require_once __DIR__ . '/../../includes/report_access.php';
if (empty($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/ledger_reports.php';

$page_title='الميزانية العمومية';
$as_of=$_GET['date_to'] ?? $_GET['as_of'] ?? date('Y-m-d');
$parsed=DateTime::createFromFormat('!Y-m-d',$as_of);
if (!$parsed || $parsed->format('Y-m-d')!==$as_of) $as_of=date('Y-m-d');
$error='';
try { $statement=yaman_ledger_balance_sheet($db,$as_of); }
catch(Throwable $e) { error_log('Ledger balance sheet failed: '.$e->getMessage()); $error='تعذر إنشاء التقرير من دفتر اليومية.'; $statement=['assets'=>[],'liabilities'=>[],'equity'=>[],'assets_total'=>0,'liabilities_total'=>0,'equity_total'=>0,'difference'=>0,'unbalanced_entries'=>[]]; }
function ledgerSection(string $title,array $rows): void {
    echo '<section class="rounded-xl bg-white p-5 shadow"><h2 class="mb-3 text-xl font-bold">'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</h2><table class="w-full"><thead><tr><th class="py-2 text-right">الحساب</th><th class="py-2 text-right">الرصيد (ر.ي)</th></tr></thead><tbody>';
    foreach($rows as $row) { $label = trim(($row['code']??'').' '.(($row['code']??'')==='1300' ? 'مشتريات (سلال الشراء)' : $row['name'])); echo '<tr class="border-t"><td class="py-2">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</td><td class="py-2 text-left">'.number_format((float)$row['value'],2).'</td></tr>'; }
    if(!$rows) echo '<tr><td colspan="2" class="py-3 text-gray-500">لا توجد أرصدة مسجلة.</td></tr>';
    echo '</tbody></table></section>';
}
include '../../includes/header.php';
?>
<main class="mx-auto max-w-6xl space-y-6 px-4 py-8" dir="rtl">
  <header class="rounded-xl bg-indigo-700 p-6 text-white"><h1 class="text-2xl font-bold"><?php echo htmlspecialchars($page_title,ENT_QUOTES,'UTF-8'); ?></h1><p class="mt-2">الأرصدة مستخرجة من دفتر اليومية حتى <?php echo htmlspecialchars($as_of,ENT_QUOTES,'UTF-8'); ?>.</p></header>
  <?php if($error): ?><div class="rounded bg-red-100 p-4 text-red-800"><?php echo htmlspecialchars($error,ENT_QUOTES,'UTF-8'); ?></div><?php endif; ?>
  <form method="GET" class="flex flex-wrap items-end gap-3 rounded bg-white p-4 shadow"><label>حتى تاريخ <input type="date" name="as_of" value="<?php echo htmlspecialchars($as_of,ENT_QUOTES,'UTF-8'); ?>" class="rounded border p-2"></label><button class="rounded bg-indigo-600 px-4 py-2 text-white">عرض</button></form>
  <div class="grid gap-5 lg:grid-cols-3"><?php ledgerSection('الأصول',$statement['assets']); ledgerSection('الالتزامات',$statement['liabilities']); ledgerSection('حقوق الملكية',$statement['equity']); ?></div>
  <div class="grid gap-4 md:grid-cols-3"><div class="rounded bg-white p-4 shadow">إجمالي الأصول: <strong><?php echo number_format($statement['assets_total'],2); ?></strong></div><div class="rounded bg-white p-4 shadow">الالتزامات + حقوق الملكية: <strong><?php echo number_format($statement['liabilities_total']+$statement['equity_total'],2); ?></strong></div><div class="rounded p-4 shadow <?php echo abs($statement['difference'])<0.01?'bg-green-100':'bg-red-100'; ?>">الفرق: <strong><?php echo number_format($statement['difference'],2); ?></strong></div></div>
  <?php if($statement['unbalanced_entries']): ?><section class="rounded-xl border border-amber-400 bg-amber-50 p-5"><h2 class="font-bold text-amber-900">هناك <?php echo count($statement['unbalanced_entries']); ?> قيد غير متوازن حتى هذا التاريخ</h2><p class="mt-1 text-sm">التقرير يعرض أرصدة الدفتر كما هي ولا يخفي الفرق. يلزم مراجعة القيود الموضحة أدناه.</p><ul class="mt-3 space-y-1"><?php foreach(array_slice($statement['unbalanced_entries'],0,30) as $entry): ?><li><?php echo htmlspecialchars(($entry['transaction_number']?:'#'.$entry['id']).' · '.$entry['entry_date'].' · '.$entry['description'],ENT_QUOTES,'UTF-8'); ?> — مدين <?php echo number_format((float)$entry['debit'],2); ?> / دائن <?php echo number_format((float)$entry['credit'],2); ?></li><?php endforeach; ?></ul></section><?php endif; ?>
  <p class="text-sm text-gray-600">هذا التقرير يستخدم القيود المرحلة فقط. أرصدة البنك والبطاقات والطلبات التي لم تُسجل في دفتر اليومية لا تُضاف تلقائياً.</p>
</main>
<?php include '../../includes/footer.php'; ?>
