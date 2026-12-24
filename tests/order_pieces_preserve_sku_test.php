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
    'create.php cart change drops flat SKU cards but keeps manual lines' =>
        str_contains($createSrc, "document.querySelectorAll('#sheinSkuGroups [data-shein-index]').forEach(card => card.remove());")
        && str_contains($createSrc, 'orphanedManual'),
    'create.php extra pieces become manual rows only via pieces, legacy key ignored' =>
        str_contains($createSrc, 'function syncManualLinesToPieces()')
        && !str_contains($createSrc, "manual_extra_rows']"),
    'edit.php extra pieces become manual lines, existing SKUs preserved' =>
        str_contains($editSrc, 'function syncManualEditRows()')
        && str_contains($editSrc, 'yaman_order_edit_row_is_empty_placeholder($item)')
        && str_contains($editSrc, "\$safe_sku = (!empty(\$sku_value)) ? \$sku_value : (\$existing_item['shein_sku'] ?? null);"),
    'shein_cart_import.js has no manual rows to append' =>
        !str_contains($sheinJsSrc, 'manualRows') && !str_contains($sheinJsSrc, 'requestedLineCount'),
];

$failed = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    if (!$ok) {
        $failed++;
    }
}
exit($failed === 0 ? 0 : 1);
