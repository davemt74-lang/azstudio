<?php
declare(strict_types=1);
require_once __DIR__ . '/universal-header.php';
require_once __DIR__ . '/member-layout.php';

function az_shop_page_start(string $title, ?array $user, string $route, bool $workspace = false): void
{
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?= az_h($title) ?> · AZHottie</title><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/universal-header.css?v=1.18.1"><link rel="stylesheet" href="assets/member-layout.css?v=1.57.1"><link rel="stylesheet" href="assets/shop-store.css?v=1.75.0"></head><body class="azh-store-body" data-page="<?= az_h($route) ?>"><?php
    az_render_universal_header($route, $user);
    if ($workspace) az_render_member_layout_open($route, $user);
    ?><main class="azh-store-workspace" id="main-content"><?php
}
function az_shop_page_end(bool $workspace = false): void
{
    ?></main><?php if ($workspace) az_render_member_layout_close(); else az_render_universal_footer(); ?></body></html><?php
}
function az_shop_admin_navigation(string $route): void
{
    ?><nav class="azh-store-nav" aria-label="Shop administration"><?php foreach (['shop-admin.php' => 'Products', 'shop-categories.php' => 'Categories', 'shop-payments.php' => 'Stripe payments', 'shop-mail-admin.php'=>'Shop email', 'shop-coupons.php'=>'Coupons', 'shop-promotions.php'=>'Promotions', 'shop-review-admin.php'=>'Product reviews', 'commerce.php?tab=orders' => 'Orders & fulfillment','shop-cart-admin.php'=>'Cart payments', 'shop-homepage-editor.php' => 'Homepage design', 'site-settings.php' => 'Main page & footer', 'shop.php' => 'View shop'] as $href => $label): ?><a href="<?= az_h($href) ?>"<?= $route === $href ? ' aria-current="page"' : '' ?>><?= az_h($label) ?></a><?php endforeach; ?></nav><?php
}
function az_shop_form_hidden(string $action): void
{
    ?><input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>"><input type="hidden" name="requestToken" value="<?= az_h(az_id()) ?>"><input type="hidden" name="action" value="<?= az_h($action) ?>"><?php
}
function az_shop_price_input(mixed $value): int
{
    if (!is_string($value) || !preg_match('/\A([0-9]{1,7})(?:\.([0-9]{1,2}))?\z/D', trim($value), $parts)) throw new AzHttpError(400, 'Enter a dollar amount with at most two decimal places.', 'invalid_price');
    return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
}
function az_shop_product_form_payload(array $post): array
{
    $fulfillment = ['sku' => $post['sku'] ?? '', 'stockMode' => $post['stockMode'] ?? 'tracked',
        'shippingEnabled' => isset($post['shippingEnabled']), 'shippingRate' => $post['shippingRate'] ?? 'flat',
        'shippingFeeCents' => az_shop_price_input($post['shippingFeeDollars'] ?? '0'),
        'freeAboveCents' => az_shop_price_input($post['freeAboveDollars'] ?? '0'),
        'stockAdjustmentReason' => $post['stockAdjustmentReason'] ?? ''];
    foreach (['stockOnHand','stockRevision','lowStockThreshold','weightGrams','lengthMm','widthMm','heightMm','handlingDays'] as $key) {
        $fulfillment[$key] = az_integer($post[$key] ?? ($key === 'handlingDays' ? 3 : 0), 0, 100000000, $key);
    }
    return ['id' => $post['id'] ?? '', 'revision' => az_integer($post['revision'] ?? 0, 0, PHP_INT_MAX, 'Product revision'),
        'title' => $post['title'] ?? '', 'description' => $post['description'] ?? '', 'priceCents' => az_shop_price_input($post['priceDollars'] ?? ''),
        'checkoutMode' => $post['checkoutMode'] ?? 'stripe', 'checkoutUrl' => $post['checkoutUrl'] ?? '', 'state' => $post['state'] ?? 'draft',
        'commissionBps' => az_shop_price_input($post['commissionPercent'] ?? '0'), 'fulfillmentSettings' => $fulfillment,
        'category' => $post['category'] ?? 'other', 'tagline' => $post['tagline'] ?? '', 'featured' => isset($post['featured']),
        'catalogRevision' => az_integer($post['catalogRevision'] ?? 0, 0, PHP_INT_MAX, 'Catalog revision'), 'requestToken' => $post['requestToken'] ?? '']
        + (array_key_exists('badges', $post) ? ['badges' => az_shop_badge_config($post['badges'])] : []);
}
