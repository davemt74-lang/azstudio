<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/shop-cart-view.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
if(!az_is_installed()){http_response_code(503);exit('The shop is not installed.');}
$user=az_current_user();$error='';
try {
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();$action=az_text($_POST['action']??'',20,'Cart action');
        if($action==='checkout'&&function_exists('az_cart_checkout_start')){
            if(!$user)az_redirect('login.php?return=cart.php');
            $result=az_cart_checkout_start($_POST);header('Location: '.$result['checkoutUrl'],true,303);exit;
        }elseif(in_array($action,['applyCoupon','removeCoupon'],true))az_cart_coupon_mutate($action,$_POST);
        elseif($action==='cancelCheckout'&&function_exists('az_cart_checkout_cancel'))az_cart_checkout_cancel(az_text($_POST['checkoutId']??'',32,'Checkout'));
        else az_cart_mutate($action,$_POST);
        az_redirect('cart.php?saved=1');
    }
    if($user)az_cart_merge_after_login();
}catch(AzHttpError $e){http_response_code($e->status);$error=$e->getMessage();}
catch(Throwable $e){az_log_exception($e);http_response_code(503);$error='Your cart could not be updated. Your saved items are still available to retry.';}
$cart=az_cart_current();$page=az_integer($_GET['page']??1,1,100000,'Page');$view=az_cart_view($cart,$page);
$open=$cart&&function_exists('az_cart_open_checkout')?az_cart_open_checkout($cart['id']):null;
az_shop_page_start('Your cart',$user,'cart');
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0"><h1>Your cart.</h1><p><a class="azh-store-button" href="shop.php">Continue shopping</a><?php if($user): ?> <a class="azh-store-button" href="shop-orders.php">My orders</a><?php endif; ?></p>
<?php if($error): ?><p class="azh-store-error" role="alert"><?=az_h($error)?></p><?php endif; ?>
<?php if(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Cart updated.</p><?php endif; ?>
<?php if($open): ?><section class="azh-store-panel"><h2>Checkout in progress</h2><p>Your items are held for this checkout. Continue payment or cancel it before changing the cart.</p><?php if(!empty($open['redirect_url'])): ?><a class="azh-store-button" href="<?=az_h($open['redirect_url'])?>">Continue payment</a><?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?=az_h(az_csrf_token())?>"><input type="hidden" name="action" value="checkout"><input type="hidden" name="clientToken" value="<?=az_h($open['client_token'])?>"><input type="hidden" name="revision" value="<?=(int)$open['cart_revision']?>"><input type="hidden" name="fingerprint" value="<?=az_h($open['fingerprint'])?>"><button class="azh-store-button" type="submit">Retry original checkout</button></form><?php endif; ?><form method="post"><?php az_shop_form_hidden('cancelCheckout'); ?><input type="hidden" name="checkoutId" value="<?=az_h($open['id'])?>"><button class="azh-store-button" type="submit">Cancel checkout</button></form></section><?php endif; ?>
<?php if(!$view['items']): ?><section class="azh-store-panel"><h2>Your cart is empty</h2><p>Add something you love from the shop.</p></section><?php endif; ?>
<div data-store-append-list><?php foreach($view['items'] as $item): ?><article class="azh-store-product" data-store-item="<?=az_h($item['id'])?>" data-cart-item><?php if($item['image']): ?><img src="<?=az_h($item['image']['src'])?>" alt="<?=az_h($item['image']['alt'])?>"><?php else: ?><span>AZHottie</span><?php endif; ?><div><h2><?=az_h($item['title'])?></h2><?php az_sale_badge($item); ?><?php az_render_card_campaign_notice($item,true); ?><p>$<?=number_format($item['unitCents']/100,2)?> each · $<?=number_format($item['unitCents']*$item['quantity']/100,2)?></p><?php if($item['priceChanged']): ?><p>Price updated from $<?=number_format($item['previousUnitCents']/100,2)?>. Review the current price before checkout.</p><?php endif; ?><?php if(!$item['available']): ?><p class="azh-store-error"><?=az_h($item['problem'])?></p><?php elseif($item['stock']!==null&&$item['quantity']>$item['stock']&&!$open): ?><p class="azh-store-error">Only <?=(int)$item['stock']?> currently available. Update the quantity to continue.</p><?php endif; ?></div>
<div class="azh-store-actions"><?php if(!$open): ?><form method="post" class="azh-cart-quantity"><?php az_shop_form_hidden('set'); ?><input type="hidden" name="revision" value="<?=$view['revision']?>"><input type="hidden" name="lineId" value="<?=az_h($item['id'])?>"><label>Quantity<input type="number" name="quantity" min="1" max="99" value="<?=$item['quantity']?>" required></label><button class="azh-store-button" type="submit">Update</button></form><form method="post"><?php az_shop_form_hidden('remove'); ?><input type="hidden" name="revision" value="<?=$view['revision']?>"><input type="hidden" name="lineId" value="<?=az_h($item['id'])?>"><button class="azh-store-button" type="submit">Remove</button></form><?php else: ?><span>Quantity <?=$item['quantity']?></span><?php endif; ?></div></article><?php endforeach; ?></div>
<?php if($view['hasMore']): ?><a class="azh-store-button" data-store-more href="cart.php?page=<?=$page+1?>">Load more</a><?php endif; ?><p data-store-load-status role="status"></p>
<?php if($view['items']): ?><section class="azh-store-panel"><h2><?= $view['hasMore'] ? 'Items on this page' : 'Items subtotal' ?> · $<?=number_format($view['totalCents']/100,2)?> USD</h2><p>Prices, stock, shipping and tax are reviewed before payment. Items in the cart are not reserved until checkout.</p>
<?php az_cart_coupon_form($cart,$open); if(!$user): ?><a class="azh-store-button azh-store-button-primary" href="login.php?return=cart.php">Sign in to checkout</a><p>New here? <a href="signup.php?return=cart.php">Create an account</a> and keep these items.</p>
<?php elseif(!$open): az_cart_checkout_form($cart); endif; ?></section><?php endif; ?>
<script type="module" src="assets/shop-store.js?v=1.69.0"></script>
<?php az_shop_page_end(); ?>
