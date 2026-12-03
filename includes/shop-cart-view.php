<?php
declare(strict_types=1);

function az_cart_checkout_form(array $cart): void
{
    try{$cfg=az_stripe_assert_ready();$prepared=az_cart_prepare($cart);}
    catch(AzHttpError $e){?><p class="azh-store-note" role="status"><?=az_h($e->getMessage())?></p><?php return;}
    $carrier=array_values(array_filter($prepared['items'],static fn($item)=>$item['stock']['shipping_enabled']&&$item['stock']['shipping_rate']==='carrier'));
    $fixed=0;foreach($prepared['items'] as $item)if($item['stock']['shipping_enabled']&&$item['stock']['shipping_rate']!=='carrier')$fixed+=az_fulfillment_shipping_fee($item['public']['id'],$item['amount']);
    ?><form method="post" id="cart-checkout" data-csrf="<?=az_h(az_csrf_token())?>" data-subtotal="<?=$prepared['subtotal']-$prepared['discountCents']?>" data-fixed-shipping="<?=$fixed?>">
    <?php az_shop_form_hidden('checkout'); ?><input type="hidden" name="revision" value="<?=(int)$cart['revision']?>"><input type="hidden" name="fingerprint" value="<?=az_h($prepared['fingerprint'])?>">
    <?php if($prepared['discountCents']): ?><p class="azh-store-success" data-coupon-summary>Coupon <?=az_h($prepared['coupon']['code'])?> · −$<?=number_format($prepared['discountCents']/100,2)?> · Items after coupon $<?=number_format(($prepared['subtotal']-$prepared['discountCents'])/100,2)?> USD</p><?php endif; ?>
    <p>Shipping is calculated separately for each product. Fixed shipping: $<?=number_format($fixed/100,2)?>. Review the final total and any tax on Stripe before paying.</p>
    <?php if($carrier): ?><fieldset data-cart-address><legend>Shipping destination · US</legend><p>Use the same address on Stripe. Carrier rates expire in 10 minutes.</p><?php foreach(['name'=>['Full name','name',120],'phone'=>['Phone','tel',24],'street'=>['Street address','shipping address-line1',180],'unit'=>['Apartment or unit','shipping address-line2',100],'city'=>['City','shipping address-level2',120],'state'=>['State','shipping address-level1',2],'zip'=>['ZIP','shipping postal-code',10]] as $key=>[$label,$autocomplete,$max]): ?><label><?=az_h($label)?><input data-address-field="<?=$key?>" autocomplete="<?=$autocomplete?>" maxlength="<?=$max?>"<?=$key!=='unit'?' required':''?>></label><?php endforeach; ?><button class="azh-store-button" type="button" data-cart-quote>Get shipping rates</button></fieldset>
    <div data-cart-rates><?php foreach($carrier as $item): $line=$item['line']; ?><section data-cart-shipping-item data-product-id="<?=az_h($line['product_id'])?>" data-line-id="<?=az_h($line['id'])?>" data-variant-id="<?=az_h($line['variant_key'])?>" data-quantity="<?=(int)$line['quantity']?>"><h3><?=az_h($item['public']['title'])?> · <?=(int)$line['quantity']?></h3><input type="hidden" name="quotes[<?=$line['id']?>][quoteId]" value=""><label>Carrier service<select name="quotes[<?=$line['id']?>][rateId]" required disabled><option value="">Get shipping rates first</option></select></label></section><?php endforeach; ?></div><noscript>Enable JavaScript to request carrier rates for these items.</noscript><?php endif; ?>
    <p data-cart-quote-status role="status" aria-live="polite"></p><button class="azh-store-button azh-store-button-primary" type="submit" data-cart-pay<?=$carrier?' disabled':''?>>Continue to Stripe</button></form><script type="module" src="assets/shop-cart.js?v=1.69.0"></script><?php
}
function az_cart_coupon_form(array $cart,?array $open): void
{
    $code=$open?(az_coupon_use('cart',$open['id'])['code']??''):az_cart_coupon_code($cart['id']);
    ?><section class="azh-store-coupon"><h3>Coupon</h3><p>One code per checkout, for Stripe items. Shipping and tax are separate. At least $0.50 USD in items must remain.</p><?php if($open): if($code!==''): ?><p>Coupon <?=az_h($code)?> is saved with this checkout.</p><?php endif; else: ?><form method="post" class="azh-store-form"><?php az_shop_form_hidden('applyCoupon'); ?><input type="hidden" name="revision" value="<?=(int)$cart['revision']?>"><label>Coupon code<input name="code" maxlength="32" autocomplete="off" value="<?=az_h($code)?>" required></label><button type="submit" class="azh-store-button">Apply coupon</button></form><?php if($code!==''): ?><form method="post"><?php az_shop_form_hidden('removeCoupon'); ?><input type="hidden" name="revision" value="<?=(int)$cart['revision']?>"><button type="submit" class="azh-store-button">Remove coupon <?=az_h($code)?></button></form><?php endif; endif; ?></section><?php
}
function az_cart_owned_receipt(array $user,string $id): array
{
    $buyer=az_feed_engagement_actor($user);$cart=az_cart_checkout_row($id,(int)$buyer['id']);
    $q=az_db()->prepare('SELECT a.id AS attempt_id,i.title,i.sku,i.order_id,i.tax_cents,i.discount_cents,i.total_cents,a.product_id,a.quantity,a.amount_cents,a.shipping_fee_cents,o.state AS order_state,o.refunded_cents,s.status AS shipping_status,s.carrier,s.tracking_number FROM shop_cart_checkout_items i JOIN commerce_checkout_attempts a ON a.id=i.attempt_id LEFT JOIN commerce_orders o ON o.id=i.order_id AND o.buyer_id=a.buyer_id LEFT JOIN commerce_shipments s ON s.order_id=o.id WHERE i.checkout_id=? ORDER BY i.attempt_id');$q->execute([$id]);
    $items=$q->fetchAll();$sales=az_sale_snapshots(array_column($items,'attempt_id'));foreach($items as &$item)$item=array_merge($item,$sales[$item['attempt_id']]??[]);unset($item);return ['checkout'=>$cart,'items'=>$items];
}
function az_cart_buyer_checkouts(array $user,int $page): array
{
    $buyer=az_feed_engagement_actor($user);$q=az_db()->prepare('SELECT id,state,created_at,mode,amount_cents,shipping_cents,total_cents,refunded_cents FROM shop_cart_checkouts WHERE buyer_id=? ORDER BY created_at DESC,id DESC LIMIT 21 OFFSET '.(($page-1)*20));$q->execute([$buyer['id']]);$rows=$q->fetchAll();return ['orders'=>array_slice($rows,0,20),'hasMore'=>count($rows)>20];
}
