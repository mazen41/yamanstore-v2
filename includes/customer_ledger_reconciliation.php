<?php
function yaman_customer_ledger_reconciliation(PDO $db): array
{
    $setting = $db->prepare("SELECT setting_value FROM accounting_settings WHERE setting_key='default_accounts_receivable_id' LIMIT 1");
    $setting->execute();
    $accountId = (int)$setting->fetchColumn();
    if ($accountId <= 0) return ['available'=>false,'ledger'=>null,'subledger'=>null,'difference'=>null];
    $account = $db->prepare("SELECT id FROM accounts WHERE id=? AND type='asset' AND is_active=1");
    $account->execute([$accountId]);
    if (!$account->fetchColumn()) return ['available'=>false,'ledger'=>null,'subledger'=>null,'difference'=>null];
    $ledger = $db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id
        WHERE jei.account_id=? AND je.entry_date<=CURRENT_DATE()");
    $ledger->execute([$accountId]);
    $subledger = $db->query("SELECT COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','canceled','rejected') THEN final_amount-paid_amount ELSE 0 END),0) FROM customer_orders")->fetchColumn();
    $ledgerValue=(float)$ledger->fetchColumn(); $subledgerValue=(float)$subledger;
    return ['available'=>true,'ledger'=>$ledgerValue,'subledger'=>$subledgerValue,'difference'=>$ledgerValue-$subledgerValue];
}
