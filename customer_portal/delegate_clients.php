<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/delegate_clients_helpers.php';
require_once __DIR__ . '/portal_helpers.php';

$token = trim((string)($_POST['portal_token'] ?? $_GET['token'] ?? ''));

$delegate = false;
if ($token !== '') {
    $stmt = $db->prepare('SELECT id, name, currency, portal_token, is_sorting_delegate, is_active, enable_create_self_order FROM customers WHERE portal_token = ? LIMIT 1');
    $stmt->execute([$token]);
    $delegate = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$delegate || (int)($delegate['is_active'] ?? 0) !== 1) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'رابط الدخول غير صالح'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(401);
    $errorTitle = 'رابط الدخول غير صالح';
    $errorHint = 'اطلب من مرسل رابط البوابة إرسال رابط جديد.';
    require __DIR__ . '/sorting_error_card.php';
    exit;
}

if ((int)($delegate['is_sorting_delegate'] ?? 0) !== 1) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'غير مصرح'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(403);
    $errorTitle = 'غير مصرح';
    $errorHint = 'هذه الصفحة متاحة للمندوبين فقط.';
    require __DIR__ . '/sorting_error_card.php';
    exit;
}

$delegateId = (int)$delegate['id'];
$token = (string)$delegate['portal_token'];
$currency = (string)($delegate['currency'] ?? 'YER');
$flashSuccess = '';
$flashError = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    yaman_csrf_require_post();
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'add_client') {
        $res = yaman_delegate_save_client($db, $delegateId, $_POST, null);
        if ($res['success']) {
            $flashSuccess = $res['message'];
        } else {
            $flashError = $res['message'];
        }
    } elseif ($action === 'edit_client') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $res = yaman_delegate_save_client($db, $delegateId, $_POST, $clientId);
        if ($res['success']) {
            $flashSuccess = $res['message'];
        } else {
            $flashError = $res['message'];
        }
    } elseif ($action === 'toggle_active') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $newState = (int)($_POST['is_active'] ?? 0);
        $res = yaman_delegate_toggle_client($db, $delegateId, $clientId, $newState);
        if ($res['success']) {
            $flashSuccess = $res['message'];
        } else {
            $flashError = $res['message'];
        }
    }
}

