-- Rollback for 2026_12_23_deactivate_junk_accounts.sql (P2-2).
UPDATE accounts
SET is_active = 1
WHERE (id, code) IN ((50, '1'), (51, '101'), (53, '1000004'));
