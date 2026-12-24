<?php
declare(strict_types=1);
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/account_helpers.php';
require_once '../../includes/purchase_card_helpers.php';
yaman_csrf_require_post();

$userId=(int)($_SESSION['user_id']??0);
if($userId<1){header('Location: ../../login.php');exit;}
if(!hasPermission($userId,'purchase_cards','delete')){
    $_SESSION['error_message']='ليس لديك صلاحية لتنفيذ هذا الإجراء.'; header('Location: index.php'); exit;
}
$cardId=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
if(!$cardId||$cardId<1){$_SESSION['error_message']='معرف البطاقة المطلوب حذفه غير صالح.';header('Location: index.php');exit;}

try{
    yamanEnsurePurchaseCardDeferredSchema($db);
    $db->beginTransaction();
    $stmt=$db->prepare('SELECT * FROM purchase_cards WHERE id=? FOR UPDATE');$stmt->execute([(int)$cardId]);$card=$stmt->fetch(PDO::FETCH_ASSOC);
    if(!$card)throw new DomainException('لم يتم العثور على البطاقة المحددة أو قد تم حذفها بالفعل.');
    if(!empty($card['closed_at']))throw new DomainException('لا يمكن حذف بطاقة مغلقة؛ يجب الاحتفاظ بسجل معالجتها المحاسبية.');
    // A never-used card may be deleted outright however large its balance:
    // its creation entry is reversed below, clearing 1400/2400 and refunding
    // the paying account. Only a used card must go through rounding-close.
    $neverUsed = yamanPurchaseCardNeverUsed($card);
    if(!$neverUsed && ((float)$card['balance']>0.009 || (float)$card['balance'] < -0.009 || (float)($card['deferred_discount_remaining']??0)>0.009)){
        throw new DomainException('لا يمكن حذف بطاقة لها رصيد متبقٍ. أغلق البطاقة وفق قاعدة التقريب أولًا');
    }
    if((float)($card['purchase_amount']??0)>0.009)throw new DomainException('لا يمكن حذف بطاقة سبق استخدامها في مشتريات.');
    $uses=$db->prepare('SELECT id FROM purchase_baskets WHERE payment_source_type=\'purchase_card\' AND payment_source_id=? LIMIT 1 FOR UPDATE');
    $uses->execute([(int)$cardId]);if($uses->fetchColumn())throw new DomainException('لا يمكن حذف البطاقة لارتباطها بسلة شراء.');
    $transactions=$db->prepare("SELECT id FROM purchase_card_transactions WHERE purchase_card_id=? AND transaction_type NOT IN ('deposit','add_balance') LIMIT 1 FOR UPDATE");
    $transactions->execute([(int)$cardId]);if($transactions->fetchColumn())throw new DomainException('لا يمكن حذف بطاقة لها سجل حركات؛ احتفظ بسجلها المحاسبي.');

    $entries=$db->prepare("SELECT id FROM journal_entries WHERE source_module='purchase_card' AND source_id=? ORDER BY id FOR UPDATE");
    $entries->execute([(int)$cardId]);$entryIds=array_map('intval',$entries->fetchAll(PDO::FETCH_COLUMN));
    $reversalEntries=[];
    foreach($entryIds as $entryId){
        $references=$db->prepare('SELECT id,source_module FROM journal_entries WHERE source_id=? AND id<>? LIMIT 1 FOR UPDATE');
        $references->execute([$entryId,$entryId]);
        if($references->fetch(PDO::FETCH_ASSOC))throw new DomainException('لا يمكن حذف البطاقة لوجود قيد لاحق يعتمد على قيد شرائها.');
        $lines=$db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
        $lines->execute([$entryId]);$reverse=[];$paidFromAccount=0.0;
        foreach($lines->fetchAll(PDO::FETCH_ASSOC) as $line){
            $reverse[]=['account_id'=>(int)$line['account_id'],'type'=>$line['type']==='debit'?'credit':'debit','amount'=>(float)$line['amount']];
            if((int)$line['account_id']===(int)($card['paying_account_id']??0) && $line['type']==='credit')$paidFromAccount+=(float)$line['amount'];
        }
        if(!$reverse)throw new DomainException('قيد شراء البطاقة فارغ؛ لا يمكن حذفه بأمان.');
        $reversalEntries[]=['original_id'=>$entryId,'lines'=>$reverse,'paid_from_account'=>round($paidFromAccount,2)];
    }

    foreach($reversalEntries as $reversal){
        create_journal_entry($db,date('Y-m-d'),'عكس شراء بطاقة ' . (string)$card['card_number'] . ' قبل حذفها',
            $reversal['lines'],'purchase_card_delete',(int)$reversal['original_id'],(int)$userId);
    }

    $paidTotal=array_sum(array_column($reversalEntries,'paid_from_account'));
    $payingAccount=(int)($card['paying_account_id']??0);
    $cashAccount=(int)(get_accounting_setting($db,'default_cash_account_id')?:0);
    if($paidTotal>0 && $payingAccount>0){
        $description='عكس دفع بطاقة مشتريات ' . (string)$card['card_number'] . ' بعد حذفها';
        if($payingAccount===$cashAccount){
            $bankColumn=bankChartLinkColumn($db);
            $cashBank=null;
            if($bankColumn!==null){$q=$db->prepare("SELECT id,currency,current_balance FROM bank_accounts WHERE `$bankColumn`=? AND bank_name='الصندوق' ORDER BY id LIMIT 1 FOR UPDATE");$q->execute([$cashAccount]);$cashBank=$q->fetch(PDO::FETCH_ASSOC)?:null;}
            if($cashBank){$ledger=getChartAccountBalance($db,$cashAccount,'asset');$newBalance=yamanBaseToCurrency($db,$ledger,(string)($cashBank['currency']?:'YER'));$nativePaid=yamanBaseToCurrency($db,$paidTotal,(string)($cashBank['currency']?:'YER'));if(abs(((float)$cashBank['current_balance']+$nativePaid)-$newBalance)>0.02)throw new DomainException('تعذر حذف البطاقة لأن رصيد الصندوق المسجل لا يطابق القيد المحاسبي.');$db->prepare('UPDATE bank_accounts SET current_balance=?,updated_at=NOW() WHERE id=?')->execute([$newBalance,(int)$cashBank['id']]);}
            $db->prepare("INSERT INTO cash_transactions (amount,type,description,created_by) VALUES (?,'in',?,?)")->execute([$paidTotal,$description,$userId]);
        }else{
            $bankColumn=bankChartLinkColumn($db);
            if($bankColumn!==null){
                $q=$db->prepare("SELECT id,currency,current_balance FROM bank_accounts WHERE `$bankColumn`=? AND is_active=1 ORDER BY id LIMIT 1 FOR UPDATE");$q->execute([$payingAccount]);$bank=$q->fetch(PDO::FETCH_ASSOC);
                if($bank){
                    $ledger=getChartAccountBalance($db,resolveBankChartAccountId($db,(int)$bank['id']),'asset');
                    $after=yamanBaseToCurrency($db,$ledger,(string)($bank['currency']?:'YER'));
                    $before=(float)$bank['current_balance'];$amount=yamanBaseToCurrency($db,$paidTotal,(string)($bank['currency']?:'YER'));
                    if(abs(($before+$amount)-$after)>0.02)throw new DomainException('تعذر حذف البطاقة لأن رصيد البنك المسجل لا يطابق القيد المحاسبي.');
                    $db->prepare('UPDATE bank_accounts SET current_balance=?,updated_at=NOW() WHERE id=?')->execute([$after,(int)$bank['id']]);
                    if($amount>0.0005)$db->prepare("INSERT INTO bank_account_transactions (account_id,transaction_type,amount,balance_before,balance_after,description,created_by) VALUES (?,'deposit',?,?,?,?,?)")->execute([(int)$bank['id'],$amount,$before,$after,$description,$userId]);
                }
            }
        }
    }
    $db->prepare('DELETE FROM purchase_card_transactions WHERE purchase_card_id=?')->execute([(int)$cardId]);
    $delete=$db->prepare('DELETE FROM purchase_cards WHERE id=?');$delete->execute([(int)$cardId]);
    if($delete->rowCount()!==1)throw new RuntimeException('تغيرت البطاقة أثناء الحذف.');
    $db->commit();
    $_SESSION['success_message']='تم حذف البطاقة وتسجيل عكس قيد شرائها بنجاح.';
}catch(Throwable $e){
    if($db->inTransaction())$db->rollBack();
    $_SESSION['error_message']=$e instanceof DomainException?$e->getMessage():'فشل حذف البطاقة. لم يتم تغيير البيانات.';
    if(!$e instanceof DomainException)error_log('Purchase card deletion failed: '.$e->getMessage());
}
header('Location: index.php');exit;
