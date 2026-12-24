<?php
declare(strict_types=1);

/**
 * Basket status transitions with accounting effect (client decision
 * 2026-12-24): setting a basket to a void status (cancelled/rejected)
 * reverses exactly what deleting it reverses -- the purchase entry
 * (Dr5000/Cr paying account + card reward release Dr2400/Cr4900) and any
 * COGS repair entry -- and restores the payment source (card balance /
 * deferred, bank mirror, cash mirror). Leaving a void status re-posts
 * the same entries and re-deducts the source.
 *
 * Idempotent: same-status and void->void transitions post nothing, and
 * the basket row is locked inside the caller's transaction so a
 * double-click cannot double-post. Editing a void basket is blocked in
 * edit_basket.php, so amounts cannot change while reversed.
 */

const YAMAN_BASKET_VOID_STATUSES = ['cancelled', 'rejected'];

function yaman_basket_is_void_status(?string $status): bool
{
    return in_array(strtolower(trim((string)$status)), YAMAN_BASKET_VOID_STATUSES, true);
}

/** Default basket statuses (keys the code itself writes/expects). */
function yaman_basket_default_statuses(): array
{
    return [
        ['status_key' => 'pending', 'status_name_en' => 'Pending', 'status_name_ar' => 'قيد الانتظار', 'is_default' => 0],
        ['status_key' => 'ordered', 'status_name_en' => 'Ordered', 'status_name_ar' => 'تم الطلب', 'is_default' => 1],
        ['status_key' => 'purchased', 'status_name_en' => 'Purchased', 'status_name_ar' => 'تم الشراء', 'is_default' => 0],
        ['status_key' => 'received', 'status_name_en' => 'Received', 'status_name_ar' => 'تم الاستلام', 'is_default' => 0],
        ['status_key' => 'under_review', 'status_name_en' => 'Under review', 'status_name_ar' => 'قيد المراجعة', 'is_default' => 0],
        ['status_key' => 'approved', 'status_name_en' => 'Approved', 'status_name_ar' => 'معتمد', 'is_default' => 0],
        ['status_key' => 'cancelled', 'status_name_en' => 'Cancelled', 'status_name_ar' => 'ملغي', 'is_default' => 0],
        ['status_key' => 'rejected', 'status_name_en' => 'Rejected', 'status_name_ar' => 'مرفوض', 'is_default' => 0],
        ['status_key' => 'draft', 'status_name_en' => 'Draft', 'status_name_ar' => 'مسودة', 'is_default' => 0],
    ];
}

/**
 * Basket statuses for dropdowns. An empty purchase_basket_statuses table
 * (fresh staging DB was never seeded) must not render an empty dropdown
 * that makes every basket unchangeable: fall back to the defaults, and
 * always include cancelled/rejected so void transitions stay reachable.
 */
