<?php
// Read-only verification 2026-12-24 (retrigger deploy): cash flow today + tomorrow range.
// Token-guarded, staging host only. Stub to 410 after use.
if ((['HTTP_HOST'] ?? '') !== 'staging.yamanstore.org') { http_response_code(404); exit; }
if (!hash_equals('0b475107c8ed92ab2d7d07e969dcbd11', (string)($_GET['t'] ?? ''))) { http_response_code(403); exit; }
header('Content-Type: application/json');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/reporting_movements.php';
$out = [];
foreach (['2026-12-24', '2026-12-25'] as $day) {
    $f = yaman_cash_flow($db, $day, $day);
    $out[$day] = [
        'opening' => $f['opening_balance'],
        'in' => $f['in'], 'total_in' => $f['total_in'],
        'out' => $f['out'], 'total_out' => $f['total_out'],
        'net_operating' => round($f['total_in'] - $f['total_out'], 2),
        'financing' => $f['financing'], 'total_financing' => $f['total_financing'],
        'closing' => $f['closing_balance'],
        'reconciles' => abs($f['opening_balance'] + $f['total_in'] - $f['total_out'] + $f['total_financing'] - $f['closing_balance']) < 0.005,
    ];
}
$out['journal_entries'] = (int)$db->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn();
$out['journal_lines'] = (int)$db->query('SELECT COUNT(*) FROM journal_entry_items')->fetchColumn();
$ids = array_map(static fn($a) => (int)$a['id'], yaman_cash_account_ids($db));
$in = implode(',', array_map('intval', $ids));
$out['cash_bank_balance'] = round((float)$db->query("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE -amount END),0) FROM journal_entry_items WHERE account_id IN ($in)")->fetchColumn(), 2);
echo json_encode($out, JSON_PRETTY_PRINT);
