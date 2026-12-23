-- ============================================================
-- P2-2: deactivate junk chart accounts that pollute every picker
-- Staging rows: id 50 "1 ديون", id 51 "101 ابي ديون", id 53 "1000004 اااا..."
-- Do NOT delete them: history and references stay intact. Inactive
-- accounts are already hidden by getAccountsForSelect() and by the
-- opening-balance picker (both filter is_active = 1).
-- Guarded by id + code and by a zero journal balance, so running this
-- on a database where those ids are real accounts changes nothing.
-- Safe to run more than once.
-- ============================================================

UPDATE accounts a
SET a.is_active = 0
WHERE (a.id, a.code) IN ((50, '1'), (51, '101'), (53, '1000004'))
  AND a.is_active = 1
  AND NOT EXISTS (
      SELECT 1
      FROM journal_entry_items jei
      WHERE jei.account_id = a.id
      GROUP BY jei.account_id
      HAVING ABS(SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END)) > 0.009
  );