$search = trim((string)($_GET['q'] ?? ''));
$clients = yaman_delegate_list_clients($db, $delegateId, $search, false);
$csrfToken = yaman_csrf_token();
$canCreateSelfOrder = ($delegate['enable_create_self_order'] ?? 'inactive') === 'active';
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>عملائي - <?php echo htmlspecialchars((string)$delegate['name'], ENT_QUOTES, 'UTF-8'); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        * { font-family: 'Cairo', sans-serif; }
    </style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<main class="mx-auto w-full max-w-6xl px-3 py-5 sm:px-6 space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <a href="portal.php?token=<?php echo rawurlencode($token); ?>" class="rounded-full bg-white px-4 py-2 text-sm font-semibold shadow hover:bg-slate-100">← العودة للبوابة</a>
            <a href="sorting_portal.php?token=<?php echo rawurlencode($token); ?>" class="rounded-full bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow hover:bg-indigo-700"><i class="fas fa-barcode ml-1"></i> فرز عملائي</a>
        </div>
        <h1 class="text-xl font-bold sm:text-2xl text-slate-900">إدارة عملائي</h1>
        <span class="rounded-full bg-indigo-50 px-3 py-1 text-xs font-semibold text-indigo-700"><?php echo htmlspecialchars((string)$delegate['name'], ENT_QUOTES, 'UTF-8'); ?></span>
    </header>

    <?php if ($flashSuccess !== ''): ?>
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800" role="status">
            <i class="fas fa-check-circle ml-1"></i> <?php echo htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800" role="alert">
            <i class="fas fa-exclamation-triangle ml-1"></i> <?php echo htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <section class="rounded-2xl bg-white p-4 shadow sm:p-6 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <form method="GET" action="delegate_clients.php" class="flex flex-1 min-w-[240px] max-w-md gap-2">
                <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="search" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="بحث بالاسم أو الهاتف..." class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                <button type="submit" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-900">بحث</button>
            </form>
            <button type="button" onclick="openAddClientModal()" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">
                <i class="fas fa-user-plus ml-1"></i> إضافة عميل
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-right text-sm">
                <thead class="border-b bg-slate-50 text-xs font-bold text-slate-600">
                    <tr>
                        <th class="px-3 py-3">العميل</th>
                        <th class="px-3 py-3">الهاتف</th>
                        <th class="px-3 py-3 text-center">عدد الطلبات</th>
                        <th class="px-3 py-3 text-center">الإجمالي</th>
                        <th class="px-3 py-3 text-center">المتبقي</th>
                        <th class="px-3 py-3 text-center">الحالة</th>
                        <th class="px-3 py-3 text-center">إجراءات</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (!$clients): ?>
                        <tr>
                            <td colspan="7" class="py-8 text-center text-slate-500">لا يوجد عملاء مسجلون حالياً.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($clients as $c):
                            $cid = (int)$c['id'];
                            $isActive = (int)($c['is_active'] ?? 1) === 1;
                            $ordersCount = (int)($c['orders_count'] ?? 0);
                            $totalAmt = (float)($c['total_amount'] ?? 0);
                            $remainingAmt = (float)($c['remaining_amount'] ?? 0);
                        ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-3 py-3">
                                <div class="font-bold text-slate-900"><?php echo htmlspecialchars((string)$c['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php if (!empty($c['notes'])): ?>
                                    <div class="text-xs text-slate-500 mt-0.5"><?php echo htmlspecialchars((string)$c['notes'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-3 font-mono text-xs text-slate-700" dir="ltr">
                                <?php echo !empty($c['phone']) ? htmlspecialchars((string)$c['phone'], ENT_QUOTES, 'UTF-8') : '-'; ?>
                            </td>
                            <td class="px-3 py-3 text-center font-semibold"><?php echo $ordersCount; ?></td>
                            <td class="px-3 py-3 text-center font-semibold" dir="ltr"><?php echo number_format($totalAmt, 2); ?> <?php echo htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'); ?></td>
                            <td class="px-3 py-3 text-center font-semibold <?php echo $remainingAmt > 0.01 ? 'text-red-600' : 'text-emerald-700'; ?>" dir="ltr"><?php echo number_format($remainingAmt, 2); ?> <?php echo htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'); ?></td>
                            <td class="px-3 py-3 text-center">
                                <?php if ($isActive): ?>
                                    <span class="inline-block rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-800">نشط</span>
                                <?php else: ?>
                                    <span class="inline-block rounded-full bg-slate-200 px-2.5 py-0.5 text-xs font-semibold text-slate-700">معطل</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-3 text-center">
                                <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                                    <?php if ($isActive && $canCreateSelfOrder): ?>
                                        <a href="create_order.php?token=<?php echo rawurlencode($token); ?>&client_id=<?php echo $cid; ?>" class="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">طلب جديد</a>
                                    <?php endif; ?>
                                    <button type="button"
                                            class="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                                            onclick='openEditClientModal(<?php echo json_encode([
                                                "id" => $cid,
                                                "name" => (string)$c["name"],
                                                "phone" => (string)($c["phone"] ?? ""),
                                                "whatsapp" => (string)($c["whatsapp"] ?? ""),
                                                "notes" => (string)($c["notes"] ?? ""),
                                            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>تعديل</button>
                                    <form method="POST" action="delegate_clients.php?token=<?php echo rawurlencode($token); ?>" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="portal_token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="client_id" value="<?php echo $cid; ?>">
                                        <input type="hidden" name="is_active" value="<?php echo $isActive ? 0 : 1; ?>">
                                        <button type="submit" class="rounded-lg border <?php echo $isActive ? 'border-red-200 bg-red-50 text-red-700 hover:bg-red-100' : 'border-blue-200 bg-blue-50 text-blue-700 hover:bg-blue-100'; ?> px-2.5 py-1 text-xs font-semibold">
                                            <?php echo $isActive ? 'تعطيل' : 'تفعيل'; ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- Add / Edit Client Modal -->
<div id="clientModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-4">
        <div class="flex items-center justify-between border-b pb-3">
            <h2 id="clientModalTitle" class="text-lg font-bold text-slate-900">إضافة عميل</h2>
            <button type="button" onclick="closeClientModal()" class="rounded-lg border px-3 py-1 text-sm hover:bg-slate-100">إغلاق</button>
        </div>
        <form id="clientForm" method="POST" action="delegate_clients.php?token=<?php echo rawurlencode($token); ?>" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="portal_token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" id="clientFormAction" value="add_client">
            <input type="hidden" name="client_id" id="clientFormId" value="">
            <div>
                <label for="clientNameInput" class="block text-sm font-semibold text-slate-700 mb-1">اسم العميل *</label>
                <input type="text" id="clientNameInput" name="name" required maxlength="190" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
                <label for="clientPhoneInput" class="block text-sm font-semibold text-slate-700 mb-1">رقم الهاتف (اختياري)</label>
                <input type="text" id="clientPhoneInput" name="phone" dir="ltr" maxlength="50" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
                <label for="clientWhatsappInput" class="block text-sm font-semibold text-slate-700 mb-1">رقم الواتساب (اختياري)</label>
                <input type="text" id="clientWhatsappInput" name="whatsapp" dir="ltr" maxlength="50" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
                <label for="clientNotesInput" class="block text-sm font-semibold text-slate-700 mb-1">ملاحظات (اختياري)</label>
                <textarea id="clientNotesInput" name="notes" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeClientModal()" class="rounded-lg bg-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-300">إلغاء</button>
                <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-700">حفظ</button>
            </div>
        </form>
    </div>
</div>

<script>
const clientModal = document.getElementById('clientModal');
const clientNameInput = document.getElementById('clientNameInput');

function openAddClientModal() {
    document.getElementById('clientModalTitle').textContent = 'إضافة عميل جديد';
    document.getElementById('clientFormAction').value = 'add_client';
    document.getElementById('clientFormId').value = '';
    clientNameInput.value = '';
    document.getElementById('clientPhoneInput').value = '';
    document.getElementById('clientWhatsappInput').value = '';
    document.getElementById('clientNotesInput').value = '';
    clientNameInput.setCustomValidity('');
    clientModal.classList.remove('hidden');
    clientModal.classList.add('flex');
    clientNameInput.focus();
}

function openEditClientModal(client) {
    document.getElementById('clientModalTitle').textContent = 'تعديل بيانات العميل';
    document.getElementById('clientFormAction').value = 'edit_client';
    document.getElementById('clientFormId').value = String(client.id || '');
    clientNameInput.value = client.name || '';
    document.getElementById('clientPhoneInput').value = client.phone || '';
    document.getElementById('clientWhatsappInput').value = client.whatsapp || '';
    document.getElementById('clientNotesInput').value = client.notes || '';
    clientNameInput.setCustomValidity('');
    clientModal.classList.remove('hidden');
    clientModal.classList.add('flex');
    clientNameInput.focus();
}

function closeClientModal() {
    clientModal.classList.add('hidden');
    clientModal.classList.remove('flex');
}

clientNameInput.addEventListener('invalid', () => {
    clientNameInput.setCustomValidity('');
    if (clientNameInput.validity.valueMissing) {
        clientNameInput.setCustomValidity('يرجى إدخال اسم العميل.');
    }
});
clientNameInput.addEventListener('input', () => clientNameInput.setCustomValidity(''));
</script>
</body>
</html>
