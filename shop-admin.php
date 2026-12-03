<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/shop-badge-editor.php';
$user = az_require_admin();
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$error = ''; $edit = null; $submitted = null;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf(); $lock = az_community_lock();
        try {
            $fresh = az_current_user(); if (!$fresh) throw new AzHttpError(401, 'Sign in again to continue.', 'authentication_required');
            if (($_POST['action'] ?? '') === 'upload') {
                az_shop_upload_image($fresh, az_text($_POST['id'] ?? '', 32, 'Product'), az_text($_POST['alt'] ?? '', 180, 'Photo description'), $_FILES['photo'] ?? []);
                $result = ['id' => $_POST['id']];
            } elseif (($_POST['action'] ?? '') === 'image') {
                az_shop_image_action($fresh, ['id' => $_POST['imageId'] ?? '', 'action' => $_POST['imageAction'] ?? '']);
                $result = ['id' => $_POST['id'] ?? ''];
            } else {
                $submitted = ($_POST['action'] ?? '') === 'starters' ? ['requestToken' => $_POST['requestToken'] ?? ''] : az_shop_product_form_payload($_POST);
                $result = az_shop_admin_mutate($fresh, $_POST['action'] === 'starters' ? 'starters' : 'product', $submitted);
            }
        } finally { flock($lock, LOCK_UN); fclose($lock); }
        az_commerce_dispatch(30);
        az_redirect('shop-admin.php?saved=1' . (!empty($result['id']) ? '&edit=' . $result['id'] : ''));
    }
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
catch (Throwable $exception) { az_log_exception($exception); $error = 'The product could not be saved. Please retry.'; http_response_code(503); }
try {
    $editId = az_text($_GET['edit'] ?? $_POST['id'] ?? '', 32, 'Product');
    if ($editId !== '') $edit = az_commerce_row($editId);
    $listing = az_shop_store_page(az_shop_homepage_public(), $_GET, true);
} catch (AzHttpError $exception) { $error = $exception->getMessage(); $listing = ['products' => [], 'total' => 0, 'hasMore' => false, 'page' => 1, 'category' => 'all', 'search' => '', 'sort' => 'featured', 'state' => 'all']; http_response_code($exception->status); }
$catalog = $edit ? az_shop_catalog_row($edit['id']) : az_shop_catalog_default();
$badgeValues = $edit ? az_shop_badge_settings($edit['id']) : az_shop_badge_defaults();
if ($error && ($_POST['action'] ?? '') === 'product' && is_array($_POST['badges'] ?? null)) {
    $badgeOptions = ['position'=>['top-left','top-right','bottom-left','bottom-right'], 'size'=>['small','medium','large'], 'saleMode'=>['hidden','sale','savings'], 'saleShape'=>array_keys(az_shop_badge_shapes()), 'saleColor'=>array_keys(az_shop_badge_colors())];
    foreach ($badgeOptions as $key => $allowed) if (in_array($_POST['badges'][$key] ?? null, $allowed, true)) $badgeValues[$key] = $_POST['badges'][$key];
    $badgeValues['items'] = [];
    foreach (array_slice(is_array($_POST['badges']['items'] ?? null) ? $_POST['badges']['items'] : [], 0, 3) as $item) {
        if (!is_array($item)) continue;
        $row = ['type'=>'none','text'=>'','shape'=>'pill','color'=>'rose'];
        foreach (['type'=>az_shop_badge_types(),'shape'=>az_shop_badge_shapes(),'color'=>az_shop_badge_colors()] as $key => $allowed) if (is_string($item[$key] ?? null) && array_key_exists($item[$key], $allowed)) $row[$key] = $item[$key];
        if (is_string($item['text'] ?? null) && mb_check_encoding($item['text'], 'UTF-8')) $row['text'] = mb_substr($item['text'], 0, 28);
        $badgeValues['items'][] = $row;
    }
}
$stock = $edit ? az_fulfillment_admin($user, $edit['id']) : ['stockMode' => 'tracked', 'onHand' => 0, 'revision' => 0, 'handlingDays' => 3, 'lowStockThreshold' => 3];
$values = ['id' => $edit['id'] ?? '', 'revision' => $edit['revision'] ?? 0, 'title' => $edit['title'] ?? '', 'description' => $edit['description'] ?? '',
    'priceDollars' => number_format((int)($edit['price_cents'] ?? 0) / 100, 2, '.', ''), 'checkoutMode' => $edit['checkout_mode'] ?? 'stripe', 'checkoutUrl' => $edit['checkout_url'] ?? '',
    'state' => $edit['state'] ?? 'draft', 'commissionPercent' => number_format((int)($edit['commission_bps'] ?? 0) / 100, 2, '.', ''),
    'category' => $catalog['category'], 'catalogRevision' => $catalog['revision'], 'tagline' => $catalog['tagline'], 'featured' => (bool)$catalog['featured'],
    'stockRevision' => $stock['revision'], 'stockOnHand' => $stock['onHand'], 'sku' => $stock['sku'] ?? '', 'stockMode' => $stock['stockMode'],
    'shippingEnabled' => $stock['shippingEnabled'] ?? false, 'shippingRate' => $stock['shippingRate'] ?? 'flat',
    'shippingFeeDollars' => number_format((int)($stock['shippingFeeCents'] ?? 0) / 100, 2, '.', ''), 'freeAboveDollars' => number_format((int)($stock['freeAboveCents'] ?? 0) / 100, 2, '.', '')];
