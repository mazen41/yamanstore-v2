<?php
/** Prepare balance-sheet opening lines and the automatic equity balancing line. */
function yaman_prepare_opening_balance_items(PDO $db, array $lines, int $openingEquityId): array
{
    if ($openingEquityId < 1) {
        throw new RuntimeException('حدد حساب حقوق الملكية للأرصدة الافتتاحية أولاً.');
    }

    $accountIds = [];
    $requested = [];
    foreach ($lines as $line) {
        if (!is_array($line)) throw new RuntimeException('بيانات أحد أسطر الرصيد الافتتاحي غير صالحة.');
        $rawId = trim((string)($line['account_id'] ?? ''));
        $rawAmount = trim((string)($line['amount'] ?? ''));
        if ($rawId === '' && $rawAmount === '') continue;
        if ($rawId === '') throw new RuntimeException('اختر حساباً لكل مبلغ مدخل.');
        $accountId = filter_var($rawId, FILTER_VALIDATE_INT);
        if (!$accountId || $accountId < 1 || $accountId === $openingEquityId) {
            throw new RuntimeException('اختر حساباً صالحاً غير حساب الموازنة التلقائي.');
        }
        if (isset($requested[$accountId])) throw new RuntimeException('لا تكرر الحساب في أكثر من سطر واحد.');
        if ($rawAmount === '') throw new RuntimeException('أدخل المبلغ للحساب المختار أو اترك السطر فارغاً.');
        $amount = filter_var($rawAmount, FILTER_VALIDATE_FLOAT);
        if ($amount === false || !is_finite((float)$amount) || (float)$amount < 0) {
            throw new RuntimeException('أدخل مبلغاً صحيحاً غير سالب.');
        }
        if ((float)$amount === 0.0) continue;
        $amount = round((float)$amount, 2);
        if ($amount <= 0) continue;
        $requested[$accountId] = $amount;
        $accountIds[] = $accountId;
    }
    if (!$requested) throw new RuntimeException('أدخل سطراً واحداً على الأقل لحساب له رصيد افتتاحي.');

    $allIds = array_merge($accountIds, [$openingEquityId]);
    $marks = implode(',', array_fill(0, count($allIds), '?'));
    $stmt = $db->prepare("SELECT id, name, type, is_active FROM accounts WHERE id IN ($marks)");
    $stmt->execute($allIds);
    $accounts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $account) $accounts[(int)$account['id']] = $account;
    $equity = $accounts[$openingEquityId] ?? null;
    if (!$equity || !(int)$equity['is_active'] || $equity['type'] !== 'equity') {
        throw new RuntimeException('حساب حقوق الملكية المحدد للأرصدة الافتتاحية غير صالح.');
    }

    $items = [];
    $debits = 0.0;
    $credits = 0.0;
    $hasNonBalancingAccount = false;
    foreach ($requested as $accountId => $amount) {
        $account = $accounts[$accountId] ?? null;
        if (!$account || !(int)$account['is_active'] || !in_array($account['type'], ['asset', 'liability', 'equity'], true)) {
            throw new RuntimeException('اختر حساب أصل أو التزام أو حقوق ملكية نشطاً.');
        }
        $side = $account['type'] === 'asset' ? 'debit' : 'credit';
        $items[] = ['account_id' => $accountId, 'type' => $side, 'amount' => $amount];
        if ($side === 'debit') $debits += $amount; else $credits += $amount;
        if ($accountId !== $openingEquityId) $hasNonBalancingAccount = true;
    }
    if (!$hasNonBalancingAccount) throw new RuntimeException('أدخل رصيد حساب واحد على الأقل بجانب حساب حقوق الملكية المستخدم للموازنة.');

    $difference = round($debits - $credits, 2);
    if ($difference > 0) {
        $items[] = ['account_id' => $openingEquityId, 'type' => 'credit', 'amount' => $difference];
        $credits += $difference;
    } elseif ($difference < 0) {
        $items[] = ['account_id' => $openingEquityId, 'type' => 'debit', 'amount' => abs($difference)];
        $debits += abs($difference);
    }

    return [
        'items' => $items,
        'debit_total' => round($debits, 2),
        'credit_total' => round($credits, 2),
        'equity_name' => $equity['name'],
    ];
}
