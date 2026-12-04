const assert = require('node:assert/strict');
const path = require('node:path');

global.window = {};
global.document = { addEventListener() {} };
require(path.join(__dirname, '..', 'assets', 'js', 'order_totals.js'));

assert.deepEqual(window.yamanCalculateOrderTotals(590, 0, 0, 15), {
    subtotal: 590,
    net: 590,
    shipping: 0,
    taxable: 590,
    tax: 88.5,
    total: 678.5,
});
assert.equal(window.yamanCalculateMinimumDeposit(188640.2), 47160.05);

console.log('Shared browser order totals checks passed.');
