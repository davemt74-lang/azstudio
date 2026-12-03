<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';require_once __DIR__.'/../includes/shop-store-view.php';require_once __DIR__.'/../includes/shop-cart-view.php';
if(is_file(AZ_CONFIG_FILE))throw new RuntimeException('Run in an uninstalled checkout.');
session_id('azstudio-cart-tests');session_start();$_SESSION=[];$_COOKIE=[];
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$db->exec('PRAGMA foreign_keys=ON');$GLOBALS['az_database']=$db;$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('cart-fixture-',8)];az_create_schema($db);$checks=0;
function cart_ok(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function cart_error(callable $fn,int $status):void{try{$fn();}catch(AzHttpError $e){cart_ok($e->status===$status,'Expected '.$status.', got '.$e->status.': '.$e->getMessage());return;}throw new RuntimeException('Expected rejection '.$status);}
function cart_event(string $type,array $object,?string $id=null):array{$raw=json_encode(['object'=>'event','id'=>$id??('evt_'.az_id()),'type'=>$type,'livemode'=>false,'data'=>['object'=>$object]],JSON_THROW_ON_ERROR);$stamp=time();return az_stripe_webhook_receive($raw,'t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$raw,'whsec_cart_fixture_long_secret'));}
function cart_add(string $id,int $quantity=1,?string $token=null):array{return az_cart_mutate('add',['productId'=>$id,'quantity'=>$quantity,'requestToken'=>$token??az_id()]);}
foreach([1=>'admin',2=>'customer',3=>'fan'] as $id=>$role){$db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Account '.$id,'cart-'.$id.'@example.invalid',password_hash('fixture-pass',PASSWORD_DEFAULT),az_now()]);$db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);}
$admin=az_account_user(1);$buyer=az_account_user(2);$other=az_account_user(3);
putenv('AZH_STRIPE_SECRET_KEY=sk_test_cart_fixture_long_secret');putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_cart_fixture_long_secret');putenv('AZH_PUBLIC_BASE_URL=https://cart.example.invalid/studio');
$products=[];foreach([1299,2599] as $i=>$price){$r=az_shop_admin_mutate($admin,'product',['title'=>'Cart product '.$i,'description'=>'Cart acceptance item','priceCents'=>$price,'checkoutMode'=>'stripe','state'=>'active','category'=>'apparel','catalogRevision'=>0,'requestToken'=>az_id(),'fulfillmentSettings'=>['stockMode'=>'tracked','stockOnHand'=>10,'stockRevision'=>0,'shippingEnabled'=>true,'shippingRate'=>'flat','shippingFeeCents'=>200+$i*100,'weightGrams'=>500,'lengthMm'=>200,'widthMm'=>100,'heightMm'=>100]]);$products[]=$r['id'];}
cart_ok(az_schema_version($db)===62,'Fresh install has cart and payment migrations.');az_upgrade_shop_cart_schema($db);az_upgrade_cart_checkout_schema($db);cart_ok(az_schema_version($db)===62,'Upgrade replay is harmless.');
$token=az_id();$add=cart_add($products[0],1,$token);$guest=az_cart_current();$cookie=$_COOKIE['azh_cart'];cart_add($products[0],1,$token);
cart_ok(az_cart_view($guest)['items'][0]['quantity']===1,'A repeated guest add is idempotent.');
$_COOKIE['azh_cart']=str_repeat('f',64);cart_ok(az_cart_current()===null,'A forged cookie cannot read another guest cart.');$_COOKIE['azh_cart']=$cookie;
$_SESSION=['user_id'=>2,'password_version'=>1];cart_add($products[0]);cart_add($products[1]);$owned=az_cart_current();az_cart_merge_after_login();$cart=az_cart_current();
cart_ok($cart['id']===$owned['id']&&az_cart_view($cart)['count']===2,'Guest merges into the account cart.');
cart_ok(array_column(az_cart_view($cart)['items'],null,'productId')[$products[0]]['quantity']===2,'Merged duplicate quantity is retained.');
cart_add($products[0],1,$token);cart_ok(array_column(az_cart_view(az_cart_current())['items'],null,'productId')[$products[0]]['quantity']===2,'Guest add receipt survives sign-in and replay.');
$_SESSION=['user_id'=>3,'password_version'=>1];cart_ok(az_cart_current()===null,'Other accounts cannot read the saved cart.');
$otherCart=cart_add($products[1]);$_SESSION=['user_id'=>2,'password_version'=>1];
$cart=az_cart_current();$view=az_cart_view($cart);$line=$view['items'][0];
cart_error(fn()=>az_cart_mutate('set',['lineId'=>$line['id'],'quantity'=>2,'revision'=>$cart['revision']-1,'requestToken'=>az_id()]),409);
cart_error(fn()=>az_cart_mutate('remove',['lineId'=>$db->query("SELECT id FROM shop_cart_lines WHERE cart_id='".$otherCart['cartId']."'")->fetchColumn(),'revision'=>$cart['revision'],'requestToken'=>az_id()]),404);
cart_error(fn()=>cart_add($products[0],99),400);
$prepared=az_cart_prepare($cart);$request=['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$prepared['fingerprint']];
$db->prepare('UPDATE commerce_products SET price_cents=price_cents+1,revision=revision+1 WHERE id=?')->execute([$products[0]]);
cart_ok(array_column(az_cart_view($cart)['items'],null,'productId')[$products[0]]['priceChanged'],'Current price changes are visible.');cart_error(fn()=>az_cart_checkout_start($request),409);
cart_ok((int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn()===0,'A stale price creates no hold or checkout attempt.');
$prepared=az_cart_prepare($cart);$request=['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$prepared['fingerprint']];
$sorted=$prepared['items'];$last=$sorted[count($sorted)-1]['public']['id'];
$db->prepare("UPDATE commerce_product_fulfillment SET shipping_rate='carrier',revision=revision+1 WHERE product_id=?")->execute([$last]);
$attemptPrepared=az_cart_prepare($cart);$badShipping=['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$attemptPrepared['fingerprint']];
cart_error(fn()=>az_cart_checkout_start($badShipping),409);
cart_ok((int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn()===0&&(int)$db->query('SELECT SUM(reserved) FROM commerce_product_fulfillment')->fetchColumn()===0,'A later shipping failure rolls back every item snapshot and reservation.');
$db->prepare("UPDATE commerce_product_fulfillment SET shipping_rate='flat',revision=revision+1 WHERE product_id=?")->execute([$last]);
$db->prepare('UPDATE commerce_product_fulfillment SET on_hand=2,revision=revision+1 WHERE product_id=?')->execute([$products[0]]);
$prepared=az_cart_prepare($cart);$request=['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$prepared['fingerprint']];
$calls=0;$providerPayload=null;$GLOBALS['az_stripe_test_transport']=function(array $payload,string $id)use(&$calls,&$providerPayload):array{$calls++;$providerPayload=$payload;return ['id'=>'cs_test_'.$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];};
$checkout=az_cart_checkout_start($request);$parent=az_cart_checkout_row($checkout['id']);$items=az_cart_checkout_items($parent['id']);
cart_ok($calls===1&&count($providerPayload['line_items'])===2,'One Stripe Checkout contains both products.');
cart_ok(str_starts_with($providerPayload['success_url'],'https://cart.example.invalid/studio/shop-cart-order.php?id='),'Provider returns to the owned subfolder receipt.');
cart_ok((int)$parent['shipping_cents']===500,'Cart sums independently configured product shipping.');
cart_ok(!az_fulfillment_public(['id'=>$products[0]])['inStock'],'The checkout holds the final available units.');
az_cart_checkout_start($request);cart_ok($calls===1,'A checkout retry reuses the original session even when its hold took the final units.');
cart_error(fn()=>cart_add($products[1]),409);cart_error(fn()=>az_cart_checkout_start(array_replace($request,['fingerprint'=>str_repeat('0',64)])),409);
cart_ok(count(az_cart_owned_receipt($buyer,$parent['id'])['items'])===2,'Owned pending receipt includes every snapshot.');cart_error(fn()=>az_cart_owned_receipt($other,$parent['id']),404);
cart_ok(az_shop_buyer_orders($buyer)['orders']===[],'Cart children do not appear as independent checkout sessions.');
$session=['id'=>$parent['session_id'],'client_reference_id'=>$parent['id'],'metadata'=>['azh_cart_checkout_id'=>$parent['id']],'mode'=>'payment','livemode'=>false,'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_cart_fixture123456','amount_subtotal'=>(int)$parent['amount_cents'],'amount_total'=>(int)$parent['amount_cents']+518,'total_details'=>['amount_tax'=>18,'amount_discount'=>0,'amount_shipping'=>500],'shipping_cost'=>['amount_tax'=>0],'shipping_details'=>['name'=>'Fixture buyer','address'=>['line1'=>'100 Test Street','city'=>'Phoenix','state'=>'AZ','postal_code'=>'85001','country'=>'US']]];
$remote=['object'=>'list','has_more'=>false,'data'=>[]];foreach($items as $index=>$item){$tax=$index?11:7;$remote['data'][]=['id'=>'li_fixture'.$item['id'],'price'=>['unit_amount'=>(int)$item['unit_cents'],'product'=>['metadata'=>['azh_cart_item'=>$item['id']]]],'quantity'=>(int)$item['quantity'],'currency'=>'usd','amount_subtotal'=>(int)$item['amount_cents'],'amount_tax'=>$tax,'amount_discount'=>0,'amount_total'=>(int)$item['amount_cents']+$tax];}
$GLOBALS['az_provider_stripe_test_transport']=function($method,$path,$params,$key)use(&$remote):array{cart_ok($method==='GET'&&str_ends_with($path,'/line_items'),'Paid item proof uses a read-only exact session lookup.');return $remote;};
cart_error(fn()=>cart_event('checkout.session.completed',array_replace($session,['amount_total'=>1])),409);cart_ok((int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===0,'A mismatched signed total creates no orders.');
$remote['data'][0]['price']['unit_amount']++;cart_error(fn()=>cart_event('checkout.session.completed',$session),409);$remote['data'][0]['price']['unit_amount']--;
cart_ok((int)$db->query('SELECT COUNT(*) FROM shop_payment_claims')->fetchColumn()===0,'Failed line proof rolls back payment ownership too.');
$eventId='evt_cart_paid123456';cart_event('checkout.session.completed',$session,$eventId);cart_ok(cart_event('checkout.session.completed',$session,$eventId)['duplicate'],'Webhook replay is acknowledged without duplicate writes.');
$parent=az_cart_checkout_row($parent['id']);$orders=az_cart_refund_balances($parent['id']);
cart_ok(count($orders)===2&&array_sum(array_column($orders,'provider_total_cents'))===$session['amount_total'],'Item totals sum exactly to the single payment.');
cart_ok(count(array_unique(array_column($orders,'provider_payment_id')))===1,'Item orders retain the real shared payment intent.');
cart_ok((int)$db->query('SELECT COUNT(*) FROM commerce_shipments')->fetchColumn()===2,'Both items have independent fulfillment.');
cart_ok(az_cart_view(az_cart_current())['count']===0,'Confirmed payment removes exactly the purchased cart lines.');
cart_event('checkout.session.completed',$session);cart_ok((int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===2,'A second provider event for the same payment remains idempotent.');
$refund=['id'=>'re_cart_dashboard123456','payment_intent'=>$session['payment_intent'],'currency'=>'usd','amount'=>1000,'status'=>'succeeded','metadata'=>[]];$charge=['payment_intent'=>$session['payment_intent'],'currency'=>'usd','amount_refunded'=>1000,'refunds'=>['data'=>[$refund],'has_more'=>false]];
cart_event('charge.refunded',$charge);cart_ok(az_cart_checkout_row($parent['id'])['state']==='refund_review','A Dashboard refund requires explicit item allocation.');cart_ok(array_sum(array_column(az_cart_refund_balances($parent['id']),'refunded_cents'))===0,'Unallocated refund never guesses which item was returned.');
$orderId=array_key_first($orders);cart_error(fn()=>az_cart_refund_admin_allocate($other,['refundId'=>$refund['id'],'allocations'=>[]]),403);
cart_error(fn()=>az_cart_refund_admin_allocate($admin,['refundId'=>$refund['id'],'allocations'=>[$orderId=>['merchandise'=>999]]]),409);
az_cart_refund_admin_allocate($admin,['refundId'=>$refund['id'],'allocations'=>[$orderId=>['merchandise'=>1000]]]);cart_ok(az_cart_checkout_row($parent['id'])['state']==='partially_refunded','Exact authorized allocation resolves refund review.');
cart_event('charge.refunded',$charge);cart_ok(array_sum(array_column(az_cart_refund_balances($parent['id']),'refunded_cents'))===1000,'Repeated refund event does not allocate twice.');
cart_event('charge.dispute.created',['payment_intent'=>$session['payment_intent']]);cart_ok(count(array_filter(az_cart_refund_balances($parent['id']),fn($o)=>$o['state']==='disputed'))===2,'A dispute holds every item on the payment.');
cart_event('charge.dispute.closed',['payment_intent'=>$session['payment_intent'],'status'=>'won']);cart_ok(az_cart_refund_balances($parent['id'])[$orderId]['state']==='partially_refunded','Winning a dispute retains the verified item refund.');
cart_error(fn()=>az_cart_refund_admin_allocate($admin,['refundId'=>$refund['id'],'allocations'=>[$orderId=>['merchandise'=>1000]]]),409);
cart_add($products[1]);$cart=az_cart_current();$prepared=az_cart_prepare($cart);$request=['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$prepared['fingerprint']];
$GLOBALS['az_stripe_test_transport']=function()use(&$calls):array{$calls++;throw new AzHttpError(502,'Fixture timeout','provider_unavailable');};cart_error(fn()=>az_cart_checkout_start($request),502);$open=az_cart_open_checkout($cart['id']);cart_ok($open['state']==='creating','Uncertain provider outcome retains its original checkout and holds.');
$GLOBALS['az_stripe_test_transport']=function($payload,$id)use(&$calls):array{$calls++;return ['id'=>'cs_test_'.$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];};az_cart_checkout_start($request);$open=az_cart_open_checkout($cart['id']);
$cancelCalls=[];$GLOBALS['az_provider_stripe_test_transport']=function($method,$path,$params,$key)use(&$cancelCalls,$open):array{$cancelCalls[]=$method;return ['id'=>$open['session_id'],'status'=>$method==='GET'?'open':'expired','livemode'=>false,'metadata'=>['azh_cart_checkout_id'=>$open['id']]];};
az_cart_checkout_cancel($open['id']);az_cart_checkout_cancel($open['id']);cart_ok($cancelCalls===['GET','POST']&&az_cart_open_checkout($cart['id'])===null,'Cancellation verifies and expires once, then releases all holds.');
cart_ok(az_cart_view(az_cart_current())['count']===1,'Cancellation retains cart contents for another checkout.');
cart_ok(az_shop_auth_return('shop-cart-order.php?id='.$parent['id'])==='shop-cart-order.php?id='.$parent['id']&&az_shop_auth_return('shop-cart-order.php?id[]=bad')==='','Receipt auth return is validated.');
echo 'Shop cart, grouped checkout, signed item proof, ownership, refunds and recovery: '.$checks." checks passed.\n";
