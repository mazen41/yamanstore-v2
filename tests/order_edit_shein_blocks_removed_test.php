<?php
// Edit page: تعديل SHEIN input, رابط سلة SHEIN import form, saved exchange
// rate block and account discount/checkout block are gone, and the save path
// no longer reads a cart import token or rewrites the stored exchange rate.
// Existing DB values (rate/discount/checkout) are preserved untouched.
$src = file_get_contents(__DIR__ . '/../modules/orders/edit.php');
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail) {
    echo ($ok ? "PASS" : "FAIL") . " $label\n";
    if (!$ok) $fail++;
};
foreach (['تعديل SHEIN', 'shein_adjustment_preview', 'shein_cart_import_form',
          'shein_cart_import.js', 'سعر الصرف المحفوظ', 'account discount',
          'app checkout total', 'shein_cart_import_token', 'editImport',
          'EDIT_SHEIN_APP_TOTAL_YER'] as $gone) {
    $check(!str_contains($src, $gone), "absent: $gone");
}
$check(!preg_match('/shein_exchange_rate_sar_yer\s*=\s*COALESCE/', $src), 'save does not rewrite stored exchange rate');
$check(str_contains($src, 'shein-cart-card'), 'SKU line cards still render');
$check(str_contains($src, 'preserve_financial_values'), 'totals preservation path intact');
exit($fail ? 1 : 0);
