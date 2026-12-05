const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const { execFileSync } = require('child_process');
const scanner = require('../assets/js/sku_scanner.js');

const SKUS = [
    'sb2308118654101610',
    'sk260714173256021956116',
    'sw260721141230121030960',
];
const KNOWN = SKUS.map((s) => s.toUpperCase());

// Generate photo-like test images:
// 1) browser_bar: dark tab bar + G icon + rounded pink/dark URL pill + SKU
// 2) label: white sticker label with product info + dark SKU text
// 3) pink_grad: white text on dark-pink gradient
// 4) light: dark text on white with slight perspective tilt
// Across 3 font sizes (22px, 30px, 40px) + Gaussian blur + noise (36 images total)
const pyScript = `
import base64, json, os, random
from PIL import Image, ImageDraw, ImageFont, ImageFilter

random.seed(42)
skus = ${JSON.stringify(SKUS)}
font_path = next((p for p in [
    'C:/Windows/Fonts/arial.ttf',
    'C:/Windows/Fonts/consola.ttf',
    'C:/Windows/Fonts/tahoma.ttf',
] if os.path.exists(p)), None)

cases = []
styles = ['browser_bar', 'label', 'pink_grad', 'light']
sizes = [22, 30, 40]

for sku in skus:
    for style in styles:
        for sz in sizes:
            font = ImageFont.truetype(font_path, sz) if font_path else ImageFont.load_default()
            small_font = ImageFont.truetype(font_path, max(14, int(sz * 0.6))) if font_path else font
            w, h = max(680, sz * 22), max(160, int(sz * 4.5))
            img = Image.new('RGB', (w, h), (245, 245, 245))
            draw = ImageDraw.Draw(img)

            if style == 'browser_bar':
                img = Image.new('RGB', (w, h), (30, 26, 36))
                draw = ImageDraw.Draw(img)
                draw.text((24, 12), 'Customer Details - Yaman', fill=(210, 200, 210), font=small_font)
                y0 = int(h * 0.42)
                draw.rounded_rectangle([18, y0, w - 18, y0 + int(sz * 1.9)], radius=20, fill=(115, 68, 92), outline=(220, 200, 210), width=2)
                draw.ellipse([32, y0 + 8, 32 + sz, y0 + 8 + sz], fill=(255, 255, 255))
                draw.text((48 + sz, y0 + int(sz * 0.35)), sku, fill=(250, 248, 252), font=font)
            elif style == 'label':
                img = Image.new('RGB', (w, h), (250, 250, 248))
                draw = ImageDraw.Draw(img)
                draw.rectangle([10, 10, w - 10, h - 10], outline=(180, 180, 180), width=2)
                draw.text((24, 18), 'QTY: 1   SIZE: M', fill=(70, 70, 70), font=small_font)
                draw.text((24, int(h * 0.45)), sku, fill=(18, 18, 22), font=font)
            elif style == 'pink_grad':
                for y in range(h):
                    t = y / max(1, h - 1)
                    col = (int(42 + 120 * t), int(20 + 25 * t), int(48 + 55 * t))
                    draw.line([(0, y), (w, y)], fill=col)
                draw.text((30, int((h - sz) / 2)), sku, fill=(252, 250, 255), font=font)
            else:
                img = Image.new('RGB', (w, h), (252, 252, 255))
                draw = ImageDraw.Draw(img)
                draw.text((36, int((h - sz) / 2)), sku, fill=(20, 22, 28), font=font)
                img = img.rotate(1.6, resample=Image.BICUBIC, expand=False, fillcolor=(248, 248, 252))

            img = img.filter(ImageFilter.GaussianBlur(radius=0.5))
            px = img.load()
            for y in range(h):
                for x in range(w):
                    r, g, b = px[x, y]
                    n = random.randint(-7, 7)
                    px[x, y] = (max(0, min(255, r+n)), max(0, min(255, g+n)), max(0, min(255, b+n)))

            rgba = img.convert('RGBA').tobytes()
            cases.append({
                'sku': sku,
                'style': style,
                'size': sz,
                'w': w,
                'h': h,
                'rgba_b64': base64.b64encode(rgba).decode('ascii'),
            })
print(json.dumps(cases))
`;

