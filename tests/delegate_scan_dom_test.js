const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');
const { execFileSync } = require('child_process');

// Minimal DOM emulator for scan.php + delegate_sorting.js + delegate_live.js
function makeEl(tag, id = '') {
    const listeners = {};
    const attrs = {};
    const classes = new Set();
    const el = {
        tagName: tag.toUpperCase(),
        id,
        value: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        hidden: false,
        checked: false,
        style: {},
        dataset: {},
        children: [],
        classList: {
            add: (c) => classes.add(c),
            remove: (c) => classes.delete(c),
            contains: (c) => classes.has(c),
        },
        setAttribute: (k, v) => { attrs[k] = String(v); },
        getAttribute: (k) => attrs[k] ?? null,
        addEventListener: (ev, fn) => {
            listeners[ev] = listeners[ev] || [];
            listeners[ev].push(fn);
        },
        dispatchEvent: (ev) => {
            ev.target = ev.target || el;
            ev.preventDefault = ev.preventDefault || (() => {});
            (listeners[ev.type] || []).forEach((fn) => fn(ev));
        },
        appendChild: (c) => { el.children.push(c); return c; },
        remove: () => {},
        closest: () => null,
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    return el;
}

const byId = {
    dsScanForm: makeEl('form', 'dsScanForm'),
    dsScanSku: makeEl('input', 'dsScanSku'),
    dsScanResults: makeEl('div', 'dsScanResults'),
    dsScanStatus: makeEl('p', 'dsScanStatus'),
    dsScanDebug: makeEl('div', 'dsScanDebug'),
    dsScanStart: makeEl('button', 'dsScanStart'),
    dsTorchBtn: makeEl('button', 'dsTorchBtn'),
    dsZoomWrap: makeEl('div', 'dsZoomWrap'),
    dsZoomRange: makeEl('input', 'dsZoomRange'),
    dsCamWrap: makeEl('div', 'dsCamWrap'),
    dsScanVideo: makeEl('video', 'dsScanVideo'),
    dsScanGuide: makeEl('div', 'dsScanGuide'),
    dsAutoSortToggle: makeEl('input', 'dsAutoSortToggle'),
    dsSessionSortedCount: makeEl('strong', 'dsSessionSortedCount'),
    dsSortSelected: makeEl('button', 'dsSortSelected'),
    dsUnsortSelected: makeEl('button', 'dsUnsortSelected'),
};
const csrfMeta = makeEl('meta');
csrfMeta.setAttribute('content', 'test-csrf-token-123');

const docListeners = {};
const document = {
    body: makeEl('body'),
    getElementById: (id) => byId[id] || null,
    querySelector: (sel) => (sel === 'meta[name="ds-csrf"]' ? csrfMeta : null),
    querySelectorAll: () => [],
    createElement: (tag) => makeEl(tag),
    addEventListener: (ev, fn) => {
        docListeners[ev] = docListeners[ev] || [];
        docListeners[ev].push(fn);
    },
};

let nextFetchOverride = null;
const requests = [];

function runRealPhpLookup(payload) {
    const phpCode = `
        require ${JSON.stringify(path.resolve(__dirname, '../includes/delegate_sorting.php'))};
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('
            CREATE TABLE delegate_clients (id INTEGER PRIMARY KEY, delegate_customer_id INTEGER, name TEXT, phone TEXT, notes TEXT, is_active INTEGER, created_at TEXT, updated_at TEXT);
            CREATE TABLE delegate_orders (id INTEGER PRIMARY KEY, delegate_customer_id INTEGER, delegate_client_id INTEGER, order_number TEXT, shein_link TEXT, extra_link TEXT, pieces INTEGER, total_yer REAL, exchange_rate REAL, created_at TEXT);
            CREATE TABLE delegate_order_items (id INTEGER PRIMARY KEY, delegate_order_id INTEGER, product_name TEXT, sku TEXT, image_url TEXT, variant TEXT, qty INTEGER, price_sar REAL, price_yer REAL, is_sorted INTEGER, sorted_at TEXT, sorted_by INTEGER, unsorted_at TEXT, created_at TEXT);
            INSERT INTO delegate_clients VALUES (1, 325, "Client 1", NULL, NULL, 1, "", ""), (2, 325, "Client 2", NULL, NULL, 1, "", "");
            INSERT INTO delegate_orders VALUES
                (1, 325, 1, "DO-1", "", NULL, 1, 0, 140, ""),
                (2, 325, 1, "DO-2", "", NULL, 1, 0, 140, ""),
                (4, 325, 2, "DO-4", "", NULL, 2, 0, 140, "");
            INSERT INTO delegate_order_items VALUES
                (10, 1, "Item A", "sk260714173256021956116", NULL, NULL, 1, 10, 1400, 0, NULL, NULL, NULL, ""),
                (11, 2, "Item B", "sk260714173256021956116", NULL, NULL, 1, 10, 1400, 1, NULL, 325, NULL, ""),
                (12, 4, "Item C", "sk260714173256021956116", NULL, NULL, 2, 20, 2800, 0, NULL, NULL, NULL, "");
        ');
        $lines = ds_find_owned_lines_by_sku($pdo, 325, ${JSON.stringify(String(payload.sku || ''))});
        echo json_encode(['success' => true, 'sku' => ${JSON.stringify(String(payload.sku || ''))}, 'lines' => $lines]);
    `;
    const out = execFileSync('php', ['-r', phpCode], { encoding: 'utf8' });
    return JSON.parse(out);
}

const windowObj = {
    location: { search: '?token=' + 'a'.repeat(64), href: 'https://staging.yamanstore.org/customer_portal/delegate_sorting/scan.php?token=' + 'a'.repeat(64) },
    isSecureContext: true,
    confirm: () => true,
    URLSearchParams,
    setTimeout: () => 0,
    clearInterval: () => {},
};

const sandbox = {
    window: windowObj,
    document,
    navigator: {},
    URL,
    URLSearchParams,
    FormData: function () {},
    console: { log: () => {}, warn: () => {}, error: () => {} },
    setTimeout: () => 0,
    clearInterval: () => {},
    fetch: (url, opts) => {
        requests.push({ url, opts });
        if (nextFetchOverride) {
            const fn = nextFetchOverride;
            nextFetchOverride = null;
            return fn(url, opts);
        }
        const body = JSON.parse(opts.body);
        if (url === 'ajax/list_skus.php') {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({ success: true, skus: ['SK260714173256021956116'] }),
            });
        }
        const data = runRealPhpLookup(body);
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve(data),
        });
    },
};
windowObj.window = windowObj;

vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../assets/js/delegate_sorting.js'), 'utf8'), sandbox);
windowObj.DelegateSorting = sandbox.window.DelegateSorting;
vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../assets/js/sku_scanner.js'), 'utf8'), sandbox);
windowObj.YamanSkuScanner = sandbox.window.YamanSkuScanner;
vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../assets/js/delegate_live.js'), 'utf8'), sandbox);

(async () => {
    await new Promise((r) => setTimeout(r, 20));
    requests.length = 0;

    // 1. Submit lowercase + whitespace + newline SKU
    byId.dsScanSku.value = '  sk260714173256021956116 \n';
    byId.dsScanForm.dispatchEvent({ type: 'submit' });
    await new Promise((r) => setTimeout(r, 30));

    assert.strictEqual(requests.length, 1);
    assert.strictEqual(requests[0].url, 'ajax/find_sku.php');
    assert.strictEqual(requests[0].opts.credentials, 'same-origin');
    assert.strictEqual(requests[0].opts.headers['X-CSRF-Token'], 'test-csrf-token-123');
    const sent = JSON.parse(requests[0].opts.body);
    assert.strictEqual(sent.sku, 'SK260714173256021956116');
    assert.strictEqual(sent.portal_token, 'a'.repeat(64));

    assert(byId.dsScanResults.innerHTML.includes('DO-1'), 'Should render DO-1');
    assert(byId.dsScanResults.innerHTML.includes('DO-2'), 'Should render DO-2');
    assert(byId.dsScanResults.innerHTML.includes('DO-4'), 'Should render DO-4');
    assert(byId.dsScanDebug.textContent.includes('sku: SK260714173256021956116') && byId.dsScanDebug.textContent.includes('results=3'), 'Debug line should show 3 results');

    // 2. Unknown SKU
    byId.dsScanSku.value = 'SK00000000';
    byId.dsScanForm.dispatchEvent({ type: 'submit' });
    await new Promise((r) => setTimeout(r, 30));
    assert(byId.dsScanStatus.textContent.includes('SKU غير موجود في طلباتك (SK00000000)'), 'Should show Arabic no-result message');
    assert(byId.dsScanDebug.textContent.includes('results=0'));

    // 3. Session expired / CSRF 403
    nextFetchOverride = () => Promise.resolve({ status: 403, json: () => Promise.resolve({ success: false, message: 'انتهت صلاحية رمز الأمان؛ حدّث الصفحة' }) });
    byId.dsScanSku.value = 'SK260714173256021956116';
    byId.dsScanForm.dispatchEvent({ type: 'submit' });
    await new Promise((r) => setTimeout(r, 30));
    assert(byId.dsScanStatus.textContent.includes('انتهت صلاحية'), 'Should show Arabic 403 message');
    assert(byId.dsScanDebug.textContent.includes('status=403'));

    // 4. Network error
    nextFetchOverride = () => Promise.reject(new Error('offline'));
    byId.dsScanSku.value = 'SK260714173256021956116';
    byId.dsScanForm.dispatchEvent({ type: 'submit' });
    await new Promise((r) => setTimeout(r, 30));
    assert(byId.dsScanStatus.textContent.includes('تعذر الاتصال بالخادم'), 'Should show Arabic network error');
    assert(byId.dsScanDebug.textContent.includes('status=0'));

    console.log('Delegate scan DOM emulator checks passed (manual SKU, normalization, 403, network error).');
})();
