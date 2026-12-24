<?php
/**
 * One-off staging data repair (client decision 2026-12-24): basket cost was
 * parked in inventory 1300 at basket purchase and moved to COGS 5000 on
 * order delivery. Now cost is expensed at purchase, so every basket cost
 * still sitting in 1300 moves to 5000 with ONE dated journal entry per
 * basket: Dr 5000 / Cr 1300, source 'basket_cogs_repair', source_id =
 * basket id. No other 1300 balance is touched.
 *
 * Per basket:  repair = net 1300 debited by its purchase entries
 *                     - net 1300 already credited by legacy per-order COGS
 *                       entries for that basket's orders
 *                     - net already moved by a previous run of this script
 * so re-running posts nothing twice (idempotent).
 *
 * Read-only dry run by default; add &confirm=1 to apply. DELETE/STUB after
 * use. Staging host + token only.
 */
$TOKEN = '50771e3054f85d1595d4cf45e44c9ae7';
$host = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
if ($host !== 'staging.yamanstore.org') { http_response_code(403); exit('Staging only.'); }
if (!hash_equals($TOKEN, (string)($_GET['token'] ?? ''))) { http_response_code(403); exit('Bad token.'); }
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/accounting_functions.php';
require_once __DIR__ . '/includes/ledger_reports.php';
header('Content-Type: text/plain; charset=UTF-8');

$confirm = ($_GET['confirm'] ?? '') === '1';
$today = date('Y-m-d');
function money($n): string { return number_format((float)$n, 2); }

function account_by_code(PDO $db, string $code): array
{
    $stmt = $db->prepare("SELECT id, code, name, type FROM accounts WHERE code = ? ORDER BY id");
    $stmt->execute([$code]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function account_net(PDO $db, int $accountId): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE -amount END),0)
        FROM journal_entry_items WHERE account_id = ?");
    $stmt->execute([$accountId]);
    return round((float)$stmt->fetchColumn(), 2);
}

