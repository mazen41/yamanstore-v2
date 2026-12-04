<?php

function yaman_build_order_approval_journal_items(array $accounts, array $amounts): array
{
    $paid = round((float)($amounts['paid'] ?? 0), 2);
    $final = round((float)($amounts['final'] ?? 0), 2);
    if ($paid < 0 || $final < 0 || $paid > $final + 0.009) {
        throw new InvalidArgumentException('مبالغ قيد الطلب غير صالحة.');
    }
    $items = [];
    if ($paid > 0) {
        $paymentAccountId = (int)($accounts['payment'] ?? 0);
        if ($paymentAccountId < 1) throw new InvalidArgumentException('حساب استلام الدفعة غير مضبوط.');
        $items[] = ['account_id' => $paymentAccountId, 'type' => 'debit', 'amount' => $paid];
    }
    $receivable = round(max(0, $final - $paid), 2);
    if ($receivable > 0) {
        $receivableAccountId = (int)($accounts['receivable'] ?? 0);
        if ($receivableAccountId < 1) throw new InvalidArgumentException('حساب العملاء غير مضبوط.');
        $items[] = ['account_id' => $receivableAccountId, 'type' => 'debit', 'amount' => $receivable];
    }
    $discount = round((float)($amounts['discount'] ?? 0), 2);
    if ($discount > 0) {
        $discountAccountId = (int)($accounts['discount'] ?? 0);
        if ($discountAccountId < 1) throw new InvalidArgumentException('حساب الخصومات غير مضبوط.');
        $items[] = ['account_id' => $discountAccountId, 'type' => 'debit', 'amount' => $discount];
    }
    $items[] = ['account_id' => (int)($accounts['sales'] ?? 0), 'type' => 'credit', 'amount' => round((float)($amounts['subtotal'] ?? 0), 2)];
    $shipping = round((float)($amounts['shipping'] ?? 0), 2);
    if ($shipping > 0) $items[] = ['account_id' => (int)($accounts['shipping'] ?? 0), 'type' => 'credit', 'amount' => $shipping];
    $tax = round((float)($amounts['tax'] ?? 0), 2);
    if ($tax > 0) $items[] = ['account_id' => (int)($accounts['tax'] ?? 0), 'type' => 'credit', 'amount' => $tax];

    $debits = 0.0;
    $credits = 0.0;
    foreach ($items as $item) {
        if ((int)$item['account_id'] < 1 || !is_finite((float)$item['amount']) || (float)$item['amount'] < 0) {
            throw new InvalidArgumentException('حساب أو مبلغ قيد الطلب غير صالح.');
        }
        if ($item['type'] === 'debit') $debits += (float)$item['amount'];
        else $credits += (float)$item['amount'];
    }
    if (abs(round($debits - $credits, 2)) > 0.009) {
        throw new InvalidArgumentException('إجمالي قيد الطلب لا يتوازن مع قيم الطلب.');
    }
    return $items;
}
