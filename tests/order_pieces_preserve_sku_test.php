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
    'create.php cart change replaces SKU groups with fetched lines' =>
        str_contains($createSrc, "document.getElementById('sheinSkuGroups')?.replaceChildren();"),
    'create.php extra pieces never become manual rows' =>
        !str_contains($createSrc, 'manualExtraRows') && !str_contains($createSrc, "manual_extra_rows']"),
    'edit.php extra pieces are refused, existing SKUs preserved' =>
        str_contains($editSrc, "elseif (\$postedTotalPieces > \$currentPiecesCount)")
        && !str_contains($editSrc, "'name' => 'قطع يدوية'")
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