const cases = JSON.parse(execFileSync('python', ['-c', pyScript], { encoding: 'utf8', maxBuffer: 120 * 1024 * 1024 }));

function avgLuma(rgba) {
    let sum = 0, n = 0;
    for (let i = 0; i < rgba.length; i += 16) {
        sum += rgba[i] * 0.299 + rgba[i + 1] * 0.587 + rgba[i + 2] * 0.114;
        n++;
    }
    return n ? sum / n : 255;
}

(async () => {
    const coreFactory = require('../assets/vendor/scanner/tesseract-core-simd-lstm.wasm.js');
    const wasmBinary = fs.readFileSync(path.resolve(__dirname, '../assets/vendor/scanner/tesseract-core-simd-lstm.wasm'));
    const trainedData = zlib.gunzipSync(fs.readFileSync(path.resolve(__dirname, '../assets/vendor/scanner/eng.traineddata.gz')));

    const Tess = await coreFactory({ wasmBinary });
    Tess.FS.writeFile('eng.traineddata', trainedData);

    const api = new Tess.TessBaseAPI();
    api.Init(null, 'eng', Tess.OEM_LSTM_ONLY);
    api.SetVariable('tessedit_char_whitelist', 'abcdefghijklmnopqrstuvwxyz0123456789');

    const stats = {};
    for (const s of SKUS) stats[s] = { total: 0, hit: 0 };
    let totalMs = 0;
    let passCount = 0;

    function runPass(rgbaRaw, w, h, mode, psm) {
        const rgba = new Uint8ClampedArray(rgbaRaw);
        scanner.preprocessImageData(rgba, w, h, mode);
        const ptr = Tess._malloc(rgba.length);
        Tess.HEAPU8.set(rgba, ptr);
        api.SetPageSegMode(psm);
        api.SetImage(ptr, w, h, 4, w * 4);
        const text = String(api.GetUTF8Text() || '').trim();
        const conf = api.MeanTextConf();
        Tess._free(ptr);
        passCount++;
        return { text, conf };
    }

    for (const c of cases) {
        const rawBuf = Buffer.from(c.rgba_b64, 'base64');
        const primaryMode = avgLuma(rawBuf) < 135 ? 'inverted' : 'normal';
        const t0 = performance.now();

        let res = runPass(rawBuf, c.w, c.h, primaryMode, Tess.PSM_SPARSE_TEXT);
        let match = scanner.matchAgainstKnownSkus(res.text, KNOWN);
        if (match.status !== 'matched') {
            res = runPass(rawBuf, c.w, c.h, 'adaptive', Tess.PSM_SINGLE_BLOCK);
            match = scanner.matchAgainstKnownSkus(res.text, KNOWN);
        }
        const elapsed = Math.round(performance.now() - t0);
        totalMs += elapsed;

        const ok = match.status === 'matched' && match.sku === c.sku.toUpperCase();
        stats[c.sku].total++;
        if (ok) stats[c.sku].hit++;
        console.log(`${c.sku} [${c.style}, ${c.size}px, ${elapsed}ms] -> ${ok ? 'HIT (' + match.matchType + ')' : 'MISS (' + match.status + ', raw="' + res.text.replace(/\s+/g, ' ').slice(0, 40) + '")'}`);
    }

    api.End();

    let allTotal = 0, allHit = 0;
    for (const s of SKUS) {
        allTotal += stats[s].total;
        allHit += stats[s].hit;
        console.log(`SUMMARY ${s}: ${stats[s].hit}/${stats[s].total} (${Math.round((stats[s].hit / stats[s].total) * 100)}%)`);
    }
    const rate = Math.round((allHit / allTotal) * 100);
    const avgMs = Math.round(totalMs / passCount);
    console.log(`TOTAL HIT RATE: ${allHit}/${allTotal} (${rate}%), avg ${avgMs} ms/pass`);
    if (rate <= 90) {
        process.exitCode = 1;
    }
})();
