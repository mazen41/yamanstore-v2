<?php
// Manual product lines on order create/edit exist ONLY via raising
// عدد القطع past the fetched/stored pieces (Round5-3). The + إضافة منتج
// button/handler stays removed; existing manual lines still save by id.
function no_manual_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$form = file_get_contents(__DIR__ . '/../includes/shein_cart_import_form.php');
$js = file_get_contents(__DIR__ . '/../assets/js/shein_cart_import.js');
$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');

// Button + handler + allow flag are gone everywhere.
foreach (['form' => $form, 'js' => $js, 'create' => $create, 'edit' => $edit] as $label => $src) {
    no_manual_assert(!str_contains($src, 'sheinAddManualRow'), "$label must not render/handle the add-manual-row button.");
    no_manual_assert(!str_contains($src, 'sheinAllowManualRows'), "$label must not carry the allow-manual-rows flag.");
}
no_manual_assert(!str_contains($form, 'إضافة منتج'), 'Import form must not offer adding a product line.');
no_manual_assert(!str_contains($js, 'manualRows') && !str_contains($js, 'renderManualRow'), 'Import JS must not build manual rows.');
no_manual_assert(!str_contains($form, 'sheinRequestedLineCount'), 'Requested line-count padding input must be gone.');

// Create save path: manual_extra_rows / appended rows / generic lines cannot save.
no_manual_assert(!str_contains($create, "\$_POST['manual_extra_rows']"), 'Create must ignore manual_extra_rows in the POST.');
no_manual_assert(!str_contains($create, 'yaman_shein_append_manual_rows'), 'Create must not append submitted rows past the fetched basket.');
no_manual_assert(!str_contains($create, 'is_generic_manual'), 'Create must not create generic manual lines.');
// Hotfix: flat orders still create order_items rows (one per piece, typed
// SKU carried, empty-SKU rows exist for hand sorting).
no_manual_assert(!str_contains($create, "if (\$mSku === '') continue;"), 'Create must keep flat cards without an SKU as sortable rows.');
no_manual_assert(str_contains($create, "'quantity' => \$flatItemCount"), 'Flat order with no cards must synthesize per-piece rows.');
no_manual_assert(str_contains($create, "\$submittedCartItems['sku']"), 'Flat rows must carry the typed SKU.');
no_manual_assert(str_contains($create, 'yaman_resolve_manual_order_total_yer'), 'F4 typed total must still resolve on the header.');
no_manual_assert(str_contains($create, 'function syncManualLinesToPieces()'), 'Create manual lines must be synced from the pieces count.');
no_manual_assert(str_contains($create, "name=\"manual_items[\${i}][sku]\""), 'Create manual lines must post as manual_items with editable SKU.');
no_manual_assert(str_contains($create, "\$_POST['manual_items']"), 'Create server must accept manual lines posted from a pieces raise.');

// Edit save path: new lines only from the fetched cart; existing by id.
no_manual_assert(!str_contains($edit, 'yaman_shein_append_manual_rows'), 'Edit must not append submitted rows past the fetched basket.');
no_manual_assert(!str_contains($edit, 'yaman_shein_expand_order_lines'), 'Edit must not pad the line count with placeholder lines.');
// Loosened rule (placeholder round): unfilled placeholder/blank manual
// rows drop silently before any rejection and never block the save; a
// genuinely new line is still rejected unless it is pieces-raised manual
// or existing by id — an imported flag alone no longer exempts it.
no_manual_assert(str_contains($edit, 'yaman_order_edit_row_is_empty_placeholder($item)'), 'Edit must drop unfilled placeholder/blank manual rows silently instead of rejecting the save.');
no_manual_assert(str_contains($edit, "if (!\$isManualLine && !isset(\$originalItemIds[\$id]))"), 'Edit must reject new lines that are neither pieces-raised manual nor existing by id.');
no_manual_assert(str_contains($edit, "if (!\$isGenericManual && \$sku === '' && !\$hasPrice)"), 'Name-and-(SKU-or-price) rule must apply only to rows without a SKU; SKU rows always save.');
no_manual_assert(str_contains($edit, 'لا يمكن إضافة سطر منتج يدوي جديد إلا برفع عدد القطع'), 'Edit rejection must be a visible Arabic error naming the pieces route.');
no_manual_assert(str_contains($edit, 'function appendManualEditRow()'), 'Edit raising pieces must append manual item rows.');
no_manual_assert(str_contains($edit, "\$postedRow['_manual_new'] = true;"), 'Edit server must mark posted pieces-raised manual lines as new.');
no_manual_assert(!str_contains($edit, "'name' => 'منتج يدوي', 'quantity' => 1, 'unit_price' => ''"), 'Edit server must not synthesise placeholder rows for a pieces excess; unfilled excess drops and pieces settle on kept rows.');
no_manual_assert(!str_contains($edit, 'function addItem()'), 'Dead add-item row builder must be gone.');
no_manual_assert(str_contains($edit, '$display_items = $original_items;'), 'Existing lines (manual included) must render as stored, keeping their id.');

// SKU counter initialises from existing edit lines and syncs on removal.
no_manual_assert(str_contains($edit, 'name="edit_total_pieces"') && str_contains($edit, 'data-baseline-pieces='), 'Edit pieces input must carry the existing-lines baseline (import-form counter removed with the SHEIN blocks).');
no_manual_assert(str_contains($js, 'function existingLineCounts()'), 'Counter must derive from existing edit lines.');
no_manual_assert(str_contains($js, "document.addEventListener('yaman:existing-lines-change', updateLineCounter)"), 'Counter must sync when existing lines change.');
no_manual_assert(str_contains($edit, "dispatchEvent(new CustomEvent('yaman:existing-lines-change'))"), 'Edit totals/removal must notify the counter.');

echo "No-new-manual-lines (create/edit) checks passed.\n";
