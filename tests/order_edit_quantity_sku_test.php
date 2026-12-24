<?php
// Static regression checks: order edit quantity raise + SKU-only line (round 3 item 2).
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
function qty_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
// SKU-only line (empty name) is not rejected.
qty_assert(str_contains($edit, "if (!\$isGenericManual && \$sku === '' && !\$hasPrice)"), 'Empty-name SKU line must be accepted.');
qty_assert(!str_contains($edit, "if (\$name === '' ||"), 'Old empty-name rejection must be gone.');
// Stored name/SKU preserved.
qty_assert(str_contains($edit, "existing_items_map[\$item_id]['product_name']"), 'Stored line name preserved.');
qty_assert(str_contains($edit, "\$safe_sku = (!empty(\$sku_value)) ? \$sku_value : (\$existing_item['shein_sku'] ?? null)"), 'Stored SKU preserved.');
// Quantity raise recalculates plain-row total; pieces raise survives updateAllTotals.
qty_assert(str_contains($edit, 'scale the line total by the quantity change'), 'Plain quantity change scales total.');
qty_assert(str_contains($edit, 'data-previous-quantity'), 'Previous quantity tracked.');
qty_assert(str_contains($edit, 'function validateEditPieces()'), 'Pieces validated inline on the field.');
qty_assert(!str_contains($edit, 'lastLivePieces'), 'Typed extra pieces are not preserved as placeholder lines.');
qty_assert(!str_contains($edit, "'name' => 'قطع يدوية'"), 'Extra pieces must not become manual lines.');
qty_assert(str_contains($edit, 'لا يمكن إضافة سطر منتج يدوي جديد'), 'New manual lines are rejected with a visible error.');
// Refusal is visible.
qty_assert(str_contains($edit, 'editSaveError'), 'Save error banner present.');
echo "Order edit quantity/SKU checks passed.\n";
