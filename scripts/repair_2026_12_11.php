<?php
declare(strict_types=1);

// Staging-only accounting repair for the 2026-12-11 reviewed findings.
// Dry-run is the default. Never add a production mode to this script.

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$args = $argv;
array_shift($args);
$isStagingFlag = in_array('--i-am-staging', $args, true);
$commitMode = in_array('--commit', $args, true);
if (!$isStagingFlag) {
    fwrite(STDERR, "Refusing to run without --i-am-staging.\n");
    exit(2);
}
if (array_diff($args, ['--i-am-staging', '--commit'])) {
    fwrite(STDERR, "Unsupported argument. This script has no production mode.\n");
    exit(2);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/accounting_functions.php';
require_once __DIR__ . '/../includes/order_accounting_helpers.php';

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
$dbServer = (string)$db->query('SELECT @@hostname')->fetchColumn();
$configuredHost = defined('DB_HOST') ? (string)DB_HOST : 'unknown';
echo "Connected database: {$dbName}\nConfigured DB host: {$configuredHost}\nMySQL host: {$dbServer}\n";
if ($dbName !== 'yaman_staging' || preg_match('/yamanstore\.org|production|prod/i', $configuredHost . ' ' . $dbServer)) {
    fwrite(STDERR, "Refusing: target is not the approved staging database.\n");
    exit(3);
}
echo $commitMode ? "Mode: COMMIT (staging only)\n" : "Mode: DRY RUN — no database changes\n";
$rowLock = $commitMode ? ' FOR UPDATE' : '';

function repair_lines(PDO $db, int $entryId): array
{
    $stmt = $db->prepare('SELECT account_id,type,ROUND(SUM(amount),2) amount FROM journal_entry_items WHERE entry_id=? GROUP BY account_id,type ORDER BY account_id,type');
    $stmt->execute([$entryId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function repair_signature(array $lines, bool $reverse = false): array
{
    $out = [];
    foreach ($lines as $line) {
        $side = (string)$line['type'];
        if ($reverse) $side = $side === 'debit' ? 'credit' : 'debit';
        $key = (int)$line['account_id'] . ':' . $side;
        $out[$key] = round(($out[$key] ?? 0.0) + (float)$line['amount'], 2);
    }
    ksort($out, SORT_STRING);
    return $out;
}

function repair_balances(PDO $db, ?int $omitEntryId = null): array
{
    $sql = "SELECT je.id, ROUND(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0),2) debit,
        ROUND(COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0),2) credit
        FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id";
    if ($omitEntryId !== null) $sql .= ' WHERE je.id <> ' . (int)$omitEntryId;
    $sql .= ' GROUP BY je.id HAVING ABS(debit-credit)>0.01 ORDER BY je.id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function repair_account_balances(PDO $db, ?int $omitEntryId = null): array
{
    $sql = "SELECT a.id,a.code,a.name,a.type,
        ROUND(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0),2) debit_natural
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id
        LEFT JOIN journal_entries je ON je.id=jei.entry_id";
    if ($omitEntryId !== null) $sql .= ' AND je.id <> ' . (int)$omitEntryId;
    $sql .= " WHERE a.code IN ('1100','1300','1400','2400','3000','4000','4200','4900','5000','5300')
        GROUP BY a.id,a.code,a.name,a.type ORDER BY a.code";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['balance'] = in_array($row['type'], ['asset','expense','contra_revenue'], true)
            ? (float)$row['debit_natural'] : -(float)$row['debit_natural'];
    }
    unset($row);
    return $rows;
}

function repair_print_table(string $title, array $headers, array $rows): void
{
    echo "\n{$title}\n";
    echo implode("\t", $headers) . "\n";
    foreach ($rows as $row) echo implode("\t", array_map(static fn($value) => (string)$value, $row)) . "\n";
    if (!$rows) echo "(none)\n";
}

function repair_cancel_status_sql(string $alias = 'o'): string
{
    return "LOWER({$alias}.status) IN ('cancelled','canceled') OR {$alias}.status LIKE '%ملغ%'";
}

$db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
if (!$commitMode) $db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $orderStmt = $db->prepare('SELECT * FROM customer_orders WHERE id=1' . $rowLock);
    $orderStmt->execute();
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order || !in_array((string)$order['order_number'], ['1','ORD-1'], true)) {
        throw new RuntimeException('Expected customer_orders.id=1 / ORD-1 (stored as either 1 or ORD-1); found a different or missing order.');
    }
    $displayOrderNumber = str_starts_with((string)$order['order_number'],'ORD-') ? (string)$order['order_number'] : 'ORD-' . (string)$order['order_number'];

    $journalStmt = $db->prepare('SELECT id,source_module,source_id,description FROM journal_entries WHERE id IN (2,3,4,5) ORDER BY id' . $rowLock);
    $journalStmt->execute();
    $entries = [];
    foreach ($journalStmt->fetchAll(PDO::FETCH_ASSOC) as $entry) $entries[(int)$entry['id']] = $entry;
    $duplicateId = null;
    $duplicateReason = 'Not proven; entry #4 will be preserved.';
    if (isset($entries[2], $entries[3], $entries[4], $entries[5])
        && $entries[2]['source_module'] === 'orders' && (int)$entries[2]['source_id'] === 1
        && $entries[3]['source_module'] === 'order_cancel_reversal' && (int)$entries[3]['source_id'] === 1
        && $entries[4]['source_module'] === 'orders_reversal' && (int)$entries[4]['source_id'] === 2
        && $entries[5]['source_module'] === 'orders' && (int)$entries[5]['source_id'] === 1
        && (int)$entries[2]['id'] < (int)$entries[3]['id'] && (int)$entries[3]['id'] < (int)$entries[4]['id'] && (int)$entries[4]['id'] < (int)$entries[5]['id']) {
        $base = repair_lines($db, 2);
        $cancel = repair_lines($db, 3);
        $candidate = repair_lines($db, 4);
        $refs = $db->prepare('SELECT id,source_module,source_id FROM journal_entries WHERE source_id=4 AND id<>4' . $rowLock);
        $refs->execute();
        $referenceRows = $refs->fetchAll(PDO::FETCH_ASSOC);
        if (repair_signature($base, true) === repair_signature($cancel)
            && repair_signature($base, true) === repair_signature($candidate)
            && !$referenceRows) {
            $duplicateId = 4;
            $duplicateReason = 'Proven duplicate: #4 exactly reverses #2 like #3, follows #3, precedes replacement #5, and no journal entry references #4.';
        } else {
            $duplicateReason = 'Refused deletion: line signatures differ or another journal entry references #4.';
        }
    }

    echo "\n{$displayOrderNumber} before: " . json_encode([
        'id'=>(int)$order['id'], 'stored_order_number'=>$order['order_number'], 'status'=>$order['status'], 'final_amount'=>$order['final_amount'],
        'paid_amount'=>$order['paid_amount'], 'automatic_discount_percentage'=>$order['automatic_discount_percentage'] ?? null,
        'automatic_discount_amount'=>$order['automatic_discount_amount'] ?? null, 'discount_amount'=>$order['discount_amount'] ?? null,
        'subtotal_amount'=>$order['subtotal_amount'] ?? null, 'total_amount'=>$order['total_amount'] ?? null,
    ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n";
    echo "ORD-1 planned: automatic_discount_percentage=0, automatic_discount_amount=0.00, discount_amount=0.00, final_amount=550000.00; preserve subtotal/shipping/paid.\n";
    echo "Duplicate journal check: {$duplicateReason}\n";
    foreach ([2,3,4,5] as $entryId) {
        if (!isset($entries[$entryId])) { echo "Journal #{$entryId}: not found\n"; continue; }
        echo 'Journal #' . $entryId . ' ' . $entries[$entryId]['source_module'] . ' source_id=' . $entries[$entryId]['source_id'] . ' lines=' . json_encode(repair_lines($db,$entryId)) . "\n";
    }

    $invalid = $db->query("SELECT o.id,o.order_number,o.status,
        (SELECT cos.status_key FROM order_state_history h JOIN customer_order_statuses cos
          ON h.status=cos.status_key OR h.status=cos.status_name_ar
          WHERE h.order_id=o.id ORDER BY h.created_at DESC,h.id DESC LIMIT 1) AS latest_valid_status
        FROM customer_orders o LEFT JOIN customer_order_statuses current_status ON current_status.status_key=o.status
        WHERE current_status.status_key IS NULL ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
    $statusPlan = [];
    $unrecoverable = [];
    foreach ($invalid as $row) {
        if (!empty($row['latest_valid_status'])) $statusPlan[] = $row;
        else $unrecoverable[] = $row;
    }
    repair_print_table('Invalid order statuses to repair', ['order','before','after'], array_map(static fn($r)=>[$r['order_number'],$r['status'],$r['latest_valid_status']],$statusPlan));
    repair_print_table('Invalid order statuses with no valid history (manual follow-up)', ['order','current status'], array_map(static fn($r)=>[$r['order_number'],$r['status']],$unrecoverable));

    $missingCogs = $db->query("SELECT o.id,o.order_number,o.status FROM customer_orders o
        JOIN customer_order_statuses s ON s.status_key=o.status
        WHERE (s.status_key LIKE '%deliver%' OR s.status_name_ar LIKE '%تسليم%') AND o.basket_id IS NOT NULL AND o.basket_id>0
        AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=o.id
            AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id))
        ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
    if ($missingCogs) {
        echo "WARNING: delivered orders appear to need COGS; repair script will not post COGS:\n";
        foreach ($missingCogs as $row) echo "  {$row['order_number']} status={$row['status']} — no 5000 entry will be created.\n";
    }

    $accountsBefore = repair_account_balances($db);
    $balancesBefore = repair_balances($db);
    $accountByCode = [];
    foreach ($accountsBefore as $row) $accountByCode[(string)$row['code']] = $row;

    $plannedStatusByOrder=[];
    foreach($statusPlan as $row)$plannedStatusByOrder[(int)$row['id']]=(string)$row['latest_valid_status'];
    $openOrderRows=$db->query('SELECT id,status,final_amount,paid_amount FROM customer_orders')->fetchAll(PDO::FETCH_ASSOC);
    $arTarget=0.0;
    foreach($openOrderRows as $openOrder){
        $projectedStatus=$plannedStatusByOrder[(int)$openOrder['id']]??(string)$openOrder['status'];
        if(!yaman_order_status_is_cancelled($db,$projectedStatus)) $arTarget+=(float)$openOrder['final_amount']-(float)$openOrder['paid_amount'];
    }
    $arTarget=round($arTarget,2);
    $currentAr = (float)($accountByCode['1100']['balance'] ?? 0);
    $afterDuplicateAr = $currentAr;
    if ($duplicateId === 4) {
        foreach (repair_lines($db,4) as $line) {
            if ((int)$line['account_id'] !== (int)($accountByCode['1100']['id'] ?? 0)) continue;
            $afterDuplicateAr += $line['type'] === 'debit' ? -(float)$line['amount'] : (float)$line['amount'];
        }
    }
    $arCorrection = round($arTarget - $afterDuplicateAr, 2);
    $repairJournalExistsStmt = $db->prepare("SELECT id FROM journal_entries WHERE source_module='repair_2026_12_11' AND source_id=1 LIMIT 1" . $rowLock);
    $repairJournalExistsStmt->execute();
    $existingRepairEntry = (int)$repairJournalExistsStmt->fetchColumn();
    echo sprintf("\n1100 reconciliation: current %.2f; after proven duplicate removal %.2f; non-cancelled orders target %.2f; planned correction %.2f\n", $currentAr, $afterDuplicateAr, $arTarget, $arCorrection);
    if (abs($arCorrection) > 0.01 && $existingRepairEntry) {
        throw new RuntimeException('A repair correction entry already exists but the AR difference remains; refusing to stack another correction.');
    }
    if (abs($arCorrection) > 0.01) {
        $retainedId = (int)(get_accounting_setting($db,'default_retained_earnings_id') ?: 0);
        $retainedAccount = null;
        if ($retainedId > 0) {
            $retainedStmt=$db->prepare('SELECT code,name FROM accounts WHERE id=?');
            $retainedStmt->execute([$retainedId]);
            $retainedAccount=$retainedStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        echo 'Planned balanced correction: ' . json_encode($arCorrection > 0
            ? [['account'=>'1100 العملاء','side'=>'debit','amount'=>$arCorrection],['account'=>$retainedAccount ? $retainedAccount['code'].' '.$retainedAccount['name'] : 'default_retained_earnings_id (unresolved)','side'=>'credit','amount'=>$arCorrection]]
            : [['account'=>$retainedAccount ? $retainedAccount['code'].' '.$retainedAccount['name'] : 'default_retained_earnings_id (unresolved)','side'=>'debit','amount'=>abs($arCorrection)],['account'=>'1100 العملاء','side'=>'credit','amount'=>abs($arCorrection)]], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo "Planned balanced correction: none; 1100 already agrees with open-order receivables after the proven duplicate removal.\n";
    }

    $statusColumn = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_state_history' AND COLUMN_NAME='changed_by_id'")->fetchColumn();
    if ($statusPlan && $statusColumn === false) throw new RuntimeException('order_state_history.changed_by_id is missing; cannot log status repairs.');

    $canCommit = $duplicateId === 4 || abs((float)$order['final_amount']-550000.0)>0.001
        || (float)($order['automatic_discount_percentage'] ?? 0)!==0.0
        || (float)($order['automatic_discount_amount'] ?? 0)!==0.0
        || (float)($order['discount_amount'] ?? 0)!==0.0
        || abs($arCorrection)>0.01 || (bool)$statusPlan;
    if ($unrecoverable) echo "Manual status rows remain untouched as requested.\n";
    if ($missingCogs) echo "Any missing COGS entries remain untouched; this script never posts cost of sales.\n";

    if ($commitMode && $missingCogs) throw new RuntimeException('Delivered orders need COGS review; refusing all repair writes as instructed.');
    if ($commitMode && $canCommit) {
        if ($duplicateId !== 4 && isset($entries[4])) {
            throw new RuntimeException('Duplicate reversal #4 was not proven safe; refusing all commit changes.');
        }
        if ($duplicateId === 4) {
            $db->prepare('DELETE FROM journal_entry_items WHERE entry_id=?')->execute([4]);
            $db->prepare("DELETE FROM journal_entries WHERE id=? AND source_module='orders_reversal' AND source_id=2")->execute([4]);
            if ($db->rowCount() !== 1) throw new RuntimeException('Duplicate journal #4 changed during repair; rolling back.');
        }
        $discountPercentageColumn = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_orders' AND COLUMN_NAME='discount_percentage'")->fetchColumn();
        if ((int)$discountPercentageColumn > 0) {
            $db->prepare('UPDATE customer_orders SET automatic_discount_percentage=0, automatic_discount_amount=0, discount_percentage=0, discount_amount=0, final_amount=550000 WHERE id=? AND order_number=?')->execute([1,(string)$order['order_number']]);
        } else {
            $db->prepare('UPDATE customer_orders SET automatic_discount_percentage=0, automatic_discount_amount=0, discount_amount=0, final_amount=550000 WHERE id=? AND order_number=?')->execute([1,(string)$order['order_number']]);
        }

        if (abs($arCorrection)>0.01) {
            $retainedId = (int)(get_accounting_setting($db,'default_retained_earnings_id') ?: 0);
            if ($retainedId < 1) throw new RuntimeException('AR correction is needed but default retained earnings is not configured.');
            $items = $arCorrection > 0
                ? [['account_id'=>(int)$accountByCode['1100']['id'],'type'=>'debit','amount'=>$arCorrection],['account_id'=>$retainedId,'type'=>'credit','amount'=>$arCorrection]]
                : [['account_id'=>$retainedId,'type'=>'debit','amount'=>abs($arCorrection)],['account_id'=>(int)$accountByCode['1100']['id'],'type'=>'credit','amount'=>abs($arCorrection)]];
            create_journal_entry($db,date('Y-m-d'),'تصحيح رصيد العملاء بعد إصلاح ORD-1',$items,'repair_2026_12_11',1,0);
        }

        foreach ($statusPlan as $row) {
            $db->prepare('UPDATE customer_orders SET status=? WHERE id=?')->execute([$row['latest_valid_status'],$row['id']]);
            $note = 'إصلاح آلي: استعادة أحدث حالة صالحة من سجل الحالات أثناء صيانة محاسبية بتاريخ 2026-12-11.';
            $history = $db->prepare('INSERT INTO order_state_history (order_id,status,changed_by_id,notes,created_at) VALUES (?,?,NULL,?,NOW())');
            $history->execute([$row['id'],$row['latest_valid_status'],$note]);
        }
    }

    $remainingUnbalanced = repair_balances($db,$commitMode ? null : $duplicateId);
    if ($remainingUnbalanced) {
        echo "Unbalanced entries after planned changes:\n";
        foreach ($remainingUnbalanced as $row) echo "  #{$row['id']}: Dr {$row['debit']} / Cr {$row['credit']}\n";
        if ($commitMode) throw new RuntimeException('Journal balance verification failed; rolling back repair.');
    } else echo "Journal verification: every remaining entry balances within 0.01.\n";

    if ($commitMode) {
        $db->commit();
        echo "Commit complete.\n";
        $accountsAfter = repair_account_balances($db);
    } else {
        $db->rollBack();
        $accountsAfter = repair_account_balances($db,$duplicateId);
        $afterByCode = [];
        foreach ($accountsAfter as $row) $afterByCode[(string)$row['code']]=$row;
        if ($duplicateId === 4) {
            foreach (repair_lines($db,4) as $line) {
                $accountId=(int)$line['account_id'];
                foreach ($afterByCode as &$row) if ((int)$row['id']===$accountId) {
                    $delta=$line['type']==='debit'?-(float)$line['amount']:(float)$line['amount'];
                    $row['balance']=round((float)$row['balance']+$delta,2);
                }
                unset($row);
            }
        }
        if (abs($arCorrection)>0.01 && isset($afterByCode['1100'])) $afterByCode['1100']['balance']=round((float)$afterByCode['1100']['balance']+$arCorrection,2);
        $accountsAfter=array_values($afterByCode);
    }

    $afterByCode=[]; foreach($accountsAfter as $row)$afterByCode[(string)$row['code']]=$row;
    $summary=[];
    foreach(['1100','1300','1400','2400','3000','4000','4200','4900','5000','5300'] as $code){
        if(!isset($accountByCode[$code]))continue;
        $summary[]=[$code,$accountByCode[$code]['name'],number_format((float)$accountByCode[$code]['balance'],2,'.',','),number_format((float)($afterByCode[$code]['balance']??$accountByCode[$code]['balance']),2,'.',',')];
    }
    repair_print_table('Account balances: before / after', ['account code','account name','before','after'], $summary);
    $statusSummary=[];
    foreach($statusPlan as $row)$statusSummary[]=[$row['order_number'],$row['status'],$row['latest_valid_status']];
    repair_print_table('Order statuses: before / after', ['order number','before status','after status'], $statusSummary);
    echo "Repair plan complete. COGS postings performed: 0.\n";
    if (!$commitMode) echo "Dry run rolled back its read-only transaction; no writes were made.\n";
    if ($missingCogs) echo "STOP CONDITION: delivered-order COGS needs review before any repair commit.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Repair stopped: " . $e->getMessage() . "\n");
    exit(4);
}
