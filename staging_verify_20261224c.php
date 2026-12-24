<?php
// One-off read-only verification for the 2026-12-24 three-issue round.
// Token-guarded, staging host only, writes nothing. Stubbed after use.
if (strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]) !== 'staging.yamanstore.org') { http_response_code(404); exit; }
if (!hash_equals('ac5b526e1dda0c6e85b8ea541f5223de', (string)($_GET['t'] ?? ''))) { http_response_code(404); exit; }
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/ledger_reports.php';
$out = [];
$edit = file_get_contents(__DIR__ . '/modules/orders/edit.php');
$plPage = file_get_contents(__DIR__ . '/modules/reports/profit_loss.php');
$out['code'] = [
    'placeholder_drop' => str_contains($edit, 'yaman_order_edit_row_is_empty_placeholder'),
    'subtotal_step' => str_contains($edit, 'id="subtotal_input" step="0.01" readonly'),
    'purchases_label' => str_contains($plPage, 'المشتريات (تكلفة سلال الشراء)'),
    'opex_excludes_5000' => str_contains($plPage, "a.code <> '5000'"),
];
foreach ([['2026-12-01','2026-12-31'], ['2000-01-01','2026-12-31']] as [$from, $to]) {
    $pl = yaman_ledger_profit_loss($db, $from, $to);
    $out["pl_{$from}_{$to}"] = [
        'revenue' => round($pl['revenue'], 2),
        'purchases' => round($pl['purchases'], 2),
        'operating_expenses' => round($pl['operating_expenses'], 2),
        'net_profit' => round($pl['net_profit'], 2),
    ];
}
$out['bs_period_result_2026-12-31'] = round(yaman_ledger_retained_earnings($db, '2026-12-31'), 2);
$bs = yaman_ledger_balance_sheet($db, '2026-12-31');
$out['bs_difference_2026-12-31'] = round($bs['difference'], 2);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
