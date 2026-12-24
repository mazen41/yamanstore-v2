<?php
require __DIR__ . '/../includes/accounting_functions.php';
require __DIR__ . '/../includes/year_close_lib.php';
$fail = 0;
$_SERVER['HTTP_HOST'] = 'yamanstore.org';
if (yc_test_flag()) { echo "FAIL production host flag on\n"; $fail++; }
$_SERVER['HTTP_HOST'] = 'staging.yamanstore.org';
if (!yc_test_flag()) { echo "FAIL staging flag off\n"; $fail++; }
$_SERVER['HTTP_HOST'] = 'staging.yamanstore.org.evil.com';
if (yc_test_flag()) { echo "FAIL lookalike host flag on\n"; $fail++; }
$page = file_get_contents(__DIR__ . '/../modules/financial/year_close.php');
foreach (['yc_preview', 'yc_test_flag', 'reopen_year', 'purge_year_close', 'yc_purge_latest_close_pair', 'معاينة قيد الإقفال'] as $n)
    if (!str_contains($page, $n)) { echo "FAIL page missing $n\n"; $fail++; }
foreach (['includes/financial_calc.php','includes/ledger_reports.php','modules/reports/profit_loss.php'] as $f) {
    $c = file_get_contents(__DIR__ . '/../' . $f);
    if (preg_match("/<>\s*'year_close'/", $c)) { echo "FAIL $f still excludes only year_close\n"; $fail++; }
    if (!str_contains($c, 'year_close_reversal')) { echo "FAIL $f missing reversal exclusion\n"; $fail++; }
}
echo $fail ? "$fail failures\n" : "year_close_flag_test PASS\n";
exit($fail ? 1 : 0);
