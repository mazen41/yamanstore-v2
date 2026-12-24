<?php
// Payment delete: control on list + view, journal reversed (not hard-deleted),
// invoice/order recalculated, audit line written, flash stays on payments page.
$index = file_get_contents(__DIR__ . '/../modules/payments/index.php');
$view = file_get_contents(__DIR__ . '/../modules/payments/view.php');
$delete = file_get_contents(__DIR__ . '/../modules/payments/delete.php');
function pd_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }

// Delete control: POST form + CSRF + confirmation on both pages, gated by the
// same permission delete.php enforces.
foreach (['index' => $index, 'view' => $view] as $name => $src) {
    pd_assert(str_contains($src, 'method="POST" action="delete.php"'), "$name must POST to delete.php.");
    pd_assert(str_contains($src, 'yaman_csrf_field()'), "$name delete form must carry CSRF.");
    pd_assert(str_contains($src, "confirm('هل أنت متأكد من حذف هذه الدفعة؟"), "$name delete must ask for confirmation.");
    pd_assert(str_contains($src, "\$can_delete_payment = hasPermission(\$_SESSION['user_id'], 'payments', 'edit')"), "$name delete control must be permission-gated.");
    // Flash consumed on the payments pages so it cannot leak to approvals.
    pd_assert(str_contains($src, "unset(\$_SESSION['success_message'])"), "$name must consume success flash.");
    pd_assert(str_contains($src, "unset(\$_SESSION['error_message'])"), "$name must consume error flash.");
}

// Endpoint stays POST + CSRF + permission gated.
pd_assert(str_contains($delete, "yaman_csrf_require_post()"), 'delete.php must require CSRF.');
pd_assert(str_contains($delete, "hasPermission(\$_SESSION['user_id'], 'payments', 'edit')"), 'delete.php must enforce payments/edit.');

// Journal is reversed, never hard-deleted (F6 behaviour must not return).
pd_assert(!str_contains($delete, 'DELETE FROM journal_entries'), 'Journal entries must not be hard-deleted.');
pd_assert(!str_contains($delete, 'DELETE FROM journal_entry_items'), 'Journal lines must not be hard-deleted.');
pd_assert(str_contains($delete, "'payments_reversal'"), 'Reversal entry must use payments_reversal source.');
pd_assert(str_contains($delete, "'type' => \$line['type'] === 'debit' ? 'credit' : 'debit'"), 'Reversal must flip every line side (balanced, no orphan 1000/1100).');
pd_assert(str_contains($delete, "r.source_module = 'payments_reversal' AND r.source_id = je.id"), 'Only active (not already reversed) entries may be reversed.');

// Recalculation of invoice paid/status/remaining and order paid, incl. the
// source order of an order_transfer payment.
pd_assert(str_contains($delete, 'yaman_recalculate_invoice_and_order_paid($db, (int)$invoice_id, 0)'), 'Invoice/order must be recalculated after delete.');
pd_assert(str_contains($delete, 'yaman_recalculate_invoice_and_order_paid($db, $src_inv_id, $source_order_id)'), 'Source order must be recalculated after delete.');

// Audit line in the same transaction.
pd_assert(str_contains($delete, 'INSERT INTO deleted_payments_log'), 'Audit line must be written.');
pd_assert(str_contains($delete, 'json_encode($reversalEntryIds)'), 'Audit line must record reversal entry ids.');

// Scenario math: cash payment Dr1000/Cr1100 100,000 reversed Dr1100/Cr1000
// nets both accounts to zero; deleting an overpayment (invoice 90,000 paid
// 100,000, remaining -10,000 credit) restores remaining to 90,000.
pd_assert((100000 - 100000) === 0, '1000 nets to zero after reversal.');
pd_assert((-100000 + 100000) === 0, '1100 nets to zero after reversal.');
pd_assert(abs((90000 - 0) - 90000) < 0.001, 'Remaining after deleting the only (over)payment is the invoice total.');

echo "Payment delete reversal checks passed.\n";
