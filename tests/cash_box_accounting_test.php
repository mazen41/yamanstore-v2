<?php
require_once __DIR__ . '/../includes/account_helpers.php';

function cash_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (!function_exists('get_accounting_setting')) {
    function get_accounting_setting(PDO $db, string $key) { return $key === 'default_cash_account_id' ? '1' : false; }
}
if (!function_exists('get_account_type')) {
    function get_account_type(PDO $db, int $accountId): ?string { return $accountId === 1 ? 'asset' : null; }
}

class CashAccountingFakePDO extends PDO
{
    public bool $transaction = false;
    public array $accounts;
    public array $journalEntries = [];
    public array $journalLines = [];
    public array $cashTransactions = [];
    public array $bankBalance = ['current_balance' => 100.00, 'currency' => 'YER'];
    private int $lastInsertId = 0;
    public function __construct() {
        $this->accounts = [
            1 => ['id'=>1,'code'=>'1000','name'=>'الصندوق النقدي','type'=>'asset','currency'=>'YER','is_active'=>1,'debit'=>100.00,'credit'=>0.00],
            2 => ['id'=>2,'code'=>'3000','name'=>'رأس المال','type'=>'equity','currency'=>'YER','is_active'=>1,'debit'=>0.00,'credit'=>0.00],
            3 => ['id'=>3,'code'=>'2100','name'=>'الموردون','type'=>'liability','currency'=>'YER','is_active'=>1,'debit'=>0.00,'credit'=>0.00],
            4 => ['id'=>4,'code'=>'1300','name'=>'حساب غير نشط','type'=>'asset','currency'=>'YER','is_active'=>0,'debit'=>0.00,'credit'=>0.00],
        ];
    }
    public function beginTransaction(): bool { $this->transaction=true; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->transaction=false; return true; }
    public function rollBack(): bool { $this->transaction=false; return true; }
    public function prepare(string $query, array $options=[]): PDOStatement|false { return new CashAccountingFakeStatement($this, $query); }
    public function query(string $query, ?int $fetchMode=null, mixed ...$fetchModeArgs): PDOStatement|false { return new CashAccountingFakeStatement($this, $query); }
    public function exec(string $statement): int|false { return 0; }
    public function lastInsertId(?string $name=null): string|false { return (string)$this->lastInsertId; }
    public function setLastInsertId(int $id): void { $this->lastInsertId=$id; }
    public function cashBalance(): float { $a=$this->accounts[1]; return journalBalanceByNature('asset',$a['debit'],$a['credit']); }
    public function applyJournalLine(int $accountId,string $type,float $amount): void {
        if ($type==='debit') $this->accounts[$accountId]['debit']+=$amount; else $this->accounts[$accountId]['credit']+=$amount;
        $entryIndex=count($this->journalEntries)-1;
        $line=['account_id'=>$accountId,'type'=>$type,'amount'=>$amount];
        $this->journalLines[$entryIndex][]=$line;
        $this->journalEntries[$entryIndex]['lines'][]=$line;
    }
    public function applyJournal(array $entry, array $lines): void {
        $this->journalEntries[]=$entry; $this->journalLines[]=[];
        foreach ($lines as $line) $this->applyJournalLine((int)$line['account_id'],(string)$line['type'],(float)$line['amount']);
        $this->setLastInsertId(count($this->journalEntries));
    }
}

class CashAccountingFakeStatement extends PDOStatement
{
    private array $rows=[]; private mixed $value=false; private string $query;
    public function __construct(private CashAccountingFakePDO $db, string $query) { $this->query=$query; }
    public function execute(?array $params=null): bool {
        $params=$params??[]; $q=strtolower($this->query); $this->rows=[]; $this->value=false;
        if (str_contains($q,'from accounting_settings')) { $this->value='1'; return true; }
        if (str_contains($q,'from accounts where id in')) { foreach ($params as $id) if (isset($this->db->accounts[(int)$id])) $this->rows[]=$this->db->accounts[(int)$id]; return true; }
        if (str_contains($q,'from accounts where id =')) { $this->value=$this->db->accounts[(int)$params[0]]['type']??false; return true; }
        if (str_contains($q,'from journal_entry_items')) {
            $id=(int)$params[0]; $a=$this->db->accounts[$id]; $this->rows[]=['total_debit'=>$a['debit'],'total_credit'=>$a['credit']]; return true;
        }
        if (str_contains($q,'insert into journal_entry_items')) {
            [$entryId,$accountId,$type,$amount]=$params; $this->db->applyJournalLine((int)$accountId,(string)$type,(float)$amount); return true;
        }
        if (str_contains($q,'insert into journal_entries')) {
            [$date,$description,$source,$sourceId,$userId,$number]=$params;
            $this->db->journalEntries[]=['entry_date'=>$date,'description'=>$description,'source_module'=>$source,'source_id'=>$sourceId,'created_by'=>$userId,'transaction_number'=>$number,'lines'=>[]];
            $this->db->setLastInsertId(count($this->db->journalEntries)); return true;
        }
        if (str_contains($q,'insert into cash_transactions')) { $this->db->cashTransactions[]=$params; $this->db->setLastInsertId(count($this->db->cashTransactions)); return true; }
        if (str_contains($q,'select id, current_balance from bank_accounts')) { $this->rows=[]; return true; }
        if (str_contains($q,'update journal_entries set source_id')) { [$sourceId,$entryId]=$params; if(isset($this->db->journalEntries[(int)$entryId-1]))$this->db->journalEntries[(int)$entryId-1]['source_id']=(int)$sourceId; $this->value=true; return true; }
        return true;
    }
    public function fetchColumn(int $column=0): mixed { return $this->value; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT, int $cursorOffset=0): mixed { return $this->rows[0]??false; }
}

