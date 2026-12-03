<?php
// includes/customer_refund_save.php (P8) - the one place that pays a customer.
// Everything happens in ONE transaction. Any error rolls back all of it.

require_once __DIR__ . '/accounting_functions.php';
require_once __DIR__ . '/account_helpers.php';
require_once __DIR__ . '/customer_refund_helpers.php';

/**
 * Pays $amount to customer $customer_id from bank $bank_id.
 * Returns the new refund id. Throws Exception with an Arabic message on refusal.
 */
function crSavePayout(PDO $db, int $bank_id, int $customer_id, float $amount, string $note, int $user_id): int
{
    if (!is_finite($amount) || $amount <= 0) throw new Exception('المبلغ يجب أن يكون أكبر من صفر.');
    $amount = round($amount, 3);

    $db->beginTransaction();
    try {
        // 1) Lock the bank row and read its balance.
        $st = $db->prepare("SELECT id, account_name, current_balance, currency FROM bank_accounts WHERE id = ? AND is_active = 1 FOR UPDATE");
        $st->execute([$bank_id]);
        $bank = $st->fetch(PDO::FETCH_ASSOC);
        if (!$bank) {
            throw new Exception('الحساب البنكي غير موجود.');
        }
        if (strtoupper((string)($bank['currency'] ?: 'YER')) !== 'YER') throw new Exception('رد مستحقات العملاء متاح حالياً من حساب بنكي بالريال اليمني فقط.');
        $bank_before = (float)$bank['current_balance'];
        $bank_chart_id = resolveBankChartAccountId($db, $bank_id);
        if (get_account_type($db, $bank_chart_id) !== 'asset') throw new Exception('الحساب البنكي غير مربوط بحساب أصل نشط.');
        $bank_ledger_before = getChartAccountBalance($db, $bank_chart_id, 'asset');

        // 2) Lock the owed orders of this customer and check the amount.
        $owed = crOwedOrders($db, $customer_id, true);
        $total_owed = 0.0;
        foreach ($owed as $o) $total_owed += (float)$o['owed'];
        $total_owed = round($total_owed, 3);

        if ($total_owed <= CR_THRESHOLD) {
            throw new Exception('لا توجد مبالغ مستحقة لهذا العميل.');
        }
        if ($amount > $total_owed + 0.0005) {
            throw new Exception('المبلغ أكبر من المستحق للعميل (' . number_format($total_owed, 3) . ').');
        }
        if ($amount > $bank_before + 0.0005 || $amount > $bank_ledger_before + 0.0005) {
            throw new Exception('الرصيد البنكي المسجل في الدليل أو كشف البنك غير كافٍ.');
        }

        // 3) Refund header (refund_number is unique, a second save with the same number fails).
        $refund_number = 'CR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $st = $db->prepare("INSERT INTO customer_refunds
            (refund_number, customer_id, bank_account_id, amount, refund_date, note, created_by)
            VALUES (?, ?, ?, ?, CURDATE(), ?, ?)");
        $st->execute([$refund_number, $customer_id, $bank_id, $amount, $note, $user_id]);
        $refund_id = (int)$db->lastInsertId();

        // 4) Allocations, oldest order first.
        $alloc = crAllocate($owed, $amount);
        $sum_alloc = 0.0;
        $st = $db->prepare("INSERT INTO customer_refund_allocations (refund_id, order_id, amount) VALUES (?, ?, ?)");
        foreach ($alloc as $a) {
            $st->execute([$refund_id, $a['order_id'], $a['amount']]);
            $sum_alloc += $a['amount'];
        }
        if (abs($sum_alloc - $amount) > 0.0005) {
            throw new Exception('خطأ في توزيع المبلغ على الطلبات.');
        }

        // 5) Deduct from the bank, only if the balance still covers it.
        $st = $db->prepare("UPDATE bank_accounts SET current_balance = current_balance - ?, updated_at = NOW()
                            WHERE id = ? AND current_balance >= ?");
        $st->execute([$amount, $bank_id, $amount]);
        if ($st->rowCount() !== 1) {
            throw new Exception('الرصيد البنكي تغيّر ولم يعد كافياً. لم يتم الحفظ.');
        }
        $bank_after = round($bank_before - $amount, 3);

        // 6) Bank ledger row.
        $desc = 'دفع مستحقات عميل #' . $refund_id;
        $st = $db->prepare("INSERT INTO bank_account_transactions
            (account_id, transaction_type, amount, balance_before, balance_after, description, created_by)
            VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)");
        $st->execute([$bank_id, $amount, $bank_before, $bank_after, $desc, $user_id]);
        $bank_tx_id = (int)$db->lastInsertId();

        // 7) Balanced journal entry: Dr 2200 (we owe less), Cr bank's chart account.
        $acc_2200 = (int)(get_accounting_setting($db, 'default_customer_deposit_liability_id') ?: 0);
        if (!$acc_2200 || get_account_type($db, $acc_2200) !== 'liability') throw new Exception('اربط حساب التزامات مستحقات العملاء قبل تسجيل الرد.');
        $je_id = create_journal_entry(
            $db,
            date('Y-m-d'),
            $desc,
            [
                ['account_id' => $acc_2200, 'type' => 'debit', 'amount' => $amount],
                ['account_id' => $bank_chart_id, 'type' => 'credit', 'amount' => $amount],
            ],
            'customer_refund',
            $refund_id,
            $user_id
        );

        // 8) Link the rows together.
        $db->prepare("UPDATE customer_refunds SET bank_transaction_id = ?, journal_entry_id = ? WHERE id = ?")
           ->execute([$bank_tx_id, $je_id, $refund_id]);

        $db->commit();
        return $refund_id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Pays the customer's due directly from chart account 1000, with allocations and journal in one transaction. */
function crSaveCashPayout(PDO $db, int $cash_account_id, int $customer_id, float $amount, string $note, int $user_id): int
{
    if (!is_finite($amount) || $amount <= 0) throw new Exception('المبلغ يجب أن يكون أكبر من صفر.');
    if ($customer_id <= 0 || $user_id <= 0) throw new Exception('اختر عميلاً ومستخدماً صالحين لإتمام الدفع.');
    $db->beginTransaction();
    try {
        $cashStmt = $db->prepare("SELECT id,code,name,type,currency,is_active FROM accounts WHERE id=? FOR UPDATE");
        $cashStmt->execute([$cash_account_id]);
        $cash = $cashStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cash || !(int)$cash['is_active'] || $cash['type'] !== 'asset' || normalizeArabicDigits($cash['code']) !== '1000') {
            throw new RuntimeException('حساب الصندوق النشط 1000 غير موجود أو غير مضبوط.');
        }
        $cashCurrency = strtoupper(trim((string)($cash['currency'] ?? '')));
        if ($cashCurrency === '') $cashCurrency = 'YER';
        if ($cashCurrency !== 'YER') throw new RuntimeException('عملة حساب الصندوق يجب أن تكون YER (ريال يمني).');

        $customerLock = $db->prepare('SELECT id,name FROM customers WHERE id=? FOR UPDATE');
        $customerLock->execute([$customer_id]);
        $customer = $customerLock->fetch(PDO::FETCH_ASSOC);
        if (!$customer) throw new RuntimeException('العميل غير موجود.');
        $owed = crOwedOrders($db, $customer_id, true);
        $totalDue = round(array_sum(array_map(static fn(array $row): float => (float)$row['owed'], $owed)), 3);
        $cashBalance = round(getChartAccountBalance($db, $cash_account_id, 'asset'), 2);
        $amount = crValidatePayoutAmount($amount, $totalDue, $cashBalance, $cashCurrency);
        $allocations = crAllocate($owed, $amount);
        $allocatedTotal = round(array_sum(array_column($allocations, 'amount')), 3);
        if (abs($allocatedTotal - $amount) > 0.0005) throw new RuntimeException('تعذر توزيع مبلغ الدفع على مستحقات العميل.');

        $liabilityId = (int)(get_accounting_setting($db, 'default_customer_deposit_liability_id') ?: 0);
        if (!$liabilityId || get_account_type($db, $liabilityId) !== 'liability') throw new RuntimeException('اربط حساب التزامات مستحقات العملاء قبل تسجيل الدفع.');
        $description = 'دفع مستحقات العميل ' . $customer['name'] . ' بمبلغ ' . number_format($amount, 3, '.', ',') . ' ريال يمني نقداً';
        if (trim($note) !== '') $description .= ' — ' . mb_substr(trim($note), 0, 150, 'UTF-8');
        $refundNumber = 'CR-CASH-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $refundStmt = $db->prepare("INSERT INTO customer_refunds (refund_number,customer_id,bank_account_id,cash_account_id,amount,refund_date,note,created_by) VALUES (?, ?, NULL, ?, ?, CURDATE(), ?, ?)");
        $refundStmt->execute([$refundNumber,$customer_id,$cash_account_id,$amount,$note,$user_id]);
        $refundId = (int)$db->lastInsertId();
        $allocationStmt = $db->prepare('INSERT INTO customer_refund_allocations (refund_id,order_id,amount) VALUES (?,?,?)');
        foreach ($allocations as $allocation) $allocationStmt->execute([$refundId,$allocation['order_id'],$allocation['amount']]);

        $entryId = create_journal_entry($db, date('Y-m-d'), $description,
            crBuildCashPayoutLines($liabilityId, $cash_account_id, $amount), 'cash_customer_refund', $refundId, $user_id);
        $db->prepare('UPDATE customer_refunds SET journal_entry_id=? WHERE id=?')->execute([$entryId,$refundId]);
        $db->commit();
        return $refundId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
