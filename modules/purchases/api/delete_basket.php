<?php
/**
 * API Endpoint to delete a purchase basket and its related items.
 * Version 2.0:
 * - Reverses financial transactions upon deletion.
 * - If paid by a purchase card, it restores the balance and DECREASES the card's purchase_amount.
 * - If paid by a bank account, it restores the balance.
 * - Deletes related basket_items and basket_tracking records.
 * - All operations are performed within a single database transaction for safety.
 */

// --- 1. INITIALIZATION & SECURITY ---
header('Content-Type: application/json');
ini_set('display_errors', 0); // Don't display errors in JSON output for production
error_reporting(E_ALL);

session_start();
require_once '../../../config/database.php';
require_once '../../../includes/accounting_setup.php';
require_once '../../../includes/csrf.php';
require_once '../../../includes/accounting_functions.php';
require_once '../../../includes/account_helpers.php';
require_once '../../../includes/basket_status_accounting.php';
yaman_setup_gate_response($db, true);
yaman_csrf_require_post();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401); // Unauthorized
    echo json_encode(['success' => false, 'message' => 'غير مصرح لك بالقيام بهذا الإجراء']);
    exit();
}

require_once '../../../includes/check_permissions.php';

$user_id = $_SESSION['user_id'];
if (!hasPermission($user_id, 'baskets', 'delete')) {
    http_response_code(403); // Forbidden
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لحذف السلات']);
    exit();
}

// --- 3. INPUT VALIDATION ---
$data = json_decode(file_get_contents('php://input'), true);
$basket_id = $data['basket_id'] ?? null;

if (empty($basket_id) || !is_numeric($basket_id)) {
    http_response_code(400); // Bad Request
    echo json_encode(['success' => false, 'message' => 'معرف السلة غير صالح']);
    exit();
}

