<?php
declare(strict_types=1);
$root=realpath($argv[1]??'');if(!$root||!is_file($root.'/.shop-hero-test-copy'))throw new RuntimeException('Disposable review fixture required.');require $root.'/includes/bootstrap.php';
if(session_status()!==PHP_SESSION_ACTIVE){session_id('review-preview-fixture');session_start();}
putenv('AZH_STRIPE_SECRET_KEY=sk_live_review_acceptance_fixture_long');putenv('AZH_STRIPE_ALLOW_LIVE=1');putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_review_acceptance_fixture_long');putenv('AZH_PUBLIC_BASE_URL=https://reviews.example.invalid/studio');
$product=substr(hash('sha256','azstudio-starter-v1:demo-hoodie'),0,32);$db=az_db();$variant='';
if(az_variant_settings($product)['enabled'])foreach(az_variant_rows($product,true)as$v){if(az_variant_available($v)===null||az_variant_available($v)>1){$variant=$v['id'];break;}}
else $db->prepare('UPDATE commerce_product_fulfillment SET on_hand=100 WHERE product_id=?')->execute([$product]);
$GLOBALS['az_stripe_test_transport']=static fn(array$p,string$id):array=>['id'=>'cs_'.$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];
foreach([102,103]as$uid){
 $user=az_account_user($uid);if(az_review_purchase($uid,$product))continue;$_SESSION=['user_id'=>$uid,'password_version'=>1];
 $token=az_id();az_stripe_checkout_start(['productId'=>$product,'variantId'=>$variant,'quantity'=>1,'clientToken'=>$token]);
 $q=$db->prepare('SELECT * FROM commerce_checkout_attempts WHERE attempt_key=?');$q->execute([hash('sha256',session_id().'|'.$uid.'|'.$token)]);$a=$q->fetch();
 $fee=(int)$a['shipping_fee_cents'];$event=['id'=>$a['session_id'],'mode'=>'payment','livemode'=>true,'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_review_acceptance_'.$a['id'],'client_reference_id'=>$a['id'],'metadata'=>['azh_attempt_id'=>$a['id']],'amount_subtotal'=>(int)$a['amount_cents'],'amount_total'=>(int)$a['amount_cents']+$fee,'total_details'=>['amount_tax'=>0,'amount_shipping'=>$fee,'amount_discount'=>0],'shipping_details'=>['name'=>'Synthetic buyer','address'=>['line1'=>'100 Fixture Street','city'=>'Phoenix','state'=>'AZ','postal_code'=>'85001','country'=>'US']]];
 $raw=json_encode(['object'=>'event','id'=>'evt_review_acceptance_'.$a['id'],'type'=>'checkout.session.completed','livemode'=>true,'data'=>['object'=>$event]],JSON_THROW_ON_ERROR);$t=time();az_stripe_webhook_receive($raw,'t='.$t.',v1='.hash_hmac('sha256',$t.'.'.$raw,'whsec_review_acceptance_fixture_long'));
}
if(!az_review_owned(103,$product)){$r=az_review_mutate(az_account_user(103),'save',['productId'=>$product,'rating'=>5,'title'=>'Synthetic acceptance review','body'=>'Fixture review for layout and moderation acceptance.','publicName'=>'Fixture shopper','requestToken'=>az_id()]);az_review_mutate(az_account_user(100),'publish',['id'=>$r['id'],'revision'=>1,'requestToken'=>az_id()]);}
echo json_encode(['product'=>$product,'eligibleFixtureBuyer'=>102]);
