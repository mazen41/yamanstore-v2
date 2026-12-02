<?php
session_start();
if (empty($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
if (!isUserAdmin($_SESSION['user_id'], $db) && !hasPermission($_SESSION['user_id'], 'financial', 'view') && !hasPermission($_SESSION['user_id'], 'journal', 'view')) {
    http_response_code(403); exit('ليس لديك صلاحية عرض القيود اليومية.');
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(400); exit('رقم القيد غير صحيح.'); }
$entryStmt = $db->prepare('SELECT je.*, u.full_name FROM journal_entries je LEFT JOIN users u ON u.id=je.created_by WHERE je.id=?');
$entryStmt->execute([$id]);
$entry = $entryStmt->fetch(PDO::FETCH_ASSOC);
if (!$entry) { http_response_code(404); exit('القيد غير موجود.'); }
$lineStmt = $db->prepare('SELECT jei.type, jei.amount, a.code, a.name FROM journal_entry_items jei JOIN accounts a ON a.id=jei.account_id WHERE jei.entry_id=? ORDER BY jei.id');
$lineStmt->execute([$id]);
$lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
$debits = 0.0; $credits = 0.0;
foreach ($lines as $line) { if ($line['type']==='debit') $debits+=(float)$line['amount']; else $credits+=(float)$line['amount']; }
$print = ($_GET['print'] ?? '') === '1';
if (!$print) include '../../includes/header.php';
?>
<main class="mx-auto max-w-5xl p-6" dir="rtl">
  <div class="mb-5 flex justify-between gap-4 <?php echo $print?'hidden':''; ?>"><h1 class="text-2xl font-bold">تفاصيل القيد</h1><button onclick="window.print()" class="rounded bg-indigo-600 px-4 py-2 text-white">طباعة</button></div>
  <section class="rounded-xl bg-white p-6 shadow">
    <h1 class="text-xl font-bold">قيد <?php echo htmlspecialchars($entry['transaction_number']??('#'.$id),ENT_QUOTES,'UTF-8'); ?></h1>
    <p class="mt-2"><?php echo htmlspecialchars($entry['entry_date'],ENT_QUOTES,'UTF-8'); ?> · <?php echo htmlspecialchars($entry['description'],ENT_QUOTES,'UTF-8'); ?></p>
    <table class="mt-5 w-full border-collapse"><thead><tr><th class="border p-2 text-right">الحساب</th><th class="border p-2">مدين</th><th class="border p-2">دائن</th></tr></thead><tbody>
      <?php foreach($lines as $line): ?><tr><td class="border p-2"><?php echo htmlspecialchars(trim($line['code'].' '.$line['name']),ENT_QUOTES,'UTF-8'); ?></td><td class="border p-2 text-left"><?php echo $line['type']==='debit'?number_format((float)$line['amount'],2):'—'; ?></td><td class="border p-2 text-left"><?php echo $line['type']==='credit'?number_format((float)$line['amount'],2):'—'; ?></td></tr><?php endforeach; ?>
    </tbody><tfoot><tr class="font-bold"><td class="border p-2">الإجمالي</td><td class="border p-2 text-left"><?php echo number_format($debits,2); ?></td><td class="border p-2 text-left"><?php echo number_format($credits,2); ?></td></tr></tfoot></table>
    <p class="mt-4 text-sm">المصدر: <?php echo htmlspecialchars($entry['source_module']??'—',ENT_QUOTES,'UTF-8'); ?> · المستخدم: <?php echo htmlspecialchars($entry['full_name']??'—',ENT_QUOTES,'UTF-8'); ?></p>
  </section>
</main>
<?php if (!$print) include '../../includes/footer.php'; else echo '<script>window.print();</script>'; ?>
