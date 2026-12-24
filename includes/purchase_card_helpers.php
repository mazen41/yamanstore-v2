<?php

require_once __DIR__ . '/account_helpers.php';

/**
 * Ensure the deferred purchase-card reward liability account (2400) and
 * supporting purchase_cards columns exist. Returns the liability account ID.
 */
function yamanEnsurePurchaseCardDeferredSchema(PDO $db): int
{
    static $cachedAccountId = null;
    static $schemaChecked = false;

    if (!$schemaChecked) {
        $cols = $db->query("SHOW COLUMNS FROM purchase_cards")->fetchAll(PDO::FETCH_COLUMN);
        $alters = [];
        if (!in_array('purchase_fee', $cols, true)) {
            $alters[] = "ADD COLUMN purchase_fee DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER card_purchase_amount";
        }
        if (!in_array('paying_account_id', $cols, true)) {
            $alters[] = "ADD COLUMN paying_account_id INT NULL AFTER purchase_fee";
        }
        if (!in_array('deferred_discount_initial', $cols, true)) {
            $alters[] = "ADD COLUMN deferred_discount_initial DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER balance";
        }
        if (!in_array('deferred_discount_remaining', $cols, true)) {
            $alters[] = "ADD COLUMN deferred_discount_remaining DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER deferred_discount_initial";
        }
        if (!in_array('closed_at', $cols, true)) {
            $alters[] = "ADD COLUMN closed_at DATETIME NULL AFTER deferred_discount_remaining";
        }
        if (!in_array('rounding_writeoff_amount', $cols, true)) {
            $alters[] = "ADD COLUMN rounding_writeoff_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER closed_at";
        }
        if (!in_array('original_face_value', $cols, true)) {
            $alters[] = "ADD COLUMN original_face_value DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER initial_balance";
        }
        if (!in_array('deferred_release_amount', $cols, true)) {
            $alters[] = "ADD COLUMN deferred_release_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER rounding_writeoff_amount";
        }
        if ($alters) {
            $db->exec("ALTER TABLE purchase_cards " . implode(', ', $alters));
        }
        // Backfill original nominal value for cards created before the column
        // existed (initial_balance may since have been edited down).
        $db->exec("UPDATE purchase_cards SET original_face_value = GREATEST(initial_balance, card_purchase_amount + deferred_discount_initial) WHERE original_face_value <= 0");
        $schemaChecked = true;
    }

    if ($cachedAccountId !== null) {
        return $cachedAccountId;
    }

    $stmt = $db->prepare("SELECT id FROM accounts WHERE code = '2400' AND type = 'liability' AND is_active = 1 LIMIT 1");
    $stmt->execute();
    $accountId = (int)$stmt->fetchColumn();

    if ($accountId <= 0) {
        $nameStmt = $db->prepare("SELECT id FROM accounts WHERE name = ? AND type = 'liability' AND is_active = 1 LIMIT 1");
        $nameStmt->execute(['إيرادات مؤجلة - مكافآت بطاقات الشراء']);
        $accountId = (int)$nameStmt->fetchColumn();
    }

    if ($accountId <= 0) {
        // Deferred card rewards are YER amounts; tag the account YER explicitly
        // (the column default tagged it SAR on staging).
        $insert = $db->prepare("INSERT INTO accounts (code, name, type, parent_id, is_active, currency, created_at) VALUES (?, ?, 'liability', NULL, 1, 'YER', NOW())");
        $insert->execute(['2400', 'إيرادات مؤجلة - مكافآت بطاقات الشراء']);
        $accountId = (int)$db->lastInsertId();
    }

    if ($accountId <= 0) {
        throw new RuntimeException('تعذر تهيئة حساب إيرادات مؤجلة - مكافآت بطاقات الشراء (2400).');
    }

    $cachedAccountId = $accountId;
    return $cachedAccountId;
}

/**
 * Return active cash and bank chart accounts (1000, 12xx) with current ledger balances.
 */
