<?php
/**
 * One-off staging tool (Round5 items 4-5). DELETE THIS FILE after use.
 *
 * Default action (order6_cogs): order 6 was charged its basket's whole
 * 600,000 purchase pool as COGS (journal entry 29) because
 * yaman_order_cost_from_baskets() allocated across only the orders linked
 * to that basket and order 6 was the sole link. With the denominator fix
 * (all non-cancelled orders in the basket's purchase group) its share is
 * 16,573.20 / 610,154.20 * 600,000 = 16,297.39. Read-only by default:
 * shows entry 29, the computed share and the 1300/5000 balances.
 * With confirm=1, in one transaction: reverses entry 29 via
 * yaman_reverse_active_order_cogs() (skipped when entry 29 is already
 * reversed), then re-posts via yaman_post_delivered_order_cogs(). Any
 * failure rolls the whole thing back, so the order is never left with the
 * reversal standing and no COGS, or with both entries active.
 *
 * action=card_residue: deleted card PC-QA-3 left its balance-edit journal
 * entry standing (the old delete reversed only the purchase_card entry;
 * modules/purchase_cards/delete.php now also reverses purchase_card_edit /
 * _close / _funding, each as purchase_card_delete pointing at the original
 * entry). The edit entry is source_module='purchase_card_edit',
 * source_id=<deleted card id>, description 'تعديل رصيد بطاقة شراء PC-QA-3'
 * (modules/purchase_cards/edit.php), with a Cr 1400 line of 100.00, which
 * is why 1400 reads 649,900 instead of 650,000. Read-only by default:
 * lists every purchase_card_edit entry whose card row no longer exists.
 * With confirm=1 it reverses the entry only when exactly one candidate
 * matches all of: source_module='purchase_card_edit', card row missing,
 * Cr 1400 = 100.00, not already reversed. Zero or multiple matches change
 * nothing. Re-running after a successful reversal is a no-op report.
 */
declare(strict_types=1);
const FIX_TOKEN = '7f845d6d5fd7e31ff76c9238c04a5783';
const ORDER_ID = 6;
const BAD_COGS_ENTRY_ID = 29;

$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if ($host !== 'staging.yamanstore.org') { http_response_code(403); exit('Staging only.'); }
if (!hash_equals(FIX_TOKEN, (string)($_GET['token'] ?? ''))) { http_response_code(403); exit('Bad token.'); }

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/order_accounting_helpers.php';
header('Content-Type: text/plain; charset=utf-8');

function fx_money(?float $amount): string
{
    return $amount === null ? 'n/a' : number_format($amount, 2, '.', ',');
}

