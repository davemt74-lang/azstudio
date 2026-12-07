<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/creative-campaign-view.php';
require_once __DIR__.'/../includes/news-feed-view.php';
if(is_file(AZ_CONFIG_FILE))throw new RuntimeException('Run in a disposable uninstalled campaign fixture.');
session_id('card-campaign-fixture-'.bin2hex(random_bytes(6)));session_start();
$_SESSION=['user_id'=>3,'password_version'=>1];$_COOKIE=[];
$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('campaign-fixture-',6),'features'=>['creator_club_test_grants'=>true]];
putenv('AZH_STRIPE_SECRET_KEY=sk_test_campaign_fixture_only');
putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_campaign_fixture_only');
putenv('AZH_PUBLIC_BASE_URL=https://fixture.example.invalid/studio');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');$GLOBALS['az_database']=$db;az_create_schema($db);
$checks=0;
function campaign_ok(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function campaign_denied(callable $operation,int $status,?string $code=null):void{
    try{$operation();}catch(AzHttpError $e){campaign_ok($e->status===$status&&($code===null||$code===$e->errorCode),'Expected '.$status.'/'.($code??'any').', got '.$e->status.'/'.$e->errorCode.': '.$e->getMessage());return;}
    throw new RuntimeException('Expected rejection '.$status.'/'.($code??'any'));
}
function campaign_actor(int $id):void{$_SESSION['user_id']=$id;$_SESSION['password_version']=1;}
function campaign_date(int $stamp):string{return (new DateTimeImmutable('@'.$stamp))->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i');}
function campaign_event(string $type,array $obj,string $mode='test',?string $event=null):array{
    $raw=json_encode(['id'=>$event??('evt_campaign_'.az_id()),'object'=>'event','livemode'=>$mode==='live','type'=>$type,'data'=>['object'=>$obj]],JSON_THROW_ON_ERROR);
    $now=time();return az_stripe_webhook_receive($raw,'t='.$now.',v1='.hash_hmac('sha256',$now.'.'.$raw,'whsec_campaign_fixture_only'));
}
function campaign_payment(array $a):array{
    return ['id'=>$a['session_id'],'object'=>'checkout.session','livemode'=>$a['mode']==='live','mode'=>'payment','client_reference_id'=>$a['id'],
        'metadata'=>['azh_attempt_id'=>$a['id']],'amount_subtotal'=>(int)$a['amount_cents'],'amount_total'=>(int)$a['amount_cents'],
        'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_campaign_'.$a['id'],'total_details'=>['amount_tax'=>0,'amount_shipping'=>0,'amount_discount'=>0]];
}
function campaign_attempt(string $product,string $mode='test'):array{
    $q=az_db()->prepare("SELECT * FROM commerce_checkout_attempts WHERE product_id=? AND mode=? AND state='open' ORDER BY created_at DESC,id DESC");$q->execute([$product,$mode]);return $q->fetch()?:throw new RuntimeException('Open checkout unavailable.');
}
foreach([1=>'admin',2=>'model',3=>'fan',4=>'fan',5=>'model'] as $id=>$role){
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Campaign '.$id,'campaign-'.$id.'@example.invalid','fixture-hash',az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin=az_account_user(1);$model=az_account_user(2);$buyer=az_account_user(3);$fan=az_account_user(4);$otherModel=az_account_user(5);
az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'campaign-fixture'],2);
$ordinary=az_commerce_product_save($admin,['title'=>'Ordinary Shop product','priceCents'=>2500,'checkoutMode'=>'stripe','state'=>'active'])['id'];
campaign_ok(!az_card_campaign_ready($db)&&az_shop_product_available($ordinary)['priceCents']===2500,'Optional tables do not block the existing Shop.');
campaign_ok(az_card_campaign_public_rows(null,$buyer)===[],'Feed starts normally before campaign tables exist.');
az_card_campaign_db();
campaign_ok(az_schema_version($db)===73&&az_card_campaign_ready($db),'Campaign setup does not advance the installed schema version.');
az_prepare_storage();
function campaign_asset(string $bytes,string $mime):string{
    $id=az_id();$size=strlen($bytes);
    az_db()->prepare('INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at) VALUES(?,2,?,?,?,?,1,?)')->execute([$id,hash('sha256',$bytes),$mime,$size,$size,az_now()]);
    file_put_contents(az_creative_asset_path($id),$bytes);return $id;
}
$face=campaign_asset(file_get_contents(AZ_ROOT.'/assets/shop-demo-bottle-v157.webp'),'image/webp');
$im=imagecreatetruecolor(3300,2550);
imagefill($im,0,0,imagecolorallocate($im,250,235,220));ob_start();imagejpeg($im,null,80);$jpeg=ob_get_clean();imagedestroy($im);
$sheet=campaign_asset($jpeg,'image/jpeg');
function campaign_design(string $name):string{
    global $face;
    $id=az_id();az_creative_save(['id'=>$id,'kind'=>'card','revision'=>0,'name'=>$name,'data'=>['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],
        'faces'=>array_fill_keys(['front','back','left','right'],['$asset'=>$face])]],2);return $id;
}
function campaign_print(string $title,string $method='self'):array{
    global $admin,$model,$sheet,$db;
    $card=campaign_design($title);$edition=az_print_submit($model,['cardId'=>$card,'requestId'=>az_id(),'revision'=>1,'title'=>$title,'price'=>'20.00','description'=>'Reviewed printed card','outside'=>$sheet,'inside'=>$sheet,'printMethod'=>$method])['id'];
    $product=az_print_review($admin,['id'=>$edition,'decision'=>'approved'])['productId'];
    $db->prepare("UPDATE commerce_products SET state='active',revision=revision+1 WHERE id=?")->execute([$product]);
    $db->prepare("UPDATE commerce_product_fulfillment SET stock_mode='tracked',on_hand=20 WHERE product_id=?")->execute([$product]);
    return [$product,$edition];
}
[$print,$printEdition]=campaign_print('Limited print');
[$promo,$promoEdition]=campaign_print('Complimentary print','azhottie');
[$pre,$preEdition]=campaign_print('Pre-sale print','azhottie');
$card=campaign_design('Digital collectible');
az_creative_publish($model,['id'=>$card,'revision'=>1]);$edition=az_digital_submit($model,['card'=>$card,'version'=>az_creative_card($card,null)['version_id'],'title'=>'Monthly collectible','priceCents'=>1400,'rights'=>true])['id'];
$digital=az_digital_review($admin,['id'=>$edition,'revision'=>1,'decision'=>'approve'])['productId'];
$tier=az_creator_club_tier($model,'Card Club','Monthly collectibles',1500)['id'];az_creator_club_review($admin,'tier',$tier,1,'approve');
$foreignTier=az_creator_club_tier($otherModel,'Other Club','Other creator',1500)['id'];az_creator_club_review($admin,'tier',$foreignTier,1,'approve');
az_creator_club_test_grant($admin,3,2,$tier,30);
function campaign_body(array $products,array $extra=[]):array{
    $ids=array_keys($products);$revs=[];foreach($ids as $p)$revs[$p]=(int)az_commerce_row($p)['revision'];
    return array_replace(['id'=>az_id(),'revision'=>0,'title'=>'Card campaign fixture','description'=>'Member launch announcement','kind'=>'collection','access'=>'public',
        'zone'=>'America/Phoenix','start'=>campaign_date(time()-600),'end'=>campaign_date(time()+604800),'publicStart'=>campaign_date(time()+3600),
        'productIds'=>$ids,'editions'=>$products,'productRevisions'=>$revs,'discountBps'=>0,'memberDiscountBps'=>0,'showFeed'=>true,'submit'=>true],$extra);
}
function campaign_approve(array $c,int $bps=0):array{
    global $admin;return az_card_campaign_review($admin,['id'=>$c['id'],'revision'=>$c['revision'],'decision'=>'approve','confirmApproval'=>true,'commissionBps'=>$bps]);
}
$input=campaign_body([$print=>$printEdition],['kind'=>'limited','access'=>'early','tier'=>$tier,'limits'=>[$print=>3],'batches'=>[$print=>3],
    'discountBps'=>1000,'memberDiscountBps'=>2000,'submit'=>false,'title'=>'Limited early release']);
campaign_denied(fn()=>az_card_campaign_save($buyer,$input),403);
campaign_denied(fn()=>az_card_campaign_save($otherModel,$input),409);
campaign_denied(fn()=>az_card_campaign_save($model,array_replace($input,['tier'=>$foreignTier])),409);
campaign_denied(fn()=>az_card_campaign_save($model,array_replace($input,['productRevisions'=>[$print=>999]])),409);
campaign_denied(fn()=>az_card_campaign_save($model,array_replace($input,['access'=>'public'])),400,'campaign_access');
campaign_denied(fn()=>az_card_campaign_save($model,array_replace($input,['limits'=>[]])),400,'campaign_limit');
$draft=az_card_campaign_save($model,$input);
campaign_ok($draft['state']==='draft'&&az_card_campaign_public_rows(2,$buyer)===[],'Draft remains private.');
campaign_denied(fn()=>az_card_campaign_public_row($draft['id'],$buyer),404);
$pending=az_card_campaign_save($model,array_replace($input,['revision'=>$draft['revision'],'submit'=>true]));
campaign_ok($pending['state']==='pending'&&az_shop_product_available($print)['priceCents']===2000,'Pending review does not change the Shop price.');
campaign_denied(fn()=>az_card_campaign_review($model,['id'=>$pending['id'],'revision'=>$pending['revision'],'decision'=>'approve']),403);
campaign_denied(fn()=>az_card_campaign_review($admin,['id'=>$pending['id'],'revision'=>$pending['revision'],'decision'=>'approve']),400,'confirmation_required');
$c=campaign_approve($pending,2500);$cid=$c['id'];
$item=az_card_campaign_items($db,$cid)[0];$job=$item['print_job_id'];
campaign_ok($c['state']==='approved'&&az_valid_id($job),'Approval schedules tracked print batch.');
$q=$db->prepare('SELECT * FROM creative_print_jobs WHERE id=?');$q->execute([$job]);$j=$q->fetch();$q->closeCursor();
campaign_ok($j['quantity']==3&&$j['print_method']==='self'&&$j['purpose']==='promotion','Print method and batch quantity follow the reviewed edition.');
campaign_denied(fn()=>campaign_approve($pending),409);
campaign_ok((int)$db->query('SELECT COUNT(*) FROM creative_print_jobs')->fetchColumn()===1,'Replayed approval cannot duplicate print job.');
campaign_ok(az_shop_product_available($print)['priceCents']===1600,'Eligible member sees the reviewed Club discount.');
campaign_ok(az_shop_product_available($print)['cardCampaign']['remaining']===3,'Limited edition stock is separate from physical inventory.');
campaign_ok(count(az_card_campaign_public_rows(2,$buyer))===1&&az_card_campaign_public_rows(2,$fan)===[],'Early-access campaign checks current member eligibility.');
campaign_ok(az_card_campaign_public_row($cid,$fan)['available']===false,'Public teaser does not grant purchasing access.');
campaign_ok(in_array($cid,array_column(az_member_news_feed($buyer,[])['posts'],'id'),true),'Member feed includes current campaign.');
campaign_ok(!in_array($cid,array_column(az_member_news_feed($fan,[])['posts'],'id'),true),'Nonmember feed omits private campaign announcement.');
campaign_denied(fn()=>az_feed_engagement_source($fan,'card_campaign',$cid),404);
campaign_ok(az_feed_engagement_source($buyer,'card_campaign',$cid)['ownerId']===2,'Campaign discussion uses the current source authority.');
campaign_actor(4);
$p=az_shop_product_available($print);campaign_ok(!$p['fulfillment']['inStock']&&!$p['stripeReady']&&!$p['localEnabled']&&$p['priceCents']===2000,'Other customers see the preview but cannot purchase early.');
campaign_denied(fn()=>az_cart_mutate('add',['productId'=>$print,'requestToken'=>az_id(),'printEdition'=>$printEdition]),409);
campaign_denied(fn()=>az_commerce_order_record($admin,['productId'=>$print]),409,'campaign_online_only');
campaign_denied(fn()=>az_sale_save($admin,['id'=>az_card_campaign_sale_id($cid,true)]),409,'campaign_managed');
campaign_actor(3);$p=az_shop_product_available($print);
az_card_campaign_remember_source($p,['cardFrom'=>'feed','cardCampaign'=>$cid],$buyer);
campaign_ok(count(az_card_campaign_store_products($db,2))===4,'Creator storefront lists real approved print and digital editions.');
$privatePrint=az_card_campaign_product($db,$promo);
$post=az_creator_club_save_post($model,['title'=>'Private print preview','body'=>'Club-only card','audience'=>'tier','tierId'=>$tier,
    'rightsConfirmed'=>true,'card_id'=>$privatePrint['card_id'],'card_revision'=>1],true);
campaign_ok(!isset(az_card_campaign_store_products($db,2,null,$buyer)[$promo]),'Pending Club attachments are not advertised to members.');
az_creator_club_review($admin,'post',$post['id'],$post['revision'],'approve');
campaign_ok(!isset(az_card_campaign_store_products($db,2,null,$fan)[$promo])&&!isset(az_card_campaign_store_products($db,2,null,null)[$promo]),
    'Private print attachments never add discovery for guests or nonmembers.');
campaign_ok(isset(az_card_campaign_store_products($db,2,null,$buyer)[$promo]),'Eligible member sees the actual current print offer.');
$db->prepare('UPDATE creator_club_entitlements SET revoked_at=? WHERE fan_id=3 AND creator_id=2 AND revoked_at IS NULL')->execute([az_now()]);
campaign_ok(!isset(az_card_campaign_store_products($db,2,null,$buyer)[$promo]),'Revoked member access removes the storefront offer.');
$db->exec('UPDATE creator_club_entitlements SET revoked_at=NULL WHERE fan_id=3 AND creator_id=2');
az_creative_publish($model,['id'=>$privatePrint['card_id'],'revision'=>1]);
campaign_ok(isset(az_card_campaign_store_products($db,2,null,$fan)[$promo]),'An explicitly public card release permits independent storefront discovery.');

$calls=0;$payload=null;
$GLOBALS['az_stripe_test_transport']=static function(array $data,string $attempt)use(&$calls,&$payload):array{
    $calls++;$payload=$data;$mode=az_stripe_config()['mode'];return ['id'=>'cs_'.$mode.'_'.$attempt,'url'=>'https://checkout.stripe.com/c/pay/'.$attempt];
};
$checkout=['productId'=>$print,'printEdition'=>$printEdition,'quantity'=>2,'clientToken'=>az_id(),'expectedUnitCents'=>1600];
$r=az_stripe_checkout_start($checkout);$a=campaign_attempt($print);
campaign_ok($a['card_campaign_id']===$cid&&$a['card_campaign_revision']===$c['revision']&&$a['card_campaign_source']==='feed','Payment attempt pins reviewed campaign and source.');
campaign_ok($payload['line_items'][0]['price_data']['unit_amount']===1600&&(int)$a['commission_bps']===2500,'Provider price and commission match review.');
campaign_ok(az_stripe_checkout_start($checkout)===$r&&$calls===1,'Same payment attempt reuses its session.');
campaign_denied(fn()=>az_stripe_checkout_start(array_replace($checkout,['clientToken'=>az_id()])),409);
campaign_ok($calls===1,'Exceeding edition cap never starts an extra payment.');
$paid=campaign_payment($a);$ev='evt_campaign_paid_fixture';
campaign_event('checkout.session.completed',$paid,'test',$ev);campaign_ok(campaign_event('checkout.session.completed',$paid,'test',$ev)['duplicate'],'Signed event replay is idempotent.');
$q=$db->prepare('SELECT * FROM commerce_orders WHERE external_reference=?');$q->execute(['stripe:'.$a['id']]);$testOrder=$q->fetch();$q->closeCursor();
campaign_ok((int)$testOrder['commission_cents']===800&&$testOrder['card_commission_owner_id']===null,'Test commissions are recorded but never payable.');
campaign_ok(az_payout_model_balance(2)['eligibleCents']===0,'No test payout balance.');
campaign_event('charge.refunded',['object'=>'charge','payment_intent'=>$paid['payment_intent'],'amount'=>3200,'amount_refunded'=>400]);
campaign_ok(az_shop_product_available($print)['cardCampaign']['remaining']===1,'Refunded copies still count toward the limited edition.');
az_cart_mutate('add',['productId'=>$print,'requestToken'=>az_id(),'printEdition'=>$printEdition,'quantity'=>1]);
$cart=az_cart_current();$prepared=az_cart_prepare($cart);$cartStart=az_cart_checkout_start(['requestToken'=>az_id(),'revision'=>$cart['revision'],'fingerprint'=>$prepared['fingerprint']]);
$parent=az_cart_checkout_row($cartStart['id']);$children=az_cart_checkout_items($parent['id']);$child=$children[0];
campaign_ok(count($children)===1&&$child['card_campaign_id']===$cid&&$child['unit_cents']==1600,'Grouped checkout pins the same price and campaign.');
campaign_ok(az_shop_product_available($print)['cardCampaign']['remaining']===0,'Cart holds the last edition copy.');
$session=['id'=>$parent['session_id'],'client_reference_id'=>$parent['id'],'metadata'=>['azh_cart_checkout_id'=>$parent['id']],'mode'=>'payment','livemode'=>false,'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_campaign_cart_fixture','amount_subtotal'=>1600,'amount_total'=>1600,'total_details'=>['amount_tax'=>0,'amount_discount'=>0,'amount_shipping'=>0]];
$remote=['object'=>'list','has_more'=>false,'data'=>[['id'=>'li_campaign_'.$child['id'],'price'=>['unit_amount'=>1600,'product'=>['metadata'=>['azh_cart_item'=>$child['id']]]],'quantity'=>1,'currency'=>'usd','amount_subtotal'=>1600,'amount_tax'=>0,'amount_discount'=>0,'amount_total'=>1600]]];
$GLOBALS['az_provider_stripe_test_transport']=static fn($method,$path,$params,$key)=>$remote;
campaign_event('checkout.session.completed',$session);
$orders=az_cart_refund_balances($parent['id']);$cartOrder=array_key_first($orders);
campaign_ok(count($orders)===1&&(int)$orders[$cartOrder]['commission_cents']===400,'Signed grouped payment records a single item commission.');
$refund=['id'=>'re_campaign_cart_fixture','payment_intent'=>$session['payment_intent'],'currency'=>'usd','amount'=>400,'status'=>'succeeded','metadata'=>[]];
campaign_event('charge.refunded',['payment_intent'=>$session['payment_intent'],'currency'=>'usd','amount_refunded'=>400,'refunds'=>['data'=>[$refund],'has_more'=>false]]);
az_cart_refund_admin_allocate($admin,['refundId'=>$refund['id'],'allocations'=>[$cartOrder=>['merchandise'=>400]]]);
campaign_ok((int)az_cart_refund_balances($parent['id'])[$cartOrder]['refunded_cents']===400,'Grouped return allocation retains verified merchandise refund.');
$q=$db->prepare('SELECT commission_cents FROM commerce_orders WHERE id=?');$q->execute([$cartOrder]);campaign_ok((int)$q->fetchColumn()===300,'Grouped refund recalculates commission on net merchandise.');$q->closeCursor();
$db->prepare('UPDATE creative_card_campaigns SET public_epoch=? WHERE id=?')->execute([time()-60,$cid]);
$db->prepare('UPDATE shop_sale_campaigns SET starts_epoch=? WHERE id=?')->execute([time()-60,az_card_campaign_sale_id($cid,false)]);$GLOBALS['az_sale_generation']++;
putenv('AZH_STRIPE_SECRET_KEY=sk_live_campaign_fixture_only');putenv('AZH_STRIPE_ALLOW_LIVE=1');
campaign_ok(az_shop_product_available($print)['priceCents']===1800&&az_shop_product_available($print)['cardCampaign']['remaining']===3,'Live mode has a separate cap and test membership cannot unlock the live member price.');
az_stripe_checkout_start(array_replace($checkout,['quantity'=>1,'clientToken'=>az_id(),'expectedUnitCents'=>1800]));$live=campaign_attempt($print,'live');$liveSession=campaign_payment($live);
campaign_event('checkout.session.completed',$liveSession,'live');
$q=$db->prepare('SELECT * FROM commerce_orders WHERE external_reference=?');$q->execute(['stripe:'.$live['id']]);$liveOrder=$q->fetch();$q->closeCursor();
campaign_ok((int)$liveOrder['commission_cents']===450&&(int)$liveOrder['card_commission_owner_id']===2,'Verified live order has one reviewed commission beneficiary.');
$db->prepare('UPDATE commerce_orders SET paid_at=? WHERE id=?')->execute([gmdate('Y-m-d\TH:i:s\Z',time()-40*86400),$liveOrder['id']]);
campaign_ok(az_payout_model_balance(2)['heldCents']===450&&az_payout_model_balance(2)['eligibleCents']===0,'Unprinted live order remains held after settlement age.');
$db->prepare("UPDATE creative_print_orders SET print_state='printed' WHERE order_id=?")->execute([$liveOrder['id']]);
campaign_ok(az_payout_model_balance(2)['eligibleCents']===450,'Confirmed fulfillment unlocks eligible settled merchandise.');
$batch=az_payout_draft($admin,['modelId'=>2]);campaign_ok($batch['amountCents']===450&&az_payout_model_balance(2)['reservedCents']===450,'Existing payout draft reserves the eligible commission.');
campaign_event('charge.refunded',['object'=>'charge','payment_intent'=>$liveSession['payment_intent'],'amount'=>1800,'amount_refunded'=>400],'live');
campaign_denied(fn()=>az_payout_change($admin,['id'=>$batch['id'],'revision'=>$batch['revision'],'decision'=>'approve','confirmApproval'=>true]),409);
$report=az_card_campaign_sales_report($model,2,'all',$cid);
campaign_ok(count($report['orders'])===3&&array_sum(array_column($report['groups'],'sales_cents'))===6600&&array_sum(array_column($report['groups'],'refunds_cents'))===1200,'Sales report reconciles each mode, actual merchandise and refunds.');
campaign_denied(fn()=>az_card_campaign_sales_report($otherModel,2),404);
putenv('AZH_STRIPE_SECRET_KEY=sk_test_campaign_fixture_only');putenv('AZH_STRIPE_ALLOW_LIVE=0');
$monthly=campaign_approve(az_card_campaign_save($model,campaign_body([$digital=>$edition],['kind'=>'monthly','access'=>'club','tier'=>$tier,'memberDiscountBps'=>2000,'rewards'=>[$digital=>true],'title'=>'Monthly Club collectible'])),2500);
$reward=az_card_campaign_items($db,$monthly['id'])[0]['reward_id'];
campaign_ok(az_valid_id($reward)&&az_shop_product_available($digital)['priceCents']===1120,'Monthly campaign creates an approved digital reward and member price.');
$greeting=['recipient'=>'Sam','sender'=>'Alex','message'=>'Private fixture note','animation'=>'tap'];
campaign_denied(fn()=>az_digital_claim_reward($fan,['id'=>$reward]+$greeting),404);
$claim=az_digital_claim_reward($buyer,['id'=>$reward]+$greeting);$again=az_digital_claim_reward($buyer,['id'=>$reward]+$greeting);
campaign_ok($claim['id']===$again['id']&&$again['existing'],'Member collectible claim is idempotent.');
$q=$db->prepare('SELECT share_token FROM creative_digital_deliveries WHERE id=?');$q->execute([$claim['id']]);$sharedToken=$q->fetchColumn();$q->closeCursor();
campaign_ok(az_digital_delivery_public($sharedToken)['greeting']['message']==='Private fixture note','Claimed collectible has its own personalized link.');
az_card_campaign_action($model,['id'=>$monthly['id'],'revision'=>$monthly['revision'],'decision'=>'end']);
campaign_ok(!az_shop_product_available($digital)['stripeReady']&&az_digital_reward_offers(2,3)===[],'Ending Club campaign closes new purchase and reward offers.');
campaign_ok(az_digital_delivery_public($sharedToken)['greeting']['message']==='Private fixture note','Ending launch preserves a previously claimed eligible reward.');
campaign_ok(az_digital_claim_reward($buyer,['id'=>$reward]+$greeting)['existing'],'Existing claim remains idempotent after claim window closes.');
$beforeOrders=(int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn();
$give=campaign_approve(az_card_campaign_save($model,campaign_body([$promo=>$promoEdition],['kind'=>'giveaway','batches'=>[$promo=>5],'title'=>'Complimentary print batch'])));
$giveItem=az_card_campaign_items($db,$give['id'])[0];
campaign_ok(az_valid_id($giveItem['print_job_id'])&&!az_commerce_row($promo)['card_campaign_id']&&(int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===$beforeOrders,'Giveaway creates a tracked batch, not a purchase or payment.');
$preInput=campaign_body([$pre=>$preEdition],['kind'=>'presale','access'=>'launch','start'=>campaign_date(time()+3600),'limits'=>[$pre=>5],'batches'=>[$pre=>5],'dispatchDate'=>gmdate('Y-m-d',time()+864000),'title'=>'Scheduled pre-sale']);
campaign_denied(fn()=>az_card_campaign_save($model,array_replace($preInput,['dispatchDate'=>gmdate('Y-m-d',time())])),400,'campaign_dispatch');
$presale=campaign_approve(az_card_campaign_save($model,$preInput));
campaign_ok(!az_shop_product_available($pre)['stripeReady']&&az_shop_product_available($pre)['cardCampaign']['dispatchDate']===$preInput['dispatchDate'],'Pre-sale is scheduled and discloses estimated dispatch before purchase.');
$jobs=(int)$db->query('SELECT COUNT(*) FROM creative_print_jobs')->fetchColumn();
az_card_campaign_action($model,['id'=>$presale['id'],'revision'=>$presale['revision'],'decision'=>'pause']);
$paused=az_card_campaign_row($db,$presale['id']);campaign_denied(fn()=>az_card_campaign_action($model,['id'=>$paused['id'],'revision'=>$paused['revision'],'decision'=>'resume']),409);
az_card_campaign_action($admin,['id'=>$paused['id'],'revision'=>$paused['revision'],'decision'=>'resume']);
campaign_ok((int)$db->query('SELECT COUNT(*) FROM creative_print_jobs')->fetchColumn()===$jobs,'Resuming a reviewed campaign never duplicates print batches.');
$presale=az_card_campaign_row($db,$presale['id']);az_card_campaign_action($model,['id'=>$presale['id'],'revision'=>$presale['revision'],'decision'=>'end']);
$ended=az_card_campaign_row($db,$presale['id']);campaign_ok(!az_shop_product_available($pre)['fulfillment']['inStock'],'Ended restricted listing stays closed.');
az_card_campaign_action($admin,['id'=>$ended['id'],'revision'=>$ended['revision'],'decision'=>'release','confirmRelease'=>true]);
campaign_ok(az_commerce_row($pre)['state']==='draft'&&az_commerce_row($pre)['card_campaign_id']===null,'Explicit staff release returns a restricted product to draft.');
$db->exec("UPDATE user_social_profiles SET visibility='private' WHERE user_id=2");
campaign_ok(az_card_campaign_public_rows(2,$buyer)===[]&&!in_array($cid,array_column(az_member_news_feed($buyer,[])['posts'],'id'),true),'Private creator profile suppresses public campaign and feed discovery.');
$db->exec("UPDATE user_social_profiles SET visibility='public' WHERE user_id=2");
$db->exec('DROP TABLE creative_card_campaign_audit');
campaign_ok(!az_card_campaign_ready($db)&&az_shop_product_available($ordinary)['priceCents']===2500&&!az_shop_product_available($print)['stripeReady'],'Partial optional table loss isolates affected campaign products.');
az_card_campaign_db();
campaign_ok(az_card_campaign_ready($db)&&az_card_campaign_row($db,$cid)['state']==='approved'&&(int)$db->query('SELECT COUNT(*) FROM creative_print_jobs')->fetchColumn()===$jobs&&az_schema_version($db)===73,'Replay restores readiness without duplicate jobs or lost campaign state.');
echo "Card campaigns, print scheduling, Club claims, verified sales, settlements and recovery: $checks checks passed.\n";
