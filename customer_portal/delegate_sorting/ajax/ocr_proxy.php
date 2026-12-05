<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ds_json(['success' => false, 'message' => 'طريقة الطلب غير مدعومة'], 405);
}

$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || !hash_equals(yaman_csrf_token(), $csrf)) {
    ds_json(['success' => false, 'message' => 'انتهت صلاحية الجلسة أو رمز الأمان؛ حدّث الصفحة'], 403);
}

$portalToken = (string)($_POST['portal_token'] ?? $_GET['token'] ?? '');
$delegate = ds_auth_delegate($db, $portalToken);
if ($delegate === null) {
    ds_json(['success' => false, 'message' => 'غير مصرح؛ رابط الجلسة غير صالح أو منتهي'], 403);
}

if (empty($_FILES['image']['tmp_name'])) {
    ds_json(['success' => false, 'sku' => null, 'message' => 'لم يتم استلام صورة من الكاميرا'], 422);
}

$groqApiKey = getenv('GROQ_API_KEY') ?: '';
if ($groqApiKey === '') {
    ds_json(['success' => false, 'sku' => null, 'message' => 'خدمة قراءة الصور غير مفعلة على الخادم'], 503);
}

$imageData = base64_encode((string)file_get_contents($_FILES['image']['tmp_name']));
$mimeType = $_FILES['image']['type'] ?: 'image/jpeg';

$payload = json_encode([
    'model' => 'meta-llama/llama-4-scout-17b-16e-instruct',
    'max_tokens' => 100,
    'messages' => [[
        'role' => 'user',
        'content' => [
            [
                'type' => 'image_url',
                'image_url' => ['url' => "data:{$mimeType};base64,{$imageData}"],
            ],
            [
                'type' => 'text',
                'text' => 'Look at this product label. Find the SKU code which starts with "sk" or "SK" followed by numbers (example: sk2410290496477028). Reply with ONLY the SKU code, nothing else. If you cannot find it, reply with: NONE',
            ],
        ],
    ]],
]);

$ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $groqApiKey,
    ],
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_TIMEOUT => 15,
]);

$response = curl_exec($ch);
$curlErr = curl_error($ch);
curl_close($ch);

if ($curlErr) {
    ds_json(['success' => false, 'sku' => null, 'message' => 'تعذر الاتصال بخدمة قراءة الملصق: ' . $curlErr], 502);
}

$data = json_decode((string)$response, true);
$raw = trim((string)($data['choices'][0]['message']['content'] ?? ''));

$sku = null;
if (preg_match('/s[ka][a-z0-9_\-]{6,25}/i', $raw, $m)) {
    $sku = ds_normalize_sku($m[0]);
}

ds_json([
    'success' => true,
    'sku' => $sku,
    'raw_text' => $raw,
]);
