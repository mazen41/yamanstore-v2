const assert = require('assert');
const scanner = require('../assets/js/sku_scanner.js');

const known = [
    'SK260714173256021956116',
    'SW260721141230121030960',
    'SB2308118654101610',
];

// 1. normalizeSku
assert.strictEqual(scanner.normalizeSku('  sk 260714173256021956116 \n'), 'SK260714173256021956116');

// 2. extractSkuCandidates + OCR confusion fixes
const c1 = scanner.extractSkuCandidates('SKU: sk260714173256021956116');
assert(c1.includes('SK260714173256021956116'));

const c2 = scanner.extractSkuCandidates('5K26O7l4173256O21956116');
assert(c2.includes('SK260714173256021956116'), 'Should fix 5K->SK, O->0, l->1');

const c3 = scanner.extractSkuCandidates('SW260721141230121030960');
assert(c3.includes('SW260721141230121030960'));

const c4 = scanner.extractSkuCandidates('sb2308118654101610');
assert(c4.includes('SB2308118654101610'));

// 3. matchAgainstKnownSkus: exact, distance-1 fuzzy, ambiguous, not_found
const exact = scanner.matchAgainstKnownSkus(['SK260714173256021956116'], known);
assert.strictEqual(exact.status, 'matched');
assert.strictEqual(exact.exact, true);

const fuzzy = scanner.matchAgainstKnownSkus(['SK260714173256021956119'], known);
assert.strictEqual(fuzzy.status, 'matched');
assert.strictEqual(fuzzy.sku, 'SK260714173256021956116');
assert.strictEqual(fuzzy.exact, false);

const ambigKnown = ['SK260714173256021956116', 'SK260714173256021956117'];
const ambig = scanner.matchAgainstKnownSkus(['SK260714173256021956118'], ambigKnown);
assert.strictEqual(ambig.status, 'ambiguous', 'Two SKUs at edit distance 1 must be rejected as ambiguous');

const notFound = scanner.matchAgainstKnownSkus(['SK999999999999999999999'], known);
assert.strictEqual(notFound.status, 'not_found');

// 3b. Last >=8 digits unique match (when prefix is garbled or missing)
const digitsOnly = scanner.matchAgainstKnownSkus('2308118654101610', known);
assert.strictEqual(digitsOnly.status, 'matched');
assert.strictEqual(digitsOnly.sku, 'SB2308118654101610');
assert.strictEqual(digitsOnly.matchType, 'digits');

const last8 = scanner.matchAgainstKnownSkus('... 54101610 ...', known);
assert.strictEqual(last8.status, 'matched');
assert.strictEqual(last8.sku, 'SB2308118654101610');
assert.strictEqual(last8.matchType, 'digits');

// 3c. Multiple known SKUs in one frame
const multi = scanner.matchAllKnownSkus('item1: sb2308118654101610\nitem2: sw260721141230121030960', known);
assert.deepStrictEqual(multi.exact.sort(), ['SB2308118654101610', 'SW260721141230121030960']);

// 4. 2-frame consecutive confirmation
const conf = scanner.createConsecutiveConfirmer(2);
assert.strictEqual(conf.push('SK260714173256021956116'), null, 'Frame 1 must not confirm');
assert.strictEqual(conf.push('SW260721141230121030960'), null, 'Different SKU resets streak');
assert.strictEqual(conf.push('SW260721141230121030960'), 'SW260721141230121030960', '2nd consecutive frame confirms');
assert.strictEqual(conf.push('SW260721141230121030960'), null, 'Resets after confirm');

console.log('SKU scanner unit tests passed (normalize, OCR fixes, fuzzy distance=1, ambiguity, 2-frame confirmation).');
