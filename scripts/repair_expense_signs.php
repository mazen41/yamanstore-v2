<?php
/**
 * Dry-run / apply script to detect and repair reversed-sign expense journal entries
 * (where an expense account was credited instead of debited on a non-reversal expense posting).
 *
 * Usage:
 *   php scripts/repair_expense_signs.php           # Dry-run (default, makes no changes)
 *   php scripts/repair_expense_signs.php --apply   # Apply inside a transaction
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$apply = in_array('--apply', $argv ?? [], true);

$sql = "
    SELECT je.id AS entry_id, je.entry_date, je.transaction_number, je.source_module, je.description,
           jei.id AS item_id, jei.account_id, a.code AS account_code, a.name AS account_name,
           jei.type AS line_type, jei.amount
    FROM journal_entries je
    JOIN journal_entry_items jei ON jei.entry_id = je.id
    JOIN accounts a ON a.id = jei.account_id
    WHERE a.type = 'expense'
      AND jei.type = 'credit'
      AND COALESCE(je.source_module, '') IN ('expenses')
    ORDER BY je.id, jei.id
";

$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
echo 'Mode: ' . ($apply ? 'APPLY' : 'DRY-RUN') . "\n";
echo 'Candidate reversed expense lines: ' . count($rows) . "\n";

if (!$rows) {
    exit(0);
}

foreach ($rows as $r) {
    echo sprintf(
        "  entry #%d (%s %s) item #%d %s %s: %s %.2f\n",
        (int)$r['entry_id'],
        (string)$r['entry_date'],
        (string)$r['transaction_number'],
        (int)$r['item_id'],
        (string)$r['account_code'],
        (string)$r['account_name'],
        (string)$r['line_type'],
        (float)$r['amount']
    );
}

if (!$apply) {
    echo "Dry-run complete. Re-run with --apply to flip matching entry pairs.\n";
    exit(0);
}

$db->beginTransaction();
try {
    $flipped = 0;
    $entryIds = array_values(array_unique(array_map(static fn($r) => (int)$r['entry_id'], $rows)));
    $flipStmt = $db->prepare("UPDATE journal_entry_items SET type = CASE WHEN type = 'debit' THEN 'credit' ELSE 'debit' END WHERE entry_id = ?");
    foreach ($entryIds as $entryId) {
        $flipStmt->execute([$entryId]);
        $flipped += $flipStmt->rowCount();
    }
    $bad = $db->query("
        SELECT je.id
        FROM journal_entries je
        LEFT JOIN journal_entry_items jei ON jei.entry_id = je.id
        GROUP BY je.id
        HAVING ABS(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END), 0)
                 - COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END), 0)) > 0.01
        LIMIT 1
    ")->fetchColumn();
    if ($bad) {
        throw new RuntimeException('Unbalanced journal entry detected after repair: #' . (int)$bad);
    }
    $db->commit();
    echo "Applied: flipped {$flipped} journal lines across " . count($entryIds) . " entries.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Repair failed: ' . $e->getMessage() . "\n");
    exit(1);
}
