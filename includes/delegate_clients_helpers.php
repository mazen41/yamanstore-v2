<?php
declare(strict_types=1);

function yaman_delegate_normalize_phone(?string $phone): ?string
{
    $clean = trim((string)$phone);
    if ($clean === '') {
        return null;
    }
    $clean = preg_replace('/\s+/', '', $clean);
    return $clean === '' ? null : $clean;
}

function yaman_delegate_get_client(PDO $db, int $delegateId, int $clientId): ?array
{
    if ($delegateId < 1 || $clientId < 1) {
        return null;
    }
    $stmt = $db->prepare('
        SELECT id, delegate_customer_id, name, phone, whatsapp, notes, is_active, created_at, updated_at
        FROM delegate_customers
        WHERE id = ? AND delegate_customer_id = ?
        LIMIT 1
    ');
    $stmt->execute([$clientId, $delegateId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function yaman_delegate_list_clients(PDO $db, int $delegateId, string $search = '', bool $activeOnly = false): array
{
    if ($delegateId < 1) {
        return [];
    }
    $where = ['dc.delegate_customer_id = ?'];
    $params = [$delegateId, $delegateId];
    if ($activeOnly) {
        $where[] = 'dc.is_active = 1';
    }
    $cleanSearch = trim($search);
    if ($cleanSearch !== '') {
        $like = '%' . $cleanSearch . '%';
        $where[] = '(dc.name LIKE ? OR COALESCE(dc.phone, \'\') LIKE ? OR COALESCE(dc.whatsapp, \'\') LIKE ?)';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $sql = "
        SELECT
            dc.id,
            dc.delegate_customer_id,
            dc.name,
            dc.phone,
            dc.whatsapp,
            dc.notes,
            dc.is_active,
            dc.created_at,
            dc.updated_at,
            COUNT(co.id) AS orders_count,
            COALESCE(SUM(co.final_amount), 0) AS total_amount,
            COALESCE(SUM(co.paid_amount), 0) AS paid_amount,
            COALESCE(SUM(co.final_amount - co.paid_amount), 0) AS remaining_amount
        FROM delegate_customers dc
        LEFT JOIN customer_orders co
            ON co.delegate_customer_id = dc.id
           AND co.customer_id = ?
           AND co.status NOT IN ('cancelled', 'rejected', 'deleted')
        WHERE " . implode(' AND ', $where) . "
        GROUP BY dc.id, dc.delegate_customer_id, dc.name, dc.phone, dc.whatsapp, dc.notes, dc.is_active, dc.created_at, dc.updated_at
        ORDER BY dc.is_active DESC, dc.id DESC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function yaman_delegate_save_client(PDO $db, int $delegateId, array $data, ?int $clientId = null): array
{
    if ($delegateId < 1) {
        return ['success' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'status' => 422, 'message' => 'اسم العميل مطلوب.'];
    }
    if (mb_strlen($name, 'UTF-8') > 190) {
        return ['success' => false, 'status' => 422, 'message' => 'اسم العميل طويل جداً (الحد الأقصى 190 حرفاً).'];
    }

    $phone = yaman_delegate_normalize_phone($data['phone'] ?? null);
    $whatsapp = yaman_delegate_normalize_phone($data['whatsapp'] ?? null);
    $notes = trim((string)($data['notes'] ?? ''));
    $notesVal = $notes !== '' ? $notes : null;

    if ($clientId !== null) {
        $existing = yaman_delegate_get_client($db, $delegateId, $clientId);
        if (!$existing) {
            return ['success' => false, 'status' => 403, 'message' => 'غير مصرح'];
        }
    }

    if ($phone !== null) {
        $dupSql = 'SELECT id FROM delegate_customers WHERE delegate_customer_id = ? AND phone = ?';
        $dupParams = [$delegateId, $phone];
        if ($clientId !== null) {
            $dupSql .= ' AND id != ?';
            $dupParams[] = $clientId;
        }
        $dupStmt = $db->prepare($dupSql . ' LIMIT 1');
        $dupStmt->execute($dupParams);
        if ($dupStmt->fetchColumn()) {
            return ['success' => false, 'status' => 422, 'message' => 'رقم الهاتف مسجل مسبقاً لعميل آخر.'];
        }
    }

    if ($clientId !== null) {
        $upd = $db->prepare('
            UPDATE delegate_customers
            SET name = ?, phone = ?, whatsapp = ?, notes = ?, updated_at = NOW()
            WHERE id = ? AND delegate_customer_id = ?
        ');
        $upd->execute([$name, $phone, $whatsapp, $notesVal, $clientId, $delegateId]);
        return ['success' => true, 'status' => 200, 'client_id' => $clientId, 'message' => 'تم تحديث بيانات العميل بنجاح.'];
    }

    $ins = $db->prepare('
        INSERT INTO delegate_customers (delegate_customer_id, name, phone, whatsapp, notes, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
    ');
    $ins->execute([$delegateId, $name, $phone, $whatsapp, $notesVal]);
    return ['success' => true, 'status' => 200, 'client_id' => (int)$db->lastInsertId(), 'message' => 'تمت إضافة العميل بنجاح.'];
}

function yaman_delegate_toggle_client(PDO $db, int $delegateId, int $clientId, int $isActive): array
{
    $existing = yaman_delegate_get_client($db, $delegateId, $clientId);
    if (!$existing) {
        return ['success' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    $val = $isActive ? 1 : 0;
    $stmt = $db->prepare('UPDATE delegate_customers SET is_active = ?, updated_at = NOW() WHERE id = ? AND delegate_customer_id = ?');
    $stmt->execute([$val, $clientId, $delegateId]);
    return [
        'success' => true,
        'status' => 200,
        'message' => $val ? 'تم تفعيل العميل بنجاح.' : 'تم تعطيل العميل بنجاح.',
    ];
}

function yaman_delegate_order_in_scope(PDO $db, int $delegateId, int $orderId): array
{
    if ($delegateId < 1 || $orderId < 1) {
        return ['ok' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    $stmt = $db->prepare('
        SELECT co.*, dc.delegate_customer_id AS dc_owner_id, dc.name AS delegate_client_name
        FROM customer_orders co
        LEFT JOIN delegate_customers dc ON dc.id = co.delegate_customer_id
        WHERE co.id = ?
        LIMIT 1
    ');
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'status' => 404, 'message' => 'الطلب غير موجود'];
    }
    if ((int)$row['customer_id'] !== $delegateId) {
        return ['ok' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    if ($row['delegate_customer_id'] !== null && (int)$row['dc_owner_id'] !== $delegateId) {
        return ['ok' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    return ['ok' => true, 'status' => 200, 'order' => $row];
}

function yaman_delegate_can_delete_order(array $orderRow, int $delegateId, int $sortedLines): array
{
    if ((int)($orderRow['customer_id'] ?? 0) !== $delegateId) {
        return ['allowed' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    if (isset($orderRow['delegate_customer_id']) && $orderRow['delegate_customer_id'] !== null
        && isset($orderRow['dc_owner_id']) && (int)$orderRow['dc_owner_id'] !== $delegateId) {
        return ['allowed' => false, 'status' => 403, 'message' => 'غير مصرح'];
    }
    if ((string)($orderRow['status'] ?? '') !== 'new') {
        return ['allowed' => false, 'status' => 400, 'message' => 'لا يمكن حذف طلب حالته ليست جديدة'];
    }
    if ($sortedLines > 0) {
        return ['allowed' => false, 'status' => 400, 'message' => 'لا يمكن حذف طلب تم فرز جزء من منتجاته'];
    }
    if ((float)($orderRow['paid_amount'] ?? 0) > 0.009) {
        return ['allowed' => false, 'status' => 400, 'message' => 'لا يمكن حذف طلب عليه دفعة مدفوعة'];
    }
    return ['allowed' => true, 'status' => 200, 'message' => ''];
}
