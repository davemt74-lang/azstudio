<?php
declare(strict_types=1);

function az_variant_select(array $product,string $selected=''): void
{
    $baseRow=az_commerce_row($product['id']);$base=(int)$baseRow['price_cents'];
    $context=az_sale_context($product['id']);
    ?><label class="azh-variant-select">Size / color<select name="variantId" aria-label="Size / color" required><option value="">Choose an option</option><?php foreach(az_variant_rows($product['id'],true) as $v):
        $available=az_variant_available($v);$quote=az_sale_price($product['id'],$v['price_cents']!==null?(int)$v['price_cents']:$base,$product['checkoutMode'],$context);$price=$quote['unitCents'];$title=$baseRow['title'].' · '.az_variant_label($v);$image=az_variant_image($v,$product['images']??[]);
        ?><option value="<?=az_h($v['id'])?>" data-cents="<?=$price?>" data-regular-cents="<?=$quote['regularCents']?>" data-available="<?=$available===null?99:min(99,$available)?>" data-unlimited="<?=$available===null?'1':'0'?>" data-stock-mode="<?=az_h($v['stock_mode'])?>" data-title="<?=az_h($title)?>" data-size="<?=az_h($v['size_label'])?>" data-color="<?=az_h($v['color_label'])?>" data-sku="<?=az_h($v['sku'])?>" data-sale-title="<?=az_h($quote['sale']['title']??'')?>" data-saving="<?=az_h(az_shop_badge_savings([$quote])['label'])?>" data-photo="<?=az_h($image?az_url($image['src']):'')?>" data-photo-alt="<?=az_h($image['alt']??'')?>"<?=$selected===$v['id']?' selected':''?><?=$available===0?' disabled':''?>><?=az_h(az_variant_label($v))?> · $<?=number_format($price/100,2)?><?=$available===0?' · Sold out':''?></option><?php endforeach; ?></select></label><?php
}
function az_variant_add_form(array $product,string $selected=''): void
{
    $variants=az_variant_rows($product['id'],true);
    if(!$variants){?><p class="azh-store-note">Product options are currently unavailable.</p><?php return;}
    ?><form method="post" action="cart.php" class="azh-store-form azh-variant-purchase" data-variant-picker><?php az_shop_form_hidden('add'); ?><input type="hidden" name="productId" value="<?=az_h($product['id'])?>"><?php az_variant_select($product,$selected); ?>
    <div class="azh-variant-choices azh-store-wide" data-variant-choices hidden>
    <?php foreach(['size'=>'Size','color'=>'Color'] as $dimension=>$label):$labels=array_values(array_unique(array_column($variants,$dimension.'_label')));if(count($labels)===1&&$labels[0]==='')continue; ?>
    <fieldset><legend><?=az_h($label)?></legend><div class="azh-variant-buttons"><?php foreach($labels as $value):$hex='';if($dimension==='color')foreach($variants as $v)if($v['color_label']===$value&&($v['color_hex']??'')!==''){$hex=$v['color_hex'];break;} ?>
    <button type="button" class="azh-variant-choice" data-variant-<?= $dimension ?>="<?=az_h($value)?>" aria-pressed="false"><?php if($hex!==''): ?><span class="azh-color-swatch" style="--swatch-color:<?=az_h($hex)?>" aria-hidden="true"></span><?php endif; ?><span><?=az_h($value!==''?$value:($dimension==='size'?'One size':'Original'))?></span><small data-choice-stock></small></button>
    <?php endforeach; ?></div></fieldset><?php endforeach; ?>
    </div><p class="azh-store-wide azh-variant-status" data-variant-status role="status" aria-live="polite">Choose a size and color to see its price and availability.</p>
    <label>Quantity<input name="quantity" type="number" min="1" max="99" value="1" required></label><button class="azh-store-button azh-store-button-primary" type="submit" data-variant-add<?=$product['fulfillment']['inStock']?'':' disabled'?>>Add selected option to cart</button></form>
    <?php $guide=az_variant_size_guide($product['id']);if($guide!==''): ?><details class="azh-variant-size-guide"><summary>Size guide</summary><p><?=nl2br(az_h($guide))?></p></details><?php endif;
}
