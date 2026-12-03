<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
ini_set('display_errors','0');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new AzHttpError(405,'Coupon preview requires POST.','method_not_allowed');
    $user=az_current_user();if(!$user)throw new AzHttpError(401,'Sign in to preview a checkout coupon.','authentication_required');az_require_csrf();$body=az_json_body();session_write_close();az_account_throttle('coupon-preview',60,900);
    $buyer=az_shop_buyer();$public=az_shop_product_available(az_text($body['productId']??'',32,'Product'));if($public['checkoutMode']!=='stripe')throw new AzHttpError(409,'Coupons apply to Stripe items.','coupon_unavailable');
    [$product,$variant]=az_variant_product(az_commerce_row($public['id']),az_text($body['variantId']??'',32,'Option'));$qty=az_integer($body['quantity']??1,1,10,'Quantity');
    az_sale_assert_coupon(az_coupon_code($body['couponCode']??''),[$product]);
    $quote=az_coupon_quote(az_coupon_code($body['couponCode']??''),(int)$product['price_cents']*$qty,(int)$buyer['id'],az_stripe_config()['mode']);
    az_json(['ok'=>true,'data'=>['code'=>$quote['code'],'discountCents'=>$quote['discountCents'],'subtotalCents'=>(int)$product['price_cents']*$qty,'unitCents'=>(int)$product['price_cents'],'netCents'=>(int)$product['price_cents']*$qty-$quote['discountCents']]]);
}catch(AzHttpError $e){az_json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->status);}
catch(Throwable $e){az_log_exception($e);az_json(['ok'=>false,'error'=>['code'=>'coupon_unavailable','message'=>'Coupon preview is temporarily unavailable.']],503);}
