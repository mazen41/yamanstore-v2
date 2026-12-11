<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/purchase_card_helpers.php';
yaman_csrf_require_post();

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1) { http_response_code(401); echo json_encode(['success'=>false,'message'=>'يرجى تسجيل الدخول'], JSON_UNESCAPED_UNICODE); exit; }
if (!hasPermission($userId, 'purchase_cards', 'edit')) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'ليس لديك صلاحية إغلاق بطاقات الشراء'], JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['success'=>false,'message'=>'طريقة الطلب غير مسموحة'], JSON_UNESCAPED_UNICODE); exit; }

try {
    yaman_setup_gate_response($db, true);
    yamanEnsurePurchaseCardDeferredSchema($db);
    $payload = json_decode(file_get_contents('php://input'), true) ?: [];
    $cardId = (int)($payload['card_id'] ?? 0);
    if ($cardId < 1) throw new InvalidArgumentException('معرف البطاقة غير صالح.');
    $db->beginTransaction();
    $cardStmt = $db->prepare('SELECT * FROM purchase_cards WHERE id=? FOR UPDATE');
    $cardStmt->execute([$cardId]);
    $card = $cardStmt->fetch(PDO::FETCH_ASSOC);
    if (!$card) throw new DomainException('البطاقة غير موجودة.');
    if (!empty($card['closed_at'])) {
        $db->commit();
        echo json_encode(['success'=>true,'message'=>'تم إغلاق البطاقة مسبقاً'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (strtoupper((string)($card['currency'] ?? 'YER')) !== 'YER') throw new DomainException('لا يمكن إغلاق بطاقة بعملة غير الريال اليمني.');

    $balance = round((float)$card['balance'], 2);
    $face = round((float)$card['initial_balance'], 2);
    $deferred = round((float)($card['deferred_discount_remaining'] ?? 0), 2);
    if ($balance < -0.009 || $face <= 0) throw new DomainException('بيانات رصيد البطاقة غير صالحة.');
    if (!yamanPurchaseCardCanRoundClose($face,$balance)) throw new DomainException('لا يمكن إغلاق البطاقة لأن الرصيد المتبقي يبلغ 1% أو أكثر من قيمتها الاسمية.');

    $accounts = [];
    $accountStmt = $db->prepare('SELECT id,type,is_active FROM accounts WHERE code=? LIMIT 1 FOR UPDATE');
    foreach (['1400'=>'asset','5300'=>'expense','2400'=>'liability','4900'=>'revenue'] as $code=>$type) {
        $accountStmt->execute([$code]);
        $row = $accountStmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !(int)$row['is_active'] || $row['type'] !== $type) {
            if (($code === '5300' && $balance <= 0.009) || ($code === '4900' && $deferred <= 0.009)) continue;
            throw new RuntimeException('تحقق من تفعيل الحساب ' . $code . ' ونوعه قبل إغلاق البطاقة.');
        }
        $accounts[$code] = (int)$row['id'];
    }

    $lines = yamanBuildPurchaseCardCloseJournalLines($accounts['1400'],$accounts['5300'],$accounts['2400'],$accounts['4900'],$balance,$deferred);
    $entryId = null;
    if ($lines) {
        $entryId = create_journal_entry($db, date('Y-m-d'), 'إغلاق رصيد بطاقة شراء ' . (string)$card['card_number'] . ' ومعالجة المتبقي', $lines, 'purchase_card_close', $cardId, $userId);
    }

    $db->prepare('UPDATE purchase_cards SET balance=0, deferred_discount_remaining=0, closed_at=NOW(), rounding_writeoff_amount=?, deferred_release_amount=? WHERE id=?')
        ->execute([$balance, $deferred, $cardId]);
    $log = $db->prepare('INSERT INTO purchase_card_transactions (purchase_card_id,transaction_type,amount,balance_before,balance_after,reference_type,reference_id,description,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())');
    if ($balance > 0.009) $log->execute([$cardId,'rounding_close',$balance,$balance,0,'purchase_card_close',$entryId,'إقفال المتبقي التقريبي للبطاقة — قيد #' . $entryId,$userId]);
    if ($deferred > 0.009) $log->execute([$cardId,'deferred_release',$deferred,0,0,'purchase_card_close',$entryId,'تحرير الإيراد المؤجل المتبقي — قيد #' . $entryId,$userId]);

    $db->commit();
    echo json_encode(['success'=>true,'message'=>'تم إغلاق البطاقة وتسجيل معالجة المتبقي','journal_entry_id'=>$entryId,'rounding_writeoff_amount'=>$balance,'deferred_release_amount'=>$deferred], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $status = $e instanceof DomainException ? 409 : ($e instanceof InvalidArgumentException ? 422 : 500);
    http_response_code($status);
    if ($status === 500) error_log('Purchase card close failed: ' . $e->getMessage());
    echo json_encode(['success'=>false,'message'=>$status===500?'تعذر إغلاق البطاقة. تحقق من الحسابات ثم أعد المحاولة.':$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
