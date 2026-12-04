<?php
/** Read-only SHEIN cart row renderer shared by the customer portal and review pages. */
function yaman_shein_card_escape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function yaman_shein_card_discount_percent(float $current, float $original): int
{
    if ($original <= 0 || $current >= $original) return 0;
    return (int)round((($original - $current) / $original) * 100);
}

function yaman_shein_render_readonly_card(array $item, bool $showPrices = true): string
{
    $title = trim((string)($item['shein_product_name'] ?? $item['product_name'] ?? $item['title'] ?? ''));
    $sku = trim((string)($item['shein_sku'] ?? $item['sku'] ?? ''));
    $image = trim((string)($item['shein_image_url'] ?? $item['image_url'] ?? ''));
    $host = strtolower((string)parse_url($image, PHP_URL_HOST));
    $isSheinImage = parse_url($image, PHP_URL_SCHEME) === 'https' && in_array($host, ['img.ltwebstatic.com', 'img.shein.com'], true);
    $isLocalOrderImage = str_starts_with(ltrim($image, '/'), 'uploads/orders/images/') && !str_contains($image, '..') && !str_contains($image, "\0");
    if (!$isSheinImage && !$isLocalOrderImage) $image = '';
    elseif ($isLocalOrderImage) $image = '/' . ltrim($image, '/');
    $seller = trim((string)($item['shein_store_name'] ?? $item['seller_name'] ?? ''));
    $variant = trim((string)($item['shein_details'] ?? $item['attributes'] ?? ''));
    if ($variant === '') {
        $variant = trim(implode(' / ', array_filter([
            trim((string)($item['shein_color'] ?? $item['color'] ?? '')),
            trim((string)($item['shein_size'] ?? $item['size'] ?? '')),
        ], static fn($part) => $part !== '')));
    }
    $note = trim((string)($item['shein_short_note'] ?? $item['short_note'] ?? ''));
    $quantity = max(1, (int)($item['item_count'] ?? $item['quantity'] ?? 1));
    $hasSarPrice = (isset($item['unit_price_sar']) && $item['unit_price_sar'] !== null) || (isset($item['price_sar']) && (float)$item['price_sar'] > 0);
    $current = isset($item['unit_price_sar']) ? (float)$item['unit_price_sar'] : (float)($item['price_sar'] ?? 0);
    $original = isset($item['shein_original_unit_price_sar']) ? (float)$item['shein_original_unit_price_sar'] : (float)($item['original_unit_price_sar'] ?? $current);
    $unitYer = (float)($item['unit_price'] ?? $item['unit_price_yer'] ?? 0);
    $lineYer = isset($item['total']) ? (float)$item['total'] : (isset($item['total_price']) ? (float)$item['total_price'] : $unitYer * $quantity);
    $discount = yaman_shein_card_discount_percent($current, $original);

    ob_start();
    ?>
    <article class="shein-cart-card<?= $image === '' ? ' shein-cart-card-no-image' : '' ?>" dir="rtl">
        <?php if ($image !== ''): ?><img class="shein-cart-image" src="<?= yaman_shein_card_escape($image) ?>" alt="<?= yaman_shein_card_escape($title) ?>" loading="eager"><?php endif; ?>
        <div class="shein-cart-content">
            <?php if ($title !== ''): ?><h4 class="shein-cart-title" title="<?= yaman_shein_card_escape($title) ?>"><?= yaman_shein_card_escape($title) ?></h4><?php endif; ?>
            <?php if ($seller !== ''): ?><div class="shein-cart-seller"><i class="fas fa-store shein-cart-store-icon" aria-hidden="true"></i><?= yaman_shein_card_escape($seller) ?></div><?php endif; ?>
            <?php if ($variant !== ''): ?><div class="shein-cart-variant"><?= yaman_shein_card_escape($variant) ?></div><?php endif; ?>
            <?php if ($note !== ''): ?><div class="shein-cart-note"><?= yaman_shein_card_escape($note) ?></div><?php endif; ?>
            <?php if ($showPrices): ?><div class="shein-cart-price-line">
                <?php if ($hasSarPrice): ?>
                    <strong class="shein-cart-current-price"><?= number_format($current, 2, '.', ',') ?> <span>SAR</span></strong>
                    <?php if ($original > $current): ?><s class="shein-cart-original-price"><?= number_format($original, 2, '.', ',') ?> SAR</s><?php endif; ?>
                    <?php if ($discount > 0): ?><span class="shein-cart-discount">−<?= $discount ?>%</span><?php endif; ?>
                <?php else: ?>
                    <strong class="shein-cart-current-price"><?= number_format($unitYer, 2, '.', ',') ?> <span>YER</span></strong>
                <?php endif; ?>
            </div>
            <div class="shein-cart-yer-line"><?= number_format($lineYer, 2, '.', ',') ?> YER</div><?php endif; ?>
            <?php if ($sku !== ''): ?><div class="shein-cart-sku text-xs font-mono text-gray-500" dir="ltr">SKU: <?= yaman_shein_card_escape($sku) ?></div><?php endif; ?>
            <div class="shein-cart-readonly-quantity" aria-label="الكمية <?= $quantity ?>">
                <span class="shein-cart-readonly-chevron" aria-hidden="true">⌄</span><span><?= $quantity ?></span>
            </div>
        </div>
    </article>
    <?php
    return (string)ob_get_clean();
}