/** Debit-minus-credit balance of every account carrying $code (1300/5000/1400 are debit-normal). */
function fx_account_balance(PDO $db, string $code): ?array
{
    $stmt = $db->prepare("SELECT a.id, a.code, a.name, a.type,
            COALESCE(SUM(CASE WHEN ji.type='debit' THEN ji.amount ELSE -ji.amount END),0) AS balance
        FROM accounts a LEFT JOIN journal_entry_items ji ON ji.account_id=a.id
        WHERE a.code=? GROUP BY a.id,a.code,a.name,a.type ORDER BY a.id");
    $stmt->execute([$code]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return null;
    $balance = 0.0;
    foreach ($rows as $row) $balance += (float)$row['balance'];
    return ['rows' => $rows, 'balance' => round($balance, 2)];
}

function fx_print_balance(PDO $db, string $code): void
{
    $info = fx_account_balance($db, $code);
    if ($info === null) { echo "Account $code: NOT FOUND\n"; return; }
    foreach ($info['rows'] as $row) {
        echo "Account {$row['code']} (#{$row['id']} {$row['name']}, {$row['type']}): balance (Dr-Cr) " . fx_money((float)$row['balance']) . "\n";
    }
    if (count($info['rows']) > 1) echo "Account $code total: " . fx_money($info['balance']) . "\n";
}

function fx_entry(PDO $db, int $entryId, bool $lock = false): ?array
{
    $stmt = $db->prepare('SELECT id, entry_date, description, source_module, source_id, created_by, transaction_number FROM journal_entries WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$entryId]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) return null;
    $lines = $db->prepare("SELECT ji.account_id, a.code, a.name, ji.type, ji.amount
        FROM journal_entry_items ji LEFT JOIN accounts a ON a.id=ji.account_id
        WHERE ji.entry_id=? ORDER BY ji.id");
    $lines->execute([$entryId]);
    $entry['lines'] = $lines->fetchAll(PDO::FETCH_ASSOC);
    $entry['debit_total'] = 0.0;
    foreach ($entry['lines'] as $line) {
        if ($line['type'] === 'debit') $entry['debit_total'] += (float)$line['amount'];
    }
    $entry['debit_total'] = round($entry['debit_total'], 2);
    return $entry;
}

function fx_print_entry(string $label, ?array $entry): void
{
    if ($entry === null) { echo "$label: NOT FOUND\n"; return; }
    echo "$label: entry #{$entry['id']} date={$entry['entry_date']} txn={$entry['transaction_number']} "
        . "source={$entry['source_module']}/{$entry['source_id']} created_by={$entry['created_by']}\n";
    echo "  description: {$entry['description']}\n";
    foreach ($entry['lines'] as $line) {
        echo '  ' . ($line['type'] === 'debit' ? 'Dr' : 'Cr') . " {$line['code']} (#{$line['account_id']} {$line['name']}) " . fx_money((float)$line['amount']) . "\n";
    }
    echo '  debit total: ' . fx_money($entry['debit_total']) . "\n";
}

/** Id of the active (not itself reversed) reversal of $entryId under $module, if any. */
function fx_active_reversal_of(PDO $db, int $entryId, string $module): ?int
{
    $stmt = $db->prepare("SELECT r.id FROM journal_entries r
        WHERE r.source_module=? AND r.source_id=?
          AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module=? AND rr.source_id=r.id)
        ORDER BY r.id DESC LIMIT 1");
    $stmt->execute([$module, $entryId, $module . '_reversal']);
    $id = (int)$stmt->fetchColumn();
    return $id > 0 ? $id : null;
}

/** Active (not reversed) orders_cogs entries for the order, oldest first. */
function fx_active_cogs_entries(PDO $db, int $orderId): array
{
    $stmt = $db->prepare("SELECT je.id FROM journal_entries je
        WHERE je.source_module='orders_cogs' AND je.source_id=?
          AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id
              AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id))
        ORDER BY je.id");
    $stmt->execute([$orderId]);
    $entries = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $entries[] = fx_entry($db, (int)$id);
    return $entries;
}

function fx_order_in_without_cogs(PDO $db, int $orderId): bool
{
    foreach (yaman_delivered_orders_without_cogs($db, 0) as $row) {
        if ((int)$row['id'] === $orderId) return true;
    }
    return false;
}

function fx_user_id(PDO $db): int
{
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId < 1) {
        $userId = (int)$db->query('SELECT id FROM users WHERE is_admin=1 ORDER BY id LIMIT 1')->fetchColumn();
    }
    return $userId;
}

/**
 * The cost yaman_post_order_cogs() would post for this order right now,
 * resolved through the same chain (lines -> basket_items -> baskets ->
 * purchase group), plus a per-basket breakdown for display and the
 * whole-pool guard flag.
 */
function fx_computed_share(PDO $db, array $order): array
{
    $orderId = (int)$order['id'];
    $orderValue = (float)($order['final_amount'] ?? 0);
    $breakdown = [];
    $wholePoolGuard = false;
    foreach (yaman_order_basket_ids($db, $order) as $basketId) {
        $pool = yaman_basket_cost_pool($db, $basketId);
        $stmt = $db->prepare('SELECT id, basket_code, status, purchase_group_id, grand_total_yer, final_amount FROM purchase_baskets WHERE id=?');
        $stmt->execute([$basketId]);
        $basket = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['basket_code' => '?', 'status' => '?', 'purchase_group_id' => null];
        $groupId = (int)($basket['purchase_group_id'] ?? 0);
        if ($groupId > 0) {
            [$cnt, $denominator] = yaman_purchase_group_order_denominator($db, $groupId, $orderId);
            $denominatorLabel = "purchase group $groupId: $cnt non-cancelled orders totalling " . fx_money($denominator);
        } else {
            $linked = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(final_amount),0) AS total FROM customer_orders
                WHERE (basket_id=? OR id IN (SELECT order_id FROM basket_items WHERE basket_id=?))
                  AND (status NOT IN ('cancelled','canceled','returned') OR id=?)");
            $linked->execute([$basketId, $basketId, $orderId]);
            $row = $linked->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'total' => 0];
            $cnt = (int)$row['cnt'];
            $denominator = (float)$row['total'];
            $denominatorLabel = "no purchase group; basket-linked: $cnt orders totalling " . fx_money($denominator);
        }
        $share = yaman_allocate_pool_cost($pool, $orderValue, $denominator, $cnt);
        if ($pool > 0 && $denominator > $orderValue && $share !== null && $share >= $pool - 0.01) {
            $wholePoolGuard = true;
        }
        $breakdown[] = "Basket #$basketId ({$basket['basket_code']}, status={$basket['status']}): pool " . fx_money($pool)
            . "; denominator = $denominatorLabel; order value " . fx_money($orderValue)
            . '; share = ' . fx_money($share);
    }

    $cost = yaman_order_cost_from_lines($db, $orderId);
    $source = 'order lines';
    if ($cost === null) { $cost = yaman_order_cost_from_basket_items($db, $orderId); $source = 'basket_items total_price'; }
    if ($cost === null) { $cost = yaman_order_cost_from_baskets($db, $order); $source = 'basket pool allocation'; }
    if ($cost === null) { $cost = yaman_order_cost_from_purchase_group($db, $order); $source = 'purchase group pool allocation'; }
    if ($cost === null) $source = 'none resolvable';
    return ['cost' => $cost, 'source' => $source, 'breakdown' => $breakdown, 'whole_pool_guard' => $wholePoolGuard];
}

