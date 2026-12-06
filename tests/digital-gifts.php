<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/shop-store-view.php';
require_once __DIR__.'/../includes/creative-gift-view.php';
if(is_file(AZ_CONFIG_FILE))throw new RuntimeException('Use a disposable gift fixture.');
session_id('digital-gifts-fixture');session_start();$_SESSION=['user_id'=>3,'password_version'=>1];
$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('gift-fixture-only-',6),'features'=>['creator_club_test_grants'=>true]];
foreach(['AZH_STRIPE_SECRET_KEY'=>'sk_live_gift_fixture_only','AZH_STRIPE_ALLOW_LIVE'=>'true',
    'AZH_STRIPE_WEBHOOK_SECRET'=>'whsec_gift_fixture_signing_only','AZH_PUBLIC_BASE_URL'=>'https://fixture.example.invalid/studio',
    'AZH_SMTP_ENABLED'=>'true','AZH_GIFT_EMAIL_ENABLED'=>'false','AZH_SMTP_HOST'=>'smtp.example.invalid','AZH_SMTP_PORT'=>'465',
    'AZH_SMTP_USERNAME'=>'fixture','AZH_SMTP_PASSWORD'=>'fixture-only','AZH_SMTP_FROM_EMAIL'=>'mail@example.invalid',
    'AZH_SMTP_FROM_NAME'=>'AZHottie','AZH_MAIL_SITE_URL'=>'https://fixture.example.invalid/studio'] as $key=>$value)putenv($key.'='.$value);
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');$GLOBALS['az_database']=$db;az_create_schema($db);
$checks=0;
function gift_ok(bool $value,string $label):void {global $checks;if(!$value)throw new RuntimeException($label);$checks++;}
function gift_denied(callable $fn,int $status,?string $code=null):void {
    try{$fn();}catch(AzHttpError $e){gift_ok($e->status===$status&&($code===null||$e->errorCode===$code),'Expected '.$status.'/'.($code??'any').', got '.$e->status.'/'.$e->errorCode.': '.$e->getMessage());return;}
    throw new RuntimeException('Expected rejection '.$status.' '.($code??''));
}
foreach([1=>'admin',2=>'model',3=>'fan',4=>'fan'] as $id=>$role){
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Gift fixture '.$id,'gift-'.$id.'@example.invalid','fixture-only',az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin=az_account_user(1);$model=az_account_user(2);$buyer=az_account_user(3);$other=az_account_user(4);
az_social_save(['revision'=>0,'visibility'=>'public','handle'=>'gift-fixture'],2);
$asset=az_id();$db->prepare("INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at) VALUES(?,?,?,'image/png',4,4,1,?)")->execute([$asset,2,hash('sha256',$asset),az_now()]);
$source=az_id();$design=['design'=>['version'=>1,'size'=>'5x7','panels'=>[]],'faces'=>array_fill_keys(['front','back','left','right'],['$asset'=>$asset])];
az_creative_save(['id'=>$source,'kind'=>'card','revision'=>0,'name'=>'Birthday card','data'=>$design],2);az_creative_publish($model,['id'=>$source,'revision'=>1]);
$edition=az_digital_submit($model,['card'=>$source,'version'=>az_creative_card($source,null)['version_id'],'title'=>'Birthday greeting','priceCents'=>1400,'rights'=>true])['id'];
$product=az_digital_review($admin,['id'=>$edition,'revision'=>1,'decision'=>'approve'])['productId'];
$physical=az_commerce_product_save($admin,['title'=>'Physical fixture','priceCents'=>1000,'checkoutMode'=>'stripe','state'=>'active'])['id'];
gift_ok(!az_gift_ready($db)&&az_shop_product_available($physical)['id']===$physical,'Old storefront does not initialize the gift schema.');
$GLOBALS['az_stripe_test_transport']=static fn(array $payload,string $id):array=>['id'=>'cs_'.(az_stripe_config()['mode']==='test'?'test_':'live_').$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];
function gift_event(string $mode,string $kind,array $object):void {
    $raw=json_encode(['id'=>'evt_gift_'.az_id(),'object'=>'event','livemode'=>$mode==='live','type'=>$kind,'data'=>['object'=>$object]],JSON_THROW_ON_ERROR);
    $stamp=time();az_stripe_webhook_receive($raw,'t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$raw,'whsec_gift_fixture_signing_only'));
}
function gift_buy(string $mode,string $product,string $edition,int $owner=3):array {
    putenv('AZH_STRIPE_SECRET_KEY=sk_'.$mode.'_gift_fixture_only');
    $_SESSION['user_id']=$owner;
    $db=az_db();$client=az_id();
    az_stripe_checkout_start(['productId'=>$product,'digitalEdition'=>$edition,'quantity'=>1,'clientToken'=>$client,
        'greeting'=>['recipient'=>'Private recipient','sender'=>'Private sender','message'=>'Private birthday note','animation'=>'tap']]);
    $q=$db->prepare("SELECT * FROM commerce_checkout_attempts WHERE buyer_id=? AND product_id=? ORDER BY created_at DESC,id DESC");$q->execute([$owner,$product]);
    $attempt=null;foreach($q->fetchAll() as $candidate)if($candidate['state']==='open'){$attempt=$candidate;break;}
    if(!$attempt)throw new RuntimeException('Fixture checkout missing.');
    gift_event($mode,'checkout.session.completed',['id'=>$attempt['session_id'],'mode'=>'payment','livemode'=>$mode==='live',
        'client_reference_id'=>$attempt['id'],'metadata'=>['azh_attempt_id'=>$attempt['id']],'amount_subtotal'=>1400,'amount_total'=>1400,
        'total_details'=>['amount_tax'=>0,'amount_shipping'=>0,'amount_discount'=>0],'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_gift_'.$attempt['id']]);
    return az_digital_intent($db,$attempt['id']);
}
$card=gift_buy('live',$product,$edition);
gift_ok(az_digital_delivery_public($card['share_token'])['greeting']['id']===$card['id'],'Verified purchased gift can be viewed without optional tables.');
gift_ok(az_gift_worker_run(1)['ready']===false,'Existing worker skips an absent optional queue.');
az_gift_db();gift_ok(az_gift_ready($db)&&az_schema_version($db)===73,'Lazy gift schema retains core version.');
gift_ok(az_gift_wall_epoch('2027-01-01T09:00',new DateTimeZone('America/Phoenix'))===strtotime('2027-01-01T16:00:00Z'),'Schedule stores the intended UTC instant.');
gift_denied(fn()=>az_gift_wall_epoch('2027-03-14T02:30',new DateTimeZone('America/New_York')),400,'gift_time_ambiguous');
gift_denied(fn()=>az_gift_wall_epoch('2027-11-07T01:30',new DateTimeZone('America/New_York')),400,'gift_time_ambiguous');
gift_denied(fn()=>az_gift_zone('not-a-zone'),400);
gift_denied(fn()=>az_gift_email("one@example.invalid\r\nBcc:two@example.invalid"),400);
gift_denied(fn()=>az_gift_email('one@example.invalid,two@example.invalid'),400);
function gift_request(array $card,string $email,string $when='now',?string $local=null):array {
    return ['action'=>'queue','cardId'=>$card['id'],'cardRevision'=>$card['revision'],'requestToken'=>az_id(),
        'email'=>$email,'when'=>$when,'zone'=>'America/Phoenix','localTime'=>$local??'','confirm'=>true];
}
function gift_action(array $job,string $action,array $extra=[]):array {
    return ['action'=>$action,'cardId'=>$job['delivery_id'],'jobId'=>$job['id'],'revision'=>$job['revision'],'requestToken'=>az_id()]+$extra;
}
$future=(new DateTimeImmutable('@'.(time()+7200)))->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i');
$request=gift_request($card,'friend@example.invalid','schedule',$future);
gift_denied(fn()=>az_gift_manage($other,$request),404);
gift_denied(fn()=>az_gift_manage($buyer,array_replace($request,['confirm'=>false])),400,'gift_confirmation');
$jobId=az_gift_manage($buyer,$request);$job=az_gift_job($db,3,$jobId);
gift_ok($job['status']==='queued'&&(int)$job['due_epoch']>time()&&str_contains(az_gift_status_label($job),'Scheduled'),'Owner schedules future greeting.');
gift_ok(az_gift_manage($buyer,$request)===$jobId,'Duplicate submission reuses exact job.');
gift_denied(fn()=>az_gift_manage($buyer,array_replace($request,['email'=>'different@example.invalid'])),409);
gift_denied(fn()=>az_gift_manage($buyer,array_replace($request,['requestToken'=>az_id()])),409);
gift_ok(!str_contains($job['recipient_ciphertext'],'friend@example.invalid')&&!str_contains(json_encode($job),'friend@example.invalid'),'Recipient address is encrypted in persisted queue.');
gift_denied(fn()=>az_gift_job($db,4,$jobId),404);
$calls=0;$message=null;$lastTarget=null;
$GLOBALS['az_gift_test_transport']=function($job,$target,$cfg,$mail)use(&$calls,&$message,&$lastTarget):array {$calls++;$message=$mail;$lastTarget=$target;return ['status'=>'accepted','code'=>'accepted'];};
gift_ok(az_gift_worker_run(5)['accepted']===0&&$calls===0,'Scheduled mail cannot send before due time.');
$edit=gift_action($job,'edit',['email'=>'second@example.invalid','zone'=>'America/Phoenix','when'=>'schedule','localTime'=>$future,'confirm'=>true]);
az_gift_manage($buyer,$edit);gift_denied(fn()=>az_gift_manage($buyer,gift_action($job,'cancel')),409);
$job=az_gift_job($db,3,$jobId);az_gift_manage($buyer,gift_action($job,'cancel'));
gift_ok(az_gift_job($db,3,$jobId)['status']==='cancelled'&&az_gift_worker_run(5,(int)$job['due_epoch']+10)['accepted']===0&&$calls===0,'Edit revision and cancellation prevent delivery.');
$jobId=az_gift_manage($buyer,gift_request($card,'friend@example.invalid'));
$paused=az_gift_worker_run(5);
gift_ok($paused['blocked']===1&&$calls===0&&az_gift_job($db,3,$jobId)['status']==='blocked','Separate gifting permission defaults to paused even with SMTP configured.');
putenv('AZH_GIFT_EMAIL_ENABLED=true');
$job=az_gift_job($db,3,$jobId);
gift_ok(az_gift_worker_run(5,(int)$job['next_epoch']+1)['accepted']===1&&$calls===1,'Authorized gift resumes when SMTP and gifting are enabled.');
$job=az_gift_job($db,3,$jobId);
gift_ok($job['status']==='accepted'&&$job['accepted_at']!==null&&(int)$job['attempts']===1,'Mail acceptance and attempt history saved.');
gift_ok($lastTarget['email']==='friend@example.invalid'&&str_contains($message['html'],'https://fixture.example.invalid/studio/digital-card.php?delivery='.$card['share_token'])
    &&str_contains($message['html'],'digital-gift-optout.php?token=')&&!str_contains($message['html'],'Private birthday note')&&!str_contains($message['html'],'gift-3@example.invalid'),'SMTP message contains only the private link and opt-out, not personalization or account email.');
gift_ok(az_gift_worker_run(5,time()+3600)['accepted']===0&&$calls===1,'Accepted job cannot auto-send twice.');
gift_denied(fn()=>az_gift_manage($buyer,gift_action($job,'retry')),409);
gift_denied(fn()=>az_gift_manage($buyer,gift_action($job,'cancel')),409);
gift_denied(fn()=>az_gift_manage($buyer,gift_action($job,'resend')),409);
$copyRequest=gift_action($job,'resend',['confirm'=>true]);$copy=az_gift_manage($buyer,$copyRequest);
gift_ok($copy!==$jobId&&az_gift_manage($buyer,$copyRequest)===$copy&&az_gift_job($db,3,$copy)['parent_id']===$jobId,'Explicit resend records one audited copy.');
gift_ok(!az_gift_optout($job['optout_token'],false),'Opt-out GET has no send or preference side effect.');
gift_ok(az_gift_optout($job['optout_token'],true)&&az_gift_job($db,3,$copy)['status']==='suppressed','Explicit recipient opt-out suppresses pending future copy.');
gift_ok(az_gift_worker_run(5)['accepted']===0&&$calls===1,'Opted-out recipient does not receive a queued email.');
// Reconstruct independently lost optional tables without forgetting consent or
// turning a lost response into another external send.
$db->exec('DROP TABLE creative_gift_requests');$db->exec('DROP TABLE creative_gift_blocks');
gift_ok(!az_gift_ready($db),'Incomplete request/consent tables pause gifting.');
az_gift_db();
gift_ok(az_gift_manage($buyer,$copyRequest)===$copy&&(int)$db->query('SELECT COUNT(*) FROM creative_gift_jobs')->fetchColumn()===3,
    'Job creation identity survives request-table recovery.');
gift_ok(az_gift_blocked($db,az_gift_email_key('friend@example.invalid'))&&az_gift_optout($job['optout_token'],false),
    'Explicit recipient consent restriction is reconstructed from retained history.');
$db->exec('DELETE FROM creative_gift_blocks');
gift_ok(!az_gift_ready($db)&&!az_gift_worker_run(1)['ready'],'Recreated empty preference table still fails closed.');
az_gift_db();gift_ok(az_gift_ready($db)&&az_gift_blocked($db,az_gift_email_key('friend@example.invalid')),'Interrupted preference repair can resume safely.');


az_gift_thanks_send($card['share_token'],['reaction'=>'loved','message'=>'<Thanks> for the greeting']);
az_gift_thanks_send($card['share_token'],['reaction'=>'thanks','message'=>'Duplicate should not overwrite']);
$thanks=az_gift_thanks_rows($db,3,$card['id'])['items'];
gift_ok(count($thanks)===1&&$thanks[0]['reply']['message']==='<Thanks> for the greeting'&&az_gift_thanks_rows($db,4,null)['items']===[],'Voluntary thank-you stays private to buyer and cannot be overwritten.');
gift_ok(!str_contains($thanks[0]['response_ciphertext'],'<Thanks>'),'Thank-you body is encrypted.');
gift_ok(count(az_gift_history($db,3,null)['items'])===3&&az_gift_history($db,4,null)['items']===[],'Delivery history is account-scoped.');
// Confirmed failure retries are bounded; uncertain SMTP outcomes never retry automatically.
$c2=gift_buy('live',$product,$edition);$failed=az_gift_manage($buyer,gift_request($c2,'retry@example.invalid'));
$GLOBALS['az_gift_test_transport']=fn()=>['status'=>'failed','code'=>'smtp_rejected'];
$clock=time();for($i=0;$i<5;$i++){
    $r=az_gift_worker_run(1,$clock);$f=az_gift_job($db,3,$failed);
    gift_ok((int)$f['attempts']===$i+1&&$f['status']===($i===4?'failed':'retry_wait'),'Confirmed retry '.($i+1).' is bounded and tracked.');
    $clock=(int)$f['next_epoch']+1;
}
$GLOBALS['az_gift_test_transport']=fn()=>['status'=>'accepted','code'=>'accepted'];
az_gift_manage($buyer,gift_action($f,'retry'));az_gift_worker_run(1);
gift_ok(az_gift_job($db,3,$failed)['status']==='accepted','Deliberate retry after confirmed failure can complete.');
$c3=gift_buy('live',$product,$edition);$uncertain=az_gift_manage($buyer,gift_request($c3,'uncertain@example.invalid'));
$GLOBALS['az_gift_test_transport']=fn()=>['status'=>'uncertain','code'=>'smtp_uncertain'];
az_gift_worker_run(1);az_gift_worker_run(1,time()+7200);$u=az_gift_job($db,3,$uncertain);
gift_ok($u['status']==='uncertain'&&(int)$u['attempts']===1,'Unknown SMTP result cannot be automatically reissued.');
gift_denied(fn()=>az_gift_manage($buyer,gift_action($u,'retry')),409);
$uCopy=az_gift_manage($buyer,gift_action($u,'resend',['confirm'=>true]));
az_digital_customer_update($buyer,['id'=>$c3['id'],'revision'=>$c3['revision'],'action'=>'rotate']);
gift_ok(az_gift_job($db,3,$uCopy)['status']==='cancelled','Replacing the private link cancels the unsent copy.');
gift_denied(fn()=>az_gift_thanks_send($c3['share_token'],['reaction'=>'thanks']),404);
// Revoked payment and old delivery windows stop future messages.
$c4=gift_buy('live',$product,$edition);$refundJob=az_gift_manage($buyer,gift_request($c4,'refund@example.invalid'));
gift_event('live','charge.refunded',['object'=>'charge','payment_intent'=>'pi_gift_'.$c4['attempt_id'],'amount'=>1400,'amount_refunded'=>1400]);
az_gift_worker_run(1);gift_ok(az_gift_job($db,3,$refundJob)['status']==='suppressed','Refunded order cannot send a scheduled greeting.');
$c5=gift_buy('live',$product,$edition);$expired=az_gift_manage($buyer,gift_request($c5,'late@example.invalid'));
az_gift_worker_run(1,time()+86401);gift_ok(az_gift_job($db,3,$expired)['status']==='expired','Late delivery expires without sending.');
$c6=gift_buy('live',$product,$edition);$interrupted=az_gift_manage($buyer,gift_request($c6,'interrupted@example.invalid'));
$db->prepare("UPDATE creative_gift_jobs SET status='sending',attempts=1,lease_epoch=? WHERE id=?")->execute([time()-300,$interrupted]);
$db->prepare("INSERT INTO creative_gift_attempts(id,job_id,attempt_number,status,started_at) VALUES(?,?,1,'sending',?)")->execute([az_id(),$interrupted,az_now()]);
az_gift_worker_run(1);gift_ok(az_gift_job($db,3,$interrupted)['status']==='uncertain','Interrupted sender recovers to review rather than a duplicate send.');
$held=fopen(AZ_STORAGE.'/gift-mail-worker.lock','c+b');flock($held,LOCK_EX);$busy=az_gift_worker_run(1);flock($held,LOCK_UN);fclose($held);gift_ok($busy['busy'],'Single sender lock rejects overlapping worker.');
// A past uncertain outcome counts toward the actual-send cap, even for jobs
// created on several earlier days and scheduled for the same occasion.
$GLOBALS['az_gift_test_transport']=fn()=>['status'=>'accepted','code'=>'accepted'];
$prior=az_gift_job($db,3,$interrupted);
for($i=0;$i<2;$i++){
    $new=az_gift_manage($buyer,gift_action($prior,'resend',['confirm'=>true]));az_gift_worker_run(1);
    $prior=az_gift_job($db,3,$new);gift_ok($prior['status']==='accepted','Explicitly confirmed copy recorded.');
}
$db->prepare('UPDATE creative_gift_jobs SET created_epoch=? WHERE delivery_id=?')->execute([time()-90000,$c6['id']]);
$limited=az_gift_manage($buyer,gift_action($prior,'resend',['confirm'=>true]));
az_gift_worker_run(1);$limitedRow=az_gift_job($db,3,$limited);
gift_ok($limitedRow['status']==='blocked'&&$limitedRow['result_code']==='delivery_rate_limit'&&(int)$limitedRow['attempts']===0,
    ' actual send rate limit prevents accumulated scheduled copies from bypassing the cap.');
az_gift_manage($buyer,gift_action($limitedRow,'cancel'));

// Test mode cannot send to arbitrary recipients.
$test=gift_buy('test',$product,$edition);
gift_denied(fn()=>az_gift_manage($buyer,gift_request($test,'external@example.invalid')),400,'gift_test_recipient');
$testJob=az_gift_manage($buyer,gift_request($test,$buyer['email']));
$GLOBALS['az_gift_test_transport']=function($job,$target,$cfg,$mail)use($buyer):array {
    gift_ok($job['mode']==='test'&&$target['email']===$buyer['email']&&str_contains($mail['subject'],'Test'),'Test delivery is visibly confined to the owning account.');
    return ['status'=>'accepted','code'=>'accepted'];
};
az_gift_worker_run(1);gift_ok(az_gift_job($db,3,$testJob)['status']==='accepted','Own-address test fixture completes.');
$tier=az_creator_club_tier($model,'Gift rewards','Member benefit',1500)['id'];az_creator_club_review($admin,'tier',$tier,1,'approve');
az_digital_reward_save($model,['tier'=>$tier,'edition'=>$edition]);
$reward=$db->query('SELECT id FROM creative_digital_rewards')->fetchColumn();az_creator_club_test_grant($admin,3,2,$tier,7);
$r=az_digital_claim_reward($buyer,['id'=>$reward,'recipient'=>'Friend','sender'=>'Me','message'=>'Club greeting','animation'=>'tap']);
$rCard=az_gift_card_row($db,3,$r['id']);$rJob=az_gift_manage($buyer,gift_request($rCard,$buyer['email']));
$db->exec("UPDATE creator_club_entitlements SET revoked_at='".az_now()."' WHERE fan_id=3");
az_gift_worker_run(1);gift_ok(az_gift_job($db,3,$rJob)['status']==='suppressed','Membership eligibility rechecked at send time.');
// Reminders are native account activity even while email is paused.
putenv('AZH_GIFT_EMAIL_ENABLED=false');
$tomorrow=(new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->modify('+1 day')->format('Y-m-d');
$occasion=['action'=>'occasionCreate','requestToken'=>az_id(),'label'=>'My friend birthday','kind'=>'birthday','date'=>$tomorrow,'zone'=>'America/Phoenix','leadDays'=>7,'annual'=>true];
$oid=az_gift_occasion_manage($buyer,$occasion);
gift_ok(az_gift_occasion_manage($buyer,$occasion)===$oid,'Reminder creation is idempotent.');
gift_denied(fn()=>az_gift_occasion($db,4,$oid),404);
$reminders=az_gift_worker_run(5);$o=az_gift_occasion($db,3,$oid);
gift_ok($reminders['reminders']===1&&$o['last_notified_date']===$tomorrow&&$o['occurrence_date']>=$tomorrow&&$o['occurrence_date']!==$tomorrow,'Annual reminder notifies once, then rolls forward.');
gift_ok(az_gift_worker_run(5)['reminders']===0,'Repeated worker cannot duplicate reminder.');
$db->exec('DROP TABLE creative_gift_requests');az_gift_db();
gift_ok(az_gift_occasion_manage($buyer,$occasion)===$oid&&count(az_gift_occasion_rows($db,3))===1,
    'Recurring reminder creation replay survives optional request table recovery.');

gift_ok(az_gift_annual_date('02-29',2027)==='2027-02-28'&&az_gift_annual_date('02-29',2028)==='2028-02-29','Leap-day annual policy preserves February 29 in leap years.');
az_commerce_dispatch(200);
$q=$db->prepare("SELECT COUNT(*) FROM agent_workspace_events WHERE recipient_id=3 AND kind='commerce_gift_occasion'");$q->execute([]);gift_ok((int)$q->fetchColumn()===1,'Occasion creates one account bell event, not a purchase or email.');
az_gift_occasion_manage($buyer,['action'=>'occasionPause','occasionId'=>$oid,'revision'=>$o['revision'],'requestToken'=>az_id()]);
gift_ok(!(int)az_gift_occasion($db,3,$oid)['active'],'Pause saves inactive reminder.');
$pause=az_gift_occasion($db,3,$oid);
az_gift_occasion_manage($buyer,['action'=>'occasionDelete','occasionId'=>$oid,'revision'=>$pause['revision'],'requestToken'=>az_id()]);
gift_ok(az_gift_occasion_rows($db,3)===[],'Owner can remove saved occasion.');
$oneTime=array_replace($occasion,['requestToken'=>az_id(),'annual'=>false,'label'=>'One-time anniversary','kind'=>'anniversary','leadDays'=>0]);
$oneId=az_gift_occasion_manage($buyer,$oneTime);$one=az_gift_occasion($db,3,$oneId);
gift_ok(az_gift_worker_run(1,max(time(),(int)$one['next_epoch']))['reminders']===1
    &&!(int)az_gift_occasion($db,3,$oneId)['active'],'One-time occasion completes once at local reminder time.');
gift_ok(az_gift_worker_run(1,max(time(),(int)$one['next_epoch'])+60)['reminders']===0,'Completed one-time reminder never repeats.');

gift_ok(az_shop_auth_return('digital-gifts.php?card='.$card['id'].'&view=thanks')==='digital-gifts.php?view=thanks&card='.$card['id'],'Authentication preserves validated gifting destination.');
gift_ok(az_shop_auth_return('https://example.invalid/digital-gifts.php')==='','Authentication target never accepts external redirect.');
// Gift schema recovery must not interrupt the old shop, card viewer or receipt queue.
$q->closeCursor();$db->exec('DROP TABLE creative_gift_health');
gift_ok(!az_gift_ready($db)&&!az_gift_worker_run(1)['ready']&&az_shop_product_available($physical)['id']===$physical
    &&az_digital_delivery_public($card['share_token'])['greeting']['id']===$card['id'],'Partial gifting schema does not block existing shop or purchased card.');
az_gift_db();gift_ok(az_gift_ready($db)&&az_gift_job($db,3,$jobId)['status']==='accepted','Optional repair preserves delivery history and recovers worker health.');
echo "Digital gift schedule, ownership, email boundaries, retry/recovery, thank-yous and reminders: $checks checks passed.\n";
