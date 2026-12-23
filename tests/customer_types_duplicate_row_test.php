<?php
// Regression check for the duplicate customer-type row (P2-1): the tiers
// loop uses a reference, which must be unset before rendering.
$page = file_get_contents(__DIR__ . '/../modules/customers/customer_types.php');
if (!str_contains($page, 'unset($type);')) {
    throw new RuntimeException('Reference from the tiers loop must be unset before rendering.');
}

// Demonstrate the mechanism the fix prevents.
$types = [['id' => 29], ['id' => 30], ['id' => 31]];
foreach ($types as &$type) { $type['tiers'] = []; }
unset($type);
$rendered = [];
foreach ($types as $type) { $rendered[] = $type['id']; }
if ($rendered !== [29, 30, 31]) {
    throw new RuntimeException('Each customer type must render exactly once.');
}

echo "Customer types duplicate-row checks passed.\n";
