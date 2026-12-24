<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/purchase_card_helpers.php';
yaman_csrf_require_post();

// Two callers: the cards list / edit page POST a plain form (flash + redirect
// back to the cards page, where index.php consumes the flash), and API-style
// callers POST JSON. Both run the same rounding-close logic below.
$wantsJson = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
$respond = static function (bool $success, string $message, int $status = 200, array $extra = []) use ($wantsJson): void {
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $success, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
    } else {
        $_SESSION[$success ? 'success_message' : 'error_message'] = $message;
        header('Location: index.php');
    }
    exit;
};

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1) { $respond(false, 'يرجى تسجيل الدخول', 401); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $respond(false, 'طريقة الطلب غير مسموحة', 405); }
if (!hasPermission($userId, 'purchase_cards', 'edit')) { $respond(false, 'ليس لديك صلاحية إغلاق بطاقات الشراء', 403); }

try {
    yaman_setup_gate_response($db, $wantsJson);
    yamanEnsurePurchaseCardDeferredSchema($db);
    $payload = $wantsJson ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_POST;
    $cardId = (int)($payload['card_id'] ?? $payload['id'] ?? 0);
    if ($cardId < 1) throw new InvalidArgumentException('معرف البطاقة غير صالح.');
    $db->beginTransaction();
    $cardStmt = $db->prepare('SELECT * FROM purchase_cards WHERE id=? FOR UPDATE');
    $cardStmt->execute([$cardId]);
    $card = $cardStmt->fetch(PDO::FETCH_ASSOC);
    if (!$card) throw new DomainException('البطاقة غير موجودة.');
    if (!empty($card['closed_at'])) {
        $db->commit();
        $respond(true, 'تم إغلاق البطاقة مسبقاً');
    }
    if (strtoupper((string)($card['currency'] ?? 'YER')) !== 'YER') throw new DomainException('لا يمكن إغلاق بطاقة بعملة غير الريال اليمني.');

    $balance = round((float)$card['balance'], 2);
    $face = yamanPurchaseCardOriginalFace($card);
    $deferred = round((float)($card['deferred_discount_remaining'] ?? 0), 2);
    if ($balance < -0.009 || $face <= 0) throw new DomainException('بيانات رصيد البطاقة غير صالحة.');
    // Rounding rule: only a remainder below 1% of face value may be written
    // off on close. A larger remainder must be spent or corrected first;
    // delete.php points users here with the same rule.
    if (!yamanPurchaseCardCanRoundClose($face,$balance)) throw new DomainException('لا يمكن إغلاق البطاقة لأن الرصيد المتبقي يبلغ 1% أو أكثر من قيمتها الاسمية.');

    // 5300/4900 are only needed when there is a balance to write off / a
    // deferred amount to release; default them to 0 so a missing optional
    // account cannot break a close that does not use it.
    $accounts = ['1400' => 0, '5300' => 0, '2400' => 0, '4900' => 0];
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

    // Clears both subledgers: Cr1400 for the full remaining balance (Dr5300
    // write-off) and Dr2400 for the full deferred remainder (Cr4900). The
    // deferred remainder is the proportional share not yet recognised during
    // consumption, so releasing it whole leaves 2400 at zero for this card.
    // Clear the card's whole 1400 subledger, not just the card balance:
    // consumption/edit history can leave 1400 holding more than balance.
    $netStmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN i.type='debit' THEN i.amount ELSE -i.amount END),0) FROM journal_entry_items i JOIN journal_entries e ON e.id=i.entry_id WHERE i.account_id=? AND e.source_id=? AND e.source_module IN ('purchase_card','purchase_card_edit','purchase_card_close','purchase_card_funding')");
    $netStmt->execute([$accounts['1400'],$cardId]);
    $net1400 = round((float)$netStmt->fetchColumn(),2);
    $writeoff = max($balance,$net1400);
    $lines = yamanBuildPurchaseCardCloseJournalLines($accounts['1400'],$accounts['5300'],$accounts['2400'],$accounts['4900'],$writeoff,$deferred);
    $entryId = null;
    if ($lines) {
        $entryId = create_journal_entry($db, date('Y-m-d'), 'إغلاق رصيد بطاقة شراء ' . (string)$card['card_number'] . ' ومعالجة المتبقي', $lines, 'purchase_card_close', $cardId, $userId);
    }

    $db->prepare('UPDATE purchase_cards SET balance=0, deferred_discount_remaining=0, closed_at=NOW(), rounding_writeoff_amount=?, deferred_release_amount=? WHERE id=?')
        ->execute([$writeoff, $deferred, $cardId]);
    $log = $db->prepare('INSERT INTO purchase_card_transactions (purchase_card_id,transaction_type,amount,balance_before,balance_after,reference_type,reference_id,description,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())');
    if ($balance > 0.009) $log->execute([$cardId,'rounding_close',$balance,$balance,0,'purchase_card_close',$entryId,'إقفال المتبقي التقريبي للبطاقة — قيد #' . $entryId,$userId]);
    if ($deferred > 0.009) $log->execute([$cardId,'deferred_release',$deferred,0,0,'purchase_card_close',$entryId,'تحرير الإيراد المؤجل المتبقي — قيد #' . $entryId,$userId]);

    $db->commit();
    $respond(true, 'تم إغلاق البطاقة وتسجيل معالجة المتبقي', 200, ['journal_entry_id'=>$entryId,'rounding_writeoff_amount'=>$balance,'deferred_release_amount'=>$deferred]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $status = $e instanceof DomainException ? 409 : ($e instanceof InvalidArgumentException ? 422 : 500);
    if ($status === 500) error_log('Purchase card close failed: ' . $e->getMessage());
    $respond(false, $status===500?'تعذر إغلاق البطاقة. تحقق من الحسابات ثم أعد المحاولة.':$e->getMessage(), $status);
}
