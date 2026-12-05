/* Shared Client-Side SKU Scanner (BarcodeDetector + self-hosted ZXing + self-hosted Tesseract.js OCR).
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
    var SKU_STRICT_RE = /(?:SK|SW|SB|SC|SH)[0-9]{15,24}/g;
    var SKU_FUZZY_RE = /[A-Z0-9]{2}[A-Z0-9]{14,25}/g;
    var DIGITS_RUN_RE = /[0-9OIL|SBZGQD]{14,24}/gi;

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
        if (clean.length < 16 || clean.length > 27) { return []; }
        var out = [];
        var rawPrefix = clean.slice(0, 2)
            .replace(/^5([KWBCH])/, 'S$1')
            .replace(/^8B/, 'SB');
        var rawDigits = fixDigits(clean.slice(2));
        if (SKU_PREFIXES.indexOf(rawPrefix) !== -1 && /^\d{15,24}$/.test(rawDigits)) {
            out.push(rawPrefix + rawDigits);
        }
        if (/^[A-Z]{2}\d{14,24}$/.test(clean.slice(0, 2) + rawDigits)) {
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

        var strictMatches = norm.match(SKU_STRICT_RE) || [];
        strictMatches.forEach(add);

        var lines = String(text || '').split(/[\r\n\s,;]+/);
        lines.push(norm);
        lines.forEach(function (part) {
            var compact = String(part || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
            if (!compact) { return; }
            var strict = compact.match(SKU_STRICT_RE) || [];
            strict.forEach(add);
            var rough = compact.match(SKU_FUZZY_RE) || [];
            rough.forEach(function (tok) {
                fixOcrToken(tok).forEach(add);
            });
            fixOcrToken(compact).forEach(add);
        });
        return list;
    }

    function extractDigitRuns(text) {
        var compact = String(text || '').replace(/[\s\r\n]+/g, '').toUpperCase();
        var matches = compact.match(DIGITS_RUN_RE) || [];
        var seen = Object.create(null);
        var runs = [];
        matches.forEach(function (m) {
            var d = fixDigits(m).replace(/[^0-9]/g, '');
            if (d.length >= 14 && d.length <= 24 && !seen[d]) {
                seen[d] = true;
                runs.push(d);
            }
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

    function matchAgainstKnownSkus(candidatesOrText, knownSkus) {
        var rawText = typeof candidatesOrText === 'string' ? candidatesOrText : '';
        var list = Array.isArray(candidatesOrText) ? candidatesOrText : extractSkuCandidates(rawText);
        var known = Array.isArray(knownSkus) ? knownSkus : [];
        var knownSet = Object.create(null);
        for (var i = 0; i < known.length; i++) {
            knownSet[normalizeSku(known[i])] = true;
        }
        for (var c = 0; c < list.length; c++) {
            var cand = normalizeSku(list[c]);
            if (knownSet[cand]) {
                return { status: 'matched', sku: cand, exact: true, raw: cand, matchType: 'exact' };
            }
        }
        var fuzzyMatches = Object.create(null);
        for (var c2 = 0; c2 < list.length; c2++) {
            var cand2 = normalizeSku(list[c2]);
            for (var k = 0; k < known.length; k++) {
                var target = normalizeSku(known[k]);
                if (editDistance(cand2, target) === 1) {
                    fuzzyMatches[target] = cand2;
                }
            }
        }
        var matchedKeys = Object.keys(fuzzyMatches);
        if (matchedKeys.length === 1) {
            return { status: 'matched', sku: matchedKeys[0], exact: false, raw: fuzzyMatches[matchedKeys[0]], matchType: 'fuzzy1' };
        }
        if (matchedKeys.length > 1) {
            return { status: 'ambiguous', candidate: list[0] };
        }

        // Digits-only match: if a long digit run uniquely matches the digits after the 2-letter prefix of 1 known SKU
        var digitRuns = extractDigitRuns(rawText || list.join(' '));
        if (digitRuns.length) {
            var digitMatches = Object.create(null);
            for (var r = 0; r < digitRuns.length; r++) {
                var run = digitRuns[r];
                for (var k2 = 0; k2 < known.length; k2++) {
                    var target2 = normalizeSku(known[k2]);
                    var targetDigits = target2.slice(2);
                    if (targetDigits === run || (run.length >= 15 && targetDigits.indexOf(run) !== -1)) {
                        digitMatches[target2] = run;
                    }
                }
            }
            var digitKeys = Object.keys(digitMatches);
            if (digitKeys.length === 1) {
                return { status: 'matched', sku: digitKeys[0], exact: false, raw: digitMatches[digitKeys[0]], matchType: 'digits' };
            }
        }

        if (!list.length) { return { status: 'none' }; }
        return { status: 'not_found', candidate: list[0] };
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

    function preprocessImageData(data, width, height, invert) {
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
        for (var j = 0, u = 0; j < data.length; j += 4, u++) {
            var val = Math.min(255, Math.max(0, Math.round(((gray[u] - minG) * 255) / span)));
            // Gentle contrast curve to sharpen dark text on light background for LSTM
            val = val < 90 ? Math.max(0, Math.round(val * 0.65)) : (val > 175 ? Math.min(255, Math.round(255 - (255 - val) * 0.5)) : val);
            data[j] = data[j + 1] = data[j + 2] = val;
            data[j + 3] = 255;
        }
    }

    function preprocessCanvas(canvas, invert) {
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        var w = canvas.width;
        var h = canvas.height;
        var imgData = ctx.getImageData(0, 0, w, h);
        preprocessImageData(imgData.data, w, h, !!invert);
        ctx.putImageData(imgData, 0, 0);
        return canvas;
    }

    function guideCropFromVideo(videoEl, guideEl) {
        var vw = videoEl.videoWidth || 0;
        var vh = videoEl.videoHeight || 0;
        if (!vw || !vh) { return { x: 0, y: 0, w: 0, h: 0 }; }
        if (!guideEl) {
            return { x: Math.round(vw * 0.08), y: Math.round(vh * 0.34), w: Math.round(vw * 0.84), h: Math.round(vh * 0.32) };
        }
        var vr = videoEl.getBoundingClientRect();
        var gr = guideEl.getBoundingClientRect();
        if (!vr.width || !vr.height || !gr.width || !gr.height) {
            return { x: Math.round(vw * 0.08), y: Math.round(vh * 0.34), w: Math.round(vw * 0.84), h: Math.round(vh * 0.32) };
        }
        // Account for object-fit: cover scaling and centering
        var scale = Math.max(vr.width / vw, vr.height / vh);
        var offX = (vw * scale - vr.width) / 2;
        var offY = (vh * scale - vr.height) / 2;
        var x = (gr.left - vr.left + offX) / scale;
        var y = (gr.top - vr.top + offY) / scale;
        var w = gr.width / scale;
        var h = gr.height / scale;
        x = Math.max(0, x - w * 0.04);
        y = Math.max(0, y - h * 0.04);
        w = Math.min(vw - x, w * 1.08);
        h = Math.min(vh - y, h * 1.08);
        return { x: Math.round(x), y: Math.round(y), w: Math.max(1, Math.round(w)), h: Math.max(1, Math.round(h)) };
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
        var running = false;
        var barcodeDetector = null;
        var zxingReader = null;
        var ocrWorker = null;
        var ocrInitPromise = null;
        var workerState = 'idle';
        var workerError = '';
        var ocrBusy = false;
        var lastOcrAt = 0;
        var frameCount = 0;
        var fpsWindowStart = Date.now();
        var currentFps = 0;
        var barcodeTimer = null;
        var ocrTimer = null;
        var confirmer = createConsecutiveConfirmer(2);
        var cooldownUntil = Object.create(null);
        var lastNotFoundSku = '';
        var offCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;
        var rawCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null;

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

        function triggerFeedback(sku, meta) {
            var now = Date.now();
            if (cooldownUntil[sku] && now < cooldownUntil[sku]) { return; }
            cooldownUntil[sku] = now + 2000;
            lastNotFoundSku = '';
            try { if (navigator.vibrate) { navigator.vibrate(80); } } catch (_) {}
            playBeep();
            if (guide) {
                guide.classList.add('is-flash');
                setTimeout(function () { guide.classList.remove('is-flash'); }, 450);
            }
            onDetected(sku, meta);
        }

        function handleDecodedText(rawText, source, ms, conf) {
            var candidates = extractSkuCandidates(rawText);
            var match = matchAgainstKnownSkus(rawText, getKnownSkus());
            if (match.status === 'matched') {
                if (match.exact) {
                    confirmer.reset();
                    emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: match.sku, reason: 'exact-1f', ms: ms, source: source });
                    triggerFeedback(match.sku, { raw: rawText, source: source, ms: ms, exact: true });
                    return true;
                }
                var confirmed = confirmer.push(match.sku);
                emitDebug({
                    raw: rawText, conf: conf, cands: candidates, matched: match.sku,
                    reason: confirmed ? ('confirmed-' + match.matchType) : ('1/2-' + match.matchType),
                    ms: ms, source: source
                });
                if (confirmed) {
                    triggerFeedback(confirmed, { raw: rawText, source: source, ms: ms, exact: false });
                    return true;
                }
                return false;
            }
            if (match.status === 'not_found') {
                confirmer.reset();
                emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: '—', reason: 'not_found:' + match.candidate, ms: ms, source: source });
                if (match.candidate && match.candidate !== lastNotFoundSku) {
                    lastNotFoundSku = match.candidate;
                    onNotFound(match.candidate, { source: source, ms: ms });
                }
            } else if (match.status === 'ambiguous') {
                confirmer.reset();
                emitDebug({ raw: rawText, conf: conf, cands: candidates, matched: '—', reason: 'ambiguous', ms: ms, source: source });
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
            ocrInitPromise = loadScriptOnce(absVendorBase + '/tesseract.min.js', 'Tesseract').then(function (Tesseract) {
                if (!Tesseract || typeof Tesseract.createWorker !== 'function') {
                    throw new Error('Tesseract unavailable');
                }
                return Tesseract.createWorker('eng', 1, {
                    workerBlobURL: false,
                    workerPath: absVendorBase + '/worker.min.js',
                    corePath: absVendorBase + '/tesseract-core-lstm.wasm.js',
                    langPath: absVendorBase
                });
            }).then(function (worker) {
                return worker.setParameters({
                    tessedit_char_whitelist: 'abcdefghijklmnopqrstuvwxyz0123456789',
                    tessedit_pageseg_mode: '7'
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

        function runBarcodeTick() {
            if (!running || !video || !video.videoWidth) { return; }
            var t0 = performance.now();
            if (barcodeDetector) {
                barcodeDetector.detect(video).then(function (codes) {
                    if (codes && codes.length && codes[0].rawValue) {
                        handleDecodedText(codes[0].rawValue, 'barcode', Math.round(performance.now() - t0), 100);
                    }
                }).catch(function () {});
            } else if (zxingReader && offCanvas) {
                try {
                    var vw = video.videoWidth;
                    var vh = video.videoHeight;
                    offCanvas.width = Math.min(960, vw);
                    offCanvas.height = Math.round(offCanvas.width * (vh / vw));
                    offCanvas.getContext('2d', { willReadFrequently: true }).drawImage(video, 0, 0, offCanvas.width, offCanvas.height);
                    var res = zxingReader.decodeFromCanvas ? zxingReader.decodeFromCanvas(offCanvas) : null;
                    if (res && res.getText) {
                        handleDecodedText(res.getText(), 'zxing', Math.round(performance.now() - t0), 100);
                    }
                } catch (_) {}
            }
        }

        function runOcrPass(worker, invert, psm) {
            offCanvas.width = rawCanvas.width;
            offCanvas.height = rawCanvas.height;
            offCanvas.getContext('2d', { willReadFrequently: true }).drawImage(rawCanvas, 0, 0);
            preprocessCanvas(offCanvas, invert);
            return worker.setParameters({ tessedit_pageseg_mode: psm }).then(function () {
                return worker.recognize(offCanvas);
            });
        }

        function runOcrTick() {
            if (!running || ocrBusy || !video || !video.videoWidth || !offCanvas || !rawCanvas) { return; }
            var now = Date.now();
            if (now - lastOcrAt < 200) { return; }
            lastOcrAt = now;
            ocrBusy = true;
            var t0 = performance.now();

            ensureOcrWorker().then(function (worker) {
                if (!running) { return null; }
                var crop = guideCropFromVideo(video, guide);
                // Keep canvas compact (max 640x160) so mid-range phones run at ~1.5-3 fps instead of 6s/frame
                var scale = Math.min(640 / Math.max(1, crop.w), 160 / Math.max(1, crop.h));
                if (crop.h < 60) { scale = Math.min(2.5, 120 / Math.max(1, crop.h)); }
                rawCanvas.width = Math.max(1, Math.round(crop.w * scale));
                rawCanvas.height = Math.max(1, Math.round(crop.h * scale));
                var rctx = rawCanvas.getContext('2d', { willReadFrequently: true });
                rctx.drawImage(video, crop.x, crop.y, crop.w, crop.h, 0, 0, rawCanvas.width, rawCanvas.height);

                // Auto-detect dark/pink screen vs light paper by average luma so we usually need only 1 fast pass
                var sample = rctx.getImageData(0, 0, rawCanvas.width, rawCanvas.height);
                var primaryInvert = averageLuma(sample.data) < 135;

                // Pass 1: PSM 6 (handles icons/adjacent text cleanly) with auto-selected polarity
                return runOcrPass(worker, primaryInvert, '6').then(function (r1) {
                    var txt1 = String((r1 && r1.data && r1.data.text) || '').trim();
                    var conf1 = Math.round((r1 && r1.data && r1.data.confidence) || 0);
                    if (matchAgainstKnownSkus(txt1, getKnownSkus()).status === 'matched') {
                        return { text: txt1, conf: conf1 };
                    }
                    // Pass 2: PSM 11 (sparse text) on same polarity if no match yet
                    return runOcrPass(worker, primaryInvert, '11').then(function (r2) {
                        var txt2 = String((r2 && r2.data && r2.data.text) || '').trim();
                        var conf2 = Math.round((r2 && r2.data && r2.data.confidence) || 0);
                        if (matchAgainstKnownSkus(txt2, getKnownSkus()).status === 'matched') {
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
                var ms = Math.round(performance.now() - t0);
                handleDecodedText(best.text, 'ocr', ms, best.conf);
            }).catch(function (err) {
                emitDebug({ raw: 'ocr-err', reason: String((err && err.message) || err), ms: Math.round(performance.now() - t0), source: 'ocr' });
            }).finally(function () {
                ocrBusy = false;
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
                video.srcObject = stream;
                return video.play();
            }).then(function () {
                running = true;
                frameCount = 0;
                fpsWindowStart = Date.now();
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
                barcodeTimer = setInterval(runBarcodeTick, 180);
                ocrTimer = setInterval(runOcrTick, 260);
                ensureOcrWorker().catch(function () {});
            }).catch(function (err) {
                stop();
                var name = (err && err.name) || '';
                if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                    onState('denied', 'تم رفض إذن الكاميرا. اسمح بالوصول من أيقونة القفل في شريط العنوان ← الكاميرا ← سماح، ثم أعد المحاولة.');
                } else {
                    onState('unavailable', 'تعذر تشغيل الكاميرا (قد تكون قيد الاستخدام في تطبيق آخر)؛ استخدم الإدخال اليدوي.');
                }
                throw err;
            });
        }

        function stop() {
            running = false;
            if (barcodeTimer) { clearInterval(barcodeTimer); barcodeTimer = null; }
            if (ocrTimer) { clearInterval(ocrTimer); ocrTimer = null; }
            if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
            track = null;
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
        matchAgainstKnownSkus: matchAgainstKnownSkus,
        createConsecutiveConfirmer: createConsecutiveConfirmer,
        preprocessImageData: preprocessImageData,
        preprocessCanvas: preprocessCanvas,
        createScanner: createScanner
    };
});
