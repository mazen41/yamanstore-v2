<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/delegate_sort_helpers.php';

$delegate = yaman_delegate_auth($db);
$ownerId = (int)$delegate['id'];
$token = (string)$delegate['portal_token'];
$customerId = (int)($_GET['customer_id'] ?? 0);
$customer = yaman_delegate_owned_customer($db, $ownerId, $customerId);
if (!$customer) {
    http_response_code(404);
    exit('العميل غير موجود');
}

$db->beginTransaction();
$lock = $db->prepare('SELECT id FROM delegate_customers WHERE id = ? AND delegate_customer_id = ? FOR UPDATE');
$lock->execute([$customerId, $ownerId]);
$sessionStmt = $db->prepare('SELECT id FROM delegate_sort_sessions WHERE delegate_customer_id = ? AND closed_at IS NULL ORDER BY id DESC LIMIT 1');
$sessionStmt->execute([$customerId]);
$sessionId = (int)$sessionStmt->fetchColumn();
if (!$sessionId) {
    $newSession = $db->prepare('INSERT INTO delegate_sort_sessions (delegate_customer_id) VALUES (?)');
    $newSession->execute([$customerId]);
    $sessionId = (int)$db->lastInsertId();
}
$db->commit();

$itemsStmt = $db->prepare('SELECT id, sku, name, image_url, unit_price, qty, is_sorted, sort_session_id FROM delegate_sort_items WHERE delegate_customer_id = ? ORDER BY id DESC');
$itemsStmt->execute([$customerId]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
$counts = yaman_delegate_counts($db, $customerId);
$customerNameJson = json_encode((string)$customer['name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>فرز <?= htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        * { box-sizing: border-box; }
        html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
        .item[hidden] { display: none !important; }
        .scan-guide { position:absolute; inset-inline:7%; top:35%; height:30%; border:2px solid #fbbf24; border-radius:12px; box-shadow:0 0 0 9999px rgba(15,23,42,.28); pointer-events:none; }
    </style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<main class="mx-auto w-full max-w-5xl min-w-0 px-3 py-4 sm:px-6 sm:py-7">
    <header class="mb-4 flex min-w-0 flex-wrap items-center justify-between gap-3">
        <a href="sorting_portal.php?token=<?= rawurlencode($token) ?>" class="shrink-0 rounded-lg bg-white px-4 py-2 shadow">← العودة</a>
        <h1 class="min-w-0 max-w-full break-words text-xl font-bold sm:text-2xl">فرز: <?= htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8') ?></h1>
    </header>

    <section class="mb-4 grid min-w-0 grid-cols-3 gap-2 text-center text-sm sm:text-base" aria-label="إحصاءات الفرز">
        <div class="min-w-0 rounded-xl bg-white p-3 shadow">الإجمالي <b id="total" class="block text-lg"><?= $counts['total'] ?></b></div>
        <div class="min-w-0 rounded-xl bg-white p-3 shadow">مفروز <b id="sorted" class="block text-lg text-emerald-700"><?= $counts['sorted'] ?></b></div>
        <div class="min-w-0 rounded-xl bg-white p-3 shadow">متبقي <b id="remaining" class="block text-lg text-amber-700"><?= $counts['remaining'] ?></b></div>
    </section>

    <section class="mb-4 min-w-0 rounded-xl bg-white p-3 shadow sm:p-4">
        <form id="scanForm" class="flex min-w-0 gap-2">
            <input id="skuInput" class="min-w-0 flex-1 rounded-lg border p-3 text-left font-mono" dir="ltr" autocomplete="off" placeholder="أدخل أو امسح SKU">
            <button class="shrink-0 rounded-lg bg-indigo-600 px-4 font-semibold text-white">فرز</button>
        </form>
        <p id="scanMessage" class="mt-2 min-h-6 break-words text-sm" role="status" aria-live="polite"></p>

        <div class="mt-3 flex min-w-0 flex-wrap gap-2">
            <button id="cameraStart" type="button" class="rounded-lg border border-indigo-300 px-3 py-2 text-sm">تشغيل كاميرا قراءة SKU</button>
            <button id="captureOcr" type="button" class="hidden rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white">قراءة SKU</button>
            <button id="cameraStop" type="button" class="hidden rounded-lg border px-3 py-2 text-sm">إيقاف الكاميرا</button>
            <button id="barcodeStart" type="button" class="hidden rounded-lg border px-3 py-2 text-sm">قارئ الباركود (اختياري)</button>
            <label class="cursor-pointer rounded-lg border px-3 py-2 text-sm">اختيار صورة SKU
                <input id="skuImageInput" type="file" accept="image/*" capture="environment" class="sr-only">
            </label>
        </div>
        <p id="cameraSupportMessage" class="mt-2 hidden break-words text-sm text-amber-700">قراءة الكاميرا المباشرة غير متاحة في هذا المتصفح. يمكنك اختيار صورة SKU أو إدخاله في الحقل أعلاه.</p>
        <div id="cameraPanel" class="relative mt-3 hidden w-full min-w-0 overflow-hidden rounded-xl bg-black">
            <video id="scannerVideo" class="block aspect-[4/3] w-full object-cover" autoplay playsinline muted></video>
            <div class="scan-guide"></div>
        </div>
        <div id="recognizedPanel" class="mt-3 hidden min-w-0 rounded-lg border border-indigo-200 bg-indigo-50 p-3">
            <label for="recognizedSku" class="block text-sm font-semibold">النص المقروء — راجعه أو عدّله قبل الفرز</label>
            <div class="mt-2 flex min-w-0 gap-2">
                <input id="recognizedSku" class="min-w-0 flex-1 rounded-lg border p-2 text-left font-mono" dir="ltr" autocomplete="off">
                <button id="confirmRecognized" type="button" class="shrink-0 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white">تأكيد والفرز</button>
            </div>
            <p id="ocrText" class="mt-2 break-all text-xs text-slate-600" dir="ltr"></p>
        </div>
        <canvas id="ocrCanvas" class="hidden"></canvas>
    </section>

    <section class="mb-4 grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-2">
        <label class="min-w-0 text-sm font-semibold">بحث SKU
            <input id="skuFilter" class="mt-1 w-full min-w-0 rounded-lg border bg-white p-2 font-mono text-sm" dir="ltr" placeholder="جزء من الرمز">
        </label>
        <label class="min-w-0 text-sm font-semibold">اسم العميل
            <input id="clientFilter" class="mt-1 w-full min-w-0 rounded-lg border bg-white p-2 text-sm" placeholder="ابحث باسم العميل">
        </label>
    </section>

    <nav class="mb-3 flex min-w-0 flex-wrap gap-2" aria-label="تصفية حالة الفرز">
        <button class="status-tab rounded-full bg-indigo-600 px-4 py-2 text-sm font-semibold text-white" data-status="all">الكل</button>
        <button class="status-tab rounded-full bg-white px-4 py-2 text-sm font-semibold" data-status="sorted">مفروز</button>
        <button class="status-tab rounded-full bg-white px-4 py-2 text-sm font-semibold" data-status="remaining">متبقي</button>
        <button id="currentSessionToggle" type="button" aria-pressed="false" class="rounded-full border border-slate-300 bg-white px-4 py-2 text-sm">الجلسة الحالية</button>
    </nav>

    <div id="items" class="grid min-w-0 grid-cols-1 gap-2">
        <?php foreach ($items as $item): $sorted = (int)$item['is_sorted'] === 1; ?>
            <article class="item flex min-w-0 items-center gap-3 rounded-xl border p-3 shadow-sm <?= $sorted ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-white' ?>"
                     data-id="<?= (int)$item['id'] ?>" data-sku="<?= htmlspecialchars(mb_strtolower(trim((string)$item['sku']), 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>"
                     data-name="<?= htmlspecialchars(mb_strtolower((string)$item['name'], 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>"
                     data-client="<?= htmlspecialchars(mb_strtolower((string)$customer['name'], 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>"
                     data-sorted="<?= $sorted ? '1' : '0' ?>" data-session="<?= (int)$item['sort_session_id'] ?>">
                <?php if (!empty($item['image_url'])): ?><img src="<?= htmlspecialchars((string)$item['image_url'], ENT_QUOTES, 'UTF-8') ?>" alt="" class="h-14 w-14 shrink-0 rounded-lg border bg-white object-cover sm:h-16 sm:w-16" loading="lazy" onerror="this.hidden=true"><?php endif; ?>
                <div class="min-w-0 flex-1">
                    <strong class="block break-words text-sm sm:text-base"><?= htmlspecialchars((string)$item['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <div class="mt-1 break-all text-xs text-slate-600 sm:text-sm" dir="ltr">SKU: <?= htmlspecialchars((string)$item['sku'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="mt-1 flex min-w-0 flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600"><span>الكمية: <?= (int)$item['qty'] ?></span><span>السعر: <?= number_format((float)$item['unit_price'], 2, '.', ',') ?> SAR</span></div>
                </div>
                <span class="item-badge max-w-24 shrink-0 break-words rounded-full px-2 py-1 text-center text-xs font-bold <?= $sorted ? 'bg-emerald-200 text-emerald-900' : 'bg-amber-200 text-amber-900' ?>"><?= $sorted ? 'مفروز' : 'متبقي' ?></span>
            </article>
        <?php endforeach; ?>
        <?php if (!$items): ?><p id="emptyItems" class="rounded-xl bg-white p-5 text-center text-slate-500">لا توجد منتجات لهذا العميل حتى الآن.</p><?php endif; ?>
    </div>
</main>
<script>
const token = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const csrf = <?= json_encode(yaman_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const customerId = <?= $customerId ?>;
const sessionId = <?= $sessionId ?>;
const customerName = <?= $customerNameJson ?>.toLocaleLowerCase();
const message = document.getElementById('scanMessage');
let activeStatus = 'all';
let onlyCurrentSession = false;
let mediaStream = null;
let barcodeDetector = null;
let ocrWorker = null;

function applyFilters() {
    const skuQuery = document.getElementById('skuFilter').value.trim().toLocaleLowerCase();
    const clientQuery = document.getElementById('clientFilter').value.trim().toLocaleLowerCase();
    document.querySelectorAll('.item').forEach((card) => {
        const sorted = card.dataset.sorted === '1';
        const statusMatch = activeStatus === 'all' || (activeStatus === 'sorted' && sorted) || (activeStatus === 'remaining' && !sorted);
        const currentMatch = !onlyCurrentSession || card.dataset.session === String(sessionId);
        const skuMatch = !skuQuery || card.dataset.sku.includes(skuQuery);
        const clientMatch = !clientQuery || customerName.includes(clientQuery);
        card.hidden = !(statusMatch && currentMatch && skuMatch && clientMatch);
    });
}

document.querySelectorAll('.status-tab').forEach((button) => button.addEventListener('click', () => {
    activeStatus = button.dataset.status;
    document.querySelectorAll('.status-tab').forEach((tab) => {
        tab.className = 'status-tab rounded-full px-4 py-2 text-sm font-semibold ' + (tab === button ? 'bg-indigo-600 text-white' : 'bg-white text-slate-700');
    });
    applyFilters();
}));
document.getElementById('currentSessionToggle').addEventListener('click', (event) => {
    onlyCurrentSession = !onlyCurrentSession;
    event.currentTarget.setAttribute('aria-pressed', onlyCurrentSession ? 'true' : 'false');
    event.currentTarget.className = 'rounded-full border px-4 py-2 text-sm ' + (onlyCurrentSession ? 'border-indigo-600 bg-indigo-50 text-indigo-800' : 'border-slate-300 bg-white');
    applyFilters();
});
document.getElementById('skuFilter').addEventListener('input', applyFilters);
document.getElementById('clientFilter').addEventListener('input', applyFilters);

function playSuccessFeedback() {
    if ('vibrate' in navigator) navigator.vibrate([70, 40, 70]);
    try {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!AudioContextClass) return;
        const context = new AudioContextClass();
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.frequency.value = 880;
        gain.gain.value = 0.07;
        oscillator.connect(gain); gain.connect(context.destination);
        oscillator.start(); oscillator.stop(context.currentTime + 0.12);
        oscillator.onended = () => context.close();
    } catch (_) {}
}

async function submitSku(rawSku) {
    const sku = String(rawSku || '').trim();
    if (!sku) return;
    try {
        const response = await fetch('sorting_scan.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: JSON.stringify({token, customer_id: customerId, session_id: sessionId, sku})
        });
        const result = await response.json();
        message.textContent = result.message || 'حدث خطأ أثناء الفرز';
        if (!result.success) {
            const alreadySorted = result.message === 'تم فرز الكمية بالكامل لهذا الرمز';
            message.className = 'mt-2 min-h-6 break-words text-sm ' + (alreadySorted ? 'text-amber-700' : 'text-red-700');
            return false;
        }
        message.className = 'mt-2 min-h-6 break-words text-sm text-emerald-700';
        document.getElementById('total').textContent = result.counts.total;
        document.getElementById('sorted').textContent = result.counts.sorted;
        document.getElementById('remaining').textContent = result.counts.remaining;
        const card = document.querySelector('.item[data-id="' + Number(result.item.id) + '"]');
        if (card) {
            card.dataset.sorted = '1'; card.dataset.session = String(sessionId);
            card.classList.remove('border-amber-200', 'bg-white'); card.classList.add('border-emerald-200', 'bg-emerald-50');
            const badge = card.querySelector('.item-badge');
            badge.textContent = 'مفروز'; badge.className = 'item-badge max-w-24 shrink-0 break-words rounded-full bg-emerald-200 px-2 py-1 text-center text-xs font-bold text-emerald-900';
        }
        applyFilters(); playSuccessFeedback();
        return true;
    } catch (_) {
        message.textContent = 'حدث خطأ أثناء الفرز';
        message.className = 'mt-2 min-h-6 break-words text-sm text-red-700';
        return false;
    }
}

document.getElementById('scanForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    const input = document.getElementById('skuInput');
    if (await submitSku(input.value)) input.value = '';
    input.focus();
});

async function ensureTesseract() {
    if (window.Tesseract) return window.Tesseract;
    await new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
        script.onload = resolve; script.onerror = () => reject(new Error('تعذر تحميل قارئ النصوص'));
        document.head.appendChild(script);
    });
    return window.Tesseract;
}

async function getOcrWorker() {
    const tesseract = await ensureTesseract();
    if (!ocrWorker) {
        ocrWorker = await tesseract.createWorker('eng');
        await ocrWorker.setParameters({tessedit_char_whitelist: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'});
    }
    return ocrWorker;
}

function prepareOcrCanvas(source, width, height) {
    const cropX = Math.round(width * 0.07);
    const cropY = Math.round(height * 0.35);
    const cropWidth = Math.max(1, Math.round(width * 0.86));
    const cropHeight = Math.max(1, Math.round(height * 0.30));
    const scale = 3;
    const canvas = document.getElementById('ocrCanvas');
    canvas.width = cropWidth * scale; canvas.height = cropHeight * scale;
    const context = canvas.getContext('2d', {willReadFrequently: true});
    context.drawImage(source, cropX, cropY, cropWidth, cropHeight, 0, 0, canvas.width, canvas.height);
    const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
    for (let i = 0; i < pixels.data.length; i += 4) {
        const gray = Math.round(pixels.data[i] * 0.299 + pixels.data[i + 1] * 0.587 + pixels.data[i + 2] * 0.114);
        const contrast = gray < 155 ? 0 : 255;
        pixels.data[i] = contrast; pixels.data[i + 1] = contrast; pixels.data[i + 2] = contrast;
    }
    context.putImageData(pixels, 0, 0);
    return canvas;
}

function normalizeRecognizedSku(text) {
    const pieces = String(text || '').match(/\b[a-z]{2}[a-z0-9]{14,19}\b/ig) || [];
    for (const piece of pieces) {
        const prefix = piece.slice(0, 2);
        const digits = piece.slice(2).replace(/[oO]/g, '0').replace(/[lI|]/g, '1').replace(/[sS]/g, '5');
        const candidate = prefix + digits;
        if (/^[a-z]{2}\d{14,19}$/i.test(candidate)) return candidate;
    }
    return '';
}

async function readSkuImage(source, width, height) {
    const panel = document.getElementById('recognizedPanel');
    const rawText = document.getElementById('ocrText');
    const target = document.getElementById('recognizedSku');
    panel.classList.remove('hidden');
    rawText.textContent = 'جارٍ قراءة النص…';
    try {
        const worker = await getOcrWorker();
        const result = await worker.recognize(prepareOcrCanvas(source, width, height));
        const recognized = String(result.data.text || '').trim();
        rawText.textContent = recognized || 'لم يُعثر على نص واضح';
        target.value = normalizeRecognizedSku(recognized);
        if (!target.value) target.focus();
        else target.select();
    } catch (error) {
        rawText.textContent = error.message || 'تعذرت قراءة الصورة';
    }
}

const cameraStart = document.getElementById('cameraStart');
const cameraPanel = document.getElementById('cameraPanel');
const video = document.getElementById('scannerVideo');
if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    cameraStart.disabled = true; cameraStart.classList.add('cursor-not-allowed', 'opacity-50');
    document.getElementById('cameraSupportMessage').classList.remove('hidden');
} else {
    cameraStart.addEventListener('click', async () => {
        try {
            mediaStream = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}}, audio: false});
            video.srcObject = mediaStream; await video.play();
            cameraPanel.classList.remove('hidden');
            document.getElementById('captureOcr').classList.remove('hidden');
            document.getElementById('cameraStop').classList.remove('hidden');
            cameraStart.classList.add('hidden');
            if ('BarcodeDetector' in window) document.getElementById('barcodeStart').classList.remove('hidden');
        } catch (_) {
            document.getElementById('cameraSupportMessage').classList.remove('hidden');
        }
    });
}

