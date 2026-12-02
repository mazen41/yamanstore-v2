<?php
/** Accounting readiness gate shared by page navigation and journal posting. */

function yaman_accounting_setup_status(PDO $db): array
{
    $required = [
        'default_cash_account_id' => ['asset'],
        'default_accounts_receivable_id' => ['asset'],
        'default_sales_revenue_id' => ['revenue'],
        'default_shipping_revenue_id' => ['revenue'],
        'default_sales_discount_id' => ['contra_revenue', 'expense'],
        'default_purchases_account_id' => ['asset', 'expense'],
        'default_accounts_payable_id' => ['liability'],
        'default_shipping_expense_id' => ['expense'],
        'default_shipping_expense_account_id' => ['expense'],
        'default_shipping_payment_account_id' => ['asset'],
        'default_purchase_card_asset_id' => ['asset'],
        'default_customer_deposit_liability_id' => ['liability'],
        'default_owner_equity_id' => ['equity'],
        'default_retained_earnings_id' => ['equity'],
    ];
    $missing = [];
    $mapping = $db->query('SELECT setting_key, setting_value FROM accounting_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $accountStmt = $db->prepare('SELECT type, is_active FROM accounts WHERE id = ?');
    foreach ($required as $key => $types) {
        $id = filter_var($mapping[$key] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) { $missing[] = $key; continue; }
        $accountStmt->execute([$id]);
        $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
        if (!$account || !(int)$account['is_active'] || !in_array($account['type'], $types, true)) $missing[] = $key;
    }

    $equityId = filter_var($mapping['default_owner_equity_id'] ?? null, FILTER_VALIDATE_INT);
    $hasCapitalEntry = false;
    if ($equityId && !in_array('default_owner_equity_id', $missing, true)) {
        $capital = $db->prepare("SELECT COUNT(*) FROM journal_entries je WHERE COALESCE(je.source_module,'') IN ('opening_balance','bank_opening','bank_opening_balance')
            AND EXISTS (SELECT 1 FROM journal_entry_items ci WHERE ci.entry_id=je.id AND ci.account_id=? AND ci.type='credit' AND ci.amount>0)
            AND EXISTS (SELECT 1 FROM journal_entry_items di JOIN accounts da ON da.id=di.account_id AND da.type='asset' WHERE di.entry_id=je.id AND di.type='debit' AND di.amount>0)
            AND ABS((SELECT COALESCE(SUM(amount),0) FROM journal_entry_items WHERE entry_id=je.id AND type='debit')-(SELECT COALESCE(SUM(amount),0) FROM journal_entry_items WHERE entry_id=je.id AND type='credit'))<=0.01");
        $capital->execute([$equityId]);
        $hasCapitalEntry = (int)$capital->fetchColumn() > 0;
    }
    if (!$hasCapitalEntry) $missing[] = 'capital_entry';

    return ['ready' => !$missing, 'missing' => $missing];
}

function yaman_require_accounting_setup(PDO $db): void
{
    $status = yaman_accounting_setup_status($db);
    if (!$status['ready']) {
        throw new RuntimeException('لا يمكن إجراء المعاملة قبل إكمال إعداد المحاسبة ورأس المال. افتح إعدادات الحسابات وأدخل قيد رأس المال/الأرصدة الافتتاحية أولاً.');
    }
}

function yaman_setup_gate_response(PDO $db, bool $json = false): void
{
    $status = yaman_accounting_setup_status($db);
    if ($status['ready']) return;
    http_response_code(423);
    $message = 'تم إيقاف المعاملة. أكمل إعداد الحسابات وسجّل رأس المال أو الأرصدة الافتتاحية أولاً من صفحة إكمال إعداد المحاسبة.';
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success'=>false,'message'=>$message,'setup_url'=>'/modules/accounting/setup.php'], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<main dir="rtl" style="max-width:720px;margin:4rem auto;padding:2rem;font-family:sans-serif;background:#fff7ed;color:#7c2d12;border:1px solid #fdba74;border-radius:12px"><h1>المحاسبة غير مهيأة</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><a href="' . htmlspecialchars(function_exists('yaman_app_path') ? yaman_app_path('/modules/accounting/setup.php') : '/modules/accounting/setup.php', ENT_QUOTES, 'UTF-8') . '">فتح إعداد المحاسبة</a></main>';
    }
    exit;
}
