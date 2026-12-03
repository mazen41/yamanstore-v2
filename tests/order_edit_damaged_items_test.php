<?php
require_once __DIR__ . '/../includes/order_edit_totals.php';

function damaged_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

class DamagedItemsFakePDO extends PDO
{
    public array $calls = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new DamagedItemsFakeStatement($this, $query);
    }
}

class DamagedItemsFakeStatement extends PDOStatement
{
    public function __construct(private DamagedItemsFakePDO $db, private string $query) {}
    public function execute(?array $params = null): bool
    {
        $this->db->calls[] = ['sql' => $this->query, 'params' => $params ?? []];
        return true;
    }
}

$posted = [['id' => 0, 'name' => 'منتج منتهي', 'price' => '100.00', 'reason' => 'expired', 'source_item_id' => 17, 'source_line_total' => '100.00']];
$normalized = yaman_normalize_order_edit_damaged_items($posted);
$db = new DamagedItemsFakePDO();
yaman_replace_order_edit_damaged_items($db, 2247, $normalized);
$insert = $db->calls[1] ?? null;
damaged_test_assert($insert !== null && str_contains($insert['sql'], 'INSERT INTO order_damaged_items'), 'Damaged line is inserted into its dedicated table.');
damaged_test_assert($insert['params'][0] === 2247 && $insert['params'][1] === 'منتج منتهي' && $insert['params'][3] === 100.0 && $insert['params'][4] === 'expired', 'Damaged line stores its order, name, price, and expired reason.');
damaged_test_assert($insert['params'][6] === 17 && $insert['params'][7] === 100.0, 'A removed product retains its source line id and subtotal contribution in the editable damaged record.');

// A fully paid order with a damaged-item allowance creates an equal customer
// credit and must still balance exactly.
$subtotal = 1000.00;
$existingDiscount = 100.00;
$damagedTotal = 100.00;
$paidAmount = 900.00;
$newTotal = round($subtotal - $existingDiscount - $damagedTotal, 2);
$customerCredit = round(max(0, $paidAmount - $newTotal), 2);
$journalDiscount = yaman_order_edit_journal_discount_total($existingDiscount, 0.0, $damagedTotal);
$debits = round(max($newTotal, $paidAmount) + $journalDiscount, 2);
$credits = round($subtotal + $customerCredit, 2);
damaged_test_assert($newTotal === 800.00 && $customerCredit === 100.00, 'Damaged reduction updates the order total and overpayment credit.');
damaged_test_assert($debits === $credits, 'Damaged allowance and customer credit produce a balanced journal.');
damaged_test_assert(yaman_order_edit_journal_discount_total(50.0, 5.0, 0.0) === 55.0, 'Orders without damaged lines retain the previous discount total.');

$invalidReasonRejected = false;
try {
    yaman_normalize_order_edit_damaged_items([['name' => 'bad', 'price' => 1, 'reason' => 'other']]);
} catch (InvalidArgumentException) {
    $invalidReasonRejected = true;
}
damaged_test_assert($invalidReasonRejected, 'Unsupported damaged-line reasons are rejected before insert.');

echo "Damaged/expired order-edit regression checks passed.\n";
