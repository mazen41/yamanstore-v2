<?php
// Keep the legacy daily-balance URL on the journal-backed balance sheet.
session_start();
if (empty($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}
$asOf = date('Y-m-d');
header('Location: balance_sheet.php?as_of=' . rawurlencode($asOf), true, 302);
exit();
