/* Shared Client-Side SKU Scanner (ImageCapture + BarcodeDetector/ZXing + self-hosted Tesseract.js SIMD OCR).
   Zero server image service, zero CDN dependencies. Reusable by delegate scan.php and admin sorting. */
(function (root, factory) {
    'use strict';
    var api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.YamanSkuScanner = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    var SKU_PREFIXES = ['SK', 'SW', 'SB', 'SC', 'SH'];
    var SKU_STRICT_RE = /(?:SK|SW|SB|SC|SH)[0-9]{12,24}/g;
    var SKU_FUZZY_RE = /[A-Z0-9]{2}[A-Z0-9]{11,25}/g;
    var DIGITS_RUN_RE = /[0-9OIL|SBZGQD]{8,24}/gi;

    function normalizeSku(raw) {
        return String(raw || '').replace(/[\s\r\n]+/g, '').trim().toUpperCase();
    }

    function fixDigits(str) {
        return String(str || '')
            .replace(/[OQD]/gi, '0')
            .replace(/[IL|]/gi, '1')
            .replace(/Z/gi, '2')
            .replace(/S/gi, '5')
            .replace(/G/gi, '6')
            .replace(/B/gi, '8');
    }

    function fixOcrToken(token) {
        var clean = String(token || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
        if (clean.length < 13 || clean.length > 27) { return []; }
        var out = [];
        var rawPrefix = clean.slice(0, 2)
            .replace(/^5([KWBCH])/, 'S$1')
            .replace(/^8B/, 'SB');
        var rawDigits = fixDigits(clean.slice(2));
        if (SKU_PREFIXES.indexOf(rawPrefix) !== -1 && /^\d{12,24}$/.test(rawDigits)) {
            out.push(rawPrefix + rawDigits);
        }
        if (/^[A-Z]{2}\d{12,24}$/.test(clean.slice(0, 2) + rawDigits)) {
            var alt = clean.slice(0, 2) + rawDigits;
            if (out.indexOf(alt) === -1) { out.push(alt); }
        }
        return out;
    }

    function extractSkuCandidates(text) {
        var norm = normalizeSku(text).replace(/[^A-Z0-9]/g, '');
        var seen = Object.create(null);
        var list = [];
        function add(val) {
            if (val && !seen[val]) {
                seen[val] = true;
                list.push(val);
            }
        }
        if (!norm) { return list; }

        (norm.match(SKU_STRICT_RE) || []).forEach(add);

        var lines = String(text || '').split(/[\r\n\s,;]+/);
        lines.push(norm);
        lines.forEach(function (part) {
            var compact = String(part || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
            if (!compact) { return; }
            (compact.match(SKU_STRICT_RE) || []).forEach(add);
            (compact.match(SKU_FUZZY_RE) || []).forEach(function (tok) {
                fixOcrToken(tok).forEach(add);
            });
            fixOcrToken(compact).forEach(add);
        });
        return list;
    }

    function extractDigitRuns(text) {
        var tokens = String(text || '').split(/[\r\n\s,;]+/);
        tokens.push(String(text || '').replace(/[\s\r\n]+/g, ''));
        var seen = Object.create(null);
        var runs = [];
        tokens.forEach(function (tok) {
            var matches = String(tok || '').toUpperCase().match(DIGITS_RUN_RE) || [];
            matches.forEach(function (m) {
                var d = fixDigits(m).replace(/[^0-9]/g, '');
                if (d.length >= 8 && d.length <= 24 && !seen[d]) {
                    seen[d] = true;
                    runs.push(d);
                }
            });
        });
        return runs;
    }

    function editDistance(a, b) {
        if (a === b) { return 0; }
        var la = a.length;
        var lb = b.length;
        if (Math.abs(la - lb) > 2) { return 99; }
        var prev = new Array(lb + 1);
        var curr = new Array(lb + 1);
        for (var j = 0; j <= lb; j++) { prev[j] = j; }
        for (var i = 1; i <= la; i++) {
            curr[0] = i;
            var minRow = curr[0];
            var ca = a.charCodeAt(i - 1);
            for (var k = 1; k <= lb; k++) {
                var cost = ca === b.charCodeAt(k - 1) ? 0 : 1;
                var val = Math.min(prev[k] + 1, curr[k - 1] + 1, prev[k - 1] + cost);
                curr[k] = val;
                if (val < minRow) { minRow = val; }
            }
            if (minRow > 2) { return 99; }
            var tmp = prev; prev = curr; curr = tmp;
        }
        return prev[lb];
    }

    /**
     * Matches all SKU candidates and >=8-digit trailing runs against knownSkus.
     * Returns { exact: string[], fuzzy: string[], digits: string[], notFound: string[] }.
     */
    function matchAllKnownSkus(candidatesOrText, knownSkus) {
        var rawText = typeof candidatesOrText === 'string' ? candidatesOrText : '';
        var list = Array.isArray(candidatesOrText) ? candidatesOrText : extractSkuCandidates(rawText);
        var known = Array.isArray(knownSkus) ? knownSkus.map(normalizeSku) : [];
        var knownSet = Object.create(null);
        for (var i = 0; i < known.length; i++) { knownSet[known[i]] = true; }

        var exactMap = Object.create(null);
        var fuzzyMap = Object.create(null);
        var ambiguousList = [];
        var notFoundList = [];

        for (var c = 0; c < list.length; c++) {
            var cand = normalizeSku(list[c]);
            if (knownSet[cand]) {
                exactMap[cand] = true;
                continue;
            }
            var close = [];
            for (var k = 0; k < known.length; k++) {
                if (editDistance(cand, known[k]) === 1) {
                    close.push(known[k]);
                }
            }
            if (close.length === 1) {
                fuzzyMap[close[0]] = true;
            } else if (close.length > 1) {
                ambiguousList.push(cand);
            } else if (/^(?:SK|SW|SB|SC|SH)[0-9]{12,24}$/.test(cand)) {
                notFoundList.push(cand);
            }
        }

        // Unique match on last 8 or more digits
        var digitMap = Object.create(null);
        var digitRuns = extractDigitRuns(rawText || list.join(' '));
        for (var r = 0; r < digitRuns.length; r++) {
            var run = digitRuns[r];
            if (run.length < 8) { continue; }
            var tailMatches = [];
            for (var k2 = 0; k2 < known.length; k2++) {
                var target = known[k2];
                var targetDigits = target.slice(2);
                if (targetDigits === run
                    || (targetDigits.length >= run.length && targetDigits.slice(-run.length) === run)
                    || (run.length > targetDigits.length && run.slice(-targetDigits.length) === targetDigits)) {
                    tailMatches.push(target);
                }
            }
            if (tailMatches.length === 1 && !exactMap[tailMatches[0]]) {
                digitMap[tailMatches[0]] = true;
            }
        }

        return {
            exact: Object.keys(exactMap),
            fuzzy: Object.keys(fuzzyMap),
            digits: Object.keys(digitMap),
            ambiguous: ambiguousList,
            notFound: notFoundList
        };
    }

    function matchAgainstKnownSkus(candidatesOrText, knownSkus) {
        var res = matchAllKnownSkus(candidatesOrText, knownSkus);
        if (res.exact.length) {
            return { status: 'matched', sku: res.exact[0], exact: true, matchType: 'exact', all: res.exact };
        }
        if (res.fuzzy.length) {
            return { status: 'matched', sku: res.fuzzy[0], exact: false, matchType: 'fuzzy1', all: res.fuzzy };
        }
        if (res.digits.length) {
            return { status: 'matched', sku: res.digits[0], exact: false, matchType: 'digits', all: res.digits };
        }
        if (res.ambiguous.length) {
            return { status: 'ambiguous', candidate: res.ambiguous[0] };
        }
        if (res.notFound.length) {
            return { status: 'not_found', candidate: res.notFound[0] };
        }
        return { status: 'none' };
    }

    function createConsecutiveConfirmer(requiredFrames) {
        var needed = Math.max(1, Number(requiredFrames) || 2);
        var last = '';
        var streak = 0;
        return {
            push: function (sku) {
                var norm = normalizeSku(sku);
                if (!norm) { last = ''; streak = 0; return null; }
                if (norm === last) { streak++; }
                else { last = norm; streak = 1; }
                if (streak >= needed) {
                    last = '';
                    streak = 0;
                    return norm;
                }
                return null;
            },
            reset: function () { last = ''; streak = 0; }
        };
    }

    function averageLuma(data) {
        var sum = 0;
        var n = 0;
        for (var i = 0; i < data.length; i += 16) {
            sum += data[i] * 0.299 + data[i + 1] * 0.587 + data[i + 2] * 0.114;
            n++;
        }
        return n ? (sum / n) : 255;
    }

    /**
     * mode: 'normal' | 'inverted' | 'adaptive'
     */
    function preprocessImageData(data, width, height, mode) {
        var m = (mode === true) ? 'inverted' : ((mode === false || !mode) ? 'normal' : mode);
        var invert = (m === 'inverted');
        var count = width * height;
        var gray = new Uint8Array(count);
        var minG = 255, maxG = 0;
        for (var i = 0, p = 0; i < data.length; i += 4, p++) {
            var g = Math.round(data[i] * 0.299 + data[i + 1] * 0.587 + data[i + 2] * 0.114);
            if (invert) { g = 255 - g; }
            gray[p] = g;
            if (g < minG) { minG = g; }
            if (g > maxG) { maxG = g; }
        }
        var span = Math.max(1, maxG - minG);
        for (var q = 0; q < count; q++) {
            gray[q] = Math.min(255, Math.max(0, Math.round(((gray[q] - minG) * 255) / span)));
        }

        if (m === 'adaptive') {
            // Fast integral-image local mean adaptive threshold (handles gradients/uneven light)
            var integ = new Int32Array(count);
            for (var y = 0; y < height; y++) {
                var rowSum = 0;
                for (var x = 0; x < width; x++) {
                    var idx = y * width + x;
                    rowSum += gray[idx];
                    integ[idx] = (y > 0 ? integ[(y - 1) * width + x] : 0) + rowSum;
                }
            }
            var rad = Math.max(6, Math.round(Math.min(width, height) / 14));
            var darkCount = 0;
            var bin = new Uint8Array(count);
            for (var yy = 0; yy < height; yy++) {
                var y1 = Math.max(0, yy - rad);
                var y2 = Math.min(height - 1, yy + rad);
                for (var xx = 0; xx < width; xx++) {
                    var x1 = Math.max(0, xx - rad);
                    var x2 = Math.min(width - 1, xx + rad);
                    var area = (x2 - x1 + 1) * (y2 - y1 + 1);
                    var s = integ[y2 * width + x2]
                        - (y1 > 0 ? integ[(y1 - 1) * width + x2] : 0)
                        - (x1 > 0 ? integ[y2 * width + (x1 - 1)] : 0)
                        + (y1 > 0 && x1 > 0 ? integ[(y1 - 1) * width + (x1 - 1)] : 0);
                    var localMean = s / area;
                    var isDark = gray[yy * width + xx] < (localMean - 6);
                    bin[yy * width + xx] = isDark ? 0 : 255;
                    if (isDark) { darkCount++; }
                }
            }
            // Ensure dark text on white background (flip if majority is dark)
            var flip = darkCount > (count / 2);
            for (var b = 0, d = 0; d < data.length; b++, d += 4) {
                var v = flip ? (255 - bin[b]) : bin[b];
                data[d] = data[d + 1] = data[d + 2] = v;
                data[d + 3] = 255;
            }
            return;
        }

        for (var j = 0, u = 0; j < data.length; j += 4, u++) {
            var val = gray[u];
            val = val < 90 ? Math.max(0, Math.round(val * 0.65)) : (val > 175 ? Math.min(255, Math.round(255 - (255 - val) * 0.5)) : val);
            data[j] = data[j + 1] = data[j + 2] = val;
            data[j + 3] = 255;
        }
    }

    function preprocessCanvas(canvas, mode) {
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        var w = canvas.width;
        var h = canvas.height;
        var imgData = ctx.getImageData(0, 0, w, h);
        preprocessImageData(imgData.data, w, h, mode);
        ctx.putImageData(imgData, 0, 0);
        return canvas;
    }

    function supportsWasmSimd() {
        try {
            if (typeof WebAssembly !== 'object' || typeof WebAssembly.validate !== 'function') { return false; }
            return WebAssembly.validate(new Uint8Array([
                0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3,
                2, 1, 0, 10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11
            ]));
        } catch (_) {
            return false;
        }
    }

    function loadScriptOnce(src, globalName) {
        if (globalName && typeof window !== 'undefined' && window[globalName]) {
            return Promise.resolve(window[globalName]);
        }
        return new Promise(function (resolve, reject) {
            var existing = document.querySelector('script[data-scanner-src="' + src + '"]');
            if (existing) {
                existing.addEventListener('load', function () { resolve(window[globalName]); });
                existing.addEventListener('error', function () { reject(new Error('Failed to load ' + src)); });
                return;
            }
            var s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.setAttribute('data-scanner-src', src);
            s.onload = function () { resolve(globalName ? window[globalName] : true); };
            s.onerror = function () { reject(new Error('Failed to load ' + src)); };
            document.head.appendChild(s);
        });
    }

    function playBeep() {
        try {
            var AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) { return; }
            var ctx = new AudioCtx();
            var osc = ctx.createOscillator();
            var gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.value = 1046;
            gain.gain.setValueAtTime(0.14, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.12);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.13);
        } catch (_) {}
    }

    function createScanner(opts) {
        var video = opts.video;
        var guide = opts.guide;
        var vendorBase = (opts.vendorBase || '../../assets/vendor/scanner').replace(/\/$/, '');
        var absVendorBase = typeof window !== 'undefined' ? new URL(vendorBase, window.location.href).href.replace(/\/$/, '') : vendorBase;
        var getKnownSkus = opts.getKnownSkus || function () { return []; };
        var onState = opts.onState || function () {};
        var onDetected = opts.onDetected || function () {};
        var onNotFound = opts.onNotFound || function () {};
        var onDebug = opts.onDebug || function () {};
        var onCapabilities = opts.onCapabilities || function () {};

        var stream = null;
        var track = null;
        var imageCapture = null;
        var running = false;
        var barcodeDetector = null;
        var zxingReader = null;
        var ocrWorker = null;
        var ocrInitPromise = null;
        var workerState = 'idle';
        var workerError = '';
        var loopBusy = false;
        var loopTimer = null;
        var frameCount = 0;
        var fpsWindowStart = Date.now();
        var currentFps = 0;
        var prevSample = null;
        var confirmer = createConsecutiveConfirmer(2);
        var cooldownUntil = Object.create(null);
        var pausedUntil = 0;
        var lastNotFoundSku = '';

        var stillCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;
        var workCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;
        var ocrCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;
        var metricCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;

        function emitDebug(extra) {
            onDebug({
                workerState: workerState,
                workerError: workerError,
                fps: currentFps,
                knownCount: getKnownSkus().length,
                raw: extra.raw !== undefined ? extra.raw : '—',
                conf: extra.conf !== undefined ? extra.conf : null,
                cands: extra.cands !== undefined ? extra.cands : [],
                matched: extra.matched !== undefined ? extra.matched : '—',
                reason: extra.reason !== undefined ? extra.reason : '',
                ms: extra.ms !== undefined ? extra.ms : 0,
                source: extra.source || ''
            });
        }

        function triggerFeedback(skus, meta) {
            var now = Date.now();
            var fresh = skus.filter(function (s) { return !(cooldownUntil[s] && now < cooldownUntil[s]); });
            if (!fresh.length) { return; }
            fresh.forEach(function (s) { cooldownUntil[s] = now + 2000; });
            pausedUntil = now + 2000;
            lastNotFoundSku = '';
            try { if (navigator.vibrate) { navigator.vibrate(80); } } catch (_) {}
            playBeep();
            if (guide) {
                guide.classList.add('is-flash');
                setTimeout(function () { guide.classList.remove('is-flash'); }, 450);
            }
            onDetected(fresh[0], { raw: meta.raw, source: meta.source, ms: meta.ms, allSkus: fresh });
        }

        function handleDecodedText(rawText, source, ms, conf) {
            var candidates = extractSkuCandidates(rawText);
            var res = matchAllKnownSkus(rawText, getKnownSkus());
            if (res.exact.length) {
                confirmer.reset();
                emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: res.exact.join(','), reason: 'exact-1f', ms: ms, source: source });
                triggerFeedback(res.exact, { raw: rawText, source: source, ms: ms });
                return true;
            }
            var fuzzyOrDigit = res.fuzzy.length ? res.fuzzy : res.digits;
            if (fuzzyOrDigit.length) {
                var confirmed = confirmer.push(fuzzyOrDigit[0]);
                var mType = res.fuzzy.length ? 'fuzzy1' : 'digits';
                emitDebug({
                    raw: rawText, conf: conf, cands: candidates, matched: fuzzyOrDigit[0],
                    reason: confirmed ? ('confirmed-' + mType) : ('1/2-' + mType),
                    ms: ms, source: source
                });
                if (confirmed) {
                    triggerFeedback(fuzzyOrDigit, { raw: rawText, source: source, ms: ms });
                    return true;
                }
                return false;
            }
            if (res.notFound.length) {
                confirmer.reset();
                emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: '—', reason: 'not_found:' + res.notFound[0], ms: ms, source: source });
                if (res.notFound[0] !== lastNotFoundSku) {
                    lastNotFoundSku = res.notFound[0];
                    onNotFound(res.notFound[0], { source: source, ms: ms });
                }
            } else {
                confirmer.reset();
                emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: '—', reason: 'no_sku_pattern', ms: ms, source: source });
            }
            return false;
        }

        function initBarcodeEngine() {
            var wanted = ['code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf', 'qr_code', 'data_matrix'];
            if ('BarcodeDetector' in window) {
                var supportedPromise = typeof window.BarcodeDetector.getSupportedFormats === 'function'
                    ? window.BarcodeDetector.getSupportedFormats().catch(function () { return wanted; })
                    : Promise.resolve(wanted);
                return supportedPromise.then(function (supported) {
                    var formats = wanted.filter(function (f) { return supported.indexOf(f) !== -1; });
                    if (formats.length) {
                        barcodeDetector = new window.BarcodeDetector({ formats: formats });
                        return 'native';
                    }
                    return null;
                }).catch(function () { return null; });
            }
            return Promise.resolve(null);
        }

        function initZxingFallback() {
            return loadScriptOnce(absVendorBase + '/zxing.min.js', 'ZXing').then(function (ZXing) {
                if (ZXing && ZXing.BrowserMultiFormatReader) {
                    zxingReader = new ZXing.BrowserMultiFormatReader();
                    return 'zxing';
                }
                return null;
            }).catch(function () { return null; });
        }

        function ensureOcrWorker() {
            if (ocrWorker) { return Promise.resolve(ocrWorker); }
            if (ocrInitPromise) { return ocrInitPromise; }
            workerState = 'loading';
            workerError = '';
            emitDebug({ reason: 'loading_tesseract' });
            var coreFile = supportsWasmSimd() ? 'tesseract-core-simd-lstm.wasm.js' : 'tesseract-core-lstm.wasm.js';
            ocrInitPromise = loadScriptOnce(absVendorBase + '/tesseract.min.js', 'Tesseract').then(function (Tesseract) {
                if (!Tesseract || typeof Tesseract.createWorker !== 'function') {
                    throw new Error('Tesseract unavailable');
                }
                return Tesseract.createWorker('eng', 1, {
                    workerBlobURL: false,
                    workerPath: absVendorBase + '/worker.min.js',
                    corePath: absVendorBase + '/' + coreFile,
                    langPath: absVendorBase
                });
            }).then(function (worker) {
                return worker.setParameters({
                    tessedit_char_whitelist: 'abcdefghijklmnopqrstuvwxyz0123456789',
                    tessedit_pageseg_mode: '11'
                }).then(function () {
                    ocrWorker = worker;
                    workerState = 'ready';
                    workerError = '';
                    emitDebug({ reason: 'worker_ready' });
                    return worker;
                });
            }).catch(function (err) {
                workerState = 'error';
                workerError = String((err && err.message) || err || 'init failed');
                ocrInitPromise = null;
                emitDebug({ reason: 'worker_err:' + workerError });
                throw err;
            });
            return ocrInitPromise;
        }

        function grabStillCanvas() {
            if (imageCapture && typeof imageCapture.grabFrame === 'function') {
                return imageCapture.grabFrame().then(function (bitmap) {
                    stillCanvas.width = bitmap.width;
                    stillCanvas.height = bitmap.height;
                    stillCanvas.getContext('2d', { willReadFrequently: true }).drawImage(bitmap, 0, 0);
                    if (typeof bitmap.close === 'function') { bitmap.close(); }
                    return stillCanvas;
                }).catch(function () {
                    return drawVideoStill();
                });
            }
            return Promise.resolve(drawVideoStill());
        }

        function drawVideoStill() {
            if (!video || !video.videoWidth || !stillCanvas) { return null; }
            stillCanvas.width = video.videoWidth;
            stillCanvas.height = video.videoHeight;
            stillCanvas.getContext('2d', { willReadFrequently: true }).drawImage(video, 0, 0, stillCanvas.width, stillCanvas.height);
            return stillCanvas;
        }

        function guideCropOnStill(still) {
            var sw = still.width || 0;
            var sh = still.height || 0;
            if (!sw || !sh) { return { x: 0, y: 0, w: 0, h: 0 }; }
            if (!guide || !video) {
                return { x: Math.round(sw * 0.06), y: Math.round(sh * 0.38), w: Math.round(sw * 0.88), h: Math.round(sh * 0.24) };
            }
            var vr = video.getBoundingClientRect();
            var gr = guide.getBoundingClientRect();
            if (!vr.width || !vr.height || !gr.width || !gr.height) {
                return { x: Math.round(sw * 0.06), y: Math.round(sh * 0.38), w: Math.round(sw * 0.88), h: Math.round(sh * 0.24) };
            }
            var scale = Math.max(vr.width / sw, vr.height / sh);
            var offX = (sw * scale - vr.width) / 2;
            var offY = (sh * scale - vr.height) / 2;
            var x = (gr.left - vr.left + offX) / scale;
            var y = (gr.top - vr.top + offY) / scale;
            var w = gr.width / scale;
            var h = gr.height / scale;
            x = Math.max(0, x - w * 0.04);
            y = Math.max(0, y - h * 0.04);
            w = Math.min(sw - x, w * 1.08);
            h = Math.min(sh - y, h * 1.08);
            return { x: Math.round(x), y: Math.round(y), w: Math.max(1, Math.round(w)), h: Math.max(1, Math.round(h)) };
        }

        function checkFrameQuality(canvas, updatePrev) {
            var mw = 64, mh = 48;
            metricCanvas.width = mw;
            metricCanvas.height = mh;
            var mctx = metricCanvas.getContext('2d', { willReadFrequently: true });
            mctx.drawImage(canvas, 0, 0, mw, mh);
            var d = mctx.getImageData(0, 0, mw, mh).data;
            var gray = new Uint8Array(mw * mh);
            for (var i = 0, p = 0; i < d.length; i += 4, p++) {
                gray[p] = Math.round(d[i] * 0.299 + d[i + 1] * 0.587 + d[i + 2] * 0.114);
            }
            var gradSum = 0;
            for (var y = 0; y < mh - 1; y++) {
                for (var x = 0; x < mw - 1; x++) {
                    var idx = y * mw + x;
                    gradSum += Math.abs(gray[idx] - gray[idx + 1]) + Math.abs(gray[idx] - gray[idx + mw]);
                }
            }
            var sharpness = gradSum / ((mw - 1) * (mh - 1));
            if (updatePrev) { prevSample = gray; }
            return { blurry: sharpness < 2.2, sharpness: sharpness };
        }

        function decodeBarcodeFromCanvas(canvas, t0) {
            if (barcodeDetector) {
                return barcodeDetector.detect(canvas).then(function (codes) {
                    if (codes && codes.length && codes[0].rawValue) {
                        return handleDecodedText(codes[0].rawValue, 'barcode', Math.round(performance.now() - t0), 100);
                    }
                    return false;
                }).catch(function () { return false; });
            }
            if (zxingReader) {
                try {
                    var res = zxingReader.decodeFromCanvas ? zxingReader.decodeFromCanvas(canvas) : null;
                    if (res && res.getText) {
                        return Promise.resolve(handleDecodedText(res.getText(), 'zxing', Math.round(performance.now() - t0), 100));
                    }
                } catch (_) {}
            }
            return Promise.resolve(false);
        }

        function runOcrVariant(worker, mode, psm) {
            ocrCanvas.width = workCanvas.width;
            ocrCanvas.height = workCanvas.height;
            ocrCanvas.getContext('2d', { willReadFrequently: true }).drawImage(workCanvas, 0, 0);
            preprocessCanvas(ocrCanvas, mode);
            return worker.setParameters({ tessedit_pageseg_mode: psm }).then(function () {
                return worker.recognize(ocrCanvas);
            });
        }

        function runLoopTick() {
            if (!running || loopBusy || Date.now() < pausedUntil) { return; }
            if (!video || !video.videoWidth) { return; }
            loopBusy = true;
            var t0 = performance.now();

            grabStillCanvas().then(function (still) {
                if (!running || !still) { return null; }
                // Step 1: Barcode / QR decoding on the full-res still
                return decodeBarcodeFromCanvas(still, t0).then(function (matchedBarcode) {
                    if (matchedBarcode || !running) { return null; }

                    // Step 2: Crop to the guide box (so OCR is fast & ignores background clutter)
                    var crop = guideCropOnStill(still);
                    var scale = Math.min(800 / Math.max(1, crop.w), 200 / Math.max(1, crop.h));
                    if (crop.h < 60) { scale = Math.min(2.5, 140 / Math.max(1, crop.h)); }
                    workCanvas.width = Math.max(1, Math.round(crop.w * scale));
                    workCanvas.height = Math.max(1, Math.round(crop.h * scale));
                    var wctx = workCanvas.getContext('2d', { willReadFrequently: true });
                    wctx.drawImage(still, crop.x, crop.y, crop.w, crop.h, 0, 0, workCanvas.width, workCanvas.height);

                    var qual = checkFrameQuality(workCanvas, false);
                    if (qual.blurry) {
                        emitDebug({ raw: '(blurry)', reason: 'skip_blur', ms: Math.round(performance.now() - t0) });
                        return null;
                    }

                    return ensureOcrWorker().then(function (worker) {
                        if (!running) { return null; }
                        var sample = wctx.getImageData(0, 0, workCanvas.width, workCanvas.height);
                        var primaryMode = averageLuma(sample.data) < 135 ? 'inverted' : 'normal';

                        // Pass 1: sparse text (PSM 11) with normal or inverted contrast stretch
                        return runOcrVariant(worker, primaryMode, '11').then(function (r1) {
                            var txt1 = String((r1 && r1.data && r1.data.text) || '').trim();
                            var conf1 = Math.round((r1 && r1.data && r1.data.confidence) || 0);
                            if (matchAllKnownSkus(txt1, getKnownSkus()).exact.length) {
                                return { text: txt1, conf: conf1 };
                            }
                            // Pass 2: adaptive threshold + PSM 6
                            return runOcrVariant(worker, 'adaptive', '6').then(function (r2) {
                                var txt2 = String((r2 && r2.data && r2.data.text) || '').trim();
                                var conf2 = Math.round((r2 && r2.data && r2.data.confidence) || 0);
                                if (matchAllKnownSkus(txt2, getKnownSkus()).exact.length) {
                                    return { text: txt2, conf: conf2 };
                                }
                                if (txt2 && (conf2 >= conf1 || !txt1)) { return { text: txt2, conf: conf2 }; }
                                return { text: txt1, conf: conf1 };
                            });
                        });
                    }).then(function (best) {
                        if (!running || !best) { return; }
                        frameCount++;
                        var elapsedWin = (Date.now() - fpsWindowStart) / 1000;
                        if (elapsedWin >= 1) {
                            currentFps = Number((frameCount / elapsedWin).toFixed(1));
                            frameCount = 0;
                            fpsWindowStart = Date.now();
                        }
                        handleDecodedText(best.text, 'ocr', Math.round(performance.now() - t0), best.conf);
                    });
                });
            }).catch(function (err) {
                emitDebug({ raw: 'loop-err', reason: String((err && err.message) || err), ms: Math.round(performance.now() - t0) });
            }).finally(function () {
                loopBusy = false;
            });
        }

        function start() {
            if (running) { return Promise.resolve(); }
            if (!window.isSecureContext) {
                onState('https_required', 'يتطلب تشغيل الكاميرا فتح الصفحة عبر اتصال آمن (HTTPS).');
                return Promise.reject(new Error('https_required'));
            }
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                onState('unavailable', 'الكاميرا غير مدعومة في هذا المتصفح؛ استخدم حقل إدخال SKU يدوياً.');
                return Promise.reject(new Error('unavailable'));
            }
            onState('starting', 'جارٍ تشغيل الكاميرا…');
            return navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } },
                audio: false
            }).then(function (mediaStream) {
                stream = mediaStream;
                track = mediaStream.getVideoTracks()[0] || null;
                imageCapture = (track && typeof window.ImageCapture === 'function') ? new window.ImageCapture(track) : null;
                video.srcObject = stream;
                return video.play();
            }).then(function () {
                running = true;
                frameCount = 0;
                fpsWindowStart = Date.now();
                prevSample = null;
                if (track && typeof track.getCapabilities === 'function') {
                    var caps = track.getCapabilities() || {};
                    var adv = [];
                    if (Array.isArray(caps.focusMode) && caps.focusMode.indexOf('continuous') !== -1) {
                        adv.push({ focusMode: 'continuous' });
                    }
                    var initZoom = null;
                    if (caps.zoom) {
                        initZoom = Math.max(caps.zoom.min, Math.min(caps.zoom.max, 1));
                        adv.push({ zoom: initZoom });
                    }
                    if (adv.length) {
                        track.applyConstraints({ advanced: adv }).catch(function () {});
                    }
                    onCapabilities({
                        torch: !!caps.torch,
                        zoom: caps.zoom ? { min: caps.zoom.min, max: caps.zoom.max, step: caps.zoom.step || 0.1, value: initZoom } : null,
                        tapToFocus: Array.isArray(caps.focusMode) && caps.focusMode.indexOf('single-shot') !== -1
                    });
                }
                return initBarcodeEngine().then(function (engine) {
                    return engine ? engine : initZxingFallback();
                });
            }).then(function () {
                if (!running) { return; }
                onState('scanning', 'الكاميرا تعمل — وجّه الكاميرا نحو الباركود أو نص SKU');
                loopTimer = setInterval(runLoopTick, 650);
                ensureOcrWorker().catch(function () {});
            }).catch(function (err) {
                stop();
                var name = (err && err.name) || '';
                if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                    onState('denied', 'تم رفض إذن الكاميرا. اسمح بالوصول من أيقونة القفل في شريط العنوان ← الكاميرا ← سماح، ثم أعد المحاولة.');
                } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                    onState('unavailable', 'لا توجد كاميرا متاحة على هذا الجهاز؛ استخدم حقل إدخال SKU يدوياً.');
                } else if (name === 'NotReadableError' || name === 'TrackStartError') {
                    onState('unavailable', 'الكاميرا قيد الاستخدام في تطبيق آخر؛ أغلقه ثم أعد المحاولة.');
                } else {
                    onState('unavailable', 'تعذر تشغيل الكاميرا؛ استخدم الإدخال اليدوي.');
                }
                throw err;
            });
        }

        function stop() {
            running = false;
            if (loopTimer) { clearInterval(loopTimer); loopTimer = null; }
            if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
            track = null;
            imageCapture = null;
            prevSample = null;
            confirmer.reset();
            if (video) { video.srcObject = null; }
            onCapabilities({ torch: false, zoom: null, tapToFocus: false });
            onState('idle', '');
        }

        function setTorch(on) {
            if (!track) { return Promise.resolve(false); }
            return track.applyConstraints({ advanced: [{ torch: !!on }] }).then(function () { return true; }).catch(function () { return false; });
        }

        function setZoom(val) {
            if (!track) { return Promise.resolve(false); }
            return track.applyConstraints({ advanced: [{ zoom: Number(val) }] }).then(function () { return true; }).catch(function () { return false; });
        }

        function tapToFocus(nx, ny) {
            if (!track) { return Promise.resolve(false); }
            return track.applyConstraints({
                advanced: [{ focusMode: 'single-shot', pointsOfInterest: [{ x: nx, y: ny }] }]
            }).then(function () { return true; }).catch(function () { return false; });
        }

        return { start: start, stop: stop, setTorch: setTorch, setZoom: setZoom, tapToFocus: tapToFocus, isRunning: function () { return running; } };
    }

    return {
        normalizeSku: normalizeSku,
        extractSkuCandidates: extractSkuCandidates,
        extractDigitRuns: extractDigitRuns,
        editDistance: editDistance,
        matchAllKnownSkus: matchAllKnownSkus,
        matchAgainstKnownSkus: matchAgainstKnownSkus,
        createConsecutiveConfirmer: createConsecutiveConfirmer,
        preprocessImageData: preprocessImageData,
        preprocessCanvas: preprocessCanvas,
        createScanner: createScanner
    };
});
