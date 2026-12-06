<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/shop-homepage-view.php';
require_once __DIR__.'/../includes/creative-card-links.php';
require_once __DIR__.'/../includes/creative-digital-view.php';
if(is_file(AZ_CONFIG_FILE))throw new RuntimeException('Use a disposable digital card fixture.');
session_id('digital-card-fixture');session_start();$_SESSION=['user_id'=>3,'password_version'=>1];
$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('digital-fixture-',6),'features'=>['creator_club_test_grants'=>true]];
putenv('AZH_STRIPE_SECRET_KEY=sk_test_digital_card_fixture_only');
putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_digital_card_fixture_only');
putenv('AZH_PUBLIC_BASE_URL=https://fixture.example.invalid/studio');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');$GLOBALS['az_database']=$db;az_create_schema($db);
$checks=0;
function digital_ok(bool $condition,string $label):void{global $checks;if(!$condition)throw new RuntimeException($label);$checks++;}
function digital_denied(callable $fn,int $status,?string $code=null):void{
    try{$fn();}catch(AzHttpError $e){digital_ok($e->status===$status&&($code===null||$code===$e->errorCode),'Expected '.$status.'/'.($code??'any').', got '.$e->status.'/'.$e->errorCode.': '.$e->getMessage());return;}
    throw new RuntimeException('Expected rejection '.$status.' '.($code??''));
}
foreach([1=>'admin',2=>'model',3=>'fan',4=>'fan',5=>'model'] as $id=>$role){
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Digital '.$id,'digital-'.$id.'@example.invalid','fixture-hash',az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin=az_account_user(1);$model=az_account_user(2);$buyer=az_account_user(3);$other=az_account_user(4);$otherModel=az_account_user(5);
az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'digital-fixture'],2);
$physical=az_commerce_product_save($admin,['title'=>'Physical fixture','priceCents'=>2500,'checkoutMode'=>'stripe','state'=>'active'])['id'];
digital_ok(!az_digital_ready($db)&&az_shop_product_available($physical)['id']===$physical,'Optional digital tables do not affect the existing storefront.');
function digital_asset(int $owner,string $mime='image/png'):string {
    $id=az_id();
    az_db()->prepare("INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at) VALUES(?,?,?,?,4,4,1,?)")
        ->execute([$id,$owner,hash('sha256',$id),$mime,az_now()]);
    return $id;
}
$asset=digital_asset(2);$videoAsset=digital_asset(2,'video/mp4');$clip=az_id();$card=az_id();
$design=['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],
    'faces'=>array_fill_keys(['front','back','left','right'],['$asset'=>$asset]),
    'media'=>['clips'=>[['id'=>$clip,'file'=>['$asset'=>$videoAsset]]],'hotspots'=>['left'=>[['clip'=>$clip,'x'=>0,'y'=>0,'w'=>1,'h'=>1]]]]];
