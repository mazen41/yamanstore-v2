<?php
require_once __DIR__ . '/../includes/order_approval_journal.php';

function approval_journal_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function approval_journal_totals(array $items): array
{
    $debits = 0.0;
    $credits = 0.0;
    foreach ($items as $item) {
        if ($item['type'] === 'debit') $debits += (float)$item['amount'];
        else $credits += (float)$item['amount'];
    }
    return [round($debits, 2), round($credits, 2)];
}

$cash = yaman_build_order_approval_journal_items(
    ['receivable' => 1200, 'sales' => 3000, 'discount' => 0, 'shipping' => 0, 'tax' => 0, 'payment' => 1000],
    ['final' => 13330.80, 'paid' => 3500, 'discount' => 0, 'subtotal' => 13330.80, 'shipping' => 0, 'tax' => 0]
);
approval_journal_assert($cash[0]['account_id'] === 1000 && $cash[0]['type'] === 'debit' && $cash[0]['amount'] === 3500.0, 'Cash is debited for the payment.');
approval_journal_assert($cash[1]['account_id'] === 1200 && $cash[1]['amount'] === 9830.8, 'Receivables are debited for the unpaid remainder.');
approval_journal_assert(approval_journal_totals($cash) === [13330.8, 13330.8], 'The cash approval journal balances to the order total.');

$transfer = yaman_build_order_approval_journal_items(
    ['receivable' => 1200, 'sales' => 3000, 'discount' => 0, 'shipping' => 0, 'tax' => 0, 'payment' => 1204],
    ['final' => 500, 'paid' => 200, 'discount' => 0, 'subtotal' => 500, 'shipping' => 0, 'tax' => 0]
);
approval_journal_assert($transfer[0]['account_id'] === 1204 && $transfer[0]['amount'] === 200.0, 'The selected bank chart account is debited for a transfer.');
approval_journal_assert($transfer[1]['account_id'] === 1200 && $transfer[1]['amount'] === 300.0, 'Transfer approval leaves only the unpaid receivable.');
approval_journal_assert(approval_journal_totals($transfer) === [500.0, 500.0], 'The transfer approval journal balances to the order total.');

$unpaid = yaman_build_order_approval_journal_items(
    ['receivable' => 1200, 'sales' => 3000, 'discount' => 0, 'shipping' => 0, 'tax' => 0],
    ['final' => 750, 'paid' => 0, 'discount' => 0, 'subtotal' => 750, 'shipping' => 0, 'tax' => 0]
);
approval_journal_assert(approval_journal_totals($unpaid) === [750.0, 750.0], 'An unpaid approval remains balanced.');

echo "Portal order approval journal regression checks passed.\n";
