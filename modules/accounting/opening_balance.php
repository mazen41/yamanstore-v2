<?php
session_start();
if (empty($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/accounting_setup.php';
if (!hasPermission($_SESSION['user_id'], 'journal', 'add')) { http_response_code(403); exit('ليس لديك صلاحية تسجيل الأرصدة الافتتاحية.'); }
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    yaman_csrf_require_post();
    try {
        if (yaman_accounting_setup_status($db)['ready']) throw new RuntimeException('إعداد المحاسبة مكتمل بالفعل.');
        $equityId=(int)(get_accounting_setting($db,'default_owner_equity_id')?:0);
        $debitAccount=(int)($_POST['asset_account_id']??0);
        $amount=filter_var($_POST['amount']??null,FILTER_VALIDATE_FLOAT);
        $date=$_POST['entry_date']??'';
        $description=trim((string)($_POST['description']??''));
        $parsed=DateTime::createFromFormat('!Y-m-d',$date);
        if ($equityId<1 || $debitAccount<1 || $amount===false || !is_finite((float)$amount) || $amount<=0 || !$parsed || $parsed->format('Y-m-d')!==$date || $description==='') throw new RuntimeException('أدخل حساب أصل، مبلغاً موجباً، تاريخاً صحيحاً، ووصفاً للقيد.');
        $check=$db->prepare("SELECT id FROM accounts WHERE id=? AND type='asset' AND is_active=1"); $check->execute([$debitAccount]);
        if (!$check->fetchColumn()) throw new RuntimeException('حساب الأصل المختار غير صالح.');
        $db->beginTransaction();
        create_journal_entry($db,$date,$description,[['account_id'=>$debitAccount,'type'=>'debit','amount'=>(float)$amount],['account_id'=>$equityId,'type'=>'credit','amount'=>(float)$amount]],'opening_balance',null,(int)$_SESSION['user_id']);
        $db->commit();
        header('Location: opening_balance.php?success=1'); exit();
    } catch(Throwable $e) { if($db->inTransaction())$db->rollBack(); $error=$e instanceof RuntimeException?$e->getMessage():'تعذر حفظ الرصيد الافتتاحي. راجع سجل الأخطاء.'; if(!($e instanceof RuntimeException))error_log('Opening balance failed: '.$e->getMessage()); }
}
$status=yaman_accounting_setup_status($db);
$accounts=$db->query("SELECT id,code,name FROM accounts WHERE is_active=1 AND type='asset' ORDER BY code,id")->fetchAll(PDO::FETCH_ASSOC);
include '../../includes/header.php';
?>
<main class="mx-auto max-w-3xl p-6" dir="rtl"><section class="rounded-xl bg-white p-6 shadow"><h1 class="text-2xl font-bold">تسجيل رأس المال / الأرصدة الافتتاحية</h1><p class="mt-2 text-gray-600">يسجل هذا القيد مبلغ الأصول الافتتاحية مقابل حساب رأس المال المحدد في إعدادات الربط المحاسبي.</p>
<?php if(isset($_GET['success'])):?><div class="mt-4 rounded bg-green-100 p-3 text-green-800">تم تسجيل القيد الافتتاحي. أكمل إعدادات الربط المحاسبي المتبقية.</div><?php endif;?>
<?php if($error):?><div class="mt-4 rounded bg-red-100 p-3 text-red-800"><?php echo htmlspecialchars($error,ENT_QUOTES,'UTF-8');?></div><?php endif;?>
<?php if(!$status['ready']):?><form method="post" class="mt-6 space-y-4"><?php echo yaman_csrf_field();?><label class="block">حساب الأصل<select required name="asset_account_id" class="mt-1 w-full rounded border p-2"><option value="">اختر حساباً</option><?php foreach($accounts as $account):?><option value="<?php echo (int)$account['id'];?>"><?php echo htmlspecialchars($account['code'].' · '.$account['name'],ENT_QUOTES,'UTF-8');?></option><?php endforeach;?></select></label><label class="block">المبلغ<input required min="0.01" step="0.01" type="number" name="amount" class="mt-1 w-full rounded border p-2"></label><label class="block">التاريخ<input required type="date" name="entry_date" value="<?php echo date('Y-m-d');?>" class="mt-1 w-full rounded border p-2"></label><label class="block">الوصف<input required name="description" value="رأس المال والأرصدة الافتتاحية" class="mt-1 w-full rounded border p-2"></label><button class="rounded bg-indigo-600 px-5 py-2 font-bold text-white">تسجيل القيد الافتتاحي</button></form><?php else:?><p class="mt-4 text-green-700">تم إعداد الحسابات المطلوبة وتسجيل قيد رأس المال أو الرصيد الافتتاحي.</p><?php endif;?>
<p class="mt-5"><a class="text-indigo-700 underline" href="settings.php">مراجعة إعدادات الربط المحاسبي</a></p></section></main>
<?php include '../../includes/footer.php';?>
