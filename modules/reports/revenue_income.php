<?php
// Legacy revenue URL now uses the journal-backed profit and loss report.
session_start();
if (empty($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}
$from = $_GET['start_date'] ?? date('Y-m-01');
$to = $_GET['end_date'] ?? date('Y-m-d');
header('Location: profit_loss.php?date_from=' . rawurlencode($from) . '&date_to=' . rawurlencode($to), true, 302);
exit();
