<?php
declare(strict_types=1);

function az_variant_select(array $product,string $selected=''): void
{
    $base=(int)az_commerce_row($product['id'])['price_cents'];
    ?><label>Size / color<select name="variantId" aria-label="Size / color" required><option value="">Choose an option</option><?php foreach(az_variant_rows($product['id'],true) as $v):$available=az_variant_available($v);$price=az_sale_price($product['id'],$v['price_cents']!==null?(int)$v['price_cents']:$base,$product['checkoutMode'])['unitCents'];$title=$product['title'].' · '.az_variant_label($v); ?><option value="<?=az_h($v['id'])?>" data-cents="<?=$price?>" data-available="<?=$available===null?99:min(99,$available)?>" data-title="<?=az_h($title)?>"<?=$selected===$v['id']?' selected':''?><?=$available===0?' disabled':''?>><?=az_h(az_variant_label($v))?> · $<?=number_format($price/100,2)?><?=$available===0?' · Sold out':''?></option><?php endforeach; ?></select></label><?php
}
function az_variant_add_form(array $product): void
{
    if(!$product['fulfillment']['inStock'])return;
    ?><form method="post" action="cart.php" class="azh-store-form azh-variant-purchase"><?php az_shop_form_hidden('add'); ?><input type="hidden" name="productId" value="<?=az_h($product['id'])?>"><?php az_variant_select($product); ?><label>Quantity<input name="quantity" type="number" min="1" max="99" value="1" required></label><button class="azh-store-button azh-store-button-primary" type="submit">Add selected option to cart</button></form><?php
}