/**
 * Every purchase_card_edit entry whose card row no longer exists, with the
 * facts needed to identify the PC-QA-3 residue precisely: its Cr 1400
 * amount, whether it is already reversed (by this script's
 * purchase_card_edit_reversal or by card delete's purchase_card_delete),
 * and whether the same deleted card's purchase entry was reversed.
 * 'strict_match' is the only shape confirm=1 will reverse.
 */
function fx_card_residue_candidates(PDO $db, bool $lock = false): array
{
    $stmt = $db->query("SELECT je.id FROM journal_entries je
        WHERE je.source_module='purchase_card_edit' AND je.source_id IS NOT NULL AND je.source_id>0
          AND NOT EXISTS (SELECT 1 FROM purchase_cards pc WHERE pc.id=je.source_id)
        ORDER BY je.id" . ($lock ? ' FOR UPDATE' : ''));
    $candidates = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $entry = fx_entry($db, (int)$id);
        if ($entry === null) continue;
        $cr1400 = 0.0;
        foreach ($entry['lines'] as $line) {
            if ((string)($line['code'] ?? '') === '1400' && $line['type'] === 'credit') {
                $cr1400 += (float)$line['amount'];
            }
        }
        $reversedBy = fx_active_reversal_of($db, (int)$entry['id'], 'purchase_card_edit_reversal')
            ?? fx_active_reversal_of($db, (int)$entry['id'], 'purchase_card_delete');
        $purchaseStmt = $db->prepare("SELECT id FROM journal_entries WHERE source_module='purchase_card' AND source_id=? ORDER BY id");
        $purchaseStmt->execute([(int)$entry['source_id']]);
        $purchaseEntries = [];
        foreach ($purchaseStmt->fetchAll(PDO::FETCH_COLUMN) as $purchaseId) {
            $purchaseEntries[] = [
                'id' => (int)$purchaseId,
                'reversed_by' => fx_active_reversal_of($db, (int)$purchaseId, 'purchase_card_delete'),
            ];
        }
        $entry['cr_1400'] = round($cr1400, 2);
        $entry['reversed_by'] = $reversedBy;
        $entry['purchase_entries'] = $purchaseEntries;
        $entry['strict_match'] = abs($entry['cr_1400'] - 100.00) < 0.005 && $reversedBy === null;
        $candidates[] = $entry;
    }
    return $candidates;
}

