<?php
declare(strict_types=1);
require_once __DIR__.'/shop-store-view.php';

function az_render_wishlist_save_buttons(array $product, ?array $viewer, bool $modelButton = false, string $selected = ''): void
{
    $selected=az_valid_id($selected)?$selected:'';
    $return = 'shop-product.php?id='.$product['id'].($selected!==''?'&variantId='.$selected:'');
    ?><div class="azh-wishlist-save-actions" data-wishlist-save>
    <?php if (!$viewer): ?><a class="azh-wishlist-save" data-wishlist-signin href="<?=az_h(az_url('login.php?return='.rawurlencode($return)))?>"><span aria-hidden="true">♡</span> Save to wishlist</a>
    <?php else: ?>
    <form method="post" action="<?=az_h(az_url('wishlist-action.php'))?>" data-wishlist-save-form>
        <?php az_shop_form_hidden('add'); ?><input type="hidden" name="list" value="personal"><input type="hidden" name="productId" value="<?=az_h($product['id'])?>"><input type="hidden" name="variantId" value="<?=az_h($selected)?>" data-wishlist-variant-input>
        <button type="submit" class="azh-wishlist-save"><span aria-hidden="true">♡</span> Save to wishlist</button>
    </form>
    <?php if ($modelButton && az_has_role($viewer,'model')): ?>
    <form method="post" action="<?=az_h(az_url('wishlist-action.php'))?>" data-wishlist-save-form>
        <?php az_shop_form_hidden('add'); ?><input type="hidden" name="list" value="model"><input type="hidden" name="productId" value="<?=az_h($product['id'])?>"><input type="hidden" name="variantId" value="<?=az_h($selected)?>" data-wishlist-variant-input>
        <button type="submit" class="azh-wishlist-save azh-wishlist-save-model"><span aria-hidden="true">♡</span> Add to model wishlist</button>
    </form><small class="azh-wishlist-public-hint">Your model wishlist appears on your profile. Profile visibility applies.</small>
    <?php endif; endif; ?>
    <p class="azh-wishlist-save-status" data-wishlist-status role="status" aria-live="polite"></p></div><?php
}

