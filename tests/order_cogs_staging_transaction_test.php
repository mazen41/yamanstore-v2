<?php
/**
 * Staging-only, rollback-safe COGS integration check.
 * Run on staging after applying the COGS migration:
 * php tests/order_cogs_staging_transaction_test.php
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/accounting_functions.php';
require_once __DIR__ . '/../includes/order_accounting_helpers.php';

function cogs_test_assert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function cogs_account_net(PDO $db, int $accountId): float
{
    $stmt=$db->prepare("SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
        FROM journal_entry_items jei JOIN journal_entries je ON je.id=jei.entry_id WHERE jei.account_id=?");
    $stmt->execute([$accountId]);
    return round((float)$stmt->fetchColumn(),2);
}

$db->beginTransaction();
try {
    $orderStmt=$db->prepare("SELECT * FROM customer_orders WHERE order_number IN ('ORD-1','1') ORDER BY id LIMIT 1 FOR UPDATE");
    $orderStmt->execute();
    $order=$orderStmt->fetch(PDO::FETCH_ASSOC);
    cogs_test_assert((bool)$order,'Staging fixture order ORD-1 was not found.');
    $cogsId=(int)get_accounting_setting($db,'default_cost_of_goods_sold_id');
    $inventoryId=(int)get_accounting_setting($db,'default_inventory_asset_id');
    cogs_test_assert($cogsId>0 && $inventoryId>0,'COGS and inventory account mappings are required.');

    $entryId=yaman_post_order_cogs($db,$order,1);
    cogs_test_assert((int)$entryId>0,'Expected a new COGS entry for ORD-1.');
    $lineStmt=$db->prepare('SELECT account_id,type,amount FROM journal_entry_items WHERE entry_id=? ORDER BY id');
    $lineStmt->execute([$entryId]); $lines=$lineStmt->fetchAll(PDO::FETCH_ASSOC);
    cogs_test_assert(count($lines)===2,'COGS journal must contain exactly two lines.');
    cogs_test_assert((int)$lines[0]['account_id']===$cogsId && $lines[0]['type']==='debit','COGS account must be debited.');
    cogs_test_assert((int)$lines[1]['account_id']===$inventoryId && $lines[1]['type']==='credit','Inventory must be credited.');
    cogs_test_assert(abs((float)$lines[0]['amount']-499998.80)<0.01 && abs((float)$lines[1]['amount']-499998.80)<0.01,'ORD-1 allocated cost must be 499,998.80.');
    cogs_test_assert(yaman_post_order_cogs($db,$order,1)===null,'A second attempt must not post another active COGS journal.');
    cogs_test_assert(abs(cogs_account_net($db,$inventoryId))<0.01,'Inventory must be zero while the sale is active.');
    cogs_test_assert(abs(cogs_account_net($db,$cogsId)-499998.80)<0.01,'COGS must be 499,998.80 while the sale is active.');
    echo "PASS approve-post simulation: Dr 5000 499,998.80 / Cr 1300 499,998.80; duplicate blocked.\n";

    $db->prepare("UPDATE customer_orders SET status='cancelled' WHERE id=?")->execute([(int)$order['id']]);
    yaman_apply_order_status_accounting($db,$order,'cancelled',1);
    cogs_test_assert(abs(cogs_account_net($db,$inventoryId)-499998.80)<0.01,'Cancellation must restore inventory to 499,998.80.');
    cogs_test_assert(abs(cogs_account_net($db,$cogsId))<0.01,'Cancellation must reverse COGS to zero.');
    $active=$db->prepare("SELECT COUNT(*) FROM journal_entries je WHERE je.source_module='orders_cogs' AND je.source_id=? AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.source_module='orders_cogs_reversal' AND r.source_id=je.id AND NOT EXISTS (SELECT 1 FROM journal_entries rr WHERE rr.source_module='orders_cogs_reversal_reversal' AND rr.source_id=r.id))");
    $active->execute([(int)$order['id']]);
    cogs_test_assert((int)$active->fetchColumn()===0,'Cancellation must leave no active COGS entry.');
    echo "PASS cancel-post simulation: COGS and revenue reversal path completed; inventory restored.\n";

    $customerId=(int)$db->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    cogs_test_assert($customerId>0,'A customer fixture is required to check missing-cost refusal.');
    $db->prepare("INSERT INTO customer_orders (order_number,customer_id,order_date,total_amount,final_amount,status) VALUES (?, ?, CURRENT_DATE, 1, 1, 'new')")
        ->execute(['COGS-NO-SOURCE-' . bin2hex(random_bytes(4)),$customerId]);
    $noCostOrder=['id'=>(int)$db->lastInsertId(),'order_number'=>'COGS-NO-SOURCE','final_amount'=>1,'purchase_group_id'=>null,'basket_id'=>null];
    $rejected=false;
    try { yaman_post_order_cogs($db,$noCostOrder,1); }
    catch (RuntimeException $e) { $rejected=str_contains($e->getMessage(),'تكلفة البضاعة'); }
    cogs_test_assert($rejected,'An order without a cost source must be refused with the Arabic cost message.');
    echo "PASS no-cost-source check: approval cost posting refused with the Arabic error.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
}

echo "PASS rollback: staging business data was not changed.\n";
