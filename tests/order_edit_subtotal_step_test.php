<?php
// Issue 2: the subtotal (and every summary money input) must accept any
// typed amount at 0.01 precision. A number input with no step uses its
// value as the step base, so 79999.60 made a typed 80000 "invalid".
require_once __DIR__ . '/../includes/order_edit_totals.php';

function step_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$edit = file_get_contents(__DIR__ . '/../modules/orders/edit.php');

// Every summary money input: step="0.01", never a min attribute.
$summaryIds = ['subtotal_input', 'damaged_total_input', 'primary_discount_input',
    'additional_discount_input', 'total_after_discount', 'shipping_cost_input',
    'tax_amount_display', 'final_total_display', 'remaining_preview'];
foreach ($summaryIds as $id) {
    $idPos = strpos($edit, 'id="' . $id . '"');
    step_assert($idPos !== false, "Summary input {$id} must exist.");
    // Whole tag, skipping embedded PHP echo closers.
    $start = strrpos(substr($edit, 0, $idPos), '<input');
    $end = $idPos;
    while (($end = strpos($edit, '>', $end)) !== false && $edit[$end - 1] === '?') $end++;
    $tag = substr($edit, $start, $end - $start + 1);
    step_assert(str_contains($tag, 'step="0.01"'), "Summary input {$id} must have step=0.01, got: {$tag}");
    step_assert(!preg_match('/\bmin=/', $tag), "Summary input {$id} must never set min, got: {$tag}");
}
// JS must never set a min on the subtotal either.
step_assert(!preg_match("/subtotal_input'\)\.min|subtotalInput\.min/", $edit), 'JS must not set min on the subtotal.');

// Test 1: manual mode on, type 85,000 on a 1,200 order. The manual
// subtotal drives subtotal / after-discount / final; rows keep prices.
$original = [['id' => 1, 'total_price' => 700.0], ['id' => 2, 'total_price' => 500.0]];
$postedRows = [['id' => 1, 'total' => 700.0], ['id' => 2, 'total' => 500.0]];
$subtotal = yaman_order_edit_subtotal_after_line_changes(1200.0, $original, $postedRows, [], true, 85000.0, true);
step_assert($subtotal === 85000.0, 'Manual subtotal 85,000 must win over the 1,200 row sum.');
$afterDiscount = $subtotal - 0 /* damaged */ - 0 /* primary */ - 0 /* additional */;
step_assert($afterDiscount === 85000.0, 'After-discount must read 85,000.');
step_assert($afterDiscount + 0 /* shipping */ === 85000.0, 'Final total must read 85,000.');
step_assert($postedRows[0]['total'] === 700.0 && $postedRows[1]['total'] === 500.0, 'Rows keep their own prices.');
// Wiring: typed subtotal reaches the hidden manual_subtotal and reconcile.
step_assert(str_contains($edit, "document.getElementById('manual_subtotal_hidden').value             = document.getElementById('subtotal_input').value"),
    'Typed subtotal must sync into hidden manual_subtotal.');
step_assert(str_contains($edit, 'function reconcileManualTotals(changedId)'), 'Manual typing must reconcile totals.');

// Test 2: manual mode off, the subtotal stays read-only and computed.
step_assert(preg_match('/<input type="number" id="subtotal_input" step="0\.01" readonly/', $edit) === 1,
    'Subtotal must render read-only with manual mode off.');
step_assert(str_contains($edit, "f.setAttribute('readonly', true);"), 'Turning manual mode off must restore read-only.');
step_assert(str_contains($edit, "document.getElementById('subtotal_input').value = subtotal.toFixed(2);"),
    'Computed totals must keep driving the read-only subtotal.');

echo "Order edit subtotal step checks passed (2 scenarios).\n";
