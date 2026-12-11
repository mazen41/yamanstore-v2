<?php
declare(strict_types=1);

// Remove only the explicitly reviewed 2026-12-11 staging-test residue.
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(2); }
$args = $argv; array_shift($args);
if (!in_array('--i-am-staging', $args, true)) { fwrite(STDERR, "Refusing to run without --i-am-staging.\n"); exit(2); }
if (array_diff($args, ['--i-am-staging', '--commit'])) { fwrite(STDERR, "Unsupported argument.\n"); exit(2); }
$commit = in_array('--commit', $args, true);
require_once __DIR__ . '/../config/database.php';

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
$configuredHost = defined('DB_HOST') ? (string)DB_HOST : 'unknown';
$mysqlHost = (string)$db->query('SELECT @@hostname')->fetchColumn();
echo "Connected database: {$dbName}\nConfigured DB host: {$configuredHost}\nMySQL host: {$mysqlHost}\n";
if ($dbName !== 'yaman_staging' || preg_match('/yamanstore\.org|production|prod/i', $configuredHost . ' ' . $mysqlHost)) {
    fwrite(STDERR, "Refusing: target is not the approved staging database.\n"); exit(3);
}
echo $commit ? "Mode: COMMIT — staging only\n" : "Mode: DRY RUN — no database changes\n";

