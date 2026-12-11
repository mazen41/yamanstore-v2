<?php
require_once __DIR__ . '/../includes/order_accounting_helpers.php';

function order_accounting_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

order_accounting_assert(yaman_order_remaining(['status'=>'new','final_amount'=>1000,'paid_amount'=>250])===750.0,'Open order remaining must be final less paid.');
order_accounting_assert(yaman_order_remaining(['status'=>'cancelled','final_amount'=>1000,'paid_amount'=>0])===0.0,'Cancelled order remaining must be zero.');
order_accounting_assert(yaman_order_remaining(['status'=>'ملغي','final_amount'=>1000,'paid_amount'=>0])===0.0,'Arabic cancelled status must also yield zero.');

echo "Order accounting helper checks passed.\n";
