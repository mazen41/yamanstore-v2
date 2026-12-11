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

echo "Purchase card deferred discount checks passed.\n";
