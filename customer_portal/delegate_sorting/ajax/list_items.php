<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$items = ds_list_items($db, (int)$delegate['id'], [
    'q' => (string)($body['q'] ?? ''),
    'state' => (string)($body['state'] ?? 'all'),
    'from' => (string)($body['from'] ?? ''),
    'to' => (string)($body['to'] ?? ''),
    'order_state' => (string)($body['order_state'] ?? ''),
]);
ds_json(['success' => true, 'items' => $items]);