function yaman_basket_statuses(PDO $db): array
{
    try {
        $rows = $db->query('SELECT status_key, status_name_ar FROM purchase_basket_statuses ORDER BY is_default DESC, status_name_ar ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    if ($rows === []) {
        return array_map(
            static fn(array $d): array => ['status_key' => $d['status_key'], 'status_name_ar' => $d['status_name_ar']],
            yaman_basket_default_statuses()
        );
    }
    $keys = array_column($rows, 'status_key');
    foreach (yaman_basket_default_statuses() as $d) {
        if (in_array($d['status_key'], YAMAN_BASKET_VOID_STATUSES, true) && !in_array($d['status_key'], $keys, true)) {
            $rows[] = ['status_key' => $d['status_key'], 'status_name_ar' => $d['status_name_ar']];
        }
    }
    return $rows;
}

/** True when $key is a stored status or one of the built-in defaults. */
function yaman_basket_status_known(PDO $db, string $key): bool
{
    foreach (yaman_basket_default_statuses() as $d) {
        if ($d['status_key'] === $key) return true;
    }
    try {
        $stmt = $db->prepare('SELECT id FROM purchase_basket_statuses WHERE status_key = ?');
        $stmt->execute([$key]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function yaman_basket_lock_suffix(PDO $db): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function yaman_basket_post_entry(PDO $db, string $description, array $lines, string $module, ?int $sourceId, int $userId): int
{
    if (function_exists('create_journal_entry')) {
        return create_journal_entry($db, date('Y-m-d'), $description, $lines, $module, $sourceId, $userId);
    }
    $db->prepare('INSERT INTO journal_entries (entry_date, description, source_module, source_id) VALUES (?, ?, ?, ?)')
        ->execute([date('Y-m-d'), $description, $module, $sourceId]);
    $id = (int)$db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (?, ?, ?, ?)');
    foreach ($lines as $line) {
        $stmt->execute([$id, (int)$line['account_id'], $line['type'], (float)$line['amount']]);
    }
    return $id;
}

function yaman_basket_entry_lines(PDO $db, int $entryId): array
{
    $stmt = $db->prepare('SELECT account_id, type, amount FROM journal_entry_items WHERE entry_id = ? ORDER BY id');
    $stmt->execute([$entryId]);
    return array_map(static fn(array $l): array => [
        'account_id' => (int)$l['account_id'],
        'type' => $l['type'],
        'amount' => (float)$l['amount'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Basket journal entries currently in force: purchase/repair entries for
 * this basket that no edit/delete/cancel reversal has already reversed.
 */
function yaman_basket_active_entries(PDO $db, int $basketId): array
{
    $stmt = $db->prepare(
        "SELECT je.id, je.source_module FROM journal_entries je
         WHERE je.source_module IN ('baskets', 'basket_cogs_repair') AND je.source_id = ?
           AND NOT EXISTS (SELECT 1 FROM journal_entries r
               WHERE r.source_id = je.id
                 AND r.source_module IN ('baskets_reversal', 'basket_cogs_repair_reversal',
                                         'baskets_cancel_reversal', 'basket_cogs_repair_cancel_reversal'))
         ORDER BY je.id" . yaman_basket_lock_suffix($db)
    );
    $stmt->execute([$basketId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Latest cancel-reversed entry per family (purchase / repair), for re-posting. */
function yaman_basket_cancel_reversed_entries(PDO $db, int $basketId): array
{
    $stmt = $db->prepare(
        "SELECT je.id, je.source_module FROM journal_entries je
         WHERE je.source_module IN ('baskets', 'basket_cogs_repair') AND je.source_id = ?
           AND EXISTS (SELECT 1 FROM journal_entries r
               WHERE r.source_id = je.id
                 AND r.source_module IN ('baskets_cancel_reversal', 'basket_cogs_repair_cancel_reversal'))
         ORDER BY je.id"
    );
    $stmt->execute([$basketId]);
    $latest = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $latest[$row['source_module']] = $row; // later generation wins
    }
    return array_values($latest);
}

function yaman_basket_deferred_account_id(PDO $db): int
{
    return (int)$db->query("SELECT id FROM accounts WHERE code = '2400' AND type = 'liability' ORDER BY id LIMIT 1")->fetchColumn();
}

function yaman_basket_amount(array $basket): float
{
    return ($basket['final_price_override'] !== null && (float)$basket['final_price_override'] > 0)
        ? (float)$basket['final_price_override']
        : (float)($basket['final_amount'] ?? 0);
}

/**
 * Move money back to / out of the payment source, mirroring delete_basket.
 * $direction: 'restore' (cancel) or 'deduct' (un-cancel).
 */
function yaman_basket_source_movement(PDO $db, array $basket, float $amount, float $recognizedDeferred, string $direction, int $userId): void
{
    $type = (string)($basket['payment_source_type'] ?? '');
    $sourceId = (int)($basket['payment_source_id'] ?? 0);
    if ($amount <= 0 || $type === '') {
        return;
    }
    $basketId = (int)$basket['id'];
    $code = (string)($basket['basket_code'] ?: ('#' . $basketId));
    $lock = yaman_basket_lock_suffix($db);

    if ($type === 'purchase_card' && $sourceId > 0) {
        $stmt = $db->prepare("SELECT id, balance, purchase_amount, deferred_discount_initial, deferred_discount_remaining, closed_at FROM purchase_cards WHERE id = ?" . $lock);
        $stmt->execute([$sourceId]);
        $card = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$card) {
            throw new DomainException('بطاقة الشراء المرتبطة بالسلة غير موجودة.');
        }
        if ($direction === 'restore') {
            // Same guard as delete: later card use makes exact reversal unsafe.
            $later = $db->prepare("SELECT id FROM purchase_baskets WHERE payment_source_type = 'purchase_card' AND payment_source_id = ? AND id > ? AND status NOT IN ('cancelled', 'rejected') LIMIT 1" . $lock);
            $later->execute([$sourceId, $basketId]);
            if ($later->fetchColumn()) {
                throw new DomainException('لا يمكن إلغاء السلة لأن بطاقة الشراء استُخدمت بعدها في سلة أخرى.');
            }
            $newBalance = round((float)$card['balance'] + $amount, 2);
            $least = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'LEAST' : 'MIN';
            $db->prepare("UPDATE purchase_cards SET balance = ?, purchase_amount = ?, deferred_discount_remaining = {$least}(deferred_discount_initial, deferred_discount_remaining + ?) WHERE id = ?")
                ->execute([$newBalance, max(0.0, round((float)$card['purchase_amount'] - $amount, 2)), round($recognizedDeferred, 2), $sourceId]);
            $db->prepare("INSERT INTO purchase_card_transactions (purchase_card_id, transaction_type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by) VALUES (?, 'refund', ?, ?, ?, 'basket_cancel', ?, ?, ?)")
                ->execute([$sourceId, $amount, (float)$card['balance'], $newBalance, $basketId, 'عكس شراء سلة ملغاة ' . $code, $userId]);
        } else {
            if (!empty($card['closed_at'])) {
                throw new DomainException('بطاقة الشراء مغلقة ولا يمكن إعادة تفعيل السلة عليها.');
            }
            if ((float)$card['balance'] + 0.0001 < $amount) {
                throw new DomainException('رصيد بطاقة الشراء غير كافٍ لإعادة تفعيل السلة. المتاح: ' . number_format((float)$card['balance'], 2));
            }
            $newBalance = round((float)$card['balance'] - $amount, 2);
            $greatest = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'GREATEST' : 'MAX';
            $db->prepare("UPDATE purchase_cards SET balance = ?, purchase_amount = ?, deferred_discount_remaining = {$greatest}(0, deferred_discount_remaining - ?) WHERE id = ?")
                ->execute([$newBalance, round((float)$card['purchase_amount'] + $amount, 2), round($recognizedDeferred, 2), $sourceId]);
            $db->prepare("INSERT INTO purchase_card_transactions (purchase_card_id, transaction_type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by) VALUES (?, 'deduct', ?, ?, ?, 'basket_uncancel', ?, ?, ?)")
                ->execute([$sourceId, $amount, (float)$card['balance'], $newBalance, $basketId, 'إعادة شراء سلة ' . $code, $userId]);
        }
        return;
    }

    if ($type === 'bank_account' && $sourceId > 0) {
        $stmt = $db->prepare("SELECT id, currency, current_balance FROM bank_accounts WHERE id = ? AND is_active = 1" . $lock);
        $stmt->execute([$sourceId]);
        $bank = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$bank) {
            throw new DomainException('الحساب البنكي المرتبط بالسلة غير موجود.');
        }
        if ($direction === 'deduct' && function_exists('resolveBankChartAccountId') && function_exists('getChartAccountBalance')) {
            // Repost entry is already posted, so ledger is post-deduction:
            // it must not have gone negative.
            $ledger = getChartAccountBalance($db, resolveBankChartAccountId($db, $sourceId), 'asset');
            if ($ledger < -0.009) {
                throw new DomainException('الرصيد المحاسبي في الحساب البنكي غير كافٍ لإعادة تفعيل السلة.');
            }
        }
        $delta = $direction === 'restore' ? $amount : -$amount;
        $newBalance = round((float)$bank['current_balance'] + $delta, 2);
        $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')->execute([$newBalance, $sourceId]);
        $db->prepare("INSERT INTO bank_account_transactions (account_id, transaction_type, amount, balance_before, balance_after, description, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$sourceId, $direction === 'restore' ? 'deposit' : 'withdrawal', $amount, (float)$bank['current_balance'], $newBalance,
                ($direction === 'restore' ? 'عكس إلغاء سلة ' : 'إعادة شراء سلة ') . $code, $userId]);
        return;
    }

    if ($type === 'cash_box') {
        if ($direction === 'deduct' && function_exists('get_accounting_setting') && function_exists('getChartAccountBalance')) {
            $cashId = (int)(get_accounting_setting($db, 'default_cash_account_id') ?: 0);
            if ($cashId > 0 && getChartAccountBalance($db, $cashId, 'asset') < -0.009) { // repost already posted
                throw new DomainException('رصيد الصندوق غير كافٍ لإعادة تفعيل السلة.');
            }
        }
        $stmt = $db->prepare("SELECT id, current_balance FROM bank_accounts WHERE bank_name = 'الصندوق' AND is_active = 1 ORDER BY id LIMIT 1" . $lock);
        $stmt->execute();
        $box = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($box) {
            $delta = $direction === 'restore' ? $amount : -$amount;
            $db->prepare('UPDATE bank_accounts SET current_balance = ? WHERE id = ?')
                ->execute([round((float)$box['current_balance'] + $delta, 2), (int)$box['id']]);
        }
        try {
            $db->prepare('INSERT INTO cash_transactions (amount, type, description, created_by) VALUES (?, ?, ?, ?)')
                ->execute([$amount, $direction === 'restore' ? 'in' : 'out',
                    ($direction === 'restore' ? 'عكس إلغاء سلة ' : 'إعادة شراء سلة ') . $code, $userId]);
        } catch (Throwable $ignored) {
            // cash_transactions is a mirror log; the journal is authoritative.
        }
    }
}


/**
 * Customer orders linked to this basket whose revenue still stands:
 * direct customer_orders.basket_id link, the basket_items.order_id link,
 * or the shared purchase group (customer_orders.purchase_group_id =
 * purchase_baskets.purchase_group_id). The group link is how ORD-1 was
 * tied to basket 2 on staging -- basket_id was NULL and basket_items had
 * no row -- and it is the attribution COGS allocation used, so missing it
 * let the cancel reverse the cost while the revenue stood.
 * Cancelled/deleted orders are excluded -- their revenue is already
 * reversed, so they do not block. Deleted orders are simply absent.
 */
function yaman_basket_linked_live_orders(PDO $db, int $basketId): array
{
    $groupId = null;
    try {
        $g = $db->prepare('SELECT purchase_group_id FROM purchase_baskets WHERE id = ?');
        $g->execute([$basketId]);
        $groupId = $g->fetchColumn();
        $groupId = ($groupId === false || $groupId === null || (int)$groupId <= 0) ? null : (int)$groupId;
    } catch (Throwable $e) {
        $groupId = null; // older schema without the column: direct links still guard
    }
    $groupClause = '';
    $params = [$basketId, $basketId];
    if ($groupId !== null) {
        try {
            $db->query('SELECT purchase_group_id FROM customer_orders LIMIT 0');
            $groupClause = ' OR o.purchase_group_id = ?';
            $params[] = $groupId;
        } catch (Throwable $e) {
            // no group column on orders: nothing more to check
        }
    }
    $stmt = $db->prepare(
        "SELECT o.id, o.order_number, o.status FROM customer_orders o
         WHERE o.basket_id = ?
            OR EXISTS (SELECT 1 FROM basket_items bi WHERE bi.basket_id = ? AND bi.order_id = o.id)"
            . $groupClause . "
         ORDER BY o.id" . yaman_basket_lock_suffix($db)
    );
    $stmt->execute($params);
    $live = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
        $status = strtolower(trim((string)($order['status'] ?? '')));
        if (in_array($status, ['cancelled', 'canceled', 'deleted', 'ملغي', 'ملغى', 'ملغية', 'ملغاة', 'محذوف'], true)
            || str_contains($status, 'cancel') || str_contains($status, 'ملغ')) {
            continue;
        }
        $live[] = $order;
    }
    return $live;
}

/**
 * Refuse voiding/deleting a basket while linked customer orders still
 * carry revenue: reversing the basket cost would leave that revenue in
 * the P&L with no cost against it. Throws before anything is posted,
 * so the caller's transaction leaves status/journal/mirrors untouched.
 */
function yaman_basket_assert_no_live_linked_orders(PDO $db, int $basketId, string $action): void
{
    $live = yaman_basket_linked_live_orders($db, $basketId);
    if ($live === []) {
        return;
    }
    $names = [];
    foreach (array_slice($live, 0, 50) as $order) {
        $number = trim((string)($order['order_number'] ?? ''));
        $names[] = ($number !== '' ? $number : 'طلب') . ' (#' . (int)$order['id'] . ')';
    }
    $list = implode('، ', $names);
    if (count($live) > 50) {
        $list .= '، و' . (count($live) - 50) . ' طلبات أخرى';
    }
    throw new DomainException(
        'لا يمكن ' . $action . ' السلة لأنها مرتبطة بطلبات عميل غير ملغية: ' . $list
        . '. ألغِ هذه الطلبات أو احذفها أولاً، حتى لا تبقى إيراداتها في الأرباح بدون تكلفة السلة.'
    );
}

/**
 * Set a basket's status, posting/reversing its purchase accounting when
 * the transition crosses the void boundary. Caller owns the transaction
 * (one is opened if none is active).
 *
 * @return array{old_status:string,new_status:string,posted_entry_ids:int[],action:string}
 */
function yaman_basket_set_status(PDO $db, int $basketId, string $newStatus, int $userId): array
{
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $stmt = $db->prepare('SELECT * FROM purchase_baskets WHERE id = ?' . yaman_basket_lock_suffix($db));
        $stmt->execute([$basketId]);
        $basket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$basket) {
            throw new DomainException('السلة غير موجودة.');
        }
        $oldStatus = (string)($basket['status'] ?? '');
        $result = ['old_status' => $oldStatus, 'new_status' => $newStatus, 'posted_entry_ids' => [], 'action' => 'none'];
        if ($oldStatus === $newStatus) {
            if ($own) $db->commit();
            return $result;
        }
        $wasVoid = yaman_basket_is_void_status($oldStatus);
        $isVoid = yaman_basket_is_void_status($newStatus);
        $code = (string)($basket['basket_code'] ?: ('#' . $basketId));
        $deferredId = yaman_basket_deferred_account_id($db);
        $recognizedDeferred = 0.0;

        if (!$wasVoid && $isVoid) {
            yaman_basket_assert_no_live_linked_orders($db, $basketId, 'إلغاء');
            foreach (yaman_basket_active_entries($db, $basketId) as $entry) {
                $lines = yaman_basket_entry_lines($db, (int)$entry['id']);
                if (!$lines) {
                    throw new DomainException('قيد السلة فارغ؛ لا يمكن عكسه بأمان.');
                }
                $reversal = [];
                foreach ($lines as $line) {
                    $reversal[] = ['account_id' => $line['account_id'],
                        'type' => $line['type'] === 'debit' ? 'credit' : 'debit',
                        'amount' => $line['amount']];
                    if ($deferredId > 0 && $line['account_id'] === $deferredId && $line['type'] === 'debit') {
                        $recognizedDeferred += $line['amount'];
                    }
                }
                $result['posted_entry_ids'][] = yaman_basket_post_entry(
                    $db,
                    'عكس إثبات مشتريات السلة الملغاة ' . $code,
                    $reversal,
                    $entry['source_module'] . '_cancel_reversal',
                    (int)$entry['id'],
                    $userId
                );
            }
            if ($result['posted_entry_ids'] !== []) {
                yaman_basket_source_movement($db, $basket, yaman_basket_amount($basket), $recognizedDeferred, 'restore', $userId);
            }
            $result['action'] = 'cancelled';
        } elseif ($wasVoid && !$isVoid) {
            foreach (yaman_basket_cancel_reversed_entries($db, $basketId) as $entry) {
                $lines = yaman_basket_entry_lines($db, (int)$entry['id']);
                if (!$lines) {
                    continue;
                }
                foreach ($lines as $line) {
                    if ($deferredId > 0 && $line['account_id'] === $deferredId && $line['type'] === 'debit') {
                        $recognizedDeferred += $line['amount'];
                    }
                }
                $result['posted_entry_ids'][] = yaman_basket_post_entry(
                    $db,
                    'إعادة إثبات مشتريات السلة ' . $code,
                    $lines,
                    $entry['source_module'],
                    $basketId,
                    $userId
                );
            }
            if ($result['posted_entry_ids'] !== []) {
                yaman_basket_source_movement($db, $basket, yaman_basket_amount($basket), $recognizedDeferred, 'deduct', $userId);
            }
            $result['action'] = 'uncancelled';
        }

        $db->prepare('UPDATE purchase_baskets SET status = ?, updated_at = ' . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'NOW()' : 'CURRENT_TIMESTAMP') . ' WHERE id = ?')
            ->execute([$newStatus, $basketId]);
        if ($own) {
            $db->commit();
        }
        return $result;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
