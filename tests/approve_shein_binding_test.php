<?php
$source = file_get_contents(__DIR__ . '/../modules/orders/api/approve_order.php');
if (!is_string($source)) throw new RuntimeException('Cannot read approval endpoint.');
if (!preg_match('/\$shein_item_stmt\s*=\s*\$db->prepare\("(.*?)"\s*\);/s', $source, $sqlMatch)) {
    throw new RuntimeException('SHEIN order item INSERT was not found.');
}
$placeholderCount = substr_count($sqlMatch[1], '?');
if (!preg_match('/\$shein_item_stmt->execute\(\[(.*?)\]\);/s', $source, $valuesMatch)) {
    throw new RuntimeException('SHEIN order item bindings were not found.');
}
$values = trim($valuesMatch[1]);
$depth = 0;
$quote = null;
$escaped = false;
$valueCount = 1;
for ($i = 0, $length = strlen($values); $i < $length; $i++) {
    $char = $values[$i];
    if ($quote !== null) {
        if ($escaped) { $escaped = false; continue; }
        if ($char === "\\") { $escaped = true; continue; }
        if ($char === $quote) $quote = null;
        continue;
    }
    if ($char === "'" || $char === '"') { $quote = $char; continue; }
    if ($char === '(' || $char === '[' || $char === '{') { $depth++; continue; }
    if ($char === ')' || $char === ']' || $char === '}') { $depth--; continue; }
    if ($char === ',' && $depth === 0) $valueCount++;
}
if ($placeholderCount !== $valueCount) {
    throw new RuntimeException("SHEIN INSERT has {$placeholderCount} placeholders but {$valueCount} bound values.");
}
echo "SHEIN approval parameter binding regression passed ({$placeholderCount} values).\n";