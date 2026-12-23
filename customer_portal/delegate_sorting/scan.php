<?php
declare(strict_types=1);
// The sorting page now lives at sorting.php (admin-style). Keep old links working.
$token = (string)($_GET['token'] ?? '');
header('Location: sorting.php' . ($token !== '' ? '?token=' . rawurlencode($token) : ''));
exit;