function fx_print_card_residue_candidate(array $entry): void
{
    fx_print_entry('Candidate', $entry);
    echo '  card row for source_id=' . $entry['source_id'] . ": missing\n";
    echo '  Cr 1400 total: ' . fx_money($entry['cr_1400']) . "\n";
    echo '  description mentions PC-QA-3: ' . (str_contains((string)$entry['description'], 'PC-QA-3') ? 'yes' : 'no') . "\n";
    echo '  already reversed: ' . ($entry['reversed_by'] ? 'yes, by entry #' . $entry['reversed_by'] : 'no') . "\n";
    if (!$entry['purchase_entries']) {
        echo "  purchase_card entries for same card: (none)\n";
    }
    foreach ($entry['purchase_entries'] as $purchase) {
        echo '  purchase_card entry #' . $purchase['id'] . ' reversed by delete: '
            . ($purchase['reversed_by'] ? 'yes, by entry #' . $purchase['reversed_by'] : 'no') . "\n";
    }
    echo '  strict match (purchase_card_edit + card missing + Cr1400 100.00 + unreversed): '
        . ($entry['strict_match'] ? 'YES' : 'no') . "\n";
}

/** Balance-sheet difference (assets - liabilities - equity) as of today, if computable. */
function fx_print_balance_sheet_diff(PDO $db): void
{
    try {
        require_once __DIR__ . '/includes/ledger_reports.php';
        $sheet = yaman_ledger_balance_sheet($db, date('Y-m-d'));
        echo 'Balance sheet as of ' . date('Y-m-d') . ': assets ' . fx_money((float)$sheet['assets_total'])
            . ', liabilities+equity ' . fx_money((float)$sheet['liabilities_total'] + (float)$sheet['equity_total'])
            . ', difference (assets - liabilities - equity) ' . fx_money((float)$sheet['difference'])
            . ', unbalanced entries ' . count($sheet['unbalanced_entries']) . "\n";
    } catch (Throwable $e) {
        echo 'Balance sheet difference: not computable (' . $e->getMessage() . ")\n";
    }
}

$action = (string)($_GET['action'] ?? 'order6_cogs');
$confirm = ($_GET['confirm'] ?? '') === '1';