function cleanup_lines(PDO $db, int $entryId): array
{
    $stmt = $db->prepare('SELECT account_id,type,ROUND(amount,2) amount FROM journal_entry_items WHERE entry_id=? ORDER BY account_id,type,amount,id');
    $stmt->execute([$entryId]);
    return array_map(static fn(array $r): array => ['account_id'=>(int)$r['account_id'],'type'=>(string)$r['type'],'amount'=>number_format((float)$r['amount'],2,'.','')], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function cleanup_natural_balances(PDO $db, array $codes, array $omitIds = []): array
{
    $marks = implode(',', array_fill(0, count($codes), '?'));
    $condition = $omitIds ? 'je.id NOT IN (' . implode(',', array_map('intval', $omitIds)) . ')' : 'je.id IS NOT NULL';
    $stmt = $db->prepare("SELECT a.code,a.name,a.type,ROUND(COALESCE(SUM(CASE WHEN {$condition} THEN CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END ELSE 0 END),0),2) AS debit_natural
        FROM accounts a LEFT JOIN journal_entry_items jei ON jei.account_id=a.id LEFT JOIN journal_entries je ON je.id=jei.entry_id
        WHERE a.code IN ({$marks}) GROUP BY a.id,a.code,a.name,a.type ORDER BY a.code");
    $stmt->execute($codes);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $out=[];
    foreach ($rows as $row) {
        $natural = in_array($row['type'], ['asset','expense','contra_revenue'], true) ? 1 : -1;
        $out[(string)$row['code']] = ['code'=>(string)$row['code'],'name'=>(string)$row['name'],'balance'=>round($natural*(float)$row['debit_natural'],2)];
    }
    return $out;
}

$expected = [
    9 => ['module'=>'cash_deposit','source_id'=>9,'number'=>'CAS-20261211-52310cff0b','lines'=>[['account_id'=>1000,'type'=>'debit','amount'=>'8820.00'],['account_id'=>3000,'type'=>'credit','amount'=>'8820.00']]],
    10 => ['module'=>'purchase_card','source_id'=>4,'number'=>'PUR-20261211-d874c2ad11','lines'=>[['account_id'=>1000,'type'=>'credit','amount'=>'8820.00'],['account_id'=>1400,'type'=>'debit','amount'=>'9800.00'],['account_id'=>2400,'type'=>'credit','amount'=>'980.00']]],
    11 => ['module'=>'baskets','source_id'=>2,'number'=>'BAS-20261211-d6b43b0030','lines'=>[['account_id'=>1300,'type'=>'debit','amount'=>'9800.00'],['account_id'=>1400,'type'=>'credit','amount'=>'9800.00'],['account_id'=>2400,'type'=>'debit','amount'=>'980.00'],['account_id'=>4900,'type'=>'credit','amount'=>'980.00']]],
];
foreach ($expected as &$spec) {
    usort($spec['lines'], static fn($a,$b) => [$a['account_id'],$a['type'],$a['amount']] <=> [$b['account_id'],$b['type'],$b['amount']]);
}
unset($spec);
$codes=['1000','1300','1400','2400','3000','4900'];
$targetIds=array_keys($expected);

try {
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    if (!$commit) $db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();

    $accountStmt=$db->prepare('SELECT id FROM accounts WHERE code=?');
    $accountIds=[];
    foreach ($codes as $code) { $accountStmt->execute([$code]); $id=(int)$accountStmt->fetchColumn(); if ($id<1) throw new RuntimeException("Required account {$code} is missing."); $accountIds[$code]=$id; }
    foreach ($expected as $entryId=>$spec) {
        foreach ($spec['lines'] as &$line) {
            // The reviewed fixture lists account codes, while journal rows store IDs.
            $codeForLine=(string)$line['account_id'];
            if (!isset($accountIds[$codeForLine])) throw new RuntimeException("Expected line for unknown account code {$codeForLine}.");
            $line['account_id']=$accountIds[$codeForLine];
        }
        unset($line);
        usort($spec['lines'], static fn($a,$b) => [$a['account_id'],$a['type'],$a['amount']] <=> [$b['account_id'],$b['type'],$b['amount']]);
        $stmt=$db->prepare('SELECT id,source_module,source_id,transaction_number FROM journal_entries WHERE id=?');
        $stmt->execute([$entryId]); $entry=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$entry) continue;
        $actualMeta=['module'=>(string)$entry['source_module'],'source_id'=>(int)$entry['source_id'],'number'=>(string)$entry['transaction_number']];
        if ($actualMeta !== ['module'=>$spec['module'],'source_id'=>$spec['source_id'],'number'=>$spec['number']]) {
            throw new RuntimeException("Journal #{$entryId} metadata differs: " . json_encode($actualMeta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }
        $actual=cleanup_lines($db,(int)$entryId);
        if ($actual !== $spec['lines']) {
            throw new RuntimeException("Journal #{$entryId} lines differ. Expected " . json_encode($spec['lines']) . '; found ' . json_encode($actual));
        }
        echo "Journal #{$entryId}: exact source and lines verified.\n";
    }

    $card=$db->prepare('SELECT id,card_number,card_name FROM purchase_cards WHERE id=4'); $card->execute();
    $cardRow=$card->fetch(PDO::FETCH_ASSOC);
    if ($cardRow) throw new RuntimeException('Source purchase card id 4 still exists: ' . json_encode($cardRow,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $basket=$db->prepare('SELECT id,basket_code,basket_name FROM purchase_baskets WHERE id=2'); $basket->execute();
    $basketRow=$basket->fetch(PDO::FETCH_ASSOC);
    if ($basketRow) throw new RuntimeException('Source purchase basket id 2 still exists: ' . json_encode($basketRow,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    echo "Source records: purchase_cards #4 and purchase_baskets #2 are absent.\n";

    $external=$db->prepare('SELECT id,source_module,source_id FROM journal_entries WHERE source_id IN (9,10,11) AND id NOT IN (9,10,11)');
    $external->execute(); $refs=$external->fetchAll(PDO::FETCH_ASSOC);
    if ($refs) throw new RuntimeException('Other journal entries depend on the targeted entries: ' . json_encode($refs,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

    $cash=$db->prepare('SELECT id,amount,type,description FROM cash_transactions WHERE id=9'); $cash->execute();
    $cashRow=$cash->fetch(PDO::FETCH_ASSOC);
    if ($cashRow && ((float)$cashRow['amount'] !== 8820.0 || $cashRow['type'] !== 'in' || $cashRow['description'] !== 'إيداع نقدي في الصندوق — TEST-E2E funding 2026-12-11')) {
        throw new RuntimeException('cash_transactions #9 differs from the reviewed row: ' . json_encode($cashRow,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    if($cashRow)echo 'cash_transactions #9 exact row verified: ' . json_encode($cashRow,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n";

    $existing=$db->query('SELECT id FROM journal_entries WHERE id IN (9,10,11)')->fetchAll(PDO::FETCH_COLUMN);
    $existing=array_map('intval',$existing);
    $cashExists=(int)$db->query('SELECT COUNT(*) FROM cash_transactions WHERE id=9')->fetchColumn()===1;
    $before=cleanup_natural_balances($db,$codes);
    $after=cleanup_natural_balances($db,$codes,$targetIds);

    if(count($existing)!==0 && count($existing)!==3)throw new RuntimeException('Only some reviewed journal headers remain; refusing partial cleanup.');
    if(!$existing && $cashExists)throw new RuntimeException('cash_transactions #9 remains without its reviewed journal entries; refusing partial cleanup.');
    if($existing && !$cashExists)echo "WARNING: cash_transactions #9 is already absent; only the three exact journal entries can be removed. No other cash transaction will be touched.\n";

    if (!$existing && !$cashExists) {
        echo "Cleanup is already complete; no rows need deletion.\n";
    } else {
        if ($cashExists && !$existing) throw new RuntimeException('Cash transaction #9 remains without its reviewed journal entry; refusing to delete it alone.');
        $hasCashSpend=$db->prepare("SELECT COUNT(*) FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id WHERE jei.account_id=? AND jei.type='credit' AND je.id>? AND je.id NOT IN (9,10,11)");
        $hasCashSpend->execute([$accountIds['1000'],9]);
        if((int)$hasCashSpend->fetchColumn()>0)throw new RuntimeException('A later cash-account outflow exists outside the reviewed entries; refusing cleanup.');
        if ($commit) {
            $db->prepare('DELETE FROM journal_entry_items WHERE entry_id IN (9,10,11)')->execute();
            $delete=$db->prepare("DELETE FROM journal_entries WHERE id IN (9,10,11) AND source_module <> 'year_close'");
            $delete->execute();
            if ($delete->rowCount() !== count($existing)) throw new RuntimeException('Journal rows changed during cleanup; transaction will roll back.');
            if ($cashExists) {
                $deleteCash=$db->prepare('DELETE FROM cash_transactions WHERE id=9 AND amount=8820.00 AND type=\'in\'');$deleteCash->execute();
                if($deleteCash->rowCount()!==1)throw new RuntimeException('cash_transactions #9 changed during cleanup; rolling back.');
            }
            $unbalanced=$db->query("SELECT je.id FROM journal_entries je LEFT JOIN journal_entry_items jei ON jei.entry_id=je.id GROUP BY je.id HAVING ABS(COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE 0 END),0)-COALESCE(SUM(CASE WHEN jei.type='credit' THEN jei.amount ELSE 0 END),0))>0.01 LIMIT 1")->fetchColumn();
            if ($unbalanced) throw new RuntimeException('Remaining journal #' . (int)$unbalanced . ' is unbalanced.');
            $after=cleanup_natural_balances($db,$codes);
            $db->commit();
            echo "Cleanup committed.\n";
        } else {
            echo 'Planned deletions: journal_entry_items for entries [' . implode(',',$existing) . '], those journal headers, and cash_transactions #9 ' . ($cashExists?'(present, exact row)':'(already absent; no cash row deletion)') . ".\n";
            $db->rollBack();
            echo "Dry run rolled back; no records changed.\n";
        }
    }

    echo "\nAccount balances: before / after\naccount code\taccount name\tbefore\tafter\n";
    foreach ($codes as $code) {
        $b=$before[$code]??['name'=>'(missing)','balance'=>0]; $a=$after[$code]??$b;
        echo $code . "\t" . $b['name'] . "\t" . number_format($b['balance'],2,'.',',') . "\t" . number_format($a['balance'],2,'.',',') . "\n";
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Cleanup stopped: " . $e->getMessage() . "\n"); exit(4);
}
