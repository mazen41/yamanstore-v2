<?php
require_once __DIR__ . '/../includes/purchase_card_helpers.php';

function pc_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

// 1. Purchase without fee (face 1000, paid 900, paying 1203)
$lines1 = yamanBuildPurchaseCardCreateJournalLines(39, 33, 43, 99, 1000.00, 900.00, 0.00);
pc_assert(count($lines1) === 3, 'Purchase without fee must have 3 lines');
pc_assert($lines1[0] === ['account_id' => 39, 'type' => 'debit', 'amount' => 1000.00], 'Debit 1400 must be 1000.00');
pc_assert($lines1[1] === ['account_id' => 33, 'type' => 'credit', 'amount' => 900.00], 'Credit paying account must be 900.00');
pc_assert($lines1[2] === ['account_id' => 99, 'type' => 'credit', 'amount' => 100.00], 'Credit 2400 deferred must be 100.00');

// 2. Purchase with fee (face 1000, paid 900, fee 25, paying 1203)
$lines2 = yamanBuildPurchaseCardCreateJournalLines(39, 33, 43, 99, 1000.00, 900.00, 25.00);
pc_assert(count($lines2) === 4, 'Purchase with fee must have 4 lines');
pc_assert($lines2[1] === ['account_id' => 43, 'type' => 'debit', 'amount' => 25.00], 'Debit 5300 fee must be 25.00');
pc_assert($lines2[2] === ['account_id' => 33, 'type' => 'credit', 'amount' => 925.00], 'Credit paying account must be price + fee (925.00)');
$debits = array_sum(array_map(fn($l) => $l['type'] === 'debit' ? $l['amount'] : 0, $lines2));
$credits = array_sum(array_map(fn($l) => $l['type'] === 'credit' ? $l['amount'] : 0, $lines2));
pc_assert(abs($debits - $credits) < 0.001, 'Purchase journal must balance');

// 3. Consumption proportional recognition (700 then 300 out of 1000, deferred 100)
$rec1 = yamanCalculateDeferredDiscountRecognition(700.00, 1000.00, 100.00, 100.00, 300.00);
pc_assert($rec1 === 70.00, '700/1000 of 100 deferred must recognize 70.00');
$rec2 = yamanCalculateDeferredDiscountRecognition(300.00, 1000.00, 100.00, 30.00, 0.00);
pc_assert($rec2 === 30.00, 'Final 300 consumption must release remaining 30.00');

// 4. Thirds rounding hits 0.00 on final consumption
$r1 = yamanCalculateDeferredDiscountRecognition(100.00, 300.00, 100.00, 100.00, 200.00);
$r2 = yamanCalculateDeferredDiscountRecognition(100.00, 300.00, 100.00, 100.00 - $r1, 100.00);
$r3 = yamanCalculateDeferredDiscountRecognition(100.00, 300.00, 100.00, 100.00 - $r1 - $r2, 0.00);
pc_assert(round($r1 + $r2 + $r3, 2) === 100.00, 'Sum of proportional recognitions must equal 100.00');

// 5. Legacy card with 0 deferred_remaining releases 0
pc_assert(yamanCalculateDeferredDiscountRecognition(500.00, 1000.00, 0.00, 0.00, 500.00) === 0.00, 'Legacy card must release 0');

// 6. Tiny remaining balances can be closed, while a 1% remainder cannot.
pc_assert(yamanPurchaseCardCanRoundClose(500000.00, 1.20), 'A 1.20 remainder is below 1% of a 500,000 face value.');
pc_assert(!yamanPurchaseCardCanRoundClose(500000.00, 5000.00), 'A remainder at 1% must stay open.');
$closeLines = yamanBuildPurchaseCardCloseJournalLines(14, 53, 24, 49, 1.20, 0.12);
pc_assert($closeLines === [
    ['account_id'=>53,'type'=>'debit','amount'=>1.20],
    ['account_id'=>14,'type'=>'credit','amount'=>1.20],
    ['account_id'=>24,'type'=>'debit','amount'=>0.12],
    ['account_id'=>49,'type'=>'credit','amount'=>0.12],
], 'Card close must write the asset writeoff and deferred income release.');
$closeDebits = array_sum(array_map(fn($l) => $l['type'] === 'debit' ? $l['amount'] : 0, $closeLines));
$closeCredits = array_sum(array_map(fn($l) => $l['type'] === 'credit' ? $l['amount'] : 0, $closeLines));
pc_assert(round($closeDebits,2) === round($closeCredits,2), 'Purchase card close journal must balance.');

// 7. Close legs are independent: balance-only and deferred-only closes still
// clear their account, and a fully-spent card needs no entry.
pc_assert(yamanBuildPurchaseCardCloseJournalLines(14, 53, 24, 49, 5.00, 0.00) === [
    ['account_id'=>53,'type'=>'debit','amount'=>5.00],
    ['account_id'=>14,'type'=>'credit','amount'=>5.00],
], 'Balance-only close must clear 1400 without touching 2400.');
pc_assert(yamanBuildPurchaseCardCloseJournalLines(14, 53, 24, 49, 0.00, 3.00) === [
    ['account_id'=>24,'type'=>'debit','amount'=>3.00],
    ['account_id'=>49,'type'=>'credit','amount'=>3.00],
], 'Deferred-only close must clear 2400 without touching 1400.');
pc_assert(yamanBuildPurchaseCardCloseJournalLines(14, 53, 24, 49, 0.00, 0.00) === [], 'Zero balance and zero deferred need no close entry.');