if ($action === 'card_residue') {
    // ---- Item 5: PC-QA-3 balance-edit residue -----------------------------
    echo "Purchase-card edit entries whose card row no longer exists:\n";
    $candidates = fx_card_residue_candidates($db);
    if (!$candidates) echo "  (none)\n";
    foreach ($candidates as $candidate) fx_print_card_residue_candidate($candidate);
    echo "\n";
    fx_print_balance($db, '1400');
    fx_print_balance_sheet_diff($db);

    if (!$confirm) {
        echo "\nRead-only. To reverse the single strict-match entry, add &action=card_residue&confirm=1\n";
        exit;
    }

    $userId = fx_user_id($db);
    if ($userId < 1) exit("\nNo user id available (not logged in and no admin user found). Nothing changed.\n");

    $db->beginTransaction();
    try {
        // Re-identify inside the transaction, with the candidate rows locked.
        $locked = fx_card_residue_candidates($db, true);
        $strict = array_values(array_filter($locked, static fn(array $e): bool => $e['strict_match']));

        if (!$strict) {
            $already = array_values(array_filter($locked, static fn(array $e): bool =>
                abs($e['cr_1400'] - 100.00) < 0.005 && $e['reversed_by'] !== null));
            if (count($already) === 1) {
                $balance1400 = fx_account_balance($db, '1400');
                $db->commit();
                echo "\nAlready reversed (idempotent, nothing changed).\n";
                echo 'Residue entry id: #' . $already[0]['id'] . ' reversal entry id: #' . $already[0]['reversed_by'] . "\n";
                echo '1400 balance: ' . fx_money($balance1400['balance'] ?? null) . "\n";
                fx_print_balance_sheet_diff($db);
                echo "Now DELETE fix_order6_cogs.php from the server/repo.\n";
                exit;
            }
            throw new RuntimeException('No unreversed entry matches purchase_card_edit + card missing + Cr1400 100.00'
                . ' (' . count($locked) . ' orphan edit candidate(s) listed above); refusing to reverse anything.');
        }
        if (count($strict) > 1) {
            throw new RuntimeException('Ambiguous: ' . count($strict) . ' entries match purchase_card_edit + card missing + Cr1400 100.00 (ids '
                . implode(',', array_map(static fn(array $e): int => (int)$e['id'], $strict)) . '); refusing to guess which is PC-QA-3.');
        }

        $target = $strict[0];
        $before = fx_account_balance($db, '1400');
        $reversalId = yaman_reverse_entry(
            $db,
            (int)$target['id'],
            'purchase_card_edit_reversal',
            (int)$target['id'],
            'عكس قيد تعديل رصيد بطاقة شراء محذوفة (قيد ' . (int)$target['id'] . '): ' . (string)$target['description'],
            $userId
        );
        if ($reversalId === null) throw new RuntimeException('Reversal returned nothing.');
        $reversalEntry = fx_entry($db, $reversalId);
        if ($reversalEntry === null || (int)$reversalEntry['source_id'] !== (int)$target['id']) {
            throw new RuntimeException("Reversal entry #$reversalId does not point at entry #{$target['id']}; rolling back.");
        }
        $after = fx_account_balance($db, '1400');
        if ($before === null || $after === null || abs(($after['balance'] - $before['balance']) - 100.00) > 0.01) {
            throw new RuntimeException('1400 did not increase by exactly 100.00 (before ' . fx_money($before['balance'] ?? null)
                . ', after ' . fx_money($after['balance'] ?? null) . '); rolling back.');
        }
        $db->commit();

        echo "\nDone.\n";
        echo 'Residue entry id: #' . $target['id'] . ' (source purchase_card_edit/' . $target['source_id'] . ")\n";
        echo 'Reversal entry id: #' . $reversalId . "\n";
        fx_print_balance($db, '1400');
        fx_print_balance_sheet_diff($db);
        echo "Now DELETE fix_order6_cogs.php from the server/repo.\n";
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo "\nFailed, rolled back, nothing changed: " . $e->getMessage() . "\n";
    }
    exit;
}

if ($action !== 'order6_cogs') {
    http_response_code(400);
    exit("Unknown action. Use action=order6_cogs (default) or action=card_residue.\n");
}

// ---- Item 4: order 6 COGS -------------------------------------------------
$orderStmt = $db->prepare('SELECT * FROM customer_orders WHERE id=?');
$orderStmt->execute([ORDER_ID]);
$order = $orderStmt->fetch(PDO::FETCH_ASSOC);
if (!$order) exit('Order ' . ORDER_ID . " not found.\n");
echo 'Order: id=' . $order['id'] . ' number=' . ($order['order_number'] ?? '') . ' status=' . $order['status']
    . ' final_amount=' . fx_money((float)$order['final_amount'])
    . ' basket_id=' . var_export($order['basket_id'] ?? null, true)
    . ' purchase_group_id=' . var_export($order['purchase_group_id'] ?? null, true) . "\n";