// --- 4. DATABASE DELETION LOGIC ---
try {
    // Begin a transaction to ensure all operations succeed or fail together.
    $db->beginTransaction();

    // Step 1: Fetch basket details for financial reversal BEFORE deleting it.
    // Lock the row for update to prevent race conditions.
    $stmt_get_basket = $db->prepare("
        SELECT 
            final_amount, 
            final_price_override, 
            payment_source_type, 
            payment_source_id,
            status,
            basket_code,
            basket_name,
            id
        FROM purchase_baskets 
        WHERE id = :basket_id 
        FOR UPDATE
    ");
    $stmt_get_basket->bindParam(':basket_id', $basket_id, PDO::PARAM_INT);
    $stmt_get_basket->execute();
    $basket = $stmt_get_basket->fetch(PDO::FETCH_ASSOC);

    if (!$basket) {
        $db->rollBack();
        http_response_code(404); // Not Found
        echo json_encode(['success' => false, 'message' => 'السلة غير موجودة']);
        exit();
    }

    // Refuse while linked customer orders still carry revenue (same rule
    // as status-cancel); cancelled linked orders do not block.
    yaman_basket_assert_no_live_linked_orders($db,(int)$basket_id,'حذف');

    // Preserve the original entry and add an exact reversal. Refuse if any later
    // journal entry already references the basket entry.
    // Reverse the basket purchase entry AND any COGS data-repair entry
    // (1300 -> 5000) for this basket, so deletion nets 5000/1300 to zero.
    // Only entries still in force: a cancelled basket already reversed its
    // purchase/repair entries and restored its payment source.
    $entryRows=yaman_basket_active_entries($db,(int)$basket_id);
    $basketIsVoid=yaman_basket_is_void_status($basket['status'] ?? '');
    $entryIds=array_map(static fn($r)=>(int)$r['id'],$entryRows);
    $entryModules=[]; foreach($entryRows as $r)$entryModules[(int)$r['id']]=$r['source_module'];
    $recognizedDeferred=0.0;
    $bankLedgerIncrease=0.0;
    $deferredAccountId=(int)$db->query("SELECT id FROM accounts WHERE code='2400' AND type='liability' ORDER BY id LIMIT 1")->fetchColumn();
    $bankChartId=null;
    if($basket['payment_source_type']==='bank_account' && $basket['payment_source_id'])$bankChartId=resolveBankChartAccountId($db,(int)$basket['payment_source_id']);
    foreach($entryIds as $entryId){
        $dependent=$db->prepare('SELECT id,source_module FROM journal_entries WHERE source_id=? AND id<>? LIMIT 1 FOR UPDATE');
        $dependent->execute([$entryId,$entryId]);
        if($dependent->fetch(PDO::FETCH_ASSOC))throw new DomainException('لا يمكن حذف السلة لوجود قيد لاحق يعتمد على قيدها المحاسبي.');
        $lineStmt=$db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
        $lineStmt->execute([$entryId]);$reversal=[];$lines=$lineStmt->fetchAll(PDO::FETCH_ASSOC);
        if(!$lines)throw new DomainException('قيد السلة فارغ؛ لا يمكن عكسه بأمان.');
        foreach($lines as $line){
            $reversal[]=['account_id'=>(int)$line['account_id'],'type'=>$line['type']==='debit'?'credit':'debit','amount'=>(float)$line['amount']];
            if($deferredAccountId>0 && (int)$line['account_id']===$deferredAccountId && $line['type']==='debit')$recognizedDeferred+=(float)$line['amount'];
            if($bankChartId!==null && (int)$line['account_id']===$bankChartId)$bankLedgerIncrease+=($line['type']==='credit'?(float)$line['amount']:-(float)$line['amount']);
        }
        create_journal_entry($db,date('Y-m-d'),'عكس إثبات مشتريات السلة ' . (string)($basket['basket_code']?:('#'.$basket_id)),$reversal,($entryModules[$entryId]??'baskets').'_reversal',$entryId,(int)$user_id);
    }

    // Step 2: Reverse financial transactions if a payment source exists.
    if ($basket['payment_source_type'] && $basket['payment_source_id']) {
        // Determine the exact amount that was deducted.
        $amount_to_revert = ($basket['final_price_override'] !== null && $basket['final_price_override'] > 0)
            ? (float) $basket['final_price_override']
            : (float) $basket['final_amount'];

        if($amount_to_revert>0 && !$entryIds && !$basketIsVoid)throw new DomainException('لا يوجد قيد محاسبي للسلة لعكسه؛ تعذر الحذف بأمان.');

        if ($amount_to_revert > 0 && !$basketIsVoid) {
            // ** LOGIC FOR PURCHASE CARD REVERSAL **
            if ($basket['payment_source_type'] === 'purchase_card') {
                $card_stmt = $db->prepare("SELECT id,balance,purchase_amount,deferred_discount_initial,deferred_discount_remaining FROM purchase_cards WHERE id = :card_id FOR UPDATE");
                $card_stmt->bindParam(':card_id', $basket['payment_source_id'], PDO::PARAM_INT);
                $card_stmt->execute();
                $card = $card_stmt->fetch(PDO::FETCH_ASSOC);

                if ($card) {
                    $laterBasket=$db->prepare("SELECT id FROM purchase_baskets WHERE payment_source_type='purchase_card' AND payment_source_id=? AND id>? LIMIT 1 FOR UPDATE");
                    $laterBasket->execute([(int)$basket['payment_source_id'],(int)$basket_id]);
                    $laterMovement=$db->prepare("SELECT id FROM purchase_card_transactions WHERE purchase_card_id=? AND reference_type='basket' AND reference_id>? LIMIT 1 FOR UPDATE");
                    $laterMovement->execute([(int)$basket['payment_source_id'],(int)$basket_id]);
                    if($laterBasket->fetchColumn() || $laterMovement->fetchColumn())throw new DomainException('لا يمكن حذف السلة لأن بطاقة الشراء استُخدمت بعدها في عمليات أخرى.');
                    // Calculate the new values: restore balance, decrease purchase amount.
                    $new_balance = $card['balance'] + $amount_to_revert;
                    $new_purchase_amount = $card['purchase_amount'] - $amount_to_revert;

                    // Update the purchase card.
                    $update_card = $db->prepare("
                        UPDATE purchase_cards 
                        SET balance = :new_balance, purchase_amount = :new_purchase_amount,
                            deferred_discount_remaining = LEAST(deferred_discount_initial, deferred_discount_remaining + :deferred_restore)
                        WHERE id = :card_id
                    ");
                    $update_card->execute([
                        ':new_balance' => $new_balance,
                        ':new_purchase_amount' => ($new_purchase_amount < 0) ? 0 : $new_purchase_amount, // Prevent negative values
                        ':deferred_restore' => round($recognizedDeferred,2),
                        ':card_id' => $basket['payment_source_id']
                    ]);
                    $db->prepare("INSERT INTO purchase_card_transactions (purchase_card_id,transaction_type,amount,balance_before,balance_after,reference_type,reference_id,description,created_by) VALUES (?,'refund',?,?,?,?,?,?,?)")
                        ->execute([(int)$basket['payment_source_id'],$amount_to_revert,(float)$card['balance'],$new_balance,'basket_delete',(int)$basket_id,'عكس شراء سلة محذوفة ' . (string)($basket['basket_code']?:('#'.$basket_id)),(int)$user_id]);
                }
            } 
            // ** LOGIC FOR BANK ACCOUNT REVERSAL **
            elseif ($basket['payment_source_type'] === 'bank_account') {
                $bankColumn=bankChartLinkColumn($db);
                if($bankColumn!==null){
                    $bankStmt=$db->prepare("SELECT id,currency,current_balance FROM bank_accounts WHERE id=? AND is_active=1 FOR UPDATE");
                    $bankStmt->execute([(int)$basket['payment_source_id']]);$bank=$bankStmt->fetch(PDO::FETCH_ASSOC);
                    if($bank){
                        $chartId=resolveBankChartAccountId($db,(int)$bank['id']);
                        $ledger=getChartAccountBalance($db,$chartId,'asset');
                        $native=yamanBaseToCurrency($db,$ledger,(string)($bank['currency']?:'YER'));
                        $nativeIncrease=yamanBaseToCurrency($db,round($bankLedgerIncrease,2),(string)($bank['currency']?:'YER'));
                        if(abs(((float)$bank['current_balance']+$nativeIncrease)-$native)>0.02)throw new DomainException('تعذر حذف السلة لأن رصيد البنك المسجل لا يطابق القيد المحاسبي. راجع تسوية البنك أولاً.');
                        $db->prepare('UPDATE bank_accounts SET current_balance=?,updated_at=NOW() WHERE id=?')->execute([$native,(int)$bank['id']]);
                        if($nativeIncrease>0.0005)$db->prepare("INSERT INTO bank_account_transactions (account_id,transaction_type,amount,balance_before,balance_after,description,created_by) VALUES (?,'deposit',?,?,?,?,?)")
                            ->execute([(int)$bank['id'],$nativeIncrease,(float)$bank['current_balance'],$native,'عكس حذف سلة ' . (string)($basket['basket_code']?:('#'.$basket_id)),(int)$user_id]);
                    }
                }
            }
        }
    }

    // Step 3: Delete associated items from the 'basket_items' table.
    $stmt_items = $db->prepare("DELETE FROM basket_items WHERE basket_id = :basket_id");
    $stmt_items->bindParam(':basket_id', $basket_id, PDO::PARAM_INT);
    $stmt_items->execute();
    
    // Step 4: Delete associated tracking numbers from the 'basket_tracking' table.
    $stmt_tracking = $db->prepare("DELETE FROM basket_tracking WHERE basket_id = :basket_id");
    $stmt_tracking->bindParam(':basket_id', $basket_id, PDO::PARAM_INT);
    $stmt_tracking->execute();

    $activityExists=$db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='basket_activity_log'");
    $activityExists->execute();
    if((int)$activityExists->fetchColumn()>0){$db->prepare('DELETE FROM basket_activity_log WHERE basket_id=?')->execute([(int)$basket_id]);}

    // Only cancelled orders can still be linked here; detach them so no
    // order points at a deleted basket. Their revenue is already reversed.
    $db->prepare('UPDATE customer_orders SET basket_id=NULL WHERE basket_id=?')->execute([(int)$basket_id]);

    // Step 5: Finally, delete the basket itself from the 'purchase_baskets' table.
    $stmt_basket = $db->prepare("DELETE FROM purchase_baskets WHERE id = :basket_id");
    $stmt_basket->bindParam(':basket_id', $basket_id, PDO::PARAM_INT);
    $stmt_basket->execute();
    
    // Step 6: Commit the transaction.
    $db->commit();
    
    echo json_encode(['success' => true, 'message' => 'تم حذف السلة وكل البيانات المرتبطة بها بنجاح.']);

} catch (Throwable $e) {
    // If any database error occurs, rollback all changes.
    if ($db->inTransaction()) $db->rollBack();
    http_response_code($e instanceof DomainException ? 409 : 500);
    // For production, log the detailed error instead of sending it to the client.
    if(!$e instanceof DomainException)error_log("Basket Deletion Failed: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e instanceof DomainException ? $e->getMessage() : 'حدث خطأ أثناء حذف السلة. لم يتم تغيير أي بيانات.'],JSON_UNESCAPED_UNICODE);
}
?>
