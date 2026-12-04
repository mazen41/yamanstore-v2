<?php

function yaman_upload_entry_at(array $files, int|string $index): ?array
{
    if (!isset($files['name'][$index])) return null;
    return [
        'name' => $files['name'][$index] ?? '',
        'type' => $files['type'][$index] ?? '',
        'tmp_name' => $files['tmp_name'][$index] ?? '',
        'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
        'size' => $files['size'][$index] ?? 0,
    ];
}

function yaman_store_order_upload(array $file, int $orderId, int $userId, PDO $db, int $displayOrder, bool $imageOnly = false): ?string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('تعذر رفع أحد الملفات؛ حاول مرة أخرى.');
    }
    $tmp = (string)$file['tmp_name'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($imageOnly) {
        $imageInfo = @getimagesize($tmp);
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
        $extension = $extensions[$imageInfo[2] ?? 0] ?? '';
        if ($extension === '') throw new RuntimeException('صورة المنتج غير صالحة.');
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][$extension];
    } else {
        $extension = preg_match('/^[a-z0-9]{1,12}$/', $extension) ? $extension : 'bin';
    }

    $directory = dirname(__DIR__) . '/uploads/orders/images/';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('تعذر تجهيز مجلد ملفات الطلب.');
    }
    $kind = $imageOnly ? 'item' : 'file';
    $storedName = 'order_' . $orderId . '_' . $kind . '_' . bin2hex(random_bytes(10)) . '.' . $extension;
    if (!move_uploaded_file($tmp, $directory . $storedName)) throw new RuntimeException('تعذر حفظ الملف المرفوع.');
    $relativePath = 'uploads/orders/images/' . $storedName;

    if (!$imageOnly) {
        $originalName = basename((string)($file['name'] ?? 'file'));
        $db->prepare('INSERT INTO order_images (order_id, image_path, image_name, image_type, image_size, display_order, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $relativePath, $originalName, $mime, (int)filesize($directory . $storedName), $displayOrder, $userId]);
    }
    return $relativePath;
}

function yaman_order_upload_absolute_path(string $relativePath): ?string
{
    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if (!str_starts_with($relativePath, 'uploads/orders/images/') || str_contains($relativePath, '..')) return null;
    return dirname(__DIR__) . '/' . $relativePath;
}
