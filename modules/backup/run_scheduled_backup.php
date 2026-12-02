<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__);
require_once '../../config/database.php';
require_once '../../includes/backup_tools.php';

$logFile = __DIR__ . '/backup_errors.log';
$log = static function (string $message) use ($logFile): void { file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX); };
$settingsFile = __DIR__ . '/backup_settings.json';
if (!is_file($settingsFile)) { $log('Scheduled backup settings file is missing.'); exit(1); }
$settings = json_decode((string)file_get_contents($settingsFile), true);
$schedule = $settings['schedule'] ?? 'disabled';
if (!in_array($schedule, ['daily', 'weekly', 'monthly'], true)) { echo "Automatic backups are disabled.\n"; exit(0); }

try {
    $dir = yaman_backup_directory();
    $backup = yaman_create_database_backup(DB_NAME . '_backup_' . $schedule);
    echo 'Created: ' . basename($backup) . PHP_EOL;
    $keep = ['daily' => 7, 'weekly' => 5, 'monthly' => 12][$schedule];
    $files = glob($dir . DIRECTORY_SEPARATOR . DB_NAME . '_backup_' . $schedule . '_*.sql.gz') ?: [];
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    foreach (array_slice($files, $keep) as $old) if (is_file($old)) @unlink($old);
} catch (Throwable $e) {
    $log('Scheduled backup failed: ' . $e->getMessage());
    exit(1);
}
