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

// Generate raw RGBA test images using Python Pillow (white text on dark/pink backgrounds, multiple sizes, blur + noise)
const pyScript = `
import json, random, sys
from PIL import Image, ImageDraw, ImageFont, ImageFilter

random.seed(42)
skus = ${JSON.stringify(SKUS)}
cases = []
bgs = [('dark', (28, 25, 42)), ('pink', (198, 56, 114))]
sizes = [24, 34, 46]

font_candidates = [
    'C:/Windows/Fonts/arial.ttf',
    'C:/Windows/Fonts/consola.ttf',
    'C:/Windows/Fonts/tahoma.ttf',
]
font_path = next((p for p in font_candidates if __import__('os').path.exists(p)), None)

for sku in skus:
    for bg_name, bg_rgb in bgs:
        for sz in sizes:
            font = ImageFont.truetype(font_path, sz) if font_path else ImageFont.load_default()
            w, h = max(520, sz * 18), max(90, int(sz * 2.4))
            img = Image.new('RGB', (w, h), bg_rgb)
            draw = ImageDraw.Draw(img)
            draw.text((24, int((h - sz) / 2) - 2), sku, fill=(248, 248, 252), font=font)
            img = img.filter(ImageFilter.GaussianBlur(radius=0.55))
            px = img.load()
            for y in range(h):
                for x in range(w):
                    r, g, b = px[x, y]
                    n = random.randint(-8, 8)
                    px[x, y] = (max(0, min(255, r+n)), max(0, min(255, g+n)), max(0, min(255, b+n)))
            rgba = img.convert('RGBA').tobytes()
            cases.append({
                'sku': sku,
                'bg': bg_name,
                'size': sz,
                'w': w,
                'h': h,
                'rgba_b64': __import__('base64').b64encode(rgba).decode('ascii'),
            })
print(json.dumps(cases))
`;

const cases = JSON.parse(execFileSync('python', ['-c', pyScript], { encoding: 'utf8', maxBuffer: 50 * 1024 * 1024 }));

(async () => {
    const coreFactory = require('../assets/vendor/scanner/tesseract-core-lstm.wasm.js');
    const wasmBinary = fs.readFileSync(path.resolve(__dirname, '../assets/vendor/scanner/tesseract-core-lstm.wasm'));
    const trainedData = zlib.gunzipSync(fs.readFileSync(path.resolve(__dirname, '../assets/vendor/scanner/eng.traineddata.gz')));

    const Tess = await coreFactory({ wasmBinary });
    Tess.FS.writeFile('eng.traineddata', trainedData);

    const api = new Tess.TessBaseAPI();
    api.Init(null, 'eng', Tess.OEM_LSTM_ONLY);
    api.SetVariable('tessedit_char_whitelist', 'abcdefghijklmnopqrstuvwxyz0123456789');
    api.SetPageSegMode(Tess.PSM_SINGLE_BLOCK);

    const stats = {};
    for (const s of SKUS) stats[s] = { total: 0, hit: 0 };

    for (const c of cases) {
        const buf = Buffer.from(c.rgba_b64, 'base64');
        const rgba = new Uint8ClampedArray(buf);
        // Apply inverted preprocessing (white text on dark/pink -> dark text on light)
        scanner.preprocessImageData(rgba, c.w, c.h, true);

        const ptr = Tess._malloc(rgba.length);
        Tess.HEAPU8.set(rgba, ptr);
        api.SetImage(ptr, c.w, c.h, 4, c.w * 4);
        const text = String(api.GetUTF8Text() || '').trim();
        const conf = api.MeanTextConf();
        Tess._free(ptr);

        const match = scanner.matchAgainstKnownSkus(text, KNOWN);
        const ok = match.status === 'matched' && match.sku === c.sku.toUpperCase();
        stats[c.sku].total++;
        if (ok) stats[c.sku].hit++;
        console.log(`${c.sku} [${c.bg}, ${c.size}px] -> raw="${text}" conf=${conf}% -> ${ok ? 'HIT (' + match.matchType + ')' : 'MISS (' + match.status + ')'}`);
    }

    api.End();

    let allTotal = 0, allHit = 0;
    for (const s of SKUS) {
        allTotal += stats[s].total;
        allHit += stats[s].hit;
        console.log(`SUMMARY ${s}: ${stats[s].hit}/${stats[s].total} (${Math.round((stats[s].hit / stats[s].total) * 100)}%)`);
    }
    console.log(`TOTAL HIT RATE: ${allHit}/${allTotal} (${Math.round((allHit / allTotal) * 100)}%)`);
})();
