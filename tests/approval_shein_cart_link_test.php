<?php
require_once __DIR__ . '/../includes/approval_shein_basket.php';

function cart_link_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Real shared carts require the fetch.
cart_link_assert(yaman_shein_is_cart_url('https://onelink.shein.com/62/69xi7h00h4cb?shc=2_RF4OUFlR48A'), 'Onelink cart must be detected.');
cart_link_assert(yaman_shein_is_cart_url('https://m.shein.com/cart/share/landing?shc=abc'), 'Cart share landing must be detected.');
// Plain / product links are not carts: portal orders approve without a fetch.
cart_link_assert(!yaman_shein_is_cart_url('https://ar.shein.com/Some-Dress-p-123456.html'), 'SHEIN product link must not be treated as a cart.');
cart_link_assert(!yaman_shein_is_cart_url('https://m.shein.com/category/dresses'), 'SHEIN store link must not be treated as a cart.');
cart_link_assert(!yaman_shein_is_cart_url('https://example.com/product/1'), 'Plain link must not be treated as a cart.');
cart_link_assert(!yaman_shein_is_cart_url('فستان أحمر'), 'Free-text product name must not be treated as a cart.');
cart_link_assert(!yaman_shein_is_cart_url('http://onelink.shein.com/abc'), 'Non-HTTPS cart link must be rejected.');

cart_link_assert(yaman_approval_basket_link([['product_link' => 'https://ar.shein.com/x-p-1.html', 'additional_link' => '']]) === '', 'Approval with only a product link has no basket to fetch.');
cart_link_assert(yaman_approval_basket_link([['product_link' => 'https://example.com', 'additional_link' => 'https://onelink.shein.com/62/abc']]) === 'https://onelink.shein.com/62/abc', 'Approval cart link must be found in either link field.');

echo "Approval SHEIN cart-link detection checks passed.\n";
