<?php
// Static regression checks for basket list footer totals after delete (P1-3).
$page = file_get_contents(__DIR__ . '/../modules/purchases/show_baskets.php');

function basket_totals_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

basket_totals_assert(str_contains($page, 'data-final-yer='), 'Rows must carry their amounts for footer recalculation.');
basket_totals_assert(str_contains($page, 'id="basketTotalFinalYer"'), 'Footer final total must be addressable.');
basket_totals_assert(str_contains($page, "setTotal('basketTotalFinalYer', finYer, 'YER')"), 'Delete must recompute the footer from remaining rows.');
basket_totals_assert(str_contains($page, 'basketEmptyRow'), 'Deleting the last basket must show an empty state.');

echo "Basket list footer-total checks passed.\n";
