<?php
require_once __DIR__ . '/../includes/account_helpers.php';

function transfer_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function transfer_test_lines(int $fromId, string $fromNature, int $toId, string $toNature, float $amount, float $balance): array
{
    $lines = yamanBuildUniversalTransferJournalLines($fromId, $fromNature, $toId, $toNature, $amount, $balance);
    transfer_test_assert(count($lines) === 2, 'Transfer has exactly two journal lines.');
    transfer_test_assert($lines[0]['type'] === 'debit' && $lines[0]['account_id'] === $toId, 'Target is debited.');
    transfer_test_assert($lines[1]['type'] === 'credit' && $lines[1]['account_id'] === $fromId, 'Source is credited.');
    transfer_test_assert(round((float)$lines[0]['amount'], 2) === round((float)$lines[1]['amount'], 2), 'Transfer is balanced to cents.');
    return $lines;
}

// Liability borrowing: Dr bank, Cr liability. No pre-existing liability balance is required.
transfer_test_lines(20, 'liability', 1, 'asset', 125.50, 0.00);

// Supplier payment: Dr liability, Cr bank, with source asset funds validation.
transfer_test_lines(1, 'asset', 20, 'liability', 75.25, 500.00);

// Bank-to-bank: Dr receiving bank, Cr sending bank.
transfer_test_lines(2, 'asset', 3, 'asset', 40.00, 100.00);

// Asset source with insufficient funds must be rejected.
$rejected = false;
try {
    yamanBuildUniversalTransferJournalLines(1, 'asset', 20, 'liability', 75.25, 75.24);
} catch (RuntimeException $e) {
    $rejected = str_contains($e->getMessage(), 'الرصيد في الحساب المصدر غير كافٍ');
}
transfer_test_assert($rejected, 'Insufficient asset source is rejected.');

echo "Universal-transfer accounting regression checks passed.\n";
