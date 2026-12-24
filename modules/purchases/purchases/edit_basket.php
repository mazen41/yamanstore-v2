<?php
// Legacy duplicate of ../edit_basket.php (old 1300 posting path). Redirect
// to the canonical page so every basket purchase/edit posts Dr5000.
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ../edit_basket.php' . ($query !== '' ? '?' . $query : ''));
exit();