foreach (['lowStockThreshold','weightGrams','lengthMm','widthMm','heightMm','handlingDays'] as $key) $values[$key] = $stock[$key] ?? 0;
if ($error && $_POST && ($_POST['action'] ?? '') === 'product') {
    foreach ($values as $key => $value) if (isset($_POST[$key]) && is_string($_POST[$key])) $values[$key] = $_POST[$key];
    $values['featured'] = isset($_POST['featured']); $values['shippingEnabled'] = isset($_POST['shippingEnabled']);
}
az_shop_page_start('Products', $user, 'shop-admin', true);
?><link rel="stylesheet" href="assets/shop-badges.css?v=1.73.0"><h1>Products.</h1><p>Manage the catalog, photos, prices, badges and stock shoppers see.</p><?php az_shop_admin_navigation('shop-admin.php'); ?>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Catalog updated.</p><?php endif; ?>
<p class="azh-store-note">Set actual stock, shipping details and Stripe settings before taking orders. Starting products are ready to edit and begin with zero stock.</p>
<section class="azh-store-panel" id="product-editor"><h2><?= $edit ? 'Edit ' . az_h($edit['title']) : 'Add a product' ?></h2>
<?php if($edit): ?><p><a class="azh-store-button" href="shop-variants.php?product=<?=az_h($edit['id'])?>">Manage sizes, colors &amp; stock</a></p><?php endif; ?>
<form method="post" action="shop-admin.php<?= $edit ? '?edit=' . az_h($edit['id']) : '' ?>" class="azh-store-form" id="shop-product-editor">
<?php az_shop_form_hidden('product'); foreach (['id','revision','catalogRevision','stockRevision'] as $key): ?><input type="hidden" name="<?= $key ?>" value="<?= az_h((string)$values[$key]) ?>"><?php endforeach; ?>
<label>Product name<input name="title" maxlength="160" value="<?= az_h((string)$values['title']) ?>" required></label>
<label>Price (USD)<input name="priceDollars" inputmode="decimal" value="<?= az_h((string)$values['priceDollars']) ?>" required></label>
<label>Category<select aria-label="Category" name="category"><?php foreach (az_shop_categories() as $slug => $name): ?><option value="<?= az_h($slug) ?>"<?= $values['category'] === $slug ? ' selected' : '' ?>><?= az_h($name) ?></option><?php endforeach; ?></select></label>
<label>Visibility<select aria-label="Visibility" name="state"><?php foreach (['draft' => 'Draft', 'active' => 'Published', 'archived' => 'Archived'] as $value => $label): ?><option value="<?= $value ?>"<?= $values['state'] === $value ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label class="azh-store-wide">Short description<input name="tagline" maxlength="180" value="<?= az_h((string)$values['tagline']) ?>"></label>
<label class="azh-store-wide">Product description<textarea aria-label="Product description" name="description" maxlength="4000" rows="5"><?= az_h((string)$values['description']) ?></textarea></label>
<label class="azh-store-checkbox"><input name="featured" type="checkbox"<?= $values['featured'] ? ' checked' : '' ?>>Feature this product</label>
<?php $badgePhotos = $edit ? az_shop_image_rows($edit['id']) : []; az_render_shop_badge_editor($badgeValues, $badgePhotos ? az_url($badgePhotos[0]['src']) : ''); ?>
<label>Product SKU<input name="sku" maxlength="64" value="<?= az_h((string)$values['sku']) ?>"></label>
<label>Inventory<select aria-label="Inventory" name="stockMode"><?php foreach (['tracked' => 'Track stock', 'made_to_order' => 'Made to order', 'unlimited' => 'Unlimited'] as $value => $label): ?><option value="<?= $value ?>"<?= $values['stockMode'] === $value ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>On-hand quantity<input name="stockOnHand" type="number" min="0" max="100000000" value="<?= az_h((string)$values['stockOnHand']) ?>" required></label>
<label>Low-stock warning<input name="lowStockThreshold" type="number" min="0" max="100000" value="<?= az_h((string)$values['lowStockThreshold']) ?>" required></label>
<label>Reason for stock change<input name="stockAdjustmentReason" maxlength="180" value="<?= az_h(is_string($_POST['stockAdjustmentReason'] ?? null) ? $_POST['stockAdjustmentReason'] : '') ?>" placeholder="New stock received"></label>
<?php if ($edit): ?><p class="azh-store-wide">Reserved <?= (int)($stock['reserved'] ?? 0) ?> · Available <?= $stock['available'] === null ? 'Unlimited' : (int)$stock['available'] ?></p><?php endif; ?>
<details><summary>Payment, shipping and creator commission</summary><div class="azh-store-form">
<label>Payment method<select aria-label="Payment method" name="checkoutMode"><?php foreach (['stripe' => 'Stripe Checkout', 'external' => 'External seller / existing cash settings'] as $value => $label): ?><option value="<?= $value ?>"<?= $values['checkoutMode'] === $value ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>External checkout URL<input name="checkoutUrl" type="url" maxlength="500" value="<?= az_h((string)$values['checkoutUrl']) ?>"></label>
<label>Creator commission (%)<input name="commissionPercent" inputmode="decimal" value="<?= az_h((string)$values['commissionPercent']) ?>" required></label>
<label class="azh-store-checkbox"><input name="shippingEnabled" type="checkbox"<?= $values['shippingEnabled'] ? ' checked' : '' ?>>Collect a shipping address at Stripe Checkout</label>
<label>Shipping price<select aria-label="Shipping price" name="shippingRate"><?php foreach (['flat' => 'Flat rate', 'free' => 'Free shipping', 'carrier' => 'Live carrier rates'] as $value => $label): ?><option value="<?= $value ?>"<?= $values['shippingRate'] === $value ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<?php foreach (['shippingFeeDollars' => 'Shipping fee (USD)', 'freeAboveDollars' => 'Free shipping above (USD)', 'weightGrams' => 'Package weight (grams)', 'lengthMm' => 'Package length (mm)', 'widthMm' => 'Package width (mm)', 'heightMm' => 'Package height (mm)', 'handlingDays' => 'Handling time (days)'] as $key => $label): ?><label><?= az_h($label) ?><input name="<?= $key ?>" inputmode="decimal" value="<?= az_h((string)$values[$key]) ?>" required></label><?php endforeach; ?>
<p class="azh-store-wide">Existing pickup, local delivery, affiliate and fulfillment controls remain available in <a href="commerce.php">Commerce</a>.</p>
</div></details>
<div class="azh-store-wide azh-store-actions"><button class="azh-store-button azh-store-button-primary" type="submit">Save product</button><a class="azh-store-button" href="shop-admin.php">New product</a><?php if ($edit && $edit['state'] === 'active'): ?><a class="azh-store-button" href="shop-product.php?id=<?= az_h($edit['id']) ?>">View product page</a><?php endif; ?></div>
</form></section>
<?php if ($edit): ?><section class="azh-store-panel"><h2>Product photos</h2><div class="azh-store-images"><?php foreach (az_shop_image_rows($edit['id']) as $index => $image): ?><article class="azh-store-image"><img src="<?= az_h($image['src']) ?>" alt="<?= az_h($image['alt']) ?>"><form method="post" class="azh-store-actions"><?php az_shop_form_hidden('image'); ?><input type="hidden" name="id" value="<?= az_h($edit['id']) ?>"><input type="hidden" name="imageId" value="<?= az_h($image['id']) ?>"><?php if ($index): ?><button class="azh-store-button" name="imageAction" value="cover">Use as cover</button><?php endif; ?><button class="azh-store-button" name="imageAction" value="delete">Remove</button></form></article><?php endforeach; ?></div>
<form method="post" enctype="multipart/form-data" class="azh-store-form"><?php az_shop_form_hidden('upload'); ?><input type="hidden" name="id" value="<?= az_h($edit['id']) ?>"><label>Product photo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><label>Photo description<input name="alt" maxlength="180" required></label><button class="azh-store-button" type="submit">Add photo</button><p>Up to six JPEG, PNG or WebP photos, 4 MB each.</p></form></section><?php endif; ?>
<section><h2>Catalog · <?= (int)$listing['total'] ?> products</h2><form class="azh-store-search" method="get" action="shop-admin.php"><label>Search products<input name="q" value="<?= az_h($listing['search']) ?>" maxlength="100"></label><label>Category<select aria-label="Category" name="category"><option value="all">All categories</option><?php foreach (az_shop_categories() as $slug => $label): ?><option value="<?= az_h($slug) ?>"<?= $listing['category'] === $slug ? ' selected' : '' ?>><?= az_h($label) ?></option><?php endforeach; ?></select></label><label>Visibility<select aria-label="Visibility" name="state"><?php foreach (['all' => 'All products', 'active' => 'Published', 'draft' => 'Drafts', 'archived' => 'Archived'] as $key => $label): ?><option value="<?= $key ?>"<?= $listing['state'] === $key ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label><button class="azh-store-button" type="submit">Apply filters</button></form>
<div class="azh-store-list" data-store-append-list><?php foreach ($listing['products'] as $product): $images = az_shop_image_rows($product['id']); $stock = az_variant_public_product(['id'=>$product['id'],'priceCents'=>(int)$product['price_cents'],'fulfillment'=>az_fulfillment_public($product)])['fulfillment']; ?><article class="azh-store-product" data-store-item="<?= az_h($product['id']) ?>"><?php if ($images): ?><img src="<?= az_h($images[0]['src']) ?>" alt="<?= az_h($images[0]['alt']) ?>"><?php else: ?><span>AZHottie</span><?php endif; ?><div><h3><?= az_h($product['title']) ?></h3><p>$<?= number_format((int)$product['price_cents'] / 100, 2) ?> · <?= az_h(az_shop_categories()[$product['category']] ?? 'Other') ?></p><p class="azh-store-meta"><?= az_h(ucfirst($product['state'])) ?> · <?= $stock['inStock'] ? 'In stock' : 'Out of stock' ?></p></div><div class="azh-store-actions"><a class="azh-store-button" href="shop-admin.php?edit=<?= az_h($product['id']) ?>#product-editor">Edit</a><?php if ($product['state'] === 'active'): ?><a class="azh-store-button" href="shop-product.php?id=<?= az_h($product['id']) ?>">View</a><?php endif; ?></div></article><?php endforeach; ?></div>
<?php if ($listing['hasMore']): ?><div class="azh-store-more"><a class="azh-store-button" data-store-more href="shop-admin.php?<?= az_h(http_build_query(['q' => $listing['search'], 'category' => $listing['category'], 'state' => $listing['state'], 'page' => $listing['page'] + 1])) ?>">Load more</a></div><?php endif; ?><p data-store-load-status role="status"></p></section>
<details class="azh-store-panel"><summary>Starting catalog</summary><p>Import the eight starting products once. Existing imported products keep your edits and stock values.</p><form method="post"><?php az_shop_form_hidden('starters'); ?><button class="azh-store-button" type="submit">Add starting products</button></form></details>
<script type="module" src="assets/shop-store.js?v=1.73.0"></script>
<script type="module" src="assets/shop-badges-admin.js?v=1.73.0"></script>
<?php az_shop_page_end(true); ?>
