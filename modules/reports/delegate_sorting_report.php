<?php
session_start(); require_once __DIR__.'/../../includes/report_access.php';
if(empty($_SESSION['user_id'])){header('Location: ../../login.php');exit();}
require_once '../../config/database.php';
$page_title='تقرير فرز المندوب';
$from=$_GET['date_from']??date('Y-m-01'); $to=$_GET['date_to']??date('Y-m-d');
foreach(['from','to'] as $k){$d=DateTime::createFromFormat('!Y-m-d',$$k); if(!$d||$d->format('Y-m-d')!==$$k)$$k=date('Y-m-d');}
$q=function($sql)use($db,$from,$to){$s=$db->prepare($sql);$s->execute([$from,$to]);return $s->fetchAll(PDO::FETCH_ASSOC);};
$tot=$q("SELECT COUNT(*) total,SUM(i.is_sorted=1) sorted FROM delegate_order_items i JOIN delegate_orders o ON o.id=i.delegate_order_id WHERE DATE(o.created_at) BETWEEN ? AND ?")[0];
$perOrder=$q("SELECT o.id label,COUNT(*) total,SUM(i.is_sorted=1) sorted FROM delegate_order_items i JOIN delegate_orders o ON o.id=i.delegate_order_id WHERE DATE(o.created_at) BETWEEN ? AND ? GROUP BY o.id ORDER BY o.id DESC LIMIT 200");
$perCust=$q("SELECT c.name label,COUNT(*) total,SUM(i.is_sorted=1) sorted FROM delegate_order_items i JOIN delegate_orders o ON o.id=i.delegate_order_id LEFT JOIN delegate_clients c ON c.id=o.delegate_client_id WHERE DATE(o.created_at) BETWEEN ? AND ? GROUP BY c.id,c.name ORDER BY total DESC LIMIT 200");
$perDel=$q("SELECT COALESCE(cu.name,o.delegate_customer_id) label,COUNT(*) total,SUM(i.is_sorted=1) sorted FROM delegate_order_items i JOIN delegate_orders o ON o.id=i.delegate_order_id LEFT JOIN customers cu ON cu.id=o.delegate_customer_id WHERE DATE(o.created_at) BETWEEN ? AND ? GROUP BY o.delegate_customer_id,cu.name ORDER BY total DESC LIMIT 200");
include '../../includes/header.php'; ?>
<main class="mx-auto max-w-6xl space-y-6 px-4 py-8" dir="rtl">
<h1 class="text-2xl font-bold">تقرير فرز المندوب</h1>
<form method="GET" class="flex flex-wrap gap-3 items-end"><label>من تاريخ <input type="date" name="date_from" value="<?=htmlspecialchars($from)?>" class="border rounded p-2"></label><label>إلى تاريخ <input type="date" name="date_to" value="<?=htmlspecialchars($to)?>" class="border rounded p-2"></label><button class="bg-indigo-600 text-white rounded px-4 py-2">عرض</button></form>
<div class="grid md:grid-cols-3 gap-4"><?php foreach([['إجمالي السطور',$tot['total']],['مفروز',$tot['sorted']],['غير مفروز',(int)$tot['total']-(int)$tot['sorted']]] as [$l,$v]):?><div class="bg-white rounded-xl p-5 shadow"><div class="text-sm text-gray-600"><?=$l?></div><div class="text-2xl font-bold"><?=(int)$v?></div></div><?php endforeach;?></div>
<?php foreach([['حسب الطلب',$perOrder],['حسب العميل',$perCust],['حسب المندوب',$perDel]] as [$title,$rows]):?>
<section class="bg-white rounded-xl p-5 shadow overflow-x-auto"><h2 class="font-bold mb-3"><?=$title?></h2><table class="w-full text-sm"><thead><tr><th class="text-right py-2"><?=$title?></th><th class="text-right py-2">الكل</th><th class="text-right py-2">مفروز</th><th class="text-right py-2">غير مفروز</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr class="border-t"><td class="py-2"><?=htmlspecialchars((string)($r['label']??'—'))?></td><td><?=(int)$r['total']?></td><td><?=(int)$r['sorted']?></td><td><?=(int)$r['total']-(int)$r['sorted']?></td></tr><?php endforeach;?>
</tbody></table></section><?php endforeach;?>
</main><?php include '../../includes/footer.php'; ?>
