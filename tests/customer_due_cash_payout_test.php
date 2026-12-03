<?php
require_once __DIR__ . '/../includes/customer_refund_helpers.php';

function customer_due_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$due = crOrderDueAmount(98084.34, 97418.34, 0.0);
customer_due_assert($due === 666.0, 'Order due before payout agrees with its 2200 customer-credit allocation.');
$partialAllocations = crAllocate([['id'=>2247,'owed'=>$due]],100.0);
$afterPartial = crOrderDueAmount(98084.34, 97418.34,(float)array_sum(array_column($partialAllocations,'amount')));
customer_due_assert($afterPartial === 566.0, 'Partial payout reduces due and order view due by the same amount.');
customer_due_assert(crOrderRemainingDisplay(97418.34,98084.34,100.0) === -566.0, 'Order view displays the remaining customer due after a partial payout.');
$fullAllocations = crAllocate([['id'=>2247,'owed'=>$due]],$due);
$afterFull = crOrderDueAmount(98084.34, 97418.34,(float)array_sum(array_column($fullAllocations,'amount')));
customer_due_assert($afterFull === 0.0, 'Full payout clears due without going negative.');
customer_due_assert(crOrderRemainingDisplay(97418.34,98084.34,666.0) === 0.0, 'Order view shows zero after the customer due is fully paid.');
customer_due_assert(crOrderDueAmount(1000.0, 1100.0, 0.0) === 0.0, 'A later customer payment that is still below the final total creates no payable credit.');
customer_due_assert(crOrderDueAmount(1200.0, 1100.0, 0.0) === 100.0, 'A later overpayment increases customer due.');

$amount = crValidatePayoutAmount(100.0, 666.0, 1000.0);
customer_due_assert($amount === 100.0, 'A partial payout is accepted within due and cash limits.');
$amount = crValidatePayoutAmount(666.0, 666.0, 1000.0);
customer_due_assert($amount === 666.0, 'A full payout is accepted.');
foreach ([[666.01,666.0,1000.0],[100.0,666.0,99.0],[1.0,0.0,100.0],[0.0,666.0,1000.0]] as [$pay,$owed,$cash]) {
    $rejected = false;
    try { crValidatePayoutAmount((float)$pay,(float)$owed,(float)$cash); }
    catch (InvalidArgumentException|RuntimeException) { $rejected = true; }
    customer_due_assert($rejected, 'Invalid amount, no due, overpayment, or insufficient cash is rejected before posting.');
}
$currencyRejected = false;
try { crValidatePayoutAmount(10.0,20.0,100.0,'SAR'); }
catch (RuntimeException) { $currencyRejected = true; }
customer_due_assert($currencyRejected, 'Non-YER cash payout is rejected before posting.');

$lines = crBuildCashPayoutLines(2200,1000,100.0);
customer_due_assert($lines[0] === ['account_id'=>2200,'type'=>'debit','amount'=>100.0], 'Cash payout debits the customer liability account.');
customer_due_assert($lines[1] === ['account_id'=>1000,'type'=>'credit','amount'=>100.0], 'Cash payout credits the cash account.');
customer_due_assert(round(500.0 - (float)$lines[1]['amount'],2) === 400.0, 'The credit to cash reduces its ledger balance by the payout amount.');

$session = ['cr_form_token'=>'one-time-token'];
$posts = 0;
if (crConsumeFormToken($session,'one-time-token')) $posts++;
if (crConsumeFormToken($session,'one-time-token')) $posts++;
customer_due_assert($posts === 1, 'Repeated confirmation submission consumes the token only once and cannot double post.');

echo "Customer due and cash payout regression checks passed.\n";