function yamanGetCashAndBankAccountsForSelect(PDO $db): array
{
    $all = getAccountsForSelect($db);
    return array_values(array_filter($all, static function (array $account): bool {
        if (($account['type'] ?? '') !== 'asset') {
            return false;
        }
        $code = normalizeArabicDigits((string)($account['code'] ?? ''));
        return $code === '1000' || strpos($code, '12') === 0;
    }));
}

/**
 * Build balanced journal entry lines when purchasing a purchase card.
 */
function yamanBuildPurchaseCardCreateJournalLines(
    int $assetId,
    int $payingAccountId,
    int $feeAccountId,
    int $deferredAccountId,
    float $faceValue,
    float $pricePaid,
    float $fee
): array {
    $faceValue = round(max(0.0, $faceValue), 2);
    $pricePaid = round(max(0.0, $pricePaid), 2);
    $fee = round(max(0.0, $fee), 2);
    $totalPaid = round($pricePaid + $fee, 2);
    $deferredAmount = round(max(0.0, $faceValue - $pricePaid), 2);
    $excessPaid = round(max(0.0, $pricePaid - $faceValue), 2);
    $totalFeeDebit = round($fee + $excessPaid, 2);

    $lines = [];
    if ($faceValue > 0) {
        $lines[] = ['account_id' => $assetId, 'type' => 'debit', 'amount' => $faceValue];
    }
    if ($totalFeeDebit > 0) {
        $lines[] = ['account_id' => $feeAccountId, 'type' => 'debit', 'amount' => $totalFeeDebit];
    }
    if ($totalPaid > 0) {
        $lines[] = ['account_id' => $payingAccountId, 'type' => 'credit', 'amount' => $totalPaid];
    }
    if ($deferredAmount > 0) {
        $lines[] = ['account_id' => $deferredAccountId, 'type' => 'credit', 'amount' => $deferredAmount];
    }
    return $lines;
}

/**
 * Rounding-close rule: a card may be closed/write-off only while its
 * remaining balance is below 1% of face value. At 1% or more the remainder
 * is real money and must be spent or corrected, not written off.
 */
/**
 * Original nominal (face) value of a card, immune to later edits of the
 * available-balance field. Falls back to purchase price + initial deferred
 * discount, which reconstructs face value for pre-column cards.
 */
function yamanPurchaseCardOriginalFace(array $card): float
{
    return round(max(
        (float)($card['original_face_value'] ?? 0),
        (float)($card['initial_balance'] ?? 0),
        (float)($card['card_purchase_amount'] ?? 0) + (float)($card['deferred_discount_initial'] ?? 0)
    ), 2);
}

/** Never used: nothing spent, so it may be deleted outright (creation reversed). */
function yamanPurchaseCardNeverUsed(array $card): bool
{
    return (float)($card['purchase_amount'] ?? 0) <= 0.009 && empty($card['closed_at']);
}

function yamanPurchaseCardCanRoundClose(float $faceValue, float $balance): bool
{
    $faceValue=round($faceValue,2);
    $balance=round($balance,2);
    return $faceValue>0 && $balance>=-0.009 && $balance<round($faceValue*0.01,2)-0.001;
}

/**
 * Close entry clearing both purchase-card subledgers for one card:
 *   Dr5300 / Cr1400  full remaining balance written off (1400 -> 0 for card)
 *   Dr2400 / Cr4900  full deferred remainder released   (2400 -> 0 for card)
 * Deferred income is recognised proportionally as the card is consumed
 * (yamanCalculateDeferredDiscountRecognition), so deferred_discount_remaining
 * is already the proportional share tied to the unspent balance; releasing
 * that whole remainder on close is what brings 2400 to zero. Net P&L effect
 * is deferred - balance. A purchase fee (legacy fee cards) was expensed to
 * 5300 at purchase time and is not part of balance/deferred, so closing a
 * fee card needs no extra line. Either leg is omitted when its amount is 0.
 */
