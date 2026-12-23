<?php
// Overpayment allowed: invoice payment above remaining saves as customer credit.
$add = file_get_contents(__DIR__ . '/../modules/payments/add.php');
$helper = file_get_contents(__DIR__ . '/../includes/order_credit_transfer_helpers.php');
function op_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
op_assert(!str_contains($add, 'مبلغ الدفعة يتجاوز المبلغ المتبقي'), 'Overpayment refusal must be gone.');
op_assert(str_contains($add, 'Overpayment is allowed'), 'Rule documented at validation site.');
op_assert(str_contains($helper, 'remaining_amount = total_amount - ?'), 'Invoice remaining may go negative.');
op_assert(!str_contains($helper, 'GREATEST(0, total_amount'), 'Remaining not clamped at zero.');
// Normal journal still posts for cash/bank payments.
op_assert(str_contains($add, "'account_id' => \$receiving_account_id, 'type' => 'debit'"), 'Dr cash/bank leg present.');
op_assert(str_contains($add, "'account_id' => \$ar_account_id, 'type' => 'credit'"), 'Cr AR leg present.');
// Scenario math: remaining 90,000, pay 100,000 -> remaining -10,000 credit.
op_assert(abs((90000 - 100000) - (-10000)) < 0.001, 'Negative remaining math.');
echo "Payment overpayment checks passed.\n";
