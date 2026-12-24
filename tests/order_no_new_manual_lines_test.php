<?php
// Item 1: no new manual product lines on order create/edit. Lines only come
// from a fetched SHEIN cart (or an entered SKU on create); existing manual
// lines on old orders still load and save by id.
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
no_manual_assert(!str_contains($create, 'manualExtraRows') && !str_contains($create, 'manualPieceRowsContainer'), 'Create UI must not render manual piece rows.');

// Edit save path: new lines only from the fetched cart; existing by id.
no_manual_assert(!str_contains($edit, 'yaman_shein_append_manual_rows'), 'Edit must not append submitted rows past the fetched basket.');
no_manual_assert(!str_contains($edit, 'yaman_shein_expand_order_lines'), 'Edit must not pad the line count with placeholder lines.');
no_manual_assert(str_contains($edit, "empty(\$item['_shein_imported']) && !isset(\$originalItemIds[\$id])"), 'Edit must reject new lines that are neither imported nor existing by id.');
no_manual_assert(str_contains($edit, 'لا يمكن إضافة سطر منتج يدوي جديد'), 'Edit rejection must be a visible Arabic error.');
no_manual_assert(!str_contains($edit, "'name' => 'قطع يدوية'"), 'Edit pieces must not synthesize manual lines.');
no_manual_assert(!str_contains($edit, 'function addItem()'), 'Dead add-item row builder must be gone.');
no_manual_assert(str_contains($edit, '$display_items = $original_items;'), 'Existing lines (manual included) must render as stored, keeping their id.');

// SKU counter initialises from existing edit lines and syncs on removal.
no_manual_assert(str_contains($edit, '$sheinExistingLinesCounter = true'), 'Edit must keep the SKU counter visible for existing lines.');
no_manual_assert(str_contains($js, 'function existingLineCounts()'), 'Counter must derive from existing edit lines.');
no_manual_assert(str_contains($js, "document.addEventListener('yaman:existing-lines-change', updateLineCounter)"), 'Counter must sync when existing lines change.');
no_manual_assert(str_contains($edit, "dispatchEvent(new CustomEvent('yaman:existing-lines-change'))"), 'Edit totals/removal must notify the counter.');

echo "No-new-manual-lines (create/edit) checks passed.\n";
