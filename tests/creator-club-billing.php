<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

if (is_file(AZ_CONFIG_FILE) || is_file(AZ_STORAGE . '/stripe-settings.php')) throw new RuntimeException('Use an isolated Club billing fixture.');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('club-fixture-', 6), 'commerce' => [
    'stripe_secret_key' => 'sk_test_club_fixture_application', 'stripe_webhook_secret' => 'whsec_club_fixture_signature',
    'public_base_url' => 'https://shop.example.invalid/studio', 'stripe_club_subscriptions' => false,
]];
$_SESSION = [];
az_create_schema($db);

$checks = 0;
function club_billing_ok(bool $value, string $label): void
{
    $GLOBALS['checks']++;
    if (!$value) throw new RuntimeException($label);
}
function club_billing_error(callable $fn, string $code): void
{
    try { $fn(); } catch (AzHttpError $error) {
        club_billing_ok($error->errorCode === $code, 'Expected ' . $code . ', got ' . $error->errorCode);
        return;
    }
    throw new RuntimeException('Expected ' . $code);
}
function club_billing_event(string $type, array $object, int $epoch, ?string $id = null): array
{
    $live = az_stripe_config()['mode'] === 'live';
    $raw = json_encode(['object' => 'event', 'id' => $id ?? 'evt_' . az_id(), 'livemode' => $live,
        'type' => $type, 'created' => $epoch, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $now = time();
    return az_stripe_webhook_receive($raw, 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $raw, 'whsec_club_fixture_signature'));
}

foreach ([1 => 'admin', 2 => 'model', 3 => 'fan', 4 => 'fan'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')
        ->execute([$id, 'Member ' . $id, 'club-' . $id . '@example.invalid', 'fixture', az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$admin=az_account_user(1);$model=az_account_user(2);$fan=az_account_user(3);$other=az_account_user(4);
az_social_save(['revision' => 0, 'visibility' => 'members'], 2);
az_creator_club_follow($other, 2, true, $db);
$tier=az_creator_club_tier($model,'Studio Circle','Monthly fixture benefits',1800,$db);
az_creator_club_review($admin,'tier',$tier['id'],1,'approve',$db);
$revision=(int)az_creator_club_tiers(2,true,$db)[0]['revision'];
$image=file_get_contents(__DIR__.'/../assets/shop-demo-bottle-v157.webp');
$asset=az_creative_begin_upload(['checksum'=>hash('sha256',$image),'mime'=>'image/webp','size'=>strlen($image)],2)['id'];
$tmp=tempnam(sys_get_temp_dir(),'club-art-');
file_put_contents($tmp,$image);
az_creative_upload_chunk($asset,0,$tmp,2);
unlink($tmp);
register_shutdown_function(static fn()=>@unlink(az_creative_asset_path($asset)));
$card=az_creative_save(['id'=>az_id(),'kind'=>'card','revision'=>0,'name'=>'Subscriber card','data'=>[
    'design'=>['version'=>1,'size'=>'5x7','panels'=>[]],'faces'=>array_fill_keys(['front','left','right','back'],['$asset'=>$asset]),
]],2);
$post=az_creator_club_save_post($model,['title'=>'Tier card','audience'=>'tier','tierId'=>$tier['id'],
    'rightsConfirmed'=>true,'card_id'=>$card['id'],'card_revision'=>$card['revision']],true,$db);
az_creator_club_review($admin,'post',$post['id'],$post['revision'],'approve',$db);
$read = static fn(array $viewer): array => az_post_card_view('club',$post['id'],$viewer,false);
club_billing_error(fn()=>az_club_subscription_start($fan,$tier['id'],$revision),'club_checkout_unavailable');
$GLOBALS['az_config_cache']['commerce']['stripe_club_subscriptions']=true;

$outbound=0;
$GLOBALS['az_stripe_test_transport']=static function(array $data,string $key)use(&$outbound):array{
    $outbound++;
    $price=$data['line_items'][0]['price_data'];
    club_billing_ok($data['mode']==='subscription'&&$price['unit_amount']===1800&&$price['recurring']['interval']==='month'
        &&$key==='club-'.$data['client_reference_id']&&$data['metadata']===$data['subscription_data']['metadata'],'The provider receives approved monthly terms and the private checkout identity.');
    $mode=az_stripe_config()['mode'];
    return ['id'=>'cs_'.$mode.'_'.$data['client_reference_id'],'url'=>'https://checkout.stripe.com/c/pay/ClubFixture',
        'mode'=>'subscription','livemode'=>$mode==='live','client_reference_id'=>$data['client_reference_id']];
};
club_billing_error(fn()=>az_club_subscription_start($fan,$tier['id'],$revision-1),'tier_changed');
$url=az_club_subscription_start($fan,$tier['id'],$revision);
club_billing_ok(az_club_subscription_start($fan,$tier['id'],$revision)===$url&&$outbound===1,'Retries reuse the exact checkout.');
$row=$db->query('SELECT * FROM creator_club_subscriptions')->fetch();
club_billing_error(fn()=>$read($fan),'not_found');
club_billing_error(fn()=>az_stripe_webhook_receive('{}','invalid'),'signature_invalid');
$sub='sub_club_fixture';$customer='cus_club_fixture';
$meta=['azh_club_checkout'=>$row['id']];
$subscription=['id'=>$sub,'customer'=>$customer,'livemode'=>false,'metadata'=>$meta,'status'=>'active','cancel_at_period_end'=>false];
$session=['id'=>$row['session_id'],'mode'=>'subscription','subscription'=>$sub,'customer'=>$customer,'currency'=>'usd','amount_subtotal'=>1800,
    'livemode'=>false,'client_reference_id'=>$row['id'],'metadata'=>$meta];
$testEpoch=time();
club_billing_event('checkout.session.completed',$session,$testEpoch);
club_billing_error(fn()=>$read($fan),'not_found');
club_billing_error(fn()=>az_club_subscription_portal($other,$row['id']),'subscription_missing');

$invoices=[];
$checkoutToExpire=null;
$GLOBALS['az_provider_stripe_test_transport']=static function(string $method,string $path,array $params,?string $key)use(&$invoices,&$subscription,&$checkoutToExpire,$customer):array{
    if($method==='GET'&&str_starts_with($path,'/invoices/'))return $invoices[basename($path)];
    if($method==='GET'&&$path==='/subscriptions/'.$subscription['id'])return $subscription;
    if($method==='POST'&&$path==='/billing_portal/sessions'&&$params['customer']===$customer)
        return ['customer'=>$customer,'livemode'=>false,'url'=>'https://billing.stripe.com/p/session/club-fixture'];
    if($checkoutToExpire&&$method==='GET'&&$path==='/checkout/sessions/'.$checkoutToExpire['id'])return $checkoutToExpire+['status'=>'open'];
    if($checkoutToExpire&&$method==='POST'&&$path==='/checkout/sessions/'.$checkoutToExpire['id'].'/expire')return $checkoutToExpire+['status'=>'expired'];
    throw new RuntimeException('Unexpected payment provider operation: '.$path);
};
club_billing_ok(az_club_subscription_portal($fan,$row['id'])==='https://billing.stripe.com/p/session/club-fixture', 'Billing Portal is available to the Stripe customer owner.');
$makeInvoice=static function(string $id,string $pi,int $start,int $end,int $paidAt,string $reason='subscription_cycle')use($sub,$customer,$meta):array{
    return ['id'=>$id,'customer'=>$customer,'livemode'=>false,'status'=>'paid','collection_method'=>'charge_automatically',
        'billing_reason'=>$reason,'parent'=>['subscription_details'=>['subscription'=>$sub,'metadata'=>$meta]],
        'currency'=>'usd','subtotal'=>1800,'amount_paid'=>1800,'amount_remaining'=>0,'total'=>1800,'status_transitions'=>['paid_at'=>$paidAt],
        'lines'=>['data'=>[['amount'=>1800,'quantity'=>1,'period'=>['start'=>$start,'end'=>$end]]],'has_more'=>false],
        'payments'=>['data'=>[['status'=>'paid','amount_paid'=>1800,'payment'=>['type'=>'payment_intent','payment_intent'=>$pi]]],'has_more'=>false]];
};
$invoice=$makeInvoice('in_club_initial','pi_club_initial',$testEpoch-86400,$testEpoch+29*86400,$testEpoch,'subscription_create');
$invoices[$invoice['id']]=array_replace($invoice,['subtotal'=>1750]);
club_billing_error(fn()=>club_billing_event('invoice.paid',$invoice,$testEpoch),'club_invoice_mismatch');
$invoices[$invoice['id']]=array_replace($invoice,['payments'=>['data'=>[['status'=>'paid','amount_paid'=>1800,'payment'=>['type'=>'payment_record']]]]]);
club_billing_event('invoice.paid',$invoice,$testEpoch);
club_billing_error(fn()=>$read($fan),'not_found');
$invoices[$invoice['id']]=$invoice;
$eventId='evt_club_initial_fixture';
club_billing_event('invoice.paid',$invoice,$testEpoch,$eventId);
club_billing_ok(club_billing_event('invoice.paid',$invoice,$testEpoch,$eventId)['duplicate'], 'Webhook delivery is idempotent.');
club_billing_event('invoice.payment_succeeded',$invoice,$testEpoch);
club_billing_ok((int)$db->query('SELECT COUNT(*) FROM creator_club_subscription_invoices')->fetchColumn()===1,'The same paid invoice creates one access period.');
club_billing_ok($read($fan)['front_asset']===$asset&&az_member_news_feed($fan,['source'=>'club'])['total']===1,'Verified Stripe payment unlocks the paid tier and its card in the main feed.');
club_billing_error(fn()=>$read($other),'not_found');
$GLOBALS['az_config_cache']['commerce']['stripe_secret_key']='sk_live_club_fixture_application';
club_billing_error(fn()=>$read($fan),'not_found');
$GLOBALS['az_config_cache']['commerce']['stripe_secret_key']='sk_test_club_fixture_application';

club_billing_event('invoice.payment_failed',$invoice,$testEpoch+1);
club_billing_ok($read($fan)['front_asset']===$asset,'A failed renewal preserves the current paid period.');
$db->exec("UPDATE creator_club_entitlements SET ends_at='2000-01-01T00:00:00Z'");
club_billing_error(fn()=>$read($fan),'not_found');
$renewal=$makeInvoice('in_club_renewal','pi_club_renewal',$testEpoch-10,$testEpoch+30*86400,$testEpoch+2);
$invoices[$renewal['id']]=$renewal;
club_billing_event('invoice.paid',$renewal,$testEpoch+2);
club_billing_ok($read($fan)['front_asset']===$asset,'The settled renewal restores access.');
club_billing_event('charge.dispute.created',['payment_intent'=>'pi_club_renewal','status'=>'needs_response'],$testEpoch+3);
club_billing_error(fn()=>$read($fan),'not_found');
club_billing_event('charge.dispute.closed',['payment_intent'=>'pi_club_renewal','status'=>'won'],$testEpoch+4);
club_billing_event('charge.dispute.created',['payment_intent'=>'pi_club_renewal','status'=>'needs_response'],$testEpoch+3);
club_billing_ok($read($fan)['front_asset']===$asset,'A later victory restores access and an earlier event cannot suspend it again.');
club_billing_event('charge.refunded',['payment_intent'=>'pi_club_renewal','refunded'=>true,'amount'=>1800,'amount_refunded'=>1800],$testEpoch+5);
club_billing_error(fn()=>$read($fan),'not_found');
club_billing_ok(count(az_club_subscription_rows($db,3))===1,'Refunded subscribers can still manage billing.');
$later=$makeInvoice('in_club_later','pi_club_later',$testEpoch-5,$testEpoch+30*86400,$testEpoch+7);
$invoices[$later['id']]=$later;
club_billing_error(fn()=>club_billing_event('charge.refunded',['payment_intent'=>'pi_club_later','refunded'=>true,'amount'=>1800,'amount_refunded'=>1800],$testEpoch+6),'payment_pending');
club_billing_event('invoice.paid',$later,$testEpoch+7);
club_billing_error(fn()=>$read($fan),'not_found');
$subscription['status']='canceled';
club_billing_event('customer.subscription.deleted',$subscription,$testEpoch+8);
club_billing_ok(az_club_subscription_rows($db,3)[0]['state']==='ended','Cancellation is recorded from the signed provider event.');

az_club_subscription_start($other,$tier['id'],$revision);
$otherRow=$db->query('SELECT * FROM creator_club_subscriptions WHERE fan_id=4')->fetch();
$checkoutToExpire=['id'=>$otherRow['session_id'],'mode'=>'subscription','livemode'=>false,
    'client_reference_id'=>$otherRow['id'],'metadata'=>['azh_club_checkout'=>$otherRow['id']]];
club_billing_error(fn()=>az_club_subscription_cancel_checkout($fan,$otherRow['id']),'club_checkout_missing');
az_club_subscription_cancel_checkout($other,$otherRow['id']);
club_billing_ok(az_club_subscription_rows($db,4)[0]['state']==='expired','Only an owner can expire their own pending checkout.');

$GLOBALS['az_config_cache']['commerce']['stripe_secret_key']='sk_live_club_fixture_application';
$GLOBALS['az_config_cache']['commerce']['stripe_allow_live']=true;
az_club_subscription_start($fan,$tier['id'],$revision);
$liveRow=$db->query("SELECT * FROM creator_club_subscriptions WHERE mode='live'")->fetch();
$liveMeta=['azh_club_checkout'=>$liveRow['id']];
$liveSub='sub_live_club_fixture';$liveCustomer='cus_live_club_fixture';
$subscription=['id'=>$liveSub,'customer'=>$liveCustomer,'livemode'=>true,'metadata'=>$liveMeta,'status'=>'active'];
$actual=$makeInvoice('in_club_live_fixture','pi_club_live_fixture',$testEpoch-5,$testEpoch+30*86400,$testEpoch+9,'subscription_create');
$actual=array_replace($actual,['livemode'=>true,'customer'=>$liveCustomer,'parent'=>['subscription_details'=>['subscription'=>$liveSub,'metadata'=>$liveMeta]]]);
$invoices[$actual['id']]=$actual;
club_billing_event('invoice.paid',$actual,$testEpoch+9);
$liveSession=array_replace($session,['id'=>$liveRow['session_id'],'livemode'=>true,'subscription'=>$liveSub,'customer'=>$liveCustomer,
    'metadata'=>$liveMeta,'client_reference_id'=>$liveRow['id']]);
club_billing_event('checkout.session.completed',$liveSession,$testEpoch+10);
club_billing_ok($read($fan)['front_asset']===$asset&&(int)$db->query("SELECT COUNT(*) FROM creator_club_entitlements WHERE origin='stripe_club_live'")->fetchColumn()===1,
    'Verified live payment grants access even when the Checkout event arrives after the invoice.');

echo 'Creator Club Stripe checkout, invoices, access, renewal, refund, dispute, cancellation and portal: '.$checks." checks passed.\n";
