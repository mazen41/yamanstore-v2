<?php
// Shared sorting report (admin + delegate). Read-only. Delegate mode never
// selects or renders money columns.

function sr_filters(array $get, bool $delegate): array {
    $preset = $get['preset'] ?? 'month';
    if (!in_array($preset, ['today','week','month','last_month','year','all','custom'], true)) $preset = 'month';
    $today = new DateTimeImmutable('today');
    [$from, $to] = match ($preset) {
        'today' => [$today, $today],
        'week' => [$today->modify('-6 days'), $today],
        'last_month' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
        'year' => [$today->setDate((int)$today->format('Y'), 1, 1), $today],
        'all' => [new DateTimeImmutable('2000-01-01'), $today],
        'custom' => [null, null],
        default => [$today->modify('first day of this month'), $today],
    };
    if ($preset === 'custom') {
        $f = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($get['date_from'] ?? ''));
        $t = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($get['date_to'] ?? ''));
        $from = $f ?: $today->modify('first day of this month');
        $to = $t ?: $today;
        if ($from > $to) [$from, $to] = [$to, $from];
    }
    $int = fn($k) => max(0, (int)($get[$k] ?? 0));
    $str = fn($k) => trim((string)($get[$k] ?? ''));
    $sortState = $str('sort_state');
    if (!in_array($sortState, ['', 'sorted', 'unsorted', 'partial'], true)) $sortState = '';
    $dateType = $str('date_type') === 'sorted' ? 'sorted' : 'order';
    $sortCol = $str('sort');
    if (!in_array($sortCol, ['date','total','sorted','pct','order'], true)) $sortCol = 'date';
    return [
        'preset' => $preset, 'date_from' => $from->format('Y-m-d'), 'date_to' => $to->format('Y-m-d'),
        'date_type' => $dateType, 'sort_state' => $sortState,
        'delegate_id' => $int('delegate_id'), 'customer_id' => $int('customer_id'),
        'order_status' => $delegate ? '' : $str('order_status'),
        'purchase_group_id' => $delegate ? 0 : $int('purchase_group_id'),
        'basket_id' => $delegate ? 0 : $int('basket_id'),
        'sku' => $str('sku'), 'product' => $str('product'), 'order_number' => $str('order_number'),
        'phone' => $str('phone'), 'min_pieces' => $int('min_pieces'), 'max_pieces' => $int('max_pieces'),
        'has_damaged' => (!$delegate && ($get['has_damaged'] ?? '') === '1') ? 1 : 0,
        'sort' => $sortCol, 'dir' => ($get['dir'] ?? '') === 'asc' ? 'ASC' : 'DESC',
        'page' => max(1, $int('page') ?: 1), 'per_page' => in_array($int('per_page'), [25,50,100], true) ? $int('per_page') : 25,
    ];
}

// Returns [whereSql, params] over aliases: oi (items), o (orders), c (customer/client)
function sr_where(array $f, bool $delegate): array {
    $w = []; $p = [];
    $dateCol = $f['date_type'] === 'sorted' ? 'oi.sorted_at' : 'o.created_at';
    $w[] = "DATE($dateCol) BETWEEN ? AND ?"; $p[] = $f['date_from']; $p[] = $f['date_to'];
    if ($delegate) {
        if ($f['delegate_id']) { $w[] = 'o.delegate_customer_id = ?'; $p[] = $f['delegate_id']; }
        if ($f['customer_id']) { $w[] = 'o.delegate_client_id = ?'; $p[] = $f['customer_id']; }
        if ($f['phone'] !== '') { $w[] = 'c.phone LIKE ?'; $p[] = '%' . $f['phone'] . '%'; }
        if ($f['sku'] !== '') { $w[] = 'oi.sku LIKE ?'; $p[] = $f['sku'] . '%'; }
    } else {
        if ($f['delegate_id']) { $w[] = 'oi.sorted_by = ?'; $p[] = $f['delegate_id']; }
        if ($f['customer_id']) { $w[] = 'o.customer_id = ?'; $p[] = $f['customer_id']; }
        if ($f['order_status'] !== '') { $w[] = 'o.status = ?'; $p[] = $f['order_status']; }
        if ($f['purchase_group_id']) { $w[] = 'o.purchase_group_id = ?'; $p[] = $f['purchase_group_id']; }
        if ($f['basket_id']) { $w[] = 'o.basket_id = ?'; $p[] = $f['basket_id']; }
        if ($f['phone'] !== '') { $w[] = '(c.phone LIKE ? OR c.mobile_number LIKE ? OR c.whatsapp_number LIKE ?)'; array_push($p, ...array_fill(0, 3, '%' . $f['phone'] . '%')); }
        if ($f['sku'] !== '') { $w[] = 'oi.shein_sku LIKE ?'; $p[] = $f['sku'] . '%'; }
        if ($f['has_damaged']) $w[] = 'EXISTS (SELECT 1 FROM order_damaged_items odi WHERE odi.order_id = o.id)';
    }
    if ($f['product'] !== '') { $w[] = 'oi.product_name LIKE ?'; $p[] = '%' . $f['product'] . '%'; }
    if ($f['order_number'] !== '') { $w[] = 'o.order_number LIKE ?'; $p[] = '%' . $f['order_number'] . '%'; }

    // Order-level conditions (sort state / pieces range) via grouped subquery.
    $itemTable = $delegate ? 'delegate_order_items' : 'order_items';
    $fk = $delegate ? 'delegate_order_id' : 'order_id';
    $sortedExpr = $delegate ? 'is_sorted = 1' : "status = 'scanned'";
    $having = [];
    if ($f['sort_state'] === 'sorted') $having[] = "SUM($sortedExpr) = COUNT(*)";
    if ($f['sort_state'] === 'unsorted') $having[] = "SUM($sortedExpr) = 0";
    if ($f['sort_state'] === 'partial') $having[] = "SUM($sortedExpr) > 0 AND SUM($sortedExpr) < COUNT(*)";
    if ($f['min_pieces']) { $having[] = 'COUNT(*) >= ?'; $p[] = $f['min_pieces']; }
    if ($f['max_pieces']) { $having[] = 'COUNT(*) <= ?'; $p[] = $f['max_pieces']; }
    if ($having) $w[] = "o.id IN (SELECT $fk FROM $itemTable GROUP BY $fk HAVING " . implode(' AND ', $having) . ')';
    return [implode(' AND ', $w), $p];
}

function sr_from(bool $delegate): string {
    return $delegate
        ? 'delegate_order_items oi JOIN delegate_orders o ON o.id = oi.delegate_order_id
           LEFT JOIN delegate_clients c ON c.id = o.delegate_client_id
           LEFT JOIN customers d ON d.id = o.delegate_customer_id'
        : 'order_items oi JOIN customer_orders o ON o.id = oi.order_id
           LEFT JOIN customers c ON c.id = o.customer_id
           LEFT JOIN users d ON d.id = oi.sorted_by
           LEFT JOIN purchase_groups pg ON pg.id = o.purchase_group_id
           LEFT JOIN purchase_baskets b ON b.id = o.basket_id';
}
function sr_sorted_expr(bool $delegate): string { return $delegate ? 'oi.is_sorted = 1' : "oi.status = 'scanned'"; }