function yamanBuildPurchaseCardCloseJournalLines(int $assetId, int $expenseId, int $deferredLiabilityId, int $revenueId, float $balance, float $deferred): array
{
    $balance=round(max(0.0,$balance),2);
    $deferred=round(max(0.0,$deferred),2);
    $lines=[];
    if($balance>0.009){
        $lines[]=['account_id'=>$expenseId,'type'=>'debit','amount'=>$balance];
        $lines[]=['account_id'=>$assetId,'type'=>'credit','amount'=>$balance];
    }
    if($deferred>0.009){
        $lines[]=['account_id'=>$deferredLiabilityId,'type'=>'debit','amount'=>$deferred];
        $lines[]=['account_id'=>$revenueId,'type'=>'credit','amount'=>$deferred];
    }
    return $lines;
}

/**
 * Calculate the deferred supplier discount to recognize when a purchase card
 * is consumed in a basket payment.
 */
function yamanCalculateDeferredDiscountRecognition(
    float $amountSpent,
    float $originalFaceValue,
    float $deferredInitial,
    float $deferredRemaining,
    float $newBalance
): float {
    if ($amountSpent <= 0 || $originalFaceValue <= 0 || $deferredInitial <= 0 || $deferredRemaining <= 0) {
        return 0.0;
    }
    $deferredRemaining = round($deferredRemaining, 2);
    if ($newBalance <= 0.009) {
        return $deferredRemaining;
    }
    $proportional = round(($amountSpent / $originalFaceValue) * $deferredInitial, 2);
    return min($deferredRemaining, max(0.0, $proportional));
}

/**
 * Journal lines for editing a card's available balance (and/or purchase
 * price) so 1400/2400 move with the card. Asset delta mirrors balance
 * delta; deferred remainder rescales proportionally to the new balance;
 * the plug is write-off expense 5300 (loss) or revenue 4900 (gain);
 * a purchase-price change settles against the paying account.
 * Returns [lines, newDeferredRemaining].
 */
function yamanBuildPurchaseCardEditAdjustmentLines(array $accounts, float $oldBalance, float $newBalance, float $oldDeferred, float $oldPrice, float $newPrice): array
{
    $oldBalance=round($oldBalance,2); $newBalance=round($newBalance,2); $oldDeferred=round(max(0.0,$oldDeferred),2);
    $newDeferred = $oldBalance>0.009 ? round($oldDeferred * max(0.0,$newBalance) / $oldBalance, 2) : 0.0;
    if ($newBalance<=0.009) $newDeferred=0.0;
    $assetDelta=round($newBalance-$oldBalance,2);
    $deferredDelta=round($newDeferred-$oldDeferred,2); // + = more liability (credit)
    $priceDelta=round($newPrice-$oldPrice,2);          // + = paid more (credit paying)
    $lines=[];
    if (abs($assetDelta)>0.009) $lines[]=['account_id'=>$accounts['1400'],'type'=>$assetDelta>0?'debit':'credit','amount'=>abs($assetDelta)];
    if (abs($deferredDelta)>0.009) $lines[]=['account_id'=>$accounts['2400'],'type'=>$deferredDelta>0?'credit':'debit','amount'=>abs($deferredDelta)];
    if (abs($priceDelta)>0.009 && !empty($accounts['paying'])) $lines[]=['account_id'=>$accounts['paying'],'type'=>$priceDelta>0?'credit':'debit','amount'=>abs($priceDelta)];
    $net=0.0; foreach($lines as $l) $net += $l['type']==='debit' ? $l['amount'] : -$l['amount'];
    $net=round($net,2);
    if ($net>0.009) $lines[]=['account_id'=>$accounts['4900'],'type'=>'credit','amount'=>$net];
    elseif ($net<-0.009) $lines[]=['account_id'=>$accounts['5300'],'type'=>'debit','amount'=>abs($net)];
    return [$lines,$newDeferred];
}
