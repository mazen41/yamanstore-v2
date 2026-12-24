<?php
// Item 6: عدد القطع below the SHEIN lines is validated inline on the field
// (create + edit), removing a line auto-adjusts pieces instead of trapping
// on a stale native minimum, and the server rule still refuses a mismatch.
function pieces_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');

// Create: inline message, validated on input, no native-min trap in cart mode.
pieces_assert(str_contains($create, 'id="piecesInlineError"'), 'Create pieces field needs an inline error element.');
pieces_assert(str_contains($create, 'function validatePiecesInline()'), 'Create must validate pieces inline.');
pieces_assert(str_contains($create, 'أقل من قطع سطور SHEIN'), 'Create inline message must name the SHEIN piece count.');
pieces_assert(str_contains($create, "quantityInput.min = '0';"), 'Create cart mode must not trap on a native pieces minimum.');
pieces_assert(str_contains($create, 'quantityInput.value = String(sheinImportedQuantity);'), 'Create pieces must auto-adjust when lines change/remove.');
pieces_assert(str_contains($create, 'if (!validatePiecesInline())'), 'Create submit must block on the inline pieces message.');
pieces_assert(!str_contains($create, 'quantityInput.min = String(Math.max(1, sheinImportedQuantity))'), 'Stale pieces minimum must be gone on create.');

// Create server rule kept: mismatch refused, not silently clamped.
pieces_assert(str_contains($create, 'عدد القطع لا يمكن أن يكون أقل من عدد القطع المجلوبة من SHEIN'), 'Create server must refuse pieces below SHEIN lines.');
pieces_assert(!str_contains($create, '$submittedTotalCount = $fetchedCount;'), 'Create server must not silently clamp pieces up.');

// Edit: inline message, validated on input, pieces derived from live lines.
pieces_assert(str_contains($edit, 'id="editPiecesInlineError"'), 'Edit pieces field needs an inline error element.');
pieces_assert(str_contains($edit, 'function validateEditPieces()'), 'Edit must validate pieces inline.');
pieces_assert(str_contains($edit, 'أقل من قطع سطور SHEIN'), 'Edit inline message must name the SHEIN piece count.');
pieces_assert(str_contains($edit, 'id="edit_total_pieces_input" min="0"'), 'Edit pieces field must not trap on a native minimum.');
pieces_assert(str_contains($edit, "piecesInput.value = String(editLiveLineCounts().totalPieces);"), 'Edit pieces must auto-adjust to live lines on removal.');
pieces_assert(!str_contains($edit, 'lastLivePieces'), 'Typed extra pieces must not be preserved as placeholder lines.');
pieces_assert(str_contains($edit, 'if (!validateEditPieces())'), 'Edit submit must block on the inline pieces message.');
pieces_assert(str_contains($edit, "document.addEventListener('yaman:shein-cart-change'"), 'Edit pieces must follow a fetched cart.');

// Edit server rule kept.
pieces_assert(str_contains($edit, 'عدد القطع لا يمكن أن يكون أقل من عدد القطع المجلوبة من SHEIN'), 'Edit server must refuse pieces below SHEIN lines.');
pieces_assert(str_contains($edit, 'عدد القطع أقل من قطع سطور الطلب'), 'Edit server must refuse pieces below current lines.');

echo "Pieces inline-validation (create/edit) checks passed.\n";
