<?php
$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
function cb_assert(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); }
cb_assert(str_contains($edit, "yaman_order_status_is_cancelled(\$db, (string)\$order['status'])"), 'Cancelled check present.');
cb_assert(str_contains($edit, 'هذا الطلب ملغي ولا يمكن تعديله'), 'Arabic refusal message present.');
$posBlock = strpos($edit, 'Cancelled orders are frozen');
$posPost = strpos($edit, "elseif (\$_SERVER['REQUEST_METHOD'] == 'POST'");
cb_assert($posBlock !== false && $posPost !== false && $posBlock < $posPost, 'Block runs before edit handling.');
echo "Cancelled order edit block checks passed.\n";
