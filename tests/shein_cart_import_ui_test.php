<?php
function shein_ui_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$js = file_get_contents(__DIR__ . '/../assets/js/shein_cart_import.js');
$form = file_get_contents(__DIR__ . '/../includes/shein_cart_import_form.php');
$create = file_get_contents(__DIR__ . '/../modules/orders/create.php');

shein_ui_assert(str_contains($js, 'appTotalInput.value = totalSar.toFixed(2)') && str_contains($js, 'appTotalYerInput.value = totalYer.toFixed(2)'), 'Automatic fetch totals are written into both inputs.');
shein_ui_assert(str_contains($js, 'priceDifferenceWarning.classList.toggle(\'hidden\', !hasAppTotal || Math.abs(enteredAppTotal - editedCurrencyComputedTotal) < 0.005)'), 'Price mismatch is hidden until a changed total differs from computed lines.');
shein_ui_assert(!str_contains($js, 'manualRows') && !str_contains($js, 'sheinAddManualRow'), 'No manual product rows can be added.');
shein_ui_assert(str_contains($js, 'shein-remove-row'), 'Fetched product rows can still be removed.');
shein_ui_assert(str_contains($js, 'function existingLineCounts()'), 'SKU counter initialises from existing edit lines.');

$fetchHandler = substr($js, strpos($js, 'fetchButton.addEventListener'), strpos($js, 'urlInput.addEventListener') - strpos($js, 'fetchButton.addEventListener'));
shein_ui_assert(!str_contains($fetchHandler, 'appTotalInput.value = \'\'') && !str_contains($fetchHandler, 'appTotalManuallyEdited = false'), 'A subsequent fetch does not erase a manual total override.');
shein_ui_assert(str_contains($js, 'appTotalManuallyEdited = false;') && str_contains($js, 'if (importedCart) recalculate();'), 'The reset link restores computed totals.');
shein_ui_assert(!str_contains($form, 'sheinAddManualRow') && !str_contains($form, 'إضافة منتج'), 'The import form exposes no manual row button.');
shein_ui_assert(str_contains($form, 'class="hidden rounded-lg bg-amber-100'), 'The mismatch warning starts hidden.');
shein_ui_assert(!str_contains($create, 'shein_requested_line_count') && !str_contains($create, 'yaman_shein_expand_order_lines'), 'No declared line-count padding at save time.');

echo "SHEIN import UI auto-total, override, row removal, and mismatch-warning checks passed.\n";
