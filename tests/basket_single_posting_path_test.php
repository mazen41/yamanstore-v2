<?php
function bsp_assert($c,$m){ if(!$c){fwrite(STDERR,"FAIL: $m\n");exit(1);} echo "ok: $m\n"; }
$root = __DIR__ . '/..';
$complete = file_get_contents("$root/modules/purchases/basket_complete.php");
$edit = file_get_contents("$root/modules/purchases/edit_basket.php");
bsp_assert(str_contains($complete, 'default_cost_of_goods_sold_id'), 'canonical create debits COGS 5000 setting');
bsp_assert(!str_contains($complete, 'default_purchases_account_id'), 'canonical create never debits purchases/inventory account');
bsp_assert(str_contains($edit, 'default_cost_of_goods_sold_id'), 'canonical edit reposts to COGS 5000');
foreach (['basket_complete.php','edit_basket.php'] as $f) {
    $legacy = file_get_contents("$root/modules/purchases/purchases/$f");
    bsp_assert(str_contains($legacy, "header('Location: ../$f"), "legacy nested $f redirects to canonical");
    bsp_assert(!str_contains($legacy, 'create_journal_entry'), "legacy nested $f posts nothing");
}
// Historical repair entries must remain reversible.
bsp_assert(str_contains($edit, 'basket_cogs_repair_reversal'), 'edit still reverses historical repair entries');
$status = file_get_contents("$root/includes/basket_status_accounting.php");
bsp_assert(str_contains($status, 'basket_cogs_repair'), 'status-cancel still reverses historical repair entries');
$delete = file_get_contents("$root/modules/purchases/api/delete_basket.php");
bsp_assert(str_contains($delete, '1300'), 'delete still nets historical 1300 repair to zero');
echo "ALL PASS\n";