// Provide the exact ledger insert behavior needed by the posting helper without using a real DB.
if (!function_exists('create_journal_entry')) {
    function create_journal_entry(PDO $db,string $entry_date,string $description,array $items,string $source_module,?int $source_id,int $created_by): int {
        $debit=0.0;$credit=0.0;foreach($items as $line){if($line['type']==='debit')$debit+=$line['amount'];else $credit+=$line['amount'];}
        cash_test_assert(abs($debit-$credit)<0.001,'Journal entry must balance exactly to cents.');
        /** @var CashAccountingFakePDO $db */
        $entry=['entry_date'=>$entry_date,'description'=>$description,'source_module'=>$source_module,'source_id'=>$source_id,'created_by'=>$created_by];
        $db->applyJournal($entry,$items); return count($db->journalEntries);
    }
}

// Fake journal helper applies lines as part of the create call.
CashAccountingFakePDO::class;
$db=new CashAccountingFakePDO();
$db->beginTransaction();
$deposit=yamanPostCashBoxAdjustment($db,25.55,'cash_deposit',2,'اختبار إيداع',7);
$db->commit();
$depositLines=$db->journalLines[0]??[];
cash_test_assert($deposit['balance_before']===100.00 && $deposit['balance_after']===125.55,'Deposit changes cash balance by exact amount.');
cash_test_assert($deposit['entry_id']===1 && $db->journalEntries[0]['created_by']===7,'Deposit records actor and entry identity.');
cash_test_assert($db->journalEntries[0]['source_module']==='cash_deposit','Deposit uses cash_deposit source label.');
cash_test_assert($deposit['cash_transaction_id']===1 && $db->journalEntries[0]['source_id']===1 && $db->cashTransactions[0][1]==='in','Deposit links its journal entry to the cash movement row.');
cash_test_assert($depositLines[0]['account_id']===1 && $depositLines[0]['type']==='debit' && $depositLines[1]['account_id']===2 && $depositLines[1]['type']==='credit','Deposit debits cash 1000 and credits selected counter account.');

$db->beginTransaction();
$withdraw=yamanPostCashBoxAdjustment($db,10.25,'cash_withdraw',3,'اختبار سحب',8);
$db->commit();
$withdrawLines=$db->journalLines[1]??[];
cash_test_assert($withdraw['balance_before']===125.55 && $withdraw['balance_after']===115.30,'Withdrawal changes cash balance by exact amount.');
cash_test_assert($db->journalEntries[1]['source_module']==='cash_withdraw' && $db->journalEntries[1]['created_by']===8,'Withdrawal source and actor are recorded.');
cash_test_assert($withdraw['cash_transaction_id']===2 && $db->journalEntries[1]['source_id']===2 && $db->cashTransactions[1][1]==='out','Withdrawal links its journal entry to the cash movement row.');
cash_test_assert($withdrawLines[0]['account_id']===1 && $withdrawLines[0]['type']==='credit' && $withdrawLines[1]['account_id']===3 && $withdrawLines[1]['type']==='debit','Withdrawal credits cash 1000 and debits selected counter account.');

$before=$db->cashBalance(); $db->beginTransaction();
try { yamanPostCashBoxAdjustment($db,115.31,'cash_withdraw',3,'overdraw',9); throw new RuntimeException('Expected over-withdrawal to fail.'); }
catch (RuntimeException $e) { cash_test_assert(str_contains($e->getMessage(),'الرصيد النقدي غير كافٍ'),'Over-withdrawal has clear rejection.'); $db->rollBack(); }
cash_test_assert($db->cashBalance()===$before && count($db->journalEntries)===2,'Rejected withdrawal makes no journal or balance change.');

$db->beginTransaction();
try { yamanPostCashBoxAdjustment($db,1.00,'cash_deposit',1,'self-counter',10); throw new RuntimeException('Expected cash self-counter to fail.'); }
catch (RuntimeException $e) { cash_test_assert(str_contains($e->getMessage(),'لا يمكن اختيار الصندوق نفسه'),'Cash account is rejected as its own counter-account.'); $db->rollBack(); }
$db->beginTransaction();
try { yamanPostCashBoxAdjustment($db,1.00,'cash_deposit',4,'inactive-counter',10); throw new RuntimeException('Expected inactive counter to fail.'); }
catch (RuntimeException $e) { cash_test_assert(str_contains($e->getMessage(),'اختر حساب مقابل نشطاً'),'Inactive counter-account is rejected.'); $db->rollBack(); }

echo "Cash-box double-entry regression checks passed.\n";
