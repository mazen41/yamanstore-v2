-- Currency tags must match the YER amounts actually posted in the journal.
-- 2400 (deferred purchase-card rewards) was tagged SAR; amounts are YER.
UPDATE accounts SET currency = 'YER' WHERE code = '2400' AND UPPER(COALESCE(currency, '')) <> 'YER';
-- Any other chart account carrying journal lines: journal is YER base.
UPDATE accounts a SET a.currency = 'YER'
WHERE UPPER(COALESCE(a.currency, '')) NOT IN ('', 'YER')
  AND EXISTS (SELECT 1 FROM journal_entry_items jei WHERE jei.account_id = a.id);
