<?php
// Static regression checks for the cash deposit modal submit path (P0-2).
// The endpoint is modules/financial/cash.php itself (POST, action=cash_deposit),
// posting through yamanPostCashBoxAdjustment() in includes/account_helpers.php.
$cash = file_get_contents(__DIR__ . '/../modules/financial/cash.php');

function cash_modal_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

cash_modal_assert(str_contains($cash, "yamanPostCashBoxAdjustment(\$db, (float)\$amount, \$action"), 'Deposit must post through the balanced cash-box helper.');
// The modal is the confirmation: no native confirm gate that can silently
// swallow the submit and leave the modal sitting there with no message.
$start = strpos($cash, 'function confirmCashMovement()');
$end = strpos($cash, "document.addEventListener('keydown'", $start);
$confirmFn = substr($cash, $start, $end - $start);
cash_modal_assert(!str_contains($confirmFn, 'window.confirm'), 'Deposit submit must not be gated on window.confirm.');
cash_modal_assert(str_contains($confirmFn, 'cashMovementFail'), 'Validation failures must show an inline message in the modal.');
cash_modal_assert(str_contains($cash, 'id="cashMovementError"'), 'Modal must contain the inline error slot.');
// Amounts typed as 100,000 must not be silently dropped by a number input.
cash_modal_assert(str_contains($cash, 'type="text" id="cashAmount"'), 'Amount input must accept thousand separators.');
cash_modal_assert(str_contains($cash, 'normalizeArabicDigits(trim((string)$rawAmount))'), 'Server must normalize Arabic digits / separators in the amount.');
// Server failures redirect back with a visible flash message.
cash_modal_assert(str_contains($cash, "\$_SESSION['cash_movement_error'] = \$e->getMessage();"), 'Deposit failure must surface as a visible message.');

echo "Cash deposit modal submit-path checks passed.\n";