/** Full repair plan + reconciliation + ambiguity flags. Read-only. */
function repair_plan(PDO $db, int $invId): array
{
    // Net 1300 (debit - credit) per basket from purchase entries + reversals.
    $purchase = [];
    $stmt = $db->prepare("SELECT CASE WHEN je.source_module = 'baskets' THEN je.source_id ELSE orig.source_id END AS basket_id,
            COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net
        FROM journal_entries je
        LEFT JOIN journal_entries orig ON orig.id = je.source_id AND je.source_module = 'baskets_reversal'
        JOIN journal_entry_items jei ON jei.entry_id = je.id AND jei.account_id = ?
        WHERE je.source_module IN ('baskets','baskets_reversal')
        GROUP BY basket_id");
    $stmt->execute([$invId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $purchase[(int)$r['basket_id']] = round((float)$r['net'], 2);

    // Net 1300 already moved to 5000 by legacy per-order COGS, per basket
    // (order attributed by basket_id, falling back to basket_items link).
    $legacyMoved = [];
    $unattributedCogs = [];
    $multiBasketOrders = [];
    $stmt = $db->prepare("SELECT je.id, je.source_id AS order_id,
            COALESCE(o.basket_id, (SELECT MIN(bi.basket_id) FROM basket_items bi WHERE bi.order_id = o.id)) AS basket_id,
            (SELECT COUNT(DISTINCT bi2.basket_id) FROM basket_items bi2 WHERE bi2.order_id = o.id) AS item_baskets,
            COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net1300
        FROM journal_entries je
        LEFT JOIN journal_entries orig ON orig.id = je.source_id AND je.source_module = 'orders_cogs_reversal'
        LEFT JOIN journal_entries rev ON rev.id = je.source_id AND je.source_module = 'orders_cogs_reversal_reversal'
        LEFT JOIN journal_entries orig2 ON orig2.id = rev.source_id
        LEFT JOIN customer_orders o ON o.id = CASE
            WHEN je.source_module = 'orders_cogs' THEN je.source_id
            WHEN je.source_module = 'orders_cogs_reversal' THEN orig.source_id
            ELSE orig2.source_id END
        JOIN journal_entry_items jei ON jei.entry_id = je.id AND jei.account_id = ?
        WHERE je.source_module IN ('orders_cogs','orders_cogs_reversal','orders_cogs_reversal_reversal')
        GROUP BY je.id, je.source_id, basket_id, item_baskets");
    $stmt->execute([$invId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $moved = round(-(float)$r['net1300'], 2); // credit to 1300 = cost already in 5000
        if (empty($r['basket_id'])) { $unattributedCogs[] = $r + ['moved' => $moved]; continue; }
        if ((int)$r['item_baskets'] > 1) $multiBasketOrders[] = $r;
        $bid = (int)$r['basket_id'];
        $legacyMoved[$bid] = round(($legacyMoved[$bid] ?? 0) + $moved, 2);
    }

    // Net already moved by previous runs of this repair, per basket.
    $already = [];
    $stmt = $db->prepare("SELECT CASE WHEN je.source_module = 'basket_cogs_repair' THEN je.source_id ELSE orig.source_id END AS basket_id,
            COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net
        FROM journal_entries je
        LEFT JOIN journal_entries orig ON orig.id = je.source_id AND je.source_module = 'basket_cogs_repair_reversal'
        JOIN journal_entry_items jei ON jei.entry_id = je.id AND jei.account_id = ?
        WHERE je.source_module IN ('basket_cogs_repair','basket_cogs_repair_reversal')
        GROUP BY basket_id");
    $stmt->execute([$invId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $already[(int)$r['basket_id']] = round(-(float)$r['net'], 2);

    $basketIds = array_unique(array_merge(array_keys($purchase), array_keys($legacyMoved), array_keys($already)));
    sort($basketIds);
    $rows = [];
    $flags = [];
    foreach ($basketIds as $bid) {
        $p = $purchase[$bid] ?? 0.0;
        $l = $legacyMoved[$bid] ?? 0.0;
        $a = $already[$bid] ?? 0.0;
        $amount = round($p - $l - $a, 2);
        $bStmt = $db->prepare('SELECT basket_code, status FROM purchase_baskets WHERE id = ?');
        $bStmt->execute([$bid]);
        $basket = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$basket && abs($amount) > 0.005) $flags[] = "basket #$bid missing from purchase_baskets but repair amount is " . money($amount);
        if ($amount < -0.005) $flags[] = "basket #$bid repair amount negative (" . money($amount) . '): purchase ' . money($p) . ', legacy COGS moved ' . money($l) . ', already repaired ' . money($a);
        $rows[] = ['basket_id' => $bid, 'code' => $basket['basket_code'] ?? '(missing)',
                   'status' => $basket['status'] ?? '-', 'purchase_net_1300' => $p,
                   'legacy_cogs_moved' => $l, 'already_repaired' => $a, 'repair_amount' => $amount];
    }
    if ($unattributedCogs) $flags[] = count($unattributedCogs) . ' legacy orders_cogs entr(ies) cannot be attributed to a basket';
    if ($multiBasketOrders) $flags[] = count($multiBasketOrders) . ' legacy COGS order(s) link to multiple baskets via basket_items';

    // Whole-1300 reconciliation by source module.
    $bySource = [];
    $stmt = $db->prepare("SELECT COALESCE(je.source_module,'(null)') AS src,
            COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0) AS net
        FROM journal_entries je JOIN journal_entry_items jei ON jei.entry_id = je.id AND jei.account_id = ?
        GROUP BY src ORDER BY src");
    $stmt->execute([$invId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $bySource[$r['src']] = round((float)$r['net'], 2);

    return ['rows' => $rows, 'flags' => $flags, 'by_source' => $bySource,
            'unattributed' => $unattributedCogs];
}

function print_state(PDO $db, string $label, string $today, int $invId, int $cogsId): void
{
    $bs = yaman_ledger_balance_sheet($db, $today);
    $pl = yaman_ledger_profit_loss($db, date('Y-01-01'), $today);
    echo "$label\n";
    echo '  1300 net (debit): ' . money(account_net($db, $invId)) . "\n";
    echo '  5000 net (debit): ' . money(account_net($db, $cogsId)) . "\n";
    echo '  P&L ' . date('Y') . " YTD: revenue " . money($pl['revenue']) . ', expenses ' . money($pl['expenses'])
       . ', net ' . money($pl['net_profit']) . "\n";
    echo '  Period result (BS equity): ' . money(yaman_ledger_retained_earnings($db, $today)) . "\n";
    echo '  Balance sheet as of ' . $today . ': assets ' . money($bs['assets_total'])
       . ', liabilities+equity ' . money($bs['liabilities_total'] + $bs['equity_total'])
       . ', difference ' . money($bs['difference']) . "\n";
    echo '  Journal entries: ' . $db->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn() . "\n";
}

try {
    $invAccounts = account_by_code($db, '1300');
    $cogsAccounts = account_by_code($db, '5000');
    echo "Basket COGS repair 1300 -> 5000 — " . ($confirm ? 'APPLY' : 'DRY RUN (read-only)') . ", date $today\n\n";
    foreach (array_merge($invAccounts, $cogsAccounts) as $a) {
        echo "Account {$a['code']} id={$a['id']} {$a['name']} type={$a['type']}\n";
    }
    if (count($invAccounts) !== 1 || count($cogsAccounts) !== 1) {
        exit("\nSTOP: expected exactly one 1300 and one 5000 account.\n");
    }
    $invId = (int)$invAccounts[0]['id'];
    $cogsId = (int)$cogsAccounts[0]['id'];
    $settingCogs = (int)(get_accounting_setting($db, 'default_cost_of_goods_sold_id') ?: 0);
    $settingInv = (int)(get_accounting_setting($db, 'default_inventory_asset_id') ?: 0);
    $settingPurchases = (int)(get_accounting_setting($db, 'default_purchases_account_id') ?: 0);
    echo "Settings: default_cost_of_goods_sold_id=$settingCogs, default_inventory_asset_id=$settingInv, "
       . "default_purchases_account_id=$settingPurchases\n\n";

    $plan = repair_plan($db, $invId);
    echo "Per-basket plan (repair = purchase net in 1300 - legacy COGS already moved - already repaired):\n";
    $total = 0.0;
    foreach ($plan['rows'] as $r) {
        $total = round($total + max(0.0, $r['repair_amount']), 2);
        echo "  basket #{$r['basket_id']} {$r['code']} [{$r['status']}]: purchase1300=" . money($r['purchase_net_1300'])
           . ' legacyMoved=' . money($r['legacy_cogs_moved']) . ' alreadyRepaired=' . money($r['already_repaired'])
           . ' => repair ' . money($r['repair_amount'])
           . ($r['repair_amount'] > 0.005 ? "  (post Dr5000/Cr1300 " . money($r['repair_amount']) . " dated $today)" : '  (no entry)')
           . "\n";
    }
    if (!$plan['rows']) echo "  (no basket cost in 1300)\n";
    echo 'TOTAL to move: ' . money($total) . "\n\n";

    echo "1300 reconciliation by source module (net debit):\n";
    $sumSources = 0.0;
    foreach ($plan['by_source'] as $src => $net) { $sumSources = round($sumSources + $net, 2); echo "  $src: " . money($net) . "\n"; }
    echo '  sum of sources: ' . money($sumSources) . ' | 1300 balance: ' . money(account_net($db, $invId))
       . ' | predicted 1300 after repair: ' . money(account_net($db, $invId) - $total) . "\n";
    foreach ($plan['unattributed'] as $u) {
        echo "  UNATTRIBUTED legacy COGS entry #{$u['id']} order {$u['order_id']} moved " . money($u['moved']) . "\n";
    }
    echo "\n";
    print_state($db, 'State BEFORE:', $today, $invId, $cogsId);
    echo 'Predicted after: 1300 ' . money(account_net($db, $invId) - $total)
       . ', 5000 ' . money(account_net($db, $cogsId) + $total)
       . ', period result decreases by ' . money($total) . ", BS difference unchanged.\n";

    if ($plan['flags']) {
        echo "\nFLAGS — do not apply until resolved:\n";
        foreach ($plan['flags'] as $f) echo "  - $f\n";
        if ($confirm) exit("\nSTOP: flags present, nothing posted.\n");
    }
    if (!$confirm) {
        echo "\nDry run only. To apply: add &confirm=1\n";
        exit;
    }
    if ($total <= 0.005) exit("\nNothing to move; no entries posted.\n");

    $userId = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    if ($userId < 1) $userId = 1;
    $db->beginTransaction();
    // Recompute inside the transaction; abort if the plan changed.
    $fresh = repair_plan($db, $invId);
    if ($fresh['flags']) { $db->rollBack(); exit("\nSTOP: flags appeared inside transaction, nothing posted.\n"); }
    $posted = [];
    foreach ($fresh['rows'] as $r) {
        if ($r['repair_amount'] <= 0.005) continue;
        $entryId = create_journal_entry($db, $today,
            'نقل تكلفة سلة الشراء ' . $r['code'] . ' من المخزون 1300 إلى تكلفة البضاعة المباعة 5000',
            [['account_id' => $cogsId, 'type' => 'debit', 'amount' => $r['repair_amount']],
             ['account_id' => $invId, 'type' => 'credit', 'amount' => $r['repair_amount']]],
            'basket_cogs_repair', (int)$r['basket_id'], $userId);
        $posted[] = ['basket_id' => $r['basket_id'], 'code' => $r['code'],
                     'amount' => $r['repair_amount'], 'entry_id' => $entryId];
    }
    $db->commit();
    echo "\nAPPLIED. Posted entries:\n";
    foreach ($posted as $p) echo "  entry #{$p['entry_id']} basket #{$p['basket_id']} {$p['code']} Dr5000/Cr1300 " . money($p['amount']) . " dated $today\n";
    echo "\n";
    print_state($db, 'State AFTER:', $today, $invId, $cogsId);
    $again = repair_plan($db, $invId);
    $remaining = 0.0;
    foreach ($again['rows'] as $r) $remaining = round($remaining + max(0.0, $r['repair_amount']), 2);
    echo "\nIdempotence check: remaining to move on re-run = " . money($remaining) . "\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code(500);
    echo "\nERROR: " . $e->getMessage() . "\n";
}
