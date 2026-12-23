<?php
// Static regression checks for manual-total editing on order edit (P1-2).
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');

function manual_edit_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Changing a component (e.g. automatic discount 55,000 -> 0) reconciles the
// manual total instead of leaving a stale total the validator rejects.
manual_edit_assert(str_contains($edit, 'function reconcileManualTotals(changedId)'), 'Manual totals must reconcile on component change.');
manual_edit_assert(str_contains($edit, "reconcileManualTotals(f.id)"), 'Summary fields must route through reconciliation.');
manual_edit_assert(str_contains($edit, 'id="manualTotalsWarning"'), 'A visible mismatch warning slot must exist.');
// Validator messages name both disagreeing numbers.
manual_edit_assert(str_contains($edit, 'إجمالي الطلب اليدوي بعد الخصم (%s ريال) لا يطابق المحسوب'), 'PHP validator must show the typed and calculated totals.');
manual_edit_assert(str_contains($edit, 'الإجمالي النهائي اليدوي (%s ريال)'), 'Final-total validator must show both numbers.');
manual_edit_assert(str_contains($edit, 'str_starts_with($e->getMessage(), $knownPrefix)'), 'Numbered validation messages must reach the user.');

echo "Order edit manual-total reconciliation checks passed.\n";
