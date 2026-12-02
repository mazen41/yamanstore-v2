<?php
/**
 * MySQL integration test. Uses an explicit disposable test database and rolls back
 * its temporary accounts, setting change, journal entry, and journal lines.
 * Run with YAMAN_TEST_DSN=mysql:host=127.0.0.1;dbname=yaman_test plus optional
 * YAMAN_TEST_DB_USER and YAMAN_TEST_DB_PASS environment variables.
 */
if (getenv('YAMAN_TEST_DSN') === false || getenv('YAMAN_TEST_DSN') === '') {
    fwrite(STDOUT, "SKIP: Set YAMAN_TEST_DSN to a disposable database whose name contains 'test'.\n");
    exit(0);
}

$dsn = (string)getenv('YAMAN_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=([^;]+)/i', $dsn, $databaseMatch) || stripos($databaseMatch[1], 'test') === false) {
    fwrite(STDERR, "Refusing to run: YAMAN_TEST_DSN must target a database with 'test' in its name.\n");
    exit(2);
}

require_once __DIR__ . '/../includes/accounting_functions.php';
require_once __DIR__ . '/../includes/opening_balance_helpers.php';

$db = new PDO($dsn, (string)(getenv('YAMAN_TEST_DB_USER') ?: ''), (string)(getenv('YAMAN_TEST_DB_PASS') ?: ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->beginTransaction();

try {
    $before = $db->query("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE 0 END),0) debit,
        COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE 0 END),0) credit FROM journal_entry_items")->fetch();
    if (abs((float)$before['debit'] - (float)$before['credit']) > 0.01) {
        throw new RuntimeException('Test database trial balance is not balanced before the test.');
    }

    $insertAccount = $db->prepare('INSERT INTO accounts (code,name,type,is_active) VALUES (?,?,?,1)');
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $testAccounts = [];
    foreach ([['asset','Opening test asset one'],['asset','Opening test asset two'],['liability','Opening test liability'],['equity','Opening test balancing equity']] as $index => [$type,$name]) {
        $insertAccount->execute(['OBT' . $suffix . $index, $name . ' ' . $suffix, $type]);
        $testAccounts[] = (int)$db->lastInsertId();
    }
    $equityId = $testAccounts[3];
    $setting = $db->prepare("INSERT INTO accounting_settings (setting_key,setting_value) VALUES ('default_owner_equity_id',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    $setting->execute([(string)$equityId]);

    $prepared = yaman_prepare_opening_balance_items($db, [
        ['account_id' => (string)$testAccounts[0], 'amount' => '101.11'],
        ['account_id' => (string)$testAccounts[1], 'amount' => '25.22'],
        ['account_id' => (string)$testAccounts[2], 'amount' => '40.13'],
    ], $equityId);
    if (count($prepared['items']) !== 4 || abs($prepared['debit_total'] - $prepared['credit_total']) > 0.001) {
        throw new RuntimeException('Three opening lines did not produce one balanced four-line entry.');
    }

    $entryDate = $db->query('SELECT DATE_ADD(COALESCE(MAX(close_date), "2000-01-01"), INTERVAL 1 DAY) FROM accounting_period_closures')->fetchColumn();
    $entryId = create_journal_entry($db, (string)$entryDate, 'Automated opening balance test', $prepared['items'], 'opening_balance', null, 0);
    $entryLineCount = $db->prepare('SELECT COUNT(*) FROM journal_entry_items WHERE entry_id=?');
    $entryLineCount->execute([$entryId]);
    if ((int)$entryLineCount->fetchColumn() !== 4) throw new RuntimeException('Expected exactly one entry containing three supplied accounts and one equity balancing line.');

    $trial = $db->query("SELECT COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE 0 END),0) debit,
        COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE 0 END),0) credit FROM journal_entry_items")->fetch();
    if (abs((float)$trial['debit'] - (float)$trial['credit']) > 0.01) {
        throw new RuntimeException('Trial balance is not balanced after the opening entry.');
    }
    fwrite(STDOUT, "PASS: three account balances created one balanced entry and the trial balance remained balanced.\n");
} finally {
    $db->rollBack();
}
