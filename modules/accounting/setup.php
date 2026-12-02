<?php
session_start();
if (empty($_SESSION['user_id'])) { header('Location: ../../login.php'); exit(); }
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_setup.php';
$status=yaman_accounting_setup_status($db);
$labels=[
 'default_cash_account_id'=>'حساب الصندوق', 'default_accounts_receivable_id'=>'الذمم المدينة', 'default_sales_revenue_id'=>'إيرادات المبيعات',
 'default_shipping_revenue_id'=>'إيرادات الشحن', 'default_sales_discount_id'=>'خصومات المبيعات', 'default_purchases_account_id'=>'المشتريات / المخزون',
 'default_inventory_asset_id'=>'حساب أصل المخزون المباع', 'default_cost_of_goods_sold_id'=>'تكلفة البضاعة المباعة',
 'default_accounts_payable_id'=>'الذمم الدائنة', 'default_shipping_expense_id'=>'شحن المشتريات', 'default_purchase_card_asset_id'=>'أصل بطاقات الشراء',
 'default_customer_deposit_liability_id'=>'التزامات العملاء', 'default_owner_equity_id'=>'حساب رأس المال', 'default_retained_earnings_id'=>'الأرباح المرحلة', 'capital_entry'=>'قيد رأس المال / الأرصدة الافتتاحية'
];
include '../../includes/header.php';
?>
<main class="mx-auto max-w-3xl p-6" dir="rtl"><section class="rounded-xl bg-white p-6 shadow"><h1 class="text-2xl font-bold">إعداد المحاسبة قبل بدء المعاملات</h1><p class="mt-2 text-gray-600">تظل صفحات إنشاء المعاملات معطلة حتى تصبح الحسابات الأساسية صحيحة، وتُسجل الأرصدة الافتتاحية، ثم تعتمد الإعداد يدوياً بعد مراجعتها.</p>
<?php if($status['ready']):?><div class="mt-5 rounded bg-green-100 p-4 text-green-800">اكتمل إعداد المحاسبة. يمكن بدء المعاملات.</div><?php else:?><div class="mt-5 rounded bg-amber-50 p-4 text-amber-900"><strong>المطلوب لإكمال الإعداد:</strong><ul class="mt-2 list-disc pr-5"><?php foreach($status['missing'] as $missing):?><li><?php echo htmlspecialchars($labels[$missing]??$missing,ENT_QUOTES,'UTF-8');?></li><?php endforeach;?></ul><?php if(in_array('capital_entry',$status['missing'],true)):?><p class="mt-3">أدخل مبلغ رأس المال أو مجموع الأرصدة الافتتاحية كما يظهر في سجلات الشركة. لا يتم افتراض المبلغ تلقائياً.</p><?php endif;?></div><?php endif;?>
<div class="mt-5 flex flex-wrap gap-3"><a class="rounded bg-indigo-600 px-4 py-2 text-white" href="settings.php">إعداد روابط الحسابات</a><a class="rounded bg-emerald-700 px-4 py-2 text-white" href="opening_balance.php">تسجيل رأس المال الافتتاحي</a></div></section></main>
<?php include '../../includes/footer.php';?>
