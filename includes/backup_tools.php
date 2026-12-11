<?php
/** Private database backup helpers shared by manual and restore workflows. */
function yaman_backup_directory(): string
{
    $configured = getenv('YAMAN_PRIVATE_BACKUP_DIR');
    $dir = $configured ?: rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'yaman-private-backups';
    if ($configured !== false && $configured !== '') {
        $webRoot = realpath(dirname(__DIR__));
        $candidateParent = realpath(dirname($dir));
        if ($webRoot && $candidateParent && strpos(str_replace('\\', '/', $candidateParent) . '/', str_replace('\\', '/', $webRoot) . '/') === 0) {
            throw new RuntimeException('يجب أن يكون مجلد النسخ الاحتياطية خارج مجلد الموقع.');
        }
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('تعذر إنشاء مجلد النسخ الاحتياطية الخاص.');
    }
    $real = realpath($dir);
    if (!$real || !is_writable($real)) throw new RuntimeException('مجلد النسخ الاحتياطية الخاص غير قابل للكتابة.');
    return $real;
}

function yaman_mysql_client(string $name): string
{
    if (!in_array($name, ['mysql', 'mysqldump'], true)) {
        throw new InvalidArgumentException('أداة MySQL المطلوبة غير صالحة.');
    }
    $executable = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? $name . '.exe' : $name;
    $candidates = [];
    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
        $candidates[] = 'C:\\xampp\\mysql\\bin\\' . $executable;
    } else {
        $candidates = array_merge($candidates, [
            '/usr/bin/' . $executable,
            '/usr/local/bin/' . $executable,
            '/opt/lampp/bin/' . $executable,
            '/opt/homebrew/bin/' . $executable,
        ]);
    }
    $pathValue = getenv('PATH');
    if (is_string($pathValue) && $pathValue !== '') {
        foreach (explode(PATH_SEPARATOR, $pathValue) as $directory) {
            if ($directory !== '') $candidates[] = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $executable;
        }
    }
    foreach (array_unique($candidates) as $path) {
        if (is_file($path) && (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' || is_executable($path))) return $path;
    }
    throw new RuntimeException('لم يتم العثور على أداة MySQL المطلوبة (' . $name . ').');
}

function yaman_mysql_environment(): array
{
    $environment = getenv();
    if (!is_array($environment)) $environment = [];
    $environment['MYSQL_PWD'] = (string)DB_PASS;
    return $environment;
}

function yaman_create_database_backup(string $prefix = 'yaman_backup'): string
{
    $dir = yaman_backup_directory();
    $file = $dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-zA-Z0-9_-]/', '_', $prefix) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql.gz';
    $errorFile = $file . '.error';
    $command = [yaman_mysql_client('mysqldump'), '--host=' . DB_HOST, '--user=' . DB_USER, '--single-transaction', '--quick', '--routines', '--triggers', '--events', '--hex-blob', '--default-character-set=utf8mb4', DB_NAME];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'r'], 2 => ['file', $errorFile, 'ab']], $pipes, null, yaman_mysql_environment());
    if (!is_resource($process)) throw new RuntimeException('تعذر بدء mysqldump.');
    fclose($pipes[0]);
    $gz = gzopen($file, 'wb6');
    if (!$gz) { fclose($pipes[1]); proc_terminate($process); proc_close($process); throw new RuntimeException('تعذر فتح ملف النسخة الاحتياطية.'); }
    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 1024 * 1024);
        if ($chunk === false) break;
        if ($chunk !== '') {
            $offset = 0;
            while ($offset < strlen($chunk)) {
                $written = gzwrite($gz, substr($chunk, $offset));
                if ($written === false || $written === 0) { fclose($pipes[1]); gzclose($gz); proc_terminate($process); proc_close($process); @unlink($file); throw new RuntimeException('تعذر كتابة النسخة الاحتياطية.'); }
                $offset += $written;
            }
        }
    }
    fclose($pipes[1]);
    $gzipClosed = gzclose($gz);
    $exitCode = proc_close($process);
    if ($gzipClosed !== true || $exitCode !== 0 || !is_file($file) || filesize($file) < 32) {
        $detail = is_file($errorFile) ? trim((string)file_get_contents($errorFile)) : '';
        @unlink($file); @unlink($errorFile);
        throw new RuntimeException('فشل إنشاء نسخة قاعدة البيانات.' . ($detail !== '' ? ' ' . $detail : ''));
    }
    @unlink($errorFile);
    return $file;
}

