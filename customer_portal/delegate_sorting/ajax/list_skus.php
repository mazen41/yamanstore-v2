<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$ownerId = (int)$delegate['id'];
$skus = ds_list_owned_skus($db, $ownerId);
ds_json(['success' => true, 'skus' => $skus]);
