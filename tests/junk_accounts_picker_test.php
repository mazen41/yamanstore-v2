<?php
// Static regression checks for junk accounts in pickers (P2-2).
$helpers = file_get_contents(__DIR__ . '/../includes/account_helpers.php');
$opening = file_get_contents(__DIR__ . '/../modules/accounting/opening_balance.php');
$migration = file_get_contents(__DIR__ . '/../database/migrations/2026_12_23_deactivate_junk_accounts.sql');

function junk_accounts_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Every picker source hides inactive accounts.
junk_accounts_assert(str_contains($helpers, 'WHERE a.is_active = 1'), 'getAccountsForSelect must hide inactive accounts.');
junk_accounts_assert(str_contains($opening, 'WHERE is_active=1'), 'Opening-balance picker must hide inactive accounts.');
// The junk rows are deactivated, never deleted, and only at zero balance.
junk_accounts_assert(str_contains($migration, 'SET a.is_active = 0'), 'Migration must deactivate, not delete.');
junk_accounts_assert(!str_contains(strtoupper($migration), 'DELETE FROM'), 'Migration must not delete accounts.');
junk_accounts_assert(str_contains($migration, "(50, '1'), (51, '101'), (53, '1000004')"), 'Migration must target only the three junk accounts.');

echo "Junk-account picker checks passed.\n";
