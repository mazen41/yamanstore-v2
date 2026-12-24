<?php
// Accounts born active: create-form default, list badge/toggle, selector membership.
require_once __DIR__ . '/../includes/account_helpers.php';
function at_assert($c,$m){ if(!$c){fwrite(STDERR,"FAIL: $m\n");exit(1);} echo "ok: $m\n"; }
$accountsPage = file_get_contents(__DIR__ . '/../modules/financial/accounts.php');
at_assert(str_contains($accountsPage, 'name="is_active" value="1" checked'), 'create form مفعّل checked by default');
at_assert(str_contains($accountsPage, 'is_active: true'), 'create form JS default active');
at_assert(str_contains($accountsPage, '>مفعّل</span>') && str_contains($accountsPage, '>غير مفعّل</span>'), 'list shows مفعّل/غير مفعّل badge');
at_assert(str_contains($accountsPage, "action === 'toggle_active'"), 'one-click toggle handler');
at_assert(str_contains($accountsPage, 'yaman_csrf_field()'), 'toggle form carries CSRF');
$transfer = file_get_contents(__DIR__ . '/../modules/financial/universal_transfer.php');
at_assert(substr_count($transfer, 'لا توجد حسابات') >= 4, 'transfer pickers show empty-class notice + chart link');
$settings = file_get_contents(__DIR__ . '/../modules/accounting/settings.php');
at_assert(str_contains($settings, 'لا توجد حسابات مفعّلة من هذا النوع'), 'mapping settings empty-class notice');

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, name TEXT, type TEXT, parent_id INTEGER, is_active INTEGER, currency TEXT, created_by INTEGER)");
$db->exec("CREATE TABLE journal_entry_items (id INTEGER PRIMARY KEY, account_id INTEGER, type TEXT, amount REAL)");
// Create without touching checkbox: POST carries is_active=1 (checked default)
$isActive = isset($_POST['is_active']) ? 1 : 0; // no POST in CLI -> simulate checked submission below
$_POST['is_active'] = '1';
$isActive = isset($_POST['is_active']) ? 1 : 0;
$db->prepare("INSERT INTO accounts (code,name,type,parent_id,is_active,currency,created_by) VALUES (?,?,?,?,?,'YER',1)")
   ->execute(['9999','حساب اختبار','asset',null,$isActive]);
$id = (int)$db->lastInsertId();
$codes = array_column(getAccountsForSelect($db), 'code');
at_assert(in_array('9999', $codes, true), 'new account active and in selector (transfer + mapping use same list)');
// Toggle off (same SQL as handler)
$db->prepare("UPDATE accounts SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
$codes = array_column(getAccountsForSelect($db), 'code');
at_assert(!in_array('9999', $codes, true), 'deactivated account disappears from selector');
at_assert((int)$db->query("SELECT is_active FROM accounts WHERE id=$id")->fetchColumn() === 0, 'stored غير مفعّل');
// Toggle back on
$db->prepare("UPDATE accounts SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
$codes = array_column(getAccountsForSelect($db), 'code');
at_assert(in_array('9999', $codes, true), 'reactivated account returns to selector');
echo "ALL PASS\n";