$links = $db->prepare('SELECT id, basket_id, quantity, unit_price, total_price FROM basket_items WHERE order_id=?');
$links->execute([ORDER_ID]);
echo 'basket_items links: ' . json_encode($links->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) . "\n\n";

$entry29 = fx_entry($db, BAD_COGS_ENTRY_ID);
fx_print_entry('Entry ' . BAD_COGS_ENTRY_ID . ' (the whole-pool COGS)', $entry29);
$reversal29 = fx_active_reversal_of($db, BAD_COGS_ENTRY_ID, 'orders_cogs_reversal');
echo 'Entry ' . BAD_COGS_ENTRY_ID . ' already reversed: ' . ($reversal29 ? "yes, by entry #$reversal29" : 'no') . "\n";
echo "Active COGS entries for order " . ORDER_ID . ":\n";
$activeCogs = fx_active_cogs_entries($db, ORDER_ID);
if (!$activeCogs) echo "  (none)\n";
foreach ($activeCogs as $active) fx_print_entry('  active COGS', $active);
echo "\n";

$computed = fx_computed_share($db, $order);
foreach ($computed['breakdown'] as $line) echo "$line\n";
echo 'Computed share to post: ' . fx_money($computed['cost']) . " (source: {$computed['source']})\n\n";
fx_print_balance($db, '1300');
fx_print_balance($db, '5000');
echo 'Order ' . ORDER_ID . ' in yaman_delivered_orders_without_cogs: ' . (fx_order_in_without_cogs($db, ORDER_ID) ? 'yes' : 'no') . "\n";

if (!$confirm) {
    echo "\nRead-only. To reverse entry " . BAD_COGS_ENTRY_ID . " and re-post the computed share, add &confirm=1\n";
    exit;
}

$userId = fx_user_id($db);
if ($userId < 1) exit("\nNo user id available (not logged in and no admin user found). Nothing changed.\n");

