<?php
$s = file_get_contents(__DIR__ . '/../modules/accounting/journal.php');
$fail = 0;
foreach (['overflow-x:auto', '-webkit-overflow-scrolling:touch', 'min-width:760px',
          'position:sticky', 'overflow-x:hidden', 'journal-tablewrap'] as $needle) {
    if (!str_contains($s, $needle)) { echo "FAIL missing $needle\n"; $fail++; }
}
if (substr_count($s, 'journal-tablewrap') < 3) { echo "FAIL both tables wrapped\n"; $fail++; }
echo $fail ? "$fail failures\n" : "journal_responsive_test PASS\n";
exit($fail ? 1 : 0);
