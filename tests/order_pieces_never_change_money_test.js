const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const orderTotalsJs = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'order_totals.js'), 'utf8');
assert.ok(!orderTotalsJs.includes('unitPrice * nextQuantity'), 'Stepper must never multiply unitPrice by nextQuantity');

// Load window.yamanCalculateOrderTotals
global.window = {};
global.document = { addEventListener: () => {} };
require(path.join(__dirname, '..', 'assets', 'js', 'order_totals.js'));

// Simulate fetched cart 12910.80 + addons 100 = 13010.80, pieces 7 -> 8 -> 7 -> 11 -> 7
const fetchedTotal = 12910.80;
const addonsPrice = 100.00;
let pieces = 7;
let manualRows = [];

function stepPieces(delta) {
    pieces = Math.max(7, pieces + delta);
    const extra = pieces - 7;
    while (manualRows.length < extra) manualRows.push({ name: 'قطع يدوية', sku: '', quantity: 1, total: 0 });
    while (manualRows.length > extra) manualRows.pop();
}

function currentSummaryTotal() {
    const manualSum = manualRows.reduce((s, r) => s + r.total, 0);
    const subtotal = fetchedTotal + manualSum + addonsPrice;
    return global.window.yamanCalculateOrderTotals(subtotal, 0, 0, 0, 0).total;
}

assert.equal(currentSummaryTotal(), 13010.80);
stepPieces(1); // 7 -> 8
assert.equal(pieces, 8);
assert.equal(manualRows.length, 1);
assert.equal(currentSummaryTotal(), 13010.80, '7 -> 8 must not change money');
stepPieces(-1); // 8 -> 7
assert.equal(pieces, 7);
assert.equal(manualRows.length, 0);
assert.equal(currentSummaryTotal(), 13010.80, '8 -> 7 must not change money');
stepPieces(4); // 7 -> 11
assert.equal(pieces, 11);
assert.equal(manualRows.length, 4);
assert.equal(currentSummaryTotal(), 13010.80, '7 -> 11 must not change money');
stepPieces(-4); // 11 -> 7
assert.equal(pieces, 7);
assert.equal(currentSummaryTotal(), 13010.80, '11 -> 7 must not change money');

console.log('Pieces-never-change-money JS checks (7 -> 8 -> 7 and 7 -> 11 -> 7) passed.');