function stopCamera() {
    if (mediaStream) mediaStream.getTracks().forEach((track) => track.stop());
    mediaStream = null; video.srcObject = null; cameraPanel.classList.add('hidden');
    document.getElementById('captureOcr').classList.add('hidden');
    document.getElementById('cameraStop').classList.add('hidden');
    document.getElementById('barcodeStart').classList.add('hidden');
    if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) cameraStart.classList.remove('hidden');
}
document.getElementById('cameraStop').addEventListener('click', stopCamera);
document.getElementById('captureOcr').addEventListener('click', () => {
    if (video.videoWidth && video.videoHeight) readSkuImage(video, video.videoWidth, video.videoHeight);
});
document.getElementById('barcodeStart').addEventListener('click', async () => {
    try {
        barcodeDetector = barcodeDetector || new BarcodeDetector({formats: ['code_128', 'qr_code', 'ean_13']});
        const codes = await barcodeDetector.detect(video);
        if (codes[0]) document.getElementById('recognizedSku').value = codes[0].rawValue;
        document.getElementById('recognizedPanel').classList.remove('hidden');
    } catch (_) { message.textContent = 'تعذرت قراءة الباركود؛ استخدم قراءة SKU أو حقل الرمز.'; }
});

document.getElementById('skuImageInput').addEventListener('change', (event) => {
    const file = event.target.files && event.target.files[0];
    if (!file) return;
    const image = new Image();
    image.onload = () => { readSkuImage(image, image.naturalWidth, image.naturalHeight); URL.revokeObjectURL(image.src); };
    image.onerror = () => { message.textContent = 'تعذر فتح الصورة'; message.className = 'mt-2 min-h-6 text-sm text-red-700'; };
    image.src = URL.createObjectURL(file);
});
document.getElementById('confirmRecognized').addEventListener('click', async () => {
    const sku = document.getElementById('recognizedSku').value.trim();
    if (await submitSku(sku)) { document.getElementById('recognizedPanel').classList.add('hidden'); document.getElementById('recognizedSku').value = ''; }
});
applyFilters();
</script>
</body>
</html>
