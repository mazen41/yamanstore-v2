<?php
// One-off staging DB backup. Token-guarded, staging host only.
// Dumps structure+data to a directory OUTSIDE the web root. No download.
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'staging.yamanstore.org') { http_response_code(403); exit("staging only\n"); }
if (!hash_equals('f34da2c53cb0bd47938abb345d784437', (string)($_GET['token'] ?? ''))) { http_response_code(403); exit("bad token\n"); }
require_once __DIR__ . '/config/database.php';
$docroot = realpath(__DIR__);
$candidates = [dirname($docroot, 2) . '/backups', dirname($docroot) . '/backups', '/root/backups'];
$dir = null;
foreach ($candidates as $c) {
    if (str_starts_with($c, $docroot)) continue;
    if (!is_dir($c)) @mkdir($c, 0700, true);
    if (is_dir($c) && is_writable($c)) { $dir = $c; break; }
}
if ($dir === null) { http_response_code(500); exit("no writable non-web backup directory\n"); }
$stamp = date('Ymd-His');
$path = $dir . '/yaman-staging-' . $stamp . '.sql.gz';
$gz = gzopen($path, 'wb9');
if (!$gz) { http_response_code(500); exit("cannot open backup file\n"); }
$write = static function (string $s) use ($gz): void { gzwrite($gz, $s); };
$write("-- Yaman staging backup {$stamp}\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$totalRows = 0;
foreach ($tables as $table) {
    $create = $db->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM);
    $write("\nDROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n");
    $stmt = $db->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
    $rows = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $cols = implode(',', array_map(static fn($c) => '`' . $c . '`', array_keys($row)));
        $vals = implode(',', array_map(static fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), array_values($row)));
        $write("INSERT INTO `{$table}` ({$cols}) VALUES ({$vals});\n");
        $rows++;
    }
    $totalRows += $rows;
    echo "table {$table}: {$rows} rows\n";
}
$write("SET FOREIGN_KEY_CHECKS=1;\n");
gzclose($gz);
chmod($path, 0600);
echo "BACKUP_OK path={$path} size=" . filesize($path) . " tables=" . count($tables) . " rows={$totalRows}\n";
