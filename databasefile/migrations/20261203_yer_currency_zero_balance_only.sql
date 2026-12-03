-- Normalize only empty, unused legacy currency rows to the system currency.
-- Non-zero balances or transaction history are intentionally left untouched.
START TRANSACTION;

SELECT id, code, name, currency, initial_balance, current_balance
FROM accounts
WHERE COALESCE(NULLIF(UPPER(TRIM(currency)), ''), '') <> 'YER'
ORDER BY id;

SELECT id, bank_name, account_name, currency, initial_balance, current_balance, is_active
FROM bank_accounts
WHERE COALESCE(NULLIF(UPPER(TRIM(currency)), ''), '') <> 'YER'
ORDER BY id;

UPDATE accounts a
SET a.currency = 'YER'
WHERE COALESCE(NULLIF(UPPER(TRIM(a.currency)), ''), '') <> 'YER'
  AND COALESCE(a.initial_balance, 0) = 0
  AND COALESCE(a.current_balance, 0) = 0
  AND NOT EXISTS (
      SELECT 1 FROM journal_entry_items jei
      WHERE jei.account_id = a.id AND ABS(jei.amount) > 0.000001
  );

UPDATE bank_accounts b
SET b.currency = 'YER'
WHERE COALESCE(NULLIF(UPPER(TRIM(b.currency)), ''), '') <> 'YER'
  AND COALESCE(b.initial_balance, 0) = 0
  AND COALESCE(b.current_balance, 0) = 0
  AND NOT EXISTS (
      SELECT 1 FROM bank_account_transactions bat
      WHERE bat.account_id = b.id AND ABS(bat.amount) > 0.000001
  )
  AND NOT EXISTS (
      SELECT 1 FROM customer_payments cp
      WHERE cp.bank_account_id = b.id AND ABS(cp.amount) > 0.000001
  )
  AND NOT EXISTS (
      SELECT 1 FROM expenses e
      WHERE e.bank_account_id = b.id AND ABS(e.amount) > 0.000001
  );

SELECT id, code, name, currency, initial_balance, current_balance
FROM accounts
WHERE COALESCE(NULLIF(UPPER(TRIM(currency)), ''), '') <> 'YER'
ORDER BY id;

SELECT id, bank_name, account_name, currency, initial_balance, current_balance, is_active
FROM bank_accounts
WHERE COALESCE(NULLIF(UPPER(TRIM(currency)), ''), '') <> 'YER'
ORDER BY id;

COMMIT;
