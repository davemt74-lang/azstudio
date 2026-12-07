<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/universal-header.php';
require_once __DIR__.'/includes/shop-store-view.php';require_once __DIR__.'/includes/shop-variant-view.php';
require_once __DIR__.'/includes/shop-wishlist-view.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
$id=is_string($_GET['id']??null)?$_GET['id']:'';$user=az_is_installed()?az_current_user():null;
$home=az_shop_homepage_public();$p=null;$products=[];$editionChanged=false;
try {
    if(az_is_installed()) $p=az_shop_product_available($id);
    if ($p && array_key_exists('printEdition', $_GET)) {
        $expectedEdition = $_GET['printEdition'];
        if (!is_string($expectedEdition) || !az_valid_id($expectedEdition)) $p = null;
        elseif (!az_print_product_matches_edition($p, $expectedEdition)) {
            $editionChanged = true;
            $p = null;
        }
    }
    if ($p && array_key_exists('digitalEdition',$_GET) && ($_GET['digitalEdition']!==($p['digitalEdition']??null))) {
        $editionChanged=true;$p=null;
    }
    if($p){az_card_campaign_remember_source($p,$_GET,$user);$products=az_shop_store_page($home,['category'=>$p['category']])['products'];}
}catch(AzHttpError $error){$p=null;}
if(!$p){http_response_code($editionChanged ? 409 : 404);}
$digitalEdition=$p['digitalEdition']??'';
$printView = !empty($p['creativeCard']['print']) || $digitalEdition!=='';
$printEdition = az_print_product_edition_id($p ?? []);
$selectedVariant = '';
$requestedVariant = $_GET['variantId'] ?? '';
if (!empty($p['hasVariants']) && is_string($requestedVariant) && az_valid_id($requestedVariant)
    && in_array($requestedVariant, array_column(az_variant_rows($p['id'], true), 'id'), true)) {
    $selectedVariant = $requestedVariant;
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#fffafc">
<title><?= $p?az_h($p['title']).' · ':'' ?>Shop · AZHottie</title><link rel="icon" href="assets/favicon.svg"><link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="assets/universal-header.css?v=1.18.1"><link rel="stylesheet" href="assets/commerce.css?v=1.36.0">
<link rel="stylesheet" href="assets/commerce-local.css?v=1.32.0"><link rel="stylesheet" href="assets/commerce-shipping-checkout.css?v=1.35.0"><link rel="stylesheet" href="assets/shop-store.css?v=1.69.0"><link rel="stylesheet" href="assets/shop-v156.css?v=1.73.0"><link rel="stylesheet" href="assets/shop-v157.css?v=1.73.0">
<link rel="stylesheet" href="assets/shop-product-options.css?v=1.70.0"><link rel="stylesheet" href="assets/shop-wishlists.css?v=1.70.0"><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0"></head>
<body data-page="shop" data-local-csrf="<?= az_h(az_csrf_token()) ?>"><?php az_render_universal_header('shop',$user); ?>
<main class="azh-commerce azh-commerce-public azh-shop" id="azh-shop"><p class="azh-shop-crumb"><a href="shop.php">← All products</a></p>
<?php if(!$p): ?><section class="azh-shop-empty">
  <?php if ($editionChanged): ?><h1>This card edition has changed</h1><p>The Shop listing no longer matches the card you saw. Review the current edition before purchasing.</p><p><a href="shop-product.php?id=<?= az_h($id) ?>">View current listing</a></p>
  <?php else: ?><h1>Product unavailable</h1><p>This product may have been removed or is no longer available for purchase.</p><?php endif; ?>
  <a href="shop.php">Return to shop</a></section>
<?php else: ?><article class="azh-shop-detail" data-variant-product>
  <div class="azh-shop-gallery" data-shop-gallery>
    <?php if ($printView): ?>
      <iframe class="azh-shop-print-frame" data-gallery-print-view
        title="<?= az_h('3D preview of ' . $p['title']) ?>" src="<?= az_h(az_url($p['creativeCard']['url'] . '&embed=1')) ?>"></iframe>
    <?php endif; ?>
    <?php if (!$printView || count($p['images']) > 1): ?>
    <div class="azh-shop-gallery-main" data-gallery-photo-view<?= $printView ? ' hidden' : '' ?>>
    <?php if($p['images']): ?><img id="azh-shop-current-image" src="<?= az_h($p['images'][0]['src']) ?>" alt="<?= az_h($p['images'][0]['alt']) ?>">
    <?php else: ?><div class="azh-shop-card-placeholder" role="img" aria-label="No product photo yet"><span aria-hidden="true">✳</span><small>AZHOTTIE</small></div><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if(count($p['images'])>1): ?><div class="azh-shop-thumbnails" aria-label="Product photos">
    <?php if ($printView): ?><button type="button" data-gallery-print aria-pressed="true">3D view</button><?php endif; ?>
    <?php foreach($p['images'] as $i=>$image): ?><button type="button" data-gallery-src="<?= az_h($image['src']) ?>" data-gallery-alt="<?= az_h($image['alt']) ?>" aria-label="View product photo <?= $i+1 ?>" aria-pressed="<?= !$printView&&$i===0?'true':'false' ?>"><img loading="lazy" src="<?= az_h($image['src']) ?>" alt=""></button><?php endforeach; ?>
    </div><?php endif; ?>
  </div>
  <div class="azh-shop-detail-copy">
    <p class="azh-shop-card-kicker"><a href="shop.php?category=<?=az_h($p['category'])?>#shop-browse"><?= az_h($p['categoryLabel']) ?></a> / AZHOTTIE</p>
    <h1><?= az_h($p['title']) ?></h1>
    <?php if (!empty($p['creativeCard'])): ?><p><a class="azh-store-button" href="<?= az_h(az_url($p['creativeCard']['url'])) ?>"><?= $printView ? 'Open full card preview' : 'Preview card in flat or 3D view' ?></a></p><?php endif; ?>
    <?php if($p['tagline']): ?><p class="azh-shop-detail-tagline"><?= az_h($p['tagline']) ?></p><?php endif; ?>
    <?php if($digitalEdition!==''): ?><p class="azh-store-note">Digital greeting · Personalize a message and share your own private, animated card link after verified payment. No printing or shipping.</p><?php endif; ?>
    <p class="azh-shop-detail-description"><?= nl2br(az_h($p['description'])) ?></p>
    <?php az_render_card_campaign_notice($p); ?>
    <?php if($p['recommendation']): ?><p class="azh-shop-creator">Featured by <?= az_h($p['recommendation']['credit']) ?> · <a href="<?= az_h($p['recommendation']['url']) ?>">Watch the creator video ↗</a></p><?php endif; ?>
    <?php if($p['bundleContents']): ?><section class="azh-shop-bundle"><h2>In this curated bundle</h2><ul><?php foreach($p['bundleContents'] as $part): ?><li><a href="<?= az_h($part['url']) ?>"><?= az_h($part['title']) ?></a></li><?php endforeach; ?></ul><small>This is one separately priced/stocked SKU. Component inventory is not reserved at checkout.</small></section><?php endif; ?>
    <div class="azh-commerce-card azh-shop-detail-checkout">
<div class="azh-commerce-card-footer azh-shop-card-footer">
<div data-variant-sale><?php az_sale_badge($p); ?></div><strong data-variant-price><?=!empty($p['priceFrom'])?'From ':''?>$<?= az_h(number_format($p['priceCents']/100,2)) ?> USD</strong>
<div class="azh-shipping-product-summary">
<?php if(!$p['fulfillment']['inStock']): ?>
<p>Out of stock · Checkout paused</p>
<?php elseif(empty($p['hasVariants']) && $p['fulfillment']['stockMode']==='made_to_order'): ?>
<p>Made to order · <?= (int)$p['fulfillment']['handlingDays'] ?>-day handling</p>
<?php elseif($p['fulfillment']['lowStock']): ?>
<p>Only <?= (int)$p['fulfillment']['available'] ?> left</p>
<?php endif; ?>
<?php if($p['fulfillment']['shippingEnabled']): ?>
<p>US shipping · <?php if($p['fulfillment']['shippingRate']==='carrier'): ?><?= $p['fulfillment']['carrierCheckoutAvailable']?'Live carrier rates at checkout':'Carrier rate checkout temporarily unavailable' ?><?php elseif($p['fulfillment']['shippingRate']==='free'): ?>Free<?php else: ?>$<?= az_h(number_format($p['fulfillment']['shippingFeeCents']/100,2)) ?><?php endif; ?>
<?php if($p['fulfillment']['shippingRate']==='flat' && $p['fulfillment']['freeAboveCents']>0): ?> · Free over $<?= az_h(number_format($p['fulfillment']['freeAboveCents']/100,2)) ?><?php endif; ?>
 · <?= (int)$p['fulfillment']['handlingDays'] ?>-day handling</p>
<?php endif; ?>
</div>
<?php if(!empty($p['hasVariants']))az_variant_add_form($p,$selectedVariant);else az_cart_add_form($p); ?>
<?php if($p['fulfillment']['inStock'] && ($p['stripeReady'] || $p['checkoutUrl'])): ?>
<a class="azh-commerce-cta"<?= !empty($p['hasVariants']) ? ' data-variant-checkout-link' : '' ?> href="<?= az_h(az_shop_checkout_path(['productId' => $p['id'], 'variantId' => $selectedVariant, 'printEdition' => $printEdition, 'digitalEdition'=>$digitalEdition])) ?>"><?= $digitalEdition!=='' ? 'Personalize digital card' : ($user ? 'Checkout' : 'Sign in to checkout') ?></a>
<?php elseif($p['fulfillment']['inStock']): ?><p>Online payments are temporarily unavailable.</p><?php endif; ?>
<?php if($p['localEnabled'] && $p['fulfillment']['inStock']): ?><button type="button" class="azh-commerce-cta azh-local-checkout-button"
data-local-order data-local-enabled="1" data-product-id="<?= az_h($p['id']) ?>"
data-product-title="<?= az_h($p['title']) ?>" data-price-cents="<?= (int)$p['priceCents'] ?>"
<?= $printEdition !== '' ? 'data-print-edition="' . az_h($printEdition) . '"' : '' ?>
data-channel="shop" data-csrf="<?= az_h(az_csrf_token()) ?>">Pay with cash · Pickup / Delivery</button><?php endif; ?>
<?php az_render_wishlist_save_buttons($p,$user,true,$selectedVariant); ?>
</div></div></div></article>
<?php $related=array_values(array_filter($products,static fn($candidate)=>$candidate['id']!==$p['id'] && $candidate['category']===$p['category'])); ?>
<?php if($related): ?><section class="azh-shop-related"><h2>More from <?= az_h($p['categoryLabel']) ?></h2><div class="azh-shop-related-grid">
<?php foreach(array_slice($related,0,4) as $item): ?><a href="shop-product.php?id=<?= az_h($item['id']) ?>">
<?php if($item['images']): ?><img src="<?= az_h($item['images'][0]['src']) ?>" alt="<?= az_h($item['images'][0]['alt']) ?>" loading="lazy"><?php else: ?><span class="azh-shop-card-placeholder" aria-hidden="true">✳</span><?php endif; ?>
<strong><?= az_h($item['title']) ?></strong><small>$<?= number_format($item['priceCents']/100,2) ?> USD</small></a><?php endforeach; ?></div></section><?php endif; ?>
<?php endif; ?>
</main><script type="module" src="assets/shop-v156.js?v=1.73.0"></script>
<script type="module" src="assets/shop-product-options.js?v=1.70.0"></script>
<script type="module" src="assets/shop-wishlists.js?v=1.70.0"></script>
<script type="module" src="assets/commerce-checkout.js?v=1.80.0"></script><script type="module" src="assets/commerce-shipping-checkout.js?v=1.35.0"></script>
<script type="module" src="assets/commerce-local.js?v=1.78.0"></script></body></html>
