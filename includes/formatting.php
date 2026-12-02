<?php
if (!function_exists('yaman_format_amount')) {
    function yaman_format_amount($amount, int $decimals = 2): string
    {
        return number_format((float)$amount, max(0, min(4, $decimals)), '.', ',');
    }
}