az_creative_save(['id'=>$card,'kind'=>'card','revision'=>0,'name'=>'Gift design','data'=>$design],2);
az_creative_publish($model,['id'=>$card,'revision'=>1,'protectVideos'=>true,'password'=>'fixture-card-password']);
$source=az_creative_card($card,null);$version=$source['version_id'];
$request=['card'=>$card,'version'=>$version,'title'=>'Birthday <greeting>','description'=>'Send a personalized greeting.','priceCents'=>1400,'rights'=>true];
digital_denied(fn()=>az_digital_submit($buyer,$request),403);
digital_denied(fn()=>az_digital_submit($model,array_replace($request,['rights'=>false])),400,'digital_rights_required');
digital_denied(fn()=>az_digital_submit($otherModel,$request),409);
digital_denied(fn()=>az_digital_submit($model,array_replace($request,['version'=>az_id()])),409);
$edition=az_digital_submit($model,$request)['id'];
digital_ok(az_digital_ready($db)&&az_schema_version($db)===73,'Additive schema initializes without advancing core version.');
digital_ok((int)$db->query('SELECT COUNT(*) FROM creative_digital_assets')->fetchColumn()===2,'Both artwork and uploaded clip are pinned.');
digital_denied(fn()=>az_digital_submit($model,$request),409,'digital_review_pending');
digital_denied(fn()=>az_digital_preview(['digitalEdition'=>$edition],$buyer),404);
digital_denied(fn()=>az_digital_review($model,['id'=>$edition,'revision'=>1,'decision'=>'approve']),403);
digital_ok(az_digital_preview(['digitalEdition'=>$edition],$admin)['id']===$edition&&az_digital_preview(['digitalEdition'=>$edition],$model)['id']===$edition,'Only creator and admin can inspect pending review art.');
digital_ok(az_digital_listing_for_card($card)===null,'Pending card is not sold.');
$approved=az_digital_review($admin,['id'=>$edition,'revision'=>1,'decision'=>'approve']);
$product=$approved['productId'];
digital_denied(fn()=>az_digital_review($admin,['id'=>$edition,'revision'=>1,'decision'=>'approve']),409);
$public=az_shop_product_available($product);
digital_ok($public['checkoutMode']==='digital_card'&&$public['digitalEdition']===$edition&&$public['stripeReady']&&!$public['localEnabled'],'Reviewed digital type and Stripe purchase availability.');
digital_ok(!$public['fulfillment']['shippingEnabled']&&$public['fulfillment']['stockMode']==='unlimited'&&empty($public['hasVariants']),'Digital cards have no physical fulfillment or size/color options.');
digital_ok($public['creativeCard']['digital']&&str_contains($public['images'][0]['src'],'face=front')&&str_contains($public['creativeCard']['url'],'digitalEdition='.$edition),'Real cover and edition-bound 3D preview.');
digital_ok(az_digital_preview(['digitalEdition'=>$edition,'digitalProduct'=>$product],null)['id']===$edition,'Guest can inspect reviewed public faces.');
digital_ok(az_shop_store_counts()[$public['category']]>=1 && in_array($product,array_column(az_shop_store_page(az_shop_homepage_public(),['category'=>$public['category']])['products'],'id'),true),'Counts and pagination include the approved product.');
digital_ok(az_digital_listing_for_card($card,1,2,$source['content']['faces'],'5x7')['id']===$product && az_digital_listing_for_card($card,2,2)===null,'Post offer binds exact owner and revision.');
digital_ok(az_digital_listing_for_card($card,1,2,array_replace($source['content']['faces'],['right'=>az_id()]),'5x7')===null,'Post artwork must match all rendered faces.');
$attachment=['card_id'=>$card,'card_revision'=>1,'owner_id'=>2,'print_size'=>'5x7'];foreach($source['content']['faces'] as $side=>$face)$attachment[$side.'_asset']=$face;
ob_start();az_render_digital_attachment_offer($attachment);$markup=ob_get_clean();
digital_ok(str_contains($markup,'Personalize digital card')&&str_contains($markup,'Birthday &lt;greeting&gt;')&&!str_contains($markup,$asset),'Escaped shoppable post metadata has no storage asset ID.');
digital_denied(fn()=>az_cart_line_product(['product_id'=>$product,'variant_key'=>'']),409,'digital_checkout_required');
digital_denied(fn()=>az_commerce_order_record($admin,['productId'=>$product]),409,'digital_checkout_required');
digital_denied(fn()=>az_local_create_order(['productId'=>$product]),409,'digital_checkout_required');
digital_denied(fn()=>az_commerce_product_save($admin,['id'=>$product,'title'=>'Convert','priceCents'=>1400,'revision'=>1,'checkoutMode'=>'stripe','state'=>'active']),409,'digital_product_managed');
digital_denied(fn()=>az_fulfillment_save($db,$product,[],1),409,'digital_checkout_required');
digital_denied(fn()=>az_local_save_product_settings($db,$product,[]),409,'digital_checkout_required');
$category=$public['category'];$db->prepare('UPDATE shop_categories SET active=0 WHERE slug=?')->execute([$category]);
digital_denied(fn()=>az_shop_product_available($product),404);
digital_denied(fn()=>az_digital_preview(['digitalEdition'=>$edition,'digitalProduct'=>$product],null),404);
$db->prepare('UPDATE shop_categories SET active=1 WHERE slug=?')->execute([$category]);
// Digital cards participate in the established native price campaign engine.
$sale=az_id();
$db->prepare("INSERT INTO shop_sale_campaigns(id,title,kind,value_amount,scope,state,created_by,published_at,created_at,updated_at)
    VALUES(?,'Digital fixture promotion','fixed',200,'products','published',1,?,?,?)")->execute([$sale,az_now(),az_now(),az_now()]);
$db->prepare('INSERT INTO shop_sale_products(campaign_id,product_id) VALUES(?,?)')->execute([$sale,$product]);
$GLOBALS['az_sale_generation']=($GLOBALS['az_sale_generation']??0)+1;
digital_ok(az_shop_product_available($product)['priceCents']===1200&&az_digital_listing_for_card($card)['priceCents']===1200,'Native promotions advertise one price across Shop and posts.');
$db->prepare("UPDATE shop_sale_campaigns SET state='paused' WHERE id=?")->execute([$sale]);$GLOBALS['az_sale_generation']++;
$greeting=['recipient'=>'Sam','sender'=>'Alex','message'=>"Private <message>\nHappy birthday!",'animation'=>'auto'];
$checkout=['productId'=>$product,'digitalEdition'=>$edition,'quantity'=>1,'clientToken'=>az_id(),'channel'=>'shop','greeting'=>$greeting,'expectedUnitCents'=>1400];
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['digitalEdition'=>''])),409,'digital_edition_changed');
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['quantity'=>2])),400,'digital_quantity');
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['greeting'=>'x'])),400);
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['expectedUnitCents'=>1300])),409,'price_changed');
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['productId'=>$physical])),409,'digital_edition_changed');
$calls=0;$payload=null;
$GLOBALS['az_stripe_test_transport']=static function(array $data,string $attempt)use(&$calls,&$payload):array{
    $calls++;$payload=$data;
    return ['id'=>'cs_test_'.$attempt,'url'=>'https://checkout.stripe.com/c/pay/fixture-'.$attempt];
};
$result=az_stripe_checkout_start($checkout);
$a=$db->query('SELECT * FROM commerce_checkout_attempts')->fetch();$intent=az_digital_intent($db,$a['id']);
digital_ok($calls===1&&$intent['edition_id']===$edition&&$intent['share_token']===null&&$intent['order_id']===null,'Checkout creates an undelivered immutable intent.');
digital_ok($payload['line_items'][0]['quantity']===1&&$payload['line_items'][0]['price_data']['unit_amount']===1400&&!isset($payload['shipping_address_collection'])&&!isset($payload['shipping_options'])&&!str_contains(json_encode($payload),'Private <message>'),'Stripe receives only price/attempt details, not the greeting or shipping.');
digital_ok(az_stripe_checkout_start($checkout)===$result&&$calls===1,'Same greeting retry uses same provider session.');
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['greeting'=>array_replace($greeting,['message'=>'Other'])])),409,'digital_attempt_mismatch');
digital_ok(az_digital_customer_rows($db,3)['items']===[],'No card delivery on browser return or before payment.');
$send=static function(string $id,string $type,array $obj):array{
    $raw=json_encode(['id'=>'evt_digital_'.$id,'object'=>'event','livemode'=>false,'type'=>$type,'data'=>['object'=>$obj]],JSON_THROW_ON_ERROR);
    $now=time();return az_stripe_webhook_receive($raw,'t='.$now.',v1='.hash_hmac('sha256',$now.'.'.$raw,'whsec_digital_card_fixture_only'));
};
$session=['id'=>$a['session_id'],'object'=>'checkout.session','livemode'=>false,'mode'=>'payment','client_reference_id'=>$a['id'],
    'metadata'=>['azh_attempt_id'=>$a['id']],'amount_subtotal'=>1400,'amount_total'=>1400,'total_details'=>['amount_tax'=>0,'amount_shipping'=>0,'amount_discount'=>0],
    'currency'=>'usd','payment_status'=>'unpaid','payment_intent'=>'pi_digital_fixture_123456'];