// 8. Proportional close scenario: face 1000, paid 900, deferred 100. Spend
// 995 (recognise 99.50), remaining balance 5 (<1% of face) and deferred 0.50.
// Close writes off 5 from 1400 and releases 0.50 from 2400: both clear.
$rec = yamanCalculateDeferredDiscountRecognition(995.00, 1000.00, 100.00, 100.00, 5.00);
pc_assert($rec === 99.50, '995/1000 of 100 deferred must recognise 99.50.');
pc_assert(yamanPurchaseCardCanRoundClose(1000.00, 5.00), '5 remaining on 1000 face is below 1%.');
$propClose = yamanBuildPurchaseCardCloseJournalLines(14, 53, 24, 49, 5.00, round(100.00 - $rec, 2));
pc_assert($propClose === [
    ['account_id'=>53,'type'=>'debit','amount'=>5.00],
    ['account_id'=>14,'type'=>'credit','amount'=>5.00],
    ['account_id'=>24,'type'=>'debit','amount'=>0.50],
    ['account_id'=>49,'type'=>'credit','amount'=>0.50],
], 'Proportional close must clear remaining 1400 and 2400 exactly.');

// 9. Legacy fee card: fee was expensed at purchase, close lines are unchanged.
$feeCreate = yamanBuildPurchaseCardCreateJournalLines(39, 33, 43, 99, 1000.00, 900.00, 25.00);
pc_assert($feeCreate[1] === ['account_id' => 43, 'type' => 'debit', 'amount' => 25.00], 'Fee card purchase must still expense the fee.');
pc_assert(yamanBuildPurchaseCardCloseJournalLines(39, 43, 99, 49, 5.00, 0.50) === [
    ['account_id'=>43,'type'=>'debit','amount'=>5.00],
    ['account_id'=>39,'type'=>'credit','amount'=>5.00],
    ['account_id'=>99,'type'=>'debit','amount'=>0.50],
    ['account_id'=>49,'type'=>'credit','amount'=>0.50],
], 'Fee card close must not re-expense the purchase fee.');

// 10. Flash stays on the cards page: index consumes it (the leak onto
// orders/approvals.php was index never reading/unsetting the session flash),
// delete keeps the exact rounding-rule message, close is a POST form on the
// row and on the edit page, and close.php redirects form posts to index.
$cardsIndex = file_get_contents(__DIR__ . '/../modules/purchase_cards/index.php');
$cardsEdit = file_get_contents(__DIR__ . '/../modules/purchase_cards/edit.php');
$cardsDelete = file_get_contents(__DIR__ . '/../modules/purchase_cards/delete.php');
$cardsClose = file_get_contents(__DIR__ . '/../modules/purchase_cards/close.php');
pc_assert(str_contains($cardsIndex, "unset(\$_SESSION['success_message'])"), 'Cards index must consume success flash.');
pc_assert(str_contains($cardsIndex, "unset(\$_SESSION['error_message'])"), 'Cards index must consume error flash.');
pc_assert(str_contains($cardsDelete, 'لا يمكن حذف بطاقة لها رصيد متبقٍ. أغلق البطاقة وفق قاعدة التقريب أولًا'), 'Delete must keep the exact rounding-rule message.');
pc_assert(str_contains($cardsDelete, "header('Location: index.php')"), 'Card delete must redirect to the cards page.');
foreach (['index' => $cardsIndex, 'edit' => $cardsEdit] as $name => $src) {
    pc_assert(str_contains($src, 'method="POST" action="close.php"'), "Cards $name must offer the close/write-off action.");
    pc_assert(str_contains($src, 'yaman_csrf_field()'), "Cards $name close form must carry CSRF.");
}
pc_assert(str_contains($cardsClose, "header('Location: index.php')"), 'Form close must redirect back to the cards page.');
pc_assert(str_contains($cardsClose, "'1400' => 0, '5300' => 0, '2400' => 0, '4900' => 0"), 'Optional 5300/4900 accounts must default safely.');

echo "Purchase card deferred discount checks passed.\n";

// Round 3: original face survives balance edits; unused card deletable.
$editedCard = ['initial_balance'=>0.40,'original_face_value'=>0,'card_purchase_amount'=>100.0,'deferred_discount_initial'=>0.40,'purchase_amount'=>0,'closed_at'=>null];
if (abs(yamanPurchaseCardOriginalFace($editedCard) - 100.40) > 0.001) { fwrite(STDERR,"original face reconstruction failed\n"); exit(1); }
if (!yamanPurchaseCardCanRoundClose(yamanPurchaseCardOriginalFace($editedCard), 0.40)) { fwrite(STDERR,"tiny remainder vs original face must close\n"); exit(1); }
if (!yamanPurchaseCardNeverUsed($editedCard)) { fwrite(STDERR,"unused card must be deletable\n"); exit(1); }
$usedCard = $editedCard; $usedCard['purchase_amount'] = 50;
if (yamanPurchaseCardNeverUsed($usedCard)) { fwrite(STDERR,"used card must not be never-used\n"); exit(1); }
echo "round3 card cleanup ok\n";

// Round3-2: balance edit 100.40 -> 0.40, deferred 0.40: Cr1400 100, Dr2400 0.40, Dr5300 99.60.
[$adjLines,$adjDef]=yamanBuildPurchaseCardEditAdjustmentLines(['1400'=>1,'2400'=>2,'5300'=>3,'4900'=>4,'paying'=>5],100.40,0.40,0.40,100.0,100.0);
$sum=0; foreach($adjLines as $l) $sum += $l['type']==='debit'?$l['amount']:-$l['amount'];
if (abs($sum)>0.001 || abs($adjDef)>0.001) { fwrite(STDERR,"edit adjustment unbalanced\n"); exit(1); }
echo "round3 edit adjustment ok\n";
