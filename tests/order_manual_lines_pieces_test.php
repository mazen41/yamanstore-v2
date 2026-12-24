<?php
// Round5-3: raising عدد القطع 7 -> 10 creates 3 manual lines (qty=1,
// editable SKU/name/price) on create + edit, never changes typed total
// money (F4), lowering below the line count warns/asks instead of trapping
// the save, and manual lines save as sortable order_items.
require_once __DIR__ . '/../includes/order_edit_totals.php';

function manual_pieces_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Money: a new manual line priced 5,000 inside a 100,000 typed total must
// not move the edit subtotal; a normal new line still would.
$original = [['id' => 1, 'total_price' => 70000.0]];
$withManual = [
    ['id' => 1, 'total' => 70000.0],
    ['id' => 0, 'total' => 5000.0, '_manual_new' => true],
    ['id' => 0, 'total' => 0.0, '_manual_new' => true],
    ['id' => 0, 'total' => 0.0, '_manual_new' => true],
];
manual_pieces_assert(
    yaman_order_edit_subtotal_after_line_changes(100000.0, $original, $withManual, []) === 100000.0,
    'Pieces-raised manual lines must not change the typed total.'
);
$withNormalNew = [['id' => 1, 'total' => 70000.0], ['id' => 0, 'total' => 5000.0]];
manual_pieces_assert(
    yaman_order_edit_subtotal_after_line_changes(100000.0, $original, $withNormalNew, []) === 105000.0,
    'Non-manual new lines keep their existing subtotal delta.'
);

$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
$form = file_get_contents(__DIR__ . '/../includes/shein_cart_import_form.php');

// No add-product button anywhere; manual lines only via pieces.
manual_pieces_assert(!str_contains($form, 'إضافة منتج'), 'Add-product button must stay removed.');
manual_pieces_assert(!str_contains($create, 'sheinAddManualRow') && !str_contains($edit, 'sheinAddManualRow'), 'No add-manual-row handler may return.');

// Create: sync creates qty=1 editable lines; lowering asks before deleting
// typed manual data; cart edits preserve manual lines.
manual_pieces_assert(str_contains($create, 'function appendManualLine(data = {})'), 'Create must append manual lines on a pieces raise.');
manual_pieces_assert(str_contains($create, 'manual_items[${i}][unit_price]'), 'Create manual line price must be editable.');
manual_pieces_assert(str_contains($create, 'manual_items[${i}][name]'), 'Create manual line name must be editable.');
manual_pieces_assert(str_contains($create, 'تقليل عدد القطع سيحذف'), 'Create lowering must ask before deleting typed manual lines.');
manual_pieces_assert(str_contains($create, 'sheinImportedQuantity + manualLineCards().length'), 'Create cart changes must preserve manual lines in the pieces count.');
// Flat cards are editable SKU/name/price too.
manual_pieces_assert(str_contains($create, 'shein_items[${i}][unit_price]'), 'Flat SKU card price must be editable.');
manual_pieces_assert(str_contains($create, 'class="form-input shein-name"'), 'Flat SKU card name must be an editable input, not hidden.');

// Create server: pieces>shein accepted with manual_items, remainder
// synthesised empty, combined count includes manual, total stays typed.
manual_pieces_assert(str_contains($create, "\$_POST['manual_items']"), 'Create server must read posted manual lines.');
manual_pieces_assert(str_contains($create, '$manualLineCount = max(count($manualRows), $submittedTotalCount - $fetchedCount, 0);'), 'Create server must fill the pieces excess with manual lines.');
manual_pieces_assert(str_contains($create, '$combinedCount = $fetchedCount + count($manualRows);'), 'Create piece count must include manual lines.');
manual_pieces_assert(str_contains($create, '$combinedTotal = round($submittedTotalAmount, 2); // F4 typed total wins'), 'Create typed total must stay the order total.');
manual_pieces_assert(!str_contains($create, 'عدد القطع أكبر من قطع سطور SHEIN'), 'Create server must not reject pieces above SHEIN lines.');
manual_pieces_assert(str_contains($create, "'manual_line' => true"), 'Create manual rows must be flagged so empty ones still save.');
manual_pieces_assert(str_contains($create, '$isManualLine = !empty($shein_item[\'manual_line\']);'), 'Create clean loop must keep empty manual lines as sortable rows.');

// Edit: append rows on raise, ask on lower, manual price excluded in JS.
manual_pieces_assert(str_contains($edit, 'function appendManualEditRow()'), 'Edit must append manual rows on a pieces raise.');
manual_pieces_assert(str_contains($edit, 'data-manual-line') || str_contains($edit, 'dataset.manualLine'), 'Edit manual rows must be marked.');
manual_pieces_assert(str_contains($edit, 'items[${index}][manual_line]'), 'Edit manual rows must post the manual_line marker.');
manual_pieces_assert(str_contains($edit, 'تقليل عدد القطع سيحذف'), 'Edit lowering must ask before deleting typed manual rows.');
manual_pieces_assert(str_contains($edit, "else if (row.dataset.manualLine !== '1') subtotalDelta += total;"), 'Edit JS totals must exclude new manual lines from money.');
manual_pieces_assert(str_contains($edit, 'data-baseline-pieces'), 'Edit flat orders without stored lines need a pieces baseline.');

// Edit server: accept pieces>lines, synthesise remainder, mark _manual_new,
// insert as order_items (status pending = sortable like every line).
manual_pieces_assert(str_contains($edit, "} elseif (\$postedTotalPieces > \$effectivePiecesCount) {"), 'Edit server must accept pieces above the line count.');
manual_pieces_assert(str_contains($edit, 'yaman_order_edit_row_is_empty_placeholder($item)'), 'Edit server must drop unfilled manual rows instead of persisting placeholders.');
manual_pieces_assert(str_contains($edit, '$postedTotalPieces = yaman_order_edit_pieces_of_kept_rows($posted_items, $flatBaselinePieces);'), 'Edit pieces must settle on the rows that remain.');
manual_pieces_assert(str_contains($edit, "\$postedRow['_manual_new'] = true;"), 'Edit server must mark posted manual lines before totals.');
manual_pieces_assert(!str_contains($edit, 'عدد القطع أكبر من قطع سطور الطلب'), 'Edit server must not reject pieces above the lines.');
manual_pieces_assert(str_contains($edit, "INSERT INTO order_items (order_id, product_name, quantity"), 'Manual lines must save as order_items rows.');

echo "Manual lines via pieces raise (create/edit, money-invariant) checks passed.\n";