$send('unpaid','checkout.session.completed',$session);
digital_ok(az_digital_customer_rows($db,3)['items']===[],'Unpaid signed event does not grant delivery.');
$session['payment_status']='paid';
digital_denied(fn()=>$send('badamount','checkout.session.completed',array_replace($session,['amount_total'=>1399])),409);
$send('paid','checkout.session.completed',$session);$send('paidAgain','checkout.session.completed',$session);
$d=az_digital_intent($db,$a['id']);$token=$d['share_token'];
digital_ok(az_valid_id($token)&&az_valid_id($d['order_id'])&&count(az_digital_customer_rows($db,3)['items'])===1&&az_digital_customer_rows($db,4)['items']===[],'Signed confirmed payment grants exactly one buyer-owned shareable greeting.');
digital_ok((int)$db->query('SELECT COUNT(*) FROM creative_print_orders')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM commerce_shipments')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM commerce_stock_reservations')->fetchColumn()===0,'No physical order, shipment or stock reservation.');
$shared=az_digital_delivery_public($token);
digital_ok($shared['greeting']['message']===$greeting['message']&&$shared['card']['content']['faces']===$source['content']['faces']&&$shared['card']['version_id']===$edition,'Unlisted recipient gets precisely purchased art and personalization.');
digital_ok(!az_creative_card_is_unlocked($shared['card']),'Purchased card keeps the clip password requirement.');
digital_denied(fn()=>az_creative_card_unlock($shared['card'],'wrong-password'),403);
az_creative_card_unlock($shared['card'],'fixture-card-password');
digital_ok(az_creative_card_is_unlocked($shared['card']),'Video unlock applies to purchased link and edition.');
digital_denied(fn()=>az_digital_customer_update($other,['id'=>$d['id'],'revision'=>1,'action'=>'rotate']),404);
az_digital_customer_update($buyer,['id'=>$d['id'],'revision'=>1,'action'=>'save']+array_replace($greeting,['message'=>'Edited']));
digital_ok(az_digital_delivery_public($token)['greeting']['message']==='Edited','Buyer may edit personal text without editing the artwork.');
digital_denied(fn()=>az_digital_customer_update($buyer,['id'=>$d['id'],'revision'=>1,'action'=>'rotate']),409);
az_digital_customer_update($buyer,['id'=>$d['id'],'revision'=>2,'action'=>'rotate']);
digital_denied(fn()=>az_digital_delivery_public($token),404);
$d=az_digital_intent($db,$a['id']);$token=$d['share_token'];
digital_ok(!az_creative_card_is_unlocked(az_digital_delivery_public($token)['card']),'Replacement link invalidates old clip unlock.');
az_digital_customer_update($buyer,['id'=>$d['id'],'revision'=>3,'action'=>'revoke']);
digital_denied(fn()=>az_digital_delivery_public($token),404);
az_digital_customer_update($buyer,['id'=>$d['id'],'revision'=>4,'action'=>'rotate']);
$d=az_digital_intent($db,$a['id']);$token=$d['share_token'];
// Club reward matches the creator, tier, mode and currently paid access.
$tier=az_creator_club_tier($model,'Digital Club','A member reward',1500)['id'];
az_creator_club_review($admin,'tier',$tier,1,'approve');
az_digital_reward_save($model,['edition'=>$edition,'tier'=>$tier]);
$reward=$db->query('SELECT * FROM creative_digital_rewards')->fetch();
digital_denied(fn()=>az_digital_claim_reward($buyer,['id'=>$reward['id']]+$greeting),404);
az_creator_club_test_grant($admin,3,2,$tier,30);
$offers=az_digital_reward_offers(2,3);
digital_ok(count($offers)===1&&$offers[0]['mode']==='test'&&az_digital_reward_offers(2,4)===[],'Only an eligible member sees the reward.');
$r=az_digital_claim_reward($buyer,['id'=>$reward['id']]+$greeting);
$duplicate=az_digital_claim_reward($buyer,['id'=>$reward['id']]+array_replace($greeting,['message'=>'Ignored duplicate']));
digital_ok($r['id']===$duplicate['id']&&$duplicate['existing'],'One claim per reward, fan and mode; repeat cannot replace greeting.');
$q=$db->prepare('SELECT * FROM creative_digital_deliveries WHERE id=?');$q->execute([$r['id']]);$claimed=$q->fetch();
digital_ok(az_digital_delivery_public($claimed['share_token'])['greeting']['message']===$greeting['message']&&(int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===1,'Reward generates no charge or order.');
az_digital_reward_pause($model,['id'=>$reward['id'],'revision'=>1]);
digital_denied(fn()=>az_digital_delivery_public($claimed['share_token']),404);
az_digital_reward_save($model,['edition'=>$edition,'tier'=>$tier]);
digital_ok(az_digital_delivery_public($claimed['share_token'])['greeting']['source']==='reward','Restored reward respects the existing current grant.');
putenv('AZH_STRIPE_SECRET_KEY=sk_live_digital_fixture_only');
digital_denied(fn()=>az_digital_delivery_public($claimed['share_token']),404);
digital_denied(fn()=>az_digital_delivery_public($token),404);
putenv('AZH_STRIPE_SECRET_KEY=sk_test_digital_card_fixture_only');
// A real paid-period origin requires a linked verified subscription invoice.
// A fixture with an arbitrary non-billing grant cannot become a live reward.
$period=az_id();$subscription=az_id();$now=az_now();$ends=gmdate('Y-m-d\TH:i:s\Z',time()+86400);
$db->prepare("INSERT INTO creator_club_entitlements(id,fan_id,creator_id,tier_id,origin,begins_at,ends_at,created_by,created_at)
    VALUES(?,4,2,?,'stripe_club_live',?,?,1,?)")->execute([$period,$tier,$now,$ends,$now]);
digital_ok(az_digital_reward_access($db,4,az_digital_reward_row($db,$reward['id']))===null,'Paid origin alone does not grant membership reward access.');
$db->prepare("INSERT INTO creator_club_subscriptions(id,fan_id,creator_id,tier_id,tier_title,monthly_cents,mode,state,payload,expires_epoch,created_at,updated_at)
    VALUES(?,4,2,?,'Digital Club',1500,'live','subscribed','{}',?,?,?)")->execute([$subscription,$tier,time()+86400,$now,$now]);
$db->prepare("INSERT INTO creator_club_subscription_invoices(invoice_id,subscription_id,entitlement_id,payment_intent,total_cents,paid_at)
    VALUES('in_digital_fixture',?,?,'pi_digital_club_fixture',1500,?)")->execute([$subscription,$period,$now]);
digital_ok(az_digital_reward_access($db,4,az_digital_reward_row($db,$reward['id']))==='live','Verified paid-period record grants the live reward.');
$liveReward=az_digital_claim_reward($other,['id'=>$reward['id']]+$greeting);
$lr=$db->prepare('SELECT share_token FROM creative_digital_deliveries WHERE id=?');$lr->execute([$liveReward['id']]);$liveToken=$lr->fetchColumn();$lr->closeCursor();
digital_ok(az_digital_delivery_public($liveToken)['greeting']['mode']==='live','Live reward delivery is independent of Stripe test mode records.');
$db->exec("INSERT INTO creator_club_payment_restrictions(payment_intent,refunded) VALUES('pi_digital_club_fixture',1)");
digital_denied(fn()=>az_digital_delivery_public($liveToken),404);

$db->exec("UPDATE creator_club_entitlements SET revoked_at='".az_now()."' WHERE fan_id=3");
digital_denied(fn()=>az_digital_delivery_public($claimed['share_token']),404);
digital_ok(az_digital_delivery_public($token)['greeting']['source']==='purchase','A paid card is independent of Club access.');
az_digital_listing_action($model,['id'=>$edition,'revision'=>2,'action'=>'pause']);
digital_denied(fn()=>az_shop_product_available($product),404);
digital_ok(az_digital_delivery_public($token)['card']['version_id']===$edition,'Pausing sales preserves previously paid greetings.');
az_digital_listing_action($model,['id'=>$edition,'revision'=>3,'action'=>'resume']);
digital_ok(az_shop_product_available($product)['digitalEdition']===$edition,'Resume uses same reviewed design.');
// New edition hides the old listing until approval, but retains paid snapshot.
$newAsset=digital_asset(2);$design['faces']['front']=['$asset'=>$newAsset];
az_creative_save(['id'=>$card,'kind'=>'card','revision'=>1,'name'=>'Edited card','data'=>$design],2);
az_creative_publish($model,['id'=>$card,'revision'=>2]);
digital_denied(fn()=>az_shop_product_available($product),404);
digital_ok(az_digital_delivery_public($token)['card']['content']['faces']['front']===$asset,'Republish does not replace purchased art.');
$newVersion=az_creative_card($card,null)['version_id'];
$next=az_digital_submit($model,array_replace($request,['version'=>$newVersion,'title'=>'Revised digital','priceCents'=>1600]))['id'];
digital_ok(az_digital_review($admin,['id'=>$next,'revision'=>1,'decision'=>'approve'])['productId']===$product,'Approval updates same catalog SKU without changing purchase identity.');
digital_ok(az_shop_product_available($product)['digitalEdition']===$next&&az_shop_product_available($product)['priceCents']===1600,'New public edition uses new reviewed price and art.');
digital_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['clientToken'=>az_id()])),409,'digital_edition_changed');
digital_denied(fn()=>az_stripe_checkout_start($checkout),409,'checkout_finished');
$oldArt=gmdate('Y-m-d\TH:i:s\Z',time()-172800);
$db->prepare('UPDATE creative_assets SET updated_at=?')->execute([$oldArt]);
az_creative_remove_publication($card,2,2,true);az_creative_collect_media(2);
digital_ok(az_creative_asset($asset,2)['id']===$asset&&az_creative_asset($videoAsset,2)['id']===$videoAsset&&az_digital_delivery_public($token)['card']['content']['faces']['front']===$asset,'Deleting source project and garbage collection cannot destroy the paid edition.');
$totals=az_digital_creator_totals($db,2);
digital_ok(count($totals)===1&&$totals[0]['mode']==='test'&&(int)$totals[0]['paid_cents']===1400&&az_digital_creator_totals($db,5)===[],'Creator sales attributed separately by mode and owner.');
$send('dispute','charge.dispute.created',['object'=>'dispute','payment_intent'=>$session['payment_intent'],'status'=>'needs_response']);
digital_denied(fn()=>az_digital_delivery_public($token),404);
$send('won','charge.dispute.closed',['object'=>'dispute','payment_intent'=>$session['payment_intent'],'status'=>'won']);
digital_ok(az_digital_delivery_public($token)['card']['version_id']===$edition,'Verified dispute won restores eligible delivery.');
$send('refund','charge.refunded',['object'=>'charge','payment_intent'=>$session['payment_intent'],'amount'=>1400,'amount_refunded'=>200]);
digital_denied(fn()=>az_digital_delivery_public($token),404);
digital_ok(!az_digital_customer_rows($db,3)['items'][0]['available'],'Refunded order is no longer deliverable.');
digital_ok((int)az_digital_creator_totals($db,2)[0]['refunded_cents']===200,'Refunds reflected in creator totals.');
// Verify no failure of regular storefront while the optional feature is incomplete.
$q->closeCursor();
$db->exec('DROP TABLE creative_digital_assets');
digital_ok(!az_digital_ready($db)&&az_shop_product_available($physical)['id']===$physical&&az_digital_listing_for_card($card)===null,'Incomplete optional schema is fail-closed only for digital cards.');
digital_denied(fn()=>az_digital_delivery_public($token),404);
az_creative_collect_media(2);
digital_ok(az_creative_asset($asset,2)['id']===$asset,'Partial schema protects paid media from collection.');
az_digital_db();
digital_ok(az_digital_ready($db)&&(int)$db->query('SELECT COUNT(*) FROM creative_digital_assets')->fetchColumn()===5,'Repair reconstructs both immutable edition asset sets.');
echo "Digital shop approval, catalog, verified checkout, private delivery, Club rewards and recovery: $checks checks passed.\n";