$db->beginTransaction();
try {
    $lock = $db->prepare('SELECT * FROM customer_orders WHERE id=? FOR UPDATE');
    $lock->execute([ORDER_ID]);
    $freshOrder = $lock->fetch(PDO::FETCH_ASSOC);
    if (!$freshOrder) throw new RuntimeException('Order ' . ORDER_ID . ' disappeared.');

    $locked29 = fx_entry($db, BAD_COGS_ENTRY_ID, true);
    if ($locked29 === null) throw new RuntimeException('Entry ' . BAD_COGS_ENTRY_ID . ' not found; refusing to guess.');
    if ($locked29['source_module'] !== 'orders_cogs' || (int)$locked29['source_id'] !== ORDER_ID) {
        throw new RuntimeException('Entry ' . BAD_COGS_ENTRY_ID . " is {$locked29['source_module']}/{$locked29['source_id']}, not orders_cogs/" . ORDER_ID . '; refusing to reverse it.');
    }

    $reversalId = fx_active_reversal_of($db, BAD_COGS_ENTRY_ID, 'orders_cogs_reversal');
    $activeNow = fx_active_cogs_entries($db, ORDER_ID);

    if ($reversalId !== null && $activeNow) {
        // Idempotent re-run: entry 29 already reversed and a replacement
        // COGS entry is active. Change nothing.
        $existing = $activeNow[count($activeNow) - 1];
        $balance1300 = fx_account_balance($db, '1300');
        $without = fx_order_in_without_cogs($db, ORDER_ID);
        $db->commit();
        echo "\nAlready fixed (idempotent, nothing changed).\n";
        echo 'Reversal entry id: #' . $reversalId . "\n";
        echo 'Active COGS entry id: #' . $existing['id'] . ' amount ' . fx_money($existing['debit_total']) . "\n";
        echo '1300 balance: ' . fx_money($balance1300['balance'] ?? null) . "\n";
        echo 'Order ' . ORDER_ID . ' still in yaman_delivered_orders_without_cogs: ' . ($without ? 'yes' : 'no') . "\n";
        echo "Now DELETE fix_order6_cogs.php from the server/repo.\n";
        exit;
    }

    // Recompute inside the transaction, under the order lock.
    $computedNow = fx_computed_share($db, $freshOrder);
    if ($computedNow['cost'] === null || $computedNow['cost'] <= 0) {
        throw new RuntimeException('No resolvable COGS cost for order ' . ORDER_ID . '; refusing to reverse entry ' . BAD_COGS_ENTRY_ID . ' with nothing to re-post.');
    }
    if ($computedNow['whole_pool_guard']) {
        throw new RuntimeException('Computed share is still the whole basket pool while the group denominator is larger; the denominator fix is not in effect. Refusing.');
    }

    if ($reversalId === null) {
        $activeIds = array_map(static fn(array $e): int => (int)$e['id'], $activeNow);
        if ($activeIds !== [BAD_COGS_ENTRY_ID]) {
            throw new RuntimeException('Active COGS entries for order ' . ORDER_ID . ' are [' . implode(',', $activeIds)
                . '], not exactly [' . BAD_COGS_ENTRY_ID . ']; refusing to reverse a different entry.');
        }
        $reversalId = yaman_reverse_active_order_cogs(
            $db,
            ORDER_ID,
            date('Y-m-d'),
            'عكس تكلفة مبيعات الطلب ' . (string)($freshOrder['order_number'] ?? ORDER_ID)
                . ' (قيد ' . BAD_COGS_ENTRY_ID . ') لتصحيح توزيع تكلفة السلة على مجموعة الشراء',
            $userId
        );
        if ($reversalId === null) throw new RuntimeException('Reversal of entry ' . BAD_COGS_ENTRY_ID . ' returned nothing.');
        $reversalEntry = fx_entry($db, $reversalId);
        if ($reversalEntry === null || (int)$reversalEntry['source_id'] !== BAD_COGS_ENTRY_ID) {
            throw new RuntimeException("Reversal entry #$reversalId does not point at entry " . BAD_COGS_ENTRY_ID . '; rolling back.');
        }
    }

    $newEntryId = yaman_post_delivered_order_cogs($db, $freshOrder, $userId);
    if ($newEntryId === null) {
        throw new RuntimeException('yaman_post_delivered_order_cogs posted nothing (not delivered, no active revenue, or no cost); rolling back so entry '
            . BAD_COGS_ENTRY_ID . ' is not left reversed with no COGS.');
    }
    $newEntry = fx_entry($db, $newEntryId);
    if ($newEntry === null || abs($newEntry['debit_total'] - $computedNow['cost']) > 0.01) {
        throw new RuntimeException("New COGS entry #$newEntryId amount " . fx_money($newEntry['debit_total'] ?? null)
            . ' does not match computed share ' . fx_money($computedNow['cost']) . '; rolling back.');
    }
    $db->commit();

    echo "\nDone.\n";
    echo 'Reversal entry id: #' . $reversalId . ' (reverses entry ' . BAD_COGS_ENTRY_ID . ")\n";
    echo 'New COGS entry id: #' . $newEntryId . ' amount ' . fx_money($newEntry['debit_total']) . "\n";
    fx_print_balance($db, '1300');
    fx_print_balance($db, '5000');
    echo 'Order ' . ORDER_ID . ' still in yaman_delivered_orders_without_cogs: ' . (fx_order_in_without_cogs($db, ORDER_ID) ? 'yes' : 'no') . "\n";
    echo "Now DELETE fix_order6_cogs.php from the server/repo.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo "\nFailed, rolled back, nothing changed: " . $e->getMessage() . "\n";
}
