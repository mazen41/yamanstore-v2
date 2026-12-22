<?php
declare(strict_types=1);

$createSrc = file_get_contents(__DIR__ . '/../modules/orders/create.php');
$editSrc = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
$sheinJsSrc = file_get_contents(__DIR__ . '/../assets/js/shein_cart_import.js');

if ($createSrc === false || $editSrc === false || $sheinJsSrc === false) {
    fwrite(STDERR, "Failed to read order files\n");
    exit(1);
}

$checks = [
    'create.php preserves existing SKUs in renderSheinProductGroups' =>
        str_contains($createSrc, "existing[idx] = {") && str_contains($createSrc, "sku:   group.querySelector('.shein-sku')?.value   || ''"),
    'create.php preserves preEnteredGroups SKUs on shein-cart-change' =>
        str_contains($createSrc, "const preEnteredGroups = Array.from(document.querySelectorAll('#sheinSkuGroups [data-shein-index]'))")
        && str_contains($createSrc, "sku: grp.sku || ''"),
    'create.php syncManualPieceRows appends empty rows without overwriting prior SKUs' =>
        str_contains($createSrc, "while (manualExtraRows.length < desired)") && str_contains($createSrc, "manualExtraRows.push({ name: 'قطع يدوية', sku: '', total: '0.00' })"),
    'edit.php appends extra pieces without wiping existing SKUs' =>
        str_contains($editSrc, "elseif (\$postedTotalPieces > \$currentPiecesCount)")
        && str_contains($editSrc, "\$safe_sku = (!empty(\$sku_value)) ? \$sku_value : (\$existing_item['shein_sku'] ?? null);"),
    'shein_cart_import.js appends empty manual rows when requestedLineCount increases' =>
        str_contains($sheinJsSrc, "while (manualRows.length < desiredManualRows) manualRows.push({ name: '', sku: '', unit_price_sar: '', quantity: '' });"),
];

$failed = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    if (!$ok) {
        $failed++;
    }
}
exit($failed === 0 ? 0 : 1);
