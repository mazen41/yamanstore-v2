<?php
declare(strict_types=1);

// Remove only the reviewed orphan cash movement #2 on staging.
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(2); }
$args=$argv;array_shift($args);
if(!in_array('--i-am-staging',$args,true)){fwrite(STDERR,"Refusing to run without --i-am-staging.\n");exit(2);}
if(array_diff($args,['--i-am-staging','--commit'])){fwrite(STDERR,"Unsupported argument.\n");exit(2);}
$commit=in_array('--commit',$args,true);
require_once __DIR__ . '/../config/database.php';
$dbName=(string)$db->query('SELECT DATABASE()')->fetchColumn();
$configuredHost=defined('DB_HOST')?(string)DB_HOST:'unknown';
$mysqlHost=(string)$db->query('SELECT @@hostname')->fetchColumn();
echo "Connected database: {$dbName}\nConfigured DB host: {$configuredHost}\nMySQL host: {$mysqlHost}\n";
if($dbName!=='yaman_staging'||preg_match('/yamanstore\.org|production|prod/i',$configuredHost.' '.$mysqlHost)){
    fwrite(STDERR,"Refusing: target is not the approved staging database.\n");exit(3);
}
echo $commit?"Mode: COMMIT — staging only\n":"Mode: DRY RUN — no database changes\n";

function orphan_fail(string $message): never
{
    throw new RuntimeException('CHECK FAILED: '.$message);
}

function orphan_assert_no_dependencies(PDO $db,int $rowId): void
{
    try {
        $fk=$db->prepare("SELECT TABLE_NAME,COLUMN_NAME,CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='cash_transactions' AND REFERENCED_COLUMN_NAME='id' ORDER BY TABLE_NAME,COLUMN_NAME");
        $fk->execute();
        foreach($fk->fetchAll(PDO::FETCH_ASSOC) as $ref){
            $table=(string)$ref['TABLE_NAME'];$column=(string)$ref['COLUMN_NAME'];
            if(!preg_match('/^[A-Za-z0-9_]+$/',$table)||!preg_match('/^[A-Za-z0-9_]+$/',$column))orphan_fail('unsafe dependency identifier returned by information_schema.');
            $q=$db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`=?");$q->execute([$rowId]);$count=(int)$q->fetchColumn();
            if($count>0)orphan_fail("dependent rows found in {$table}.{$column}: {$count} (constraint {$ref['CONSTRAINT_NAME']}).");
        }
        $named=$db->prepare("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME IN ('cash_transaction_id','cash_transactions_id') ORDER BY TABLE_NAME,COLUMN_NAME");
        $named->execute();
        foreach($named->fetchAll(PDO::FETCH_ASSOC) as $ref){
            $table=(string)$ref['TABLE_NAME'];$column=(string)$ref['COLUMN_NAME'];
            if(!preg_match('/^[A-Za-z0-9_]+$/',$table)||!preg_match('/^[A-Za-z0-9_]+$/',$column))orphan_fail('unsafe dependency identifier returned by information_schema.');
            $q=$db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`=?");$q->execute([$rowId]);$count=(int)$q->fetchColumn();
            if($count>0)orphan_fail("dependent rows found in {$table}.{$column}: {$count}.");
        }
    } catch(Throwable $e) {
        if(str_starts_with($e->getMessage(),'CHECK FAILED:'))throw $e;
        orphan_fail('could not complete the dependency scan: '.$e->getMessage());
    }
    echo "Dependency scan: foreign keys and cash_transaction_id columns checked; no dependent rows found.\n";
}

try {
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    if(!$commit)$db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();

    $stmt=$db->prepare('SELECT * FROM cash_transactions WHERE id=2'.($commit?' FOR UPDATE':''));
    $stmt->execute();$row=$stmt->fetch(PDO::FETCH_ASSOC);
    if(!$row){
        echo "cash_transactions #2: already absent; no changes needed.\n";
        $db->rollBack();
        exit(0);
    }
    echo "cash_transactions #2 before: ".json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";

    if(abs((float)$row['amount']-8820.00)>0.001)orphan_fail('cash_transactions #2 amount is not 8,820.00.');
    if((string)$row['type']!=='out')orphan_fail("cash_transactions #2 type is not 'out'.");
    if(stripos((string)$row['description'],'TEST-E2E-CARD')===false)orphan_fail('cash_transactions #2 description does not contain TEST-E2E-CARD.');
    if(substr((string)$row['created_at'],0,10)!=='2026-12-11')orphan_fail('cash_transactions #2 created_at is not on 2026-12-11.');

    $user=$db->prepare('SELECT id,username,full_name,role,is_admin FROM users WHERE id=?');$user->execute([(int)$row['created_by']]);$admin=$user->fetch(PDO::FETCH_ASSOC);
    if(!$admin || !((int)$admin['is_admin']===1 || strtolower((string)$admin['role'])==='admin' || strtolower((string)$admin['username'])==='admin' || strtolower((string)$admin['full_name'])==='admin')){
        orphan_fail("created_by #".(int)$row['created_by']." is not an Admin user.");
    }
    echo "Check passed: row identity, amount, type, description, date, and Admin creator.\n";

    $purchase=$db->prepare("SELECT id,source_module,source_id FROM journal_entries WHERE source_module='purchase_card' AND source_id=4");$purchase->execute();
    if($purchase->fetch(PDO::FETCH_ASSOC))orphan_fail('journal_entries still contains purchase_card source_id=4.');
    $cashJournals=$db->prepare("SELECT id,source_module,source_id FROM journal_entries WHERE source_module IN ('cash_withdraw','cash_deposit') AND source_id=2");$cashJournals->execute();
    $cashRefs=$cashJournals->fetchAll(PDO::FETCH_ASSOC);
    if($cashRefs)orphan_fail('journal_entries contains cash_deposit/cash_withdraw source_id=2: '.json_encode($cashRefs));
    echo "Check passed: no purchase_card journal for source #4 and no cash deposit/withdrawal journal references source #2.\n";

    orphan_assert_no_dependencies($db,2);
    if($commit){
        $delete=$db->prepare('DELETE FROM cash_transactions WHERE id=2');$delete->execute();
        if($delete->rowCount()!==1)orphan_fail('cash_transactions #2 changed before deletion.');
        $db->commit();
        echo "cash_transactions #2 after: deleted\n";
    }else{
        $db->rollBack();
        echo "cash_transactions #2 after: would be deleted\nDry run rolled back; no records changed.\n";
    }
}catch(Throwable $e){
    if($db->inTransaction())$db->rollBack();
    fwrite(STDERR,"Cleanup stopped: ".$e->getMessage()."\n");exit(4);
}