function az_render_wishlist_cards(array $listing, bool $owner, string $kind, ?array $viewer = null): void
{
    ?><div class="azh-wishlist-grid" data-store-append-list><?php foreach ($listing['items'] as $item): $row=$item['row'];$product=$item['product']; ?>
    <article class="azh-wishlist-card" data-store-item="<?=az_h($row['id'])?>" data-wishlist-item>
    <?php if ($product): $image=$product['images'][0]??null;$url='shop-product.php?id='.$product['id'].($row['variant_key']!==''?'&variantId='.$row['variant_key']:''); ?>
    <div class="azh-wishlist-media azh-shop-card-media"><?php if ($image): ?><a href="<?=az_h(az_url($url))?>"><img src="<?=az_h(az_url($image['src']))?>" alt="<?=az_h($image['alt'])?>" loading="lazy"></a><?php else: ?><a class="azh-wishlist-photo-empty" href="<?=az_h(az_url($url))?>" aria-label="<?=az_h($product['title'])?>">AZHOTTIE</a><?php endif; ?><?php az_render_shop_badges($product); ?></div>
    <div class="azh-wishlist-card-body"><p class="azh-wishlist-category"><?=az_h($product['categoryLabel'])?></p><h3><a href="<?=az_h(az_url($url))?>"><?=az_h($product['title'])?></a></h3>
    <p class="azh-wishlist-price"><?=!empty($product['priceFrom'])?'From ':''?>$<?=number_format($product['priceCents']/100,2)?> USD</p>
    <?php if (!$product['fulfillment']['inStock']): ?><p class="azh-wishlist-stock">Currently sold out</p><?php endif; ?>
    <?php if ($row['note']!==''): ?><p class="azh-wishlist-note"><?=nl2br(az_h($row['note']))?></p><?php endif; ?>
    <a class="azh-store-button" href="<?=az_h(az_url($url))?>">View product</a>
    <?php if($kind==='model'&&az_schema_version(az_db())>=72):$progress=az_gift_progress($row['id']);?><p class="azh-gift-progress"><?=max(0,(int)$row['requested_quantity'])?> requested · <?=$progress['purchased']?> purchased · <?=$progress['received']?> received</p>
    <?php try{$giftContext=az_gift_wish($row['id'],$viewer);$ownGift=$viewer&&(int)$viewer['id']===(int)$giftContext['model']['id'];$test=az_stripe_config()['mode']==='test';$current=$test?az_gift_progress($row['id'],'test'):$progress;
    if(!$ownGift&&az_gift_ready($giftContext,az_stripe_config())&&$current['held']+$current['purchased']<(int)$row['requested_quantity']):?><a class="azh-store-button azh-store-button-primary" href="<?=az_h(az_url('gift-checkout.php?wish='.$row['id']))?>">Buy a gift<?=$test?' (test)':''?></a><?php endif;}catch(AzHttpError $e){if(!in_array($e->status,[404,409],true))throw $e;}endif;?>
    <?php if ($owner): ?><details class="azh-wishlist-edit"><summary>Edit preferences</summary><form method="post" action="<?=az_h(az_url('wishlist.php?list='.$kind))?>" class="azh-wishlist-edit-form">
    <?php az_shop_form_hidden('update'); ?><input type="hidden" name="list" value="<?=az_h($kind)?>"><input type="hidden" name="id" value="<?=az_h($row['id'])?>"><input type="hidden" name="revision" value="<?=(int)$row['revision']?>">
    <?php if (!empty($product['hasVariants'])): ?><label>Preferred size / color<select name="variantId" aria-label="Preferred size / color"><option value="">Any size / color</option><?php foreach (az_variant_rows($product['id'],true) as $variant): ?><option value="<?=az_h($variant['id'])?>"<?=$row['variant_key']===$variant['id']?' selected':''?>><?=az_h(az_variant_label($variant))?><?=az_variant_available($variant)===0?' · Sold out':''?></option><?php endforeach; ?></select></label><?php endif; ?>
    <?php if($kind==='model'&&az_schema_version(az_db())>=72):?><label>Requested quantity<input type="number" name="requestedQuantity" min="0" max="99" value="<?=(int)$row['requested_quantity']?>" required></label><?php endif;?>
    <label><?=$kind==='model'?'Public note':'Private note'?><textarea name="note" rows="3" maxlength="280"><?=az_h($row['note'])?></textarea></label>
    <button class="azh-store-button" type="submit">Save preferences</button></form></details><?php endif; ?>
    </div>
    <?php else: ?><div class="azh-wishlist-card-body"><h3>Product or option unavailable</h3><p>This saved item is no longer available in the public shop.</p><?php if ($row['note']!==''): ?><p class="azh-wishlist-note"><?=nl2br(az_h($row['note']))?></p><?php endif; ?></div><?php endif; ?>
    <?php if ($owner): ?><form method="post" action="<?=az_h(az_url('wishlist.php?list='.$kind))?>" class="azh-wishlist-remove"><?php az_shop_form_hidden('remove'); ?><input type="hidden" name="list" value="<?=az_h($kind)?>"><input type="hidden" name="id" value="<?=az_h($row['id'])?>"><input type="hidden" name="revision" value="<?=(int)$row['revision']?>"><button class="azh-store-button" type="submit" aria-label="Remove <?=az_h($product?$product['title']:'unavailable item')?> from wishlist">Remove</button></form><?php endif; ?>
    </article><?php endforeach; ?></div><?php
}

function az_render_model_wishlist_profile(array $target, ?array $viewer, bool $owner): void
{
    if (!az_has_role($target,'model')) return;
    $listing=az_wishlist_model_page((int)$target['id'],$viewer,1,6);
    ?><section class="social-posts-section azh-wishlist-scope" id="model-wishlist" aria-label="Model wishlist"><div class="social-section-heading"><div><p class="social-eyebrow">THINGS I LOVE</p><h2>Wishlist</h2></div><a href="<?=az_h(az_url('model-wishlist.php?user='.(int)$target['id']))?>">View full wishlist</a></div>
    <?php if ($owner): ?><p class="azh-wishlist-intro">Choose products and preferred sizes or colors for your profile wishlist. <a href="<?=az_h(az_url('wishlist.php?list=model'))?>">Manage model wishlist</a></p><?php endif; ?>
    <?php if ($listing['items']): az_render_wishlist_cards($listing,false,'model',$viewer); else: ?><p class="azh-wishlist-empty"><?=$owner?'Add your first wish from a product page.':'No wishes have been added yet.'?></p><?php endif; ?></section><?php
}