function yaman_restore_database_backup(string $file): void
{
    $mysql = yaman_mysql_client('mysql');
    $errorFile = $file . '.restore-error';
    $nullDevice = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? 'NUL' : '/dev/null';
    $process = proc_open([$mysql, '--host=' . DB_HOST, '--user=' . DB_USER, '--default-character-set=utf8mb4', DB_NAME], [0 => ['pipe', 'r'], 1 => ['file', $nullDevice, 'ab'], 2 => ['file', $errorFile, 'wb']], $pipes, null, yaman_mysql_environment());
    if (!is_resource($process)) throw new RuntimeException('تعذر بدء mysql.');
    $input = preg_match('/\.gz$/i', $file) ? gzopen($file, 'rb') : fopen($file, 'rb');
    if (!$input) { fclose($pipes[0]); proc_terminate($process); proc_close($process); throw new RuntimeException('تعذر قراءة ملف قاعدة البيانات.'); }
    $copyOk = true;
    while (!feof($input)) {
        $chunk = preg_match('/\.gz$/i', $file) ? gzread($input, 1024 * 1024) : fread($input, 1024 * 1024);
        if ($chunk === false) { $copyOk = false; break; }
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($pipes[0], substr($chunk, $offset));
            if ($written === false || $written === 0) { $copyOk = false; break 2; }
            $offset += $written;
        }
    }
    preg_match('/\.gz$/i', $file) ? gzclose($input) : fclose($input);
    fclose($pipes[0]);
    $exitCode = proc_close($process);
    $detail = is_file($errorFile) ? trim((string)file_get_contents($errorFile)) : '';
    @unlink($errorFile);
    if (!$copyOk || $exitCode !== 0) throw new RuntimeException('فشل استيراد النسخة.' . ($detail !== '' ? ' ' . $detail : ''));
}

function yaman_validate_uploaded_dump(string $path, ?bool $gzip = null): void
{
    $isGzip = $gzip ?? (preg_match('/\.gz$/i', $path) === 1);
    $handle = $isGzip ? gzopen($path, 'rb') : fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('تعذر فتح ملف النسخة الاحتياطية.');
    $sample = '';
    $hasDatabaseHeader = false;
    $pending = '';
    $bytesRead = 0;
    $rejected = false;
    while (!($isGzip ? gzeof($handle) : feof($handle))) {
        $chunk = $isGzip ? gzread($handle, 65536) : fread($handle, 65536);
        if (!is_string($chunk) || $chunk === '') {
            if ($isGzip && !gzeof($handle)) $rejected = true;
            break;
        }
        $bytesRead += strlen($chunk);
        if (strlen($sample) < 65536) $sample .= substr($chunk, 0, 65536 - strlen($sample));
        if (!$hasDatabaseHeader && stripos($sample, 'Database: ' . DB_NAME) !== false) $hasDatabaseHeader = true;
        // Inspect the complete dump, retaining enough overlap for tokens split across chunks.
        $scan = $pending . $chunk;
        // mysqldump emits SQL statements one per line. Strip comments before
        // checking so harmless explanatory text cannot trigger a rejection.
        $scan = preg_replace('/^\s*(?:--|#).*$/m', '', $scan);
        if (preg_match('/\b(?:CREATE|DROP)\s+DATABASE\b|\bUSE\s+[`\w]|\b(?:LOAD\s+DATA|INTO\s+(?:OUTFILE|DUMPFILE)|SOURCE\s+)/i', $scan)
            || preg_match('/<\?php|<script\b/i', $scan)) {
            $rejected = true;
            break;
        }
        $pending = substr($scan, -64);
    }
    $closed = $isGzip ? gzclose($handle) : fclose($handle);
    if ($bytesRead === 0 || $sample === '') throw new RuntimeException('الملف فارغ أو تالف.');
    if ($rejected) throw new RuntimeException('الملف يحتوي أوامر غير مسموح بها أو ليس نسخة SQL صالحة؛ تم رفضه.');
    if (!$hasDatabaseHeader) throw new RuntimeException('النسخة لا تحتوي اسم قاعدة البيانات الحالية؛ ارفع نسخة منشأة من شاشة النسخ الاحتياطي الحالية.');
    if ($isGzip && $closed !== true) throw new RuntimeException('ملف gzip تالف.');
}
