<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
[$delegate, $body] = ds_ajax_begin($db);
$prefix = trim((string)($body['prefix'] ?? ''));
ds_json(['success' => true, 'lines' => ds_suggest_owned_lines($db, (int)$delegate['id'], $prefix)]);
