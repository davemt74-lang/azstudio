<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php'; require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/shop-variant-view.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$path = az_shop_auth_return('shop-checkout.php?' . http_build_query($_GET));
$user = az_current_user();
if (!$user) az_redirect('login.php?return=' . rawurlencode($path ?: 'shop-orders.php'));
$error = ''; $product = null;
$selected = ''; $printEdition = ''; $digitalEdition='';
try {
    $id = az_text($_GET['id'] ?? '', 32, 'Product');
    $quantity = az_integer($_GET['quantity'] ?? 1, 1, 10, 'Quantity');
    $product = az_shop_product_available($id);
    $expected = az_print_expected_edition($_GET['printEdition'] ?? '');
    if ($expected !== '' && !az_print_product_matches_edition($product, $expected)) az_print_edition_changed();
    $printEdition = az_print_product_edition_id($product);
    $digitalEdition=$product['digitalEdition']??'';
    $expectedDigital=az_digital_expected_edition($_GET['digitalEdition']??'');
    if ($expectedDigital!==''&&$expectedDigital!==$digitalEdition) az_digital_changed();
    if ($digitalEdition!=='') {
        if ($quantity!==1||!empty($_GET['variantId'])) throw new AzHttpError(400,'Personalize one greeting at a time.','digital_quantity');
        $quantity=1;
    }
    $defaultImage = $product['images'][0] ?? null;
    $selected = az_text($_GET['variantId'] ?? '', 32, 'Product option');
    if ($selected !== '') $product = az_variant_cart_product($product, $selected);
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
az_shop_page_start('Checkout', $user, 'shop');
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0"><p><a href="shop.php">Back to shop</a> · <a href="shop-orders.php">My orders</a></p><h1>Checkout.</h1>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php else: ?>
<?php if (isset($_GET['cancelled'])): ?><p class="azh-store-note" role="status">Checkout was cancelled. No payment is confirmed. You can start a new checkout below.</p><?php endif; ?>
<article class="azh-store-checkout" data-variant-checkout>
<div><?php if ($product['images']): ?><img data-variant-checkout-photo src="<?= az_h($product['images'][0]['src']) ?>" alt="<?= az_h($product['images'][0]['alt']) ?>" data-default-src="<?= az_h($defaultImage['src']) ?>" data-default-alt="<?= az_h($defaultImage['alt']) ?>"><?php endif; ?></div>
<section class="azh-store-panel"><p><?= az_h($product['categoryLabel']) ?></p><h2 data-variant-title><?= az_h($product['title']) ?></h2><p><?= az_h($product['tagline']) ?></p><div data-variant-sale><?php az_sale_badge($product); ?></div><p><strong data-variant-price><?=!empty($product['priceFrom'])?'From ':''?>$<?= number_format($product['priceCents'] / 100, 2) ?> USD each</strong></p><p>Checking out as <?= az_h($user['name']) ?>.</p>
<?php az_render_card_campaign_notice($product); ?>
<?php if (!$product['fulfillment']['inStock']): ?><p class="azh-store-note">This product is currently out of stock.</p>
<?php elseif ($product['stripeReady']): ?>
<?php if ($product['fulfillment']['shippingEnabled']): ?><p>US shipping · <?= $product['fulfillment']['shippingRate'] === 'free' ? 'Free shipping' : ($product['fulfillment']['shippingRate'] === 'carrier' ? 'Choose a carrier rate before payment' : '$' . number_format($product['fulfillment']['shippingFeeCents'] / 100, 2)) ?> · <?= (int)$product['fulfillment']['handlingDays'] ?>-day handling.</p><?php endif; ?>
<form data-stripe-checkout data-csrf="<?= az_h(az_csrf_token()) ?>" data-product-id="<?= az_h($product['id']) ?>" data-product-title="<?= az_h($product['title']) ?>" data-price-cents="<?= (int)$product['priceCents'] ?>" data-shipping-mode="<?= az_h($product['fulfillment']['shippingRate']) ?>" data-quantity="<?= $quantity ?>"<?= $printEdition !== '' ? ' data-print-edition="' . az_h($printEdition) . '"' : '' ?><?= $digitalEdition !== '' ? ' data-digital-edition="' . az_h($digitalEdition) . '"' : '' ?><?php foreach (['channel' => 'channel','videoId' => 'video-id','promotionId' => 'promotion-id','roomId' => 'room-id'] as $key => $attribute): ?> data-<?= $attribute ?>="<?= az_h(is_string($_GET[$key] ?? null) ? $_GET[$key] : ($key === 'channel' ? 'shop' : '')) ?>"<?php endforeach; ?>>
<?php if(!empty($product['hasVariants']))az_variant_select($product,$selected); ?>
<?php if ($digitalEdition!==''): ?>
<?php require_once __DIR__.'/includes/creative-digital-view.php'; az_digital_personalization_fields(); ?>
<p class="azh-store-note">One personalized greeting. No delivery address or print job. Once payment is confirmed, open My digital cards to edit or share it.</p>
<?php else: ?><label>Quantity<input type="number" name="quantity" min="1" max="<?= $product['fulfillment']['available'] === null ? 10 : min(10, (int)$product['fulfillment']['available']) ?>" value="<?= $quantity ?>" required></label><?php endif; ?>
<label>Coupon code (optional)<input name="couponCode" maxlength="32" autocomplete="off"></label><button class="azh-store-button" type="button" data-coupon-preview>Apply coupon</button><p data-coupon-status role="status" aria-live="polite"></p>
<button class="azh-commerce-cta" type="submit">Continue to Stripe</button><p data-checkout-status role="status" aria-live="polite"></p></form><p><?= $digitalEdition!==''?'Review tax and the final total securely on Stripe before paying.':'Review shipping, tax and the final total securely on Stripe before paying.' ?></p>
<?php elseif ($product['checkoutMode'] === 'external' && $product['checkoutUrl']): ?>
<p>Payment for this product is handled by its seller.</p><a class="azh-store-button azh-store-button-primary" href="<?= az_h($product['checkoutUrl']) ?>" rel="noopener noreferrer external nofollow">Continue to seller checkout</a>
<?php else: ?><p class="azh-store-note">Online payments are temporarily unavailable. Please check back soon.</p><?php endif; ?>
<?php if ($product['localEnabled'] && $product['fulfillment']['inStock']): ?><button class="azh-store-button" type="button" data-local-order data-local-enabled="1" data-product-id="<?= az_h($product['id']) ?>" data-product-title="<?= az_h($product['title']) ?>" data-price-cents="<?= (int)$product['priceCents'] ?>"<?= $printEdition !== '' ? ' data-print-edition="' . az_h($printEdition) . '"' : '' ?> data-channel="shop" data-csrf="<?= az_h(az_csrf_token()) ?>">Cash pickup / delivery</button><?php endif; ?>
<p><a href="<?= az_h('shop-product.php?id=' . $product['id'] . ($selected !== '' ? '&variantId=' . $selected : '') . ($printEdition !== '' ? '&printEdition=' . $printEdition : '') . ($digitalEdition!==''?'&digitalEdition='.$digitalEdition:'')) ?>">Product details</a></p></section></article>
<?php endif; ?>
<link rel="stylesheet" href="assets/creative-digital.css?v=1.80.0"><link rel="stylesheet" href="assets/commerce-shipping-checkout.css?v=1.35.0"><link rel="stylesheet" href="assets/commerce-local.css?v=1.32.0"><script type="module" src="assets/commerce-checkout.js?v=1.80.0"></script><script type="module" src="assets/commerce-shipping-checkout.js?v=1.35.0"></script><script type="module" src="assets/commerce-local.js?v=1.78.0"></script>
<?php if (!$error && !empty($product['hasVariants'])): ?><script type="module" src="assets/shop-product-options.js?v=1.70.0"></script><?php endif; ?>
<script type="module" src="assets/shop-coupons.js?v=1.69.0"></script><?php az_shop_page_end(); ?>
