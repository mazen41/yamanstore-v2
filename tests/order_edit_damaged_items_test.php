<?php
require_once __DIR__ . '/../includes/order_edit_totals.php';

function damaged_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

class DamagedItemsFakePDO extends PDO
{
    public array $calls = [];
    public array $existing = [['id' => 41, 'product_name' => 'منتج قديم', 'product_link' => 'https://example.com', 'price' => 25.0, 'reason' => 'damaged', 'notes' => 'ملاحظة', 'source_item_id' => 17, 'source_line_total' => 25.0]];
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
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return str_contains($this->query, 'SELECT id, product_name') ? $this->db->existing : [];
    }
}

$posted = [['id' => 41, 'name' => 'منتج منتهي', 'price' => '100.00', 'reason' => 'expired', 'source_item_id' => 17, 'source_line_total' => '100.00']];
$normalized = yaman_normalize_order_edit_damaged_items($posted);
$db = new DamagedItemsFakePDO();
yaman_replace_order_edit_damaged_items($db, 2247, $normalized);
$update = $db->calls[1] ?? null;
damaged_test_assert($update !== null && str_contains($update['sql'], 'UPDATE order_damaged_items'), 'Existing damaged line is updated in place.');
damaged_test_assert($update['params'][0] === 'منتج منتهي' && $update['params'][2] === 100.0 && $update['params'][3] === 'expired' && $update['params'][7] === 41, 'Damaged update keeps the same row id and saves editable fields.');
damaged_test_assert($update['params'][5] === 17 && $update['params'][6] === 100.0 && $update['params'][8] === 2247, 'Source line link and subtotal contribution remain attached to the order.');
damaged_test_assert(count(array_filter($db->calls, fn($call) => str_contains($call['sql'], 'DELETE FROM order_damaged_items'))) === 0, 'Damaged history is never deleted during save.');
$preserved = yaman_preserve_unposted_order_edit_damaged_items([], $db->existing);
damaged_test_assert(count($preserved) === 1 && $preserved[0]['id'] === 41 && $preserved[0]['notes'] === 'ملاحظة', 'An omitted existing damaged row is retained with its id and note.');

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
damaged_test_assert(!yaman_order_edit_financial_figures_changed(['final_amount' => 500, 'subtotal_amount' => 600], ['final_amount' => 500, 'subtotal_amount' => 600]), 'An unchanged save does not require a reversal or replacement journal.');
damaged_test_assert(yaman_order_edit_financial_figures_changed(['final_amount' => 500], ['final_amount' => 499]), 'A financial change requires a replacement journal.');

$invalidReasonRejected = false;
try {
    yaman_normalize_order_edit_damaged_items([['name' => 'bad', 'price' => 1, 'reason' => 'other']]);
} catch (InvalidArgumentException) {
    $invalidReasonRejected = true;
}
damaged_test_assert($invalidReasonRejected, 'Unsupported damaged-line reasons are rejected before insert.');

$skippedZero = yaman_normalize_order_edit_damaged_items([
    ['name' => 'zero line', 'price' => 0, 'reason' => 'damaged'],
    ['name' => 'valid line', 'price' => 25, 'reason' => 'damaged'],
]);
damaged_test_assert(count($skippedZero) === 1 && $skippedZero[0]['price'] === 25.00, 'Damaged rows with price <= 0 are skipped cleanly.');

echo "Damaged/expired order-edit regression checks passed.\n";
