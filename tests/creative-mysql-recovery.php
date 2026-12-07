<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shop-homepage-view.php';
require_once __DIR__ . '/../includes/creative-print-batches.php';
session_id('creative-mysql-recovery'); session_start();

function require_recovery_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$port = filter_var(getenv('AZSTUDIO_CREATIVE_FIXTURE_PORT'), FILTER_VALIDATE_INT);
require_recovery_check(PHP_SAPI === 'cli' && !is_file(AZ_CONFIG_FILE) && $port > 0, 'Use an isolated MySQL recovery fixture.');
$configuration = [
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port,
    'name' => 'azstudio_recovery_fixture', 'user' => 'azstudio_recovery',
    'password' => 'fixture-only-mysql-password',
];
$db = az_connect_database($configuration);
$empty = $db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()');
require_recovery_check((int)$empty->fetchColumn() === 0, 'The MySQL test database must be empty.');
az_prepare_storage();
$fixtureConfig = [
    'installed' => true, 'database' => $configuration, 'app_secret' => str_repeat('fixture-only-', 6),
];
$file = fopen(AZ_CONFIG_FILE, 'x');
require_recovery_check(is_resource($file), 'Could not create the disposable test configuration.');
register_shutdown_function(static function (): void { unlink(AZ_CONFIG_FILE); });
$contents = '<?php return ' . var_export($fixtureConfig, true) . ';';
$written = fwrite($file, $contents);
fclose($file);
require_recovery_check($written === strlen($contents) && chmod(AZ_CONFIG_FILE, 0600), 'Could not install the test configuration.');
$GLOBALS['az_database'] = $db;
$_SESSION = [];
az_create_schema($db);
$now = az_now();
$db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(100,?,?,?,?)')->execute([
    'Recovery fixture', 'azstudio-recovery@example.invalid', password_hash('fixture-only-password', PASSWORD_DEFAULT), $now,
]);
$db->exec("INSERT INTO user_roles(user_id,role) VALUES(100,'admin')");
$product = az_shop_import_starters($db, 100)['mapping']['demo-hoodie'];
$asset = str_repeat('a', 32);
$card = str_repeat('b', 32);
$db->prepare("INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at)
    VALUES(?,100,?,'image/jpeg',3,3,1,?)")->execute([$asset, str_repeat('c', 64), $now]);
$db->prepare("INSERT INTO creative_projects(id,owner_id,kind,name,payload,preview_asset,updated_at)
    VALUES(?,100,'card','Existing card design','{}',?,?)")->execute([$card, $asset, $now]);
$db->prepare('INSERT INTO creative_card_products(product_id,card_id) VALUES(?,?)')->execute([$product, $card]);

// Reproduce a database marked upgraded before the required publications table is present.
$db->exec('DROP TABLE creative_print_jobs');
$db->exec('ALTER TABLE creative_print_editions DROP COLUMN print_method');
$db->exec('ALTER TABLE creative_print_orders DROP COLUMN print_state, DROP COLUMN print_updated_at, DROP COLUMN print_updated_by');
$db->exec('UPDATE studio_schema SET version=70 WHERE id=1');
$edition = str_repeat('e', 32);
$order = str_repeat('f', 32);
$db->prepare("INSERT INTO creative_print_editions(id,card_id,owner_id,card_revision,title,description,price_cents,
    print_size,images,request_hash,state,created_at) VALUES(?,?,100,1,'Existing print edition','',1200,'5x7','{}',?,'approved',?)")
    ->execute([$edition, $card, str_repeat('1', 64), $now]);
$db->prepare("INSERT INTO commerce_orders(id,external_reference,product_id,quantity,amount_cents,commission_bps,
    commission_cents,state,recorded_by,created_at,paid_at,updated_at) VALUES(?,'previous-print-fixture',?,1,1200,0,0,'paid',100,?,?,?)")
    ->execute([$order, $product, $now, $now, $now]);
$db->prepare('INSERT INTO creative_print_orders(order_id,edition_id) VALUES(?,?)')->execute([$order, $edition]);
$db->exec('DROP TABLE creative_card_publications');
require_recovery_check(az_schema_version($db) === 70 && !az_creative_schema_ready($db), 'The fixture must match the live failure.');
$lock = AZ_STORAGE . '/schema-migration.lock';
$savedLock = $lock . '.mysql-fixture';
require_recovery_check(is_file($lock) && !file_exists($savedLock) && rename($lock, $savedLock), 'Could not preserve the test lock.');
try {
    require_recovery_check(mkdir($lock), 'Could not simulate an unavailable migration lock.');
    unset($GLOBALS['az_database']);
    $html = az_shop_homepage_render(az_shop_homepage_public(), false, false);
    require_recovery_check(str_contains($html, 'AZHottie Crop Hoodie'), 'The missing card table interrupted the existing storefront.');
    require_recovery_check(!az_creative_schema_ready(az_db()), 'The migration unexpectedly finished while its lock was unavailable.');
} finally {
    if (is_dir($lock)) rmdir($lock);
    rename($savedLock, $lock);
}

unset($GLOBALS['az_database']);
$db = az_db();
require_recovery_check(az_creative_schema_ready($db, 71) && az_schema_version($db) === 73, 'Startup did not restore the missing table and upgrade printing.');
$actor = az_account_user(100);
$history = az_print_job_rows($db, $actor, 'all', 1);
require_recovery_check(count($history) === 1 && $history[0]['id'] === $order && $history[0]['print_state'] === 'previous'
    && $history[0]['print_method'] === 'azhottie', 'The previous paid order changed printer or entered the active queue.');
require_recovery_check(az_print_job_rows($db, $actor, 'queue', 1) === [], 'Previously paid orders must not auto-queue.');
az_print_job_update($db, $actor, ['id' => $order, 'source' => 'order', 'expected' => 'previous', 'state' => 'printing']);
require_recovery_check(az_print_job_rows($db, $actor, 'queue', 1)[0]['print_state'] === 'printing', 'A prior paid order could not be started manually.');
require_recovery_check(az_creative_project($card, 100)['name'] === 'Existing card design', 'The repair changed the saved design.');
require_recovery_check(az_creative_product_card_id($product) === $card, 'The repair changed the existing product link.');
$db->prepare("INSERT INTO creative_card_publications(card_id,name,snapshot,draft_revision,version_id,published_at)
    VALUES(?,'Recovered publication','{}',1,?,?)")->execute([$card, str_repeat('d', 32), $now]);
unset($GLOBALS['az_database']);
require_recovery_check((az_creative_product_cards([$product])[$product]['name'] ?? null) === 'Recovered publication', 'Card lookup failed after repeat startup.');
$db = az_db();
$db->exec('DROP TABLE creative_post_cards');
require_recovery_check(az_schema_version($db) === 73 && !az_post_cards_ready($db), 'The post-card table must be checked after an interrupted upgrade.');
unset($GLOBALS['az_database']);
require_recovery_check(az_post_cards_ready(az_db()), 'Startup did not restore the missing post-card table.');
echo "MySQL storefront stays available while the missing Stillroom table is repaired. Existing cards and catalog links survive.\n";

$db = az_print_batches_db();
require_recovery_check(az_print_batches_db() === $db && az_schema_version($db) === 73, 'Print batches must initialize on the existing database.');
$newOrder = str_repeat('2', 32);
$job = str_repeat('3', 32);
$db->prepare('UPDATE creative_print_editions SET images=? WHERE id=?')
    ->execute([json_encode(['outside' => $asset, 'inside' => $asset], JSON_THROW_ON_ERROR), $edition]);
$db->prepare("INSERT INTO commerce_orders(id,external_reference,product_id,quantity,amount_cents,commission_bps,
    commission_cents,state,recorded_by,created_at,paid_at,updated_at) VALUES(?,'batch-print-fixture',?,3,3600,0,0,'paid',100,?,?,?)")
    ->execute([$newOrder, $product, $now, $now, $now]);
$db->prepare("INSERT INTO creative_print_orders(order_id,edition_id,print_state) VALUES(?,?,'queued')")->execute([$newOrder, $edition]);
$db->prepare("INSERT INTO creative_print_jobs(id,owner_id,card_id,card_revision,title,print_size,purpose,quantity,
    print_method,print_state,outside_asset,inside_asset,request_hash,created_at)
    VALUES(?,100,?,1,'Promotion fixture','4x6','promotion',2,'azhottie','queued',?,?,?,?)")
    ->execute([$job, $card, $asset, $asset, str_repeat('4', 64), $now]);
$selection = az_print_batch_selection(['order:' . $newOrder, 'job:' . $job]);
$batchId = str_repeat('5', 32);
az_print_batch_start($db, $actor, $batchId, $selection, 'super-b', 4);
$batch = az_print_batch_get($db, $actor, $batchId);
az_print_batch_require_jobs($db, $actor, $batch);
require_recovery_check($batch['plan']['copies'] === 5 && $batch['plan']['sheets'] === 3, 'The batch did not retain both job quantities.');
az_print_batch_finish($db, $actor, $batchId, 'printed');
require_recovery_check(az_print_job_row($db, 'order', $newOrder, $actor)['print_state'] === 'printed'
    && az_print_job_row($db, 'job', $job, $actor)['print_state'] === 'printed', 'Both MySQL print job types must commit together.');
echo "MySQL lazily adds print batches and commits queued editions and promotion jobs together.\n";

// The optional creative library is added against the preserved v73 tables.
require_recovery_check(!az_creative_library_ready($db), 'The library must not be required by the old storefront.');
az_creative_library_db();
$folder = az_creative_collection_save(100, ['kind'=>'card', 'name'=>'Existing artwork']);
az_creative_collection_move(100, ['kind'=>'card','projectId'=>$card,'collectionId'=>$folder['id'],'previousCollectionId'=>'']);
require_recovery_check(az_creative_library_projects(100,'card',1,$folder['id'])['items'][0]['id']===$card,
    'A preserved MySQL card could not be added to the library.');
$gallery = az_creative_gallery_save(100, ['enabled'=>true,'displayName'=>'Fixture gallery','bio'=>'Preserved artwork','theme'=>'rose','cover'=>$card]);
$gallery = az_creative_gallery_group_save(100, ['name'=>'Original edition','cards'=>[$card]]);
require_recovery_check($gallery['cover']===$card && $gallery['collections'][0]['cards']===[$card], 'MySQL gallery relations failed.');
$greeting = az_creative_greeting_save(100,['card'=>$card,'recipient'=>'Fixture recipient','sender'=>'Studio','message'=>'A card for you','animation'=>'tap']);
require_recovery_check(az_creative_digital_public($greeting['id'],null)['card']['card_id']===$card, 'MySQL greeting lookup failed.');
az_creative_greeting_revoke(100,['id'=>$greeting['id']]);
$db->exec('DROP TABLE creative_digital_greetings');
require_recovery_check(!az_creative_library_ready($db),'The optional library repair must detect a missing table.');
az_creative_library_db();
require_recovery_check(az_creative_library_ready($db)
    && az_creative_library_projects(100,'card',1,$folder['id'])['items'][0]['id']===$card
    && az_creative_gallery_state(100)['collections'][0]['cards']===[$card]
    && az_creative_product_card_id($product)===$card,
    'Repair must preserve library memberships, gallery groups and existing catalog links.');
echo "MySQL adds and repairs creative library tables without disturbing existing projects, releases, or print orders.\n";

// Digital commerce remains optional even on a previously upgraded shared host.
require_recovery_check(!az_digital_ready($db), 'Digital commerce must remain optional.');
$sourceVersion=str_repeat('d',32);
$snapshot=['size'=>'5x7','defaultView'=>'front','faces'=>array_fill_keys(['front','back','left','right'],$asset),'clips'=>[],'hotspots'=>[]];
$db->prepare('UPDATE creative_card_publications SET snapshot=? WHERE card_id=?')->execute([json_encode($snapshot,JSON_THROW_ON_ERROR),$card]);
$digital=az_digital_submit($actor,['card'=>$card,'version'=>$sourceVersion,'title'=>'Digital recovery card','priceCents'=>1400,'rights'=>true])['id'];
$digitalProduct=az_digital_review($actor,['id'=>$digital,'revision'=>1,'decision'=>'approve'])['productId'];
require_recovery_check(az_digital_ready($db)&&az_shop_product_available($digitalProduct)['digitalEdition']===$digital,'MySQL failed to list the approved edition.');
putenv('AZH_STRIPE_SECRET_KEY=sk_test_digital_mysql_fixture_only');
putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_digital_mysql_fixture_only');
putenv('AZH_PUBLIC_BASE_URL=https://fixture.example.invalid/studio');
$_SESSION=['user_id'=>100,'password_version'=>1];
$GLOBALS['az_stripe_test_transport']=static fn(array $data,string $id):array=>['id'=>'cs_test_'.$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];
$checkout=az_stripe_checkout_start(['productId'=>$digitalProduct,'digitalEdition'=>$digital,'quantity'=>1,'clientToken'=>az_id(),
    'greeting'=>['recipient'=>'Fixture','sender'=>'Creator','message'=>'MySQL greeting','animation'=>'tap']]);
$q=$db->prepare('SELECT * FROM commerce_checkout_attempts WHERE product_id=?');$q->execute([$digitalProduct]);$attempt=$q->fetch();$q->closeCursor();
require_recovery_check($attempt['fulfillment_method']==='none'&&(int)$attempt['shipping_fee_cents']===0,'MySQL checkout acquired a physical fulfillment method.');
$raw=json_encode(['id'=>'evt_digital_mysql_fixture','object'=>'event','livemode'=>false,'type'=>'checkout.session.completed','data'=>['object'=>[
    'id'=>$attempt['session_id'],'mode'=>'payment','livemode'=>false,'client_reference_id'=>$attempt['id'],'metadata'=>['azh_attempt_id'=>$attempt['id']],
    'amount_subtotal'=>1400,'amount_total'=>1400,'total_details'=>['amount_tax'=>0,'amount_shipping'=>0,'amount_discount'=>0],
    'currency'=>'usd','payment_status'=>'paid','payment_intent'=>'pi_digital_mysql_fixture']]],JSON_THROW_ON_ERROR);
$stamp=time();az_stripe_webhook_receive($raw,'t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$raw,'whsec_digital_mysql_fixture_only'));
$delivery=az_digital_intent($db,$attempt['id']);
require_recovery_check(az_digital_delivery_public($delivery['share_token'])['card']['version_id']===$digital,'MySQL verified payment did not grant the pinned edition.');
$db->exec('DROP TABLE creative_digital_assets');
require_recovery_check(!az_digital_ready($db),'Missing optional digital asset refs must fail closed.');
require_recovery_check((az_creative_product_cards([$product])[$product]['name']??null)==='Recovered publication','Missing digital refs broke existing card lookup.');
az_digital_db();
require_recovery_check(az_digital_ready($db)&&(int)$db->query('SELECT COUNT(*) FROM creative_digital_assets')->fetchColumn()===1
    &&az_digital_delivery_public($delivery['share_token'])['greeting']['message']==='MySQL greeting','Optional MySQL repair failed to restore paid asset refs.');
echo "MySQL creates, verifies payment for, and recovers immutable digital card editions without affecting legacy commerce.\n";

// Gift queue is a separate optional layer; existing digital purchases survive
// an interrupted first use and subsequent health-table repair.
require_recovery_check(!az_gift_ready($db),'Gifting must not be a core schema requirement.');
az_gift_db();
$future=(new DateTimeImmutable('@'.(time()+7200)))->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i');
$purchase=az_gift_card_row($db,100,$delivery['id']);
$giftRequest=['action'=>'queue','cardId'=>$purchase['id'],'cardRevision'=>$purchase['revision'],'requestToken'=>az_id(),
    'email'=>$actor['email'],'when'=>'schedule','zone'=>'America/Phoenix','localTime'=>$future,'confirm'=>true];
$giftJob=az_gift_manage($actor,$giftRequest);
require_recovery_check(az_gift_manage($actor,$giftRequest)===$giftJob&&az_gift_job($db,100,$giftJob)['status']==='queued','MySQL gift request identity failed.');
foreach(['AZH_SMTP_ENABLED'=>'true','AZH_GIFT_EMAIL_ENABLED'=>'true','AZH_SMTP_HOST'=>'smtp.example.invalid','AZH_SMTP_PORT'=>'465',
    'AZH_SMTP_USERNAME'=>'fixture','AZH_SMTP_PASSWORD'=>'fixture-only','AZH_SMTP_FROM_EMAIL'=>'gift@example.invalid',
    'AZH_MAIL_SITE_URL'=>'https://fixture.example.invalid/studio'] as $key=>$value)putenv($key.'='.$value);
$giftCalls=0;
$GLOBALS['az_gift_test_transport']=static function($job,$target,$cfg,$message)use(&$giftCalls,$actor):array {
    $giftCalls++;require_recovery_check($target['email']===$actor['email']&&$job['mode']==='test','MySQL gift recipient or mode changed.');
    return ['status'=>'accepted','code'=>'accepted'];
};
az_gift_worker_run(1);
require_recovery_check($giftCalls===0,'A future MySQL scheduled gift was sent early.');
az_gift_worker_run(1,(int)az_gift_job($db,100,$giftJob)['due_epoch']+1);
require_recovery_check($giftCalls===1&&az_gift_job($db,100,$giftJob)['status']==='accepted','MySQL worker did not commit one accepted gift.');
az_gift_thanks_send($delivery['share_token'],['reaction'=>'thanks','message'=>'MySQL reply']);
require_recovery_check(az_gift_thanks_rows($db,100,$delivery['id'])['items'][0]['reply']['message']==='MySQL reply','MySQL private reply was not retained.');
$tomorrow=(new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->modify('+1 day')->format('Y-m-d');
$occasion=az_gift_occasion_manage($actor,['action'=>'occasionCreate','requestToken'=>az_id(),'label'=>'Fixture birthday','kind'=>'birthday',
    'date'=>$tomorrow,'zone'=>'America/Phoenix','leadDays'=>7,'annual'=>true]);
require_recovery_check(az_gift_worker_run(1)['reminders']===1&&az_gift_occasion($db,100,$occasion)['last_notified_date']===$tomorrow,'MySQL occasion reminder failed.');
$db->exec('DROP TABLE creative_gift_health');
require_recovery_check(!az_gift_ready($db)&&!az_gift_worker_run(1)['ready']&&az_digital_delivery_public($delivery['share_token'])['greeting']['id']===$delivery['id'],'Missing gifting health table interrupted an existing greeting.');
az_gift_db();
require_recovery_check(az_gift_ready($db)&&az_gift_job($db,100,$giftJob)['status']==='accepted'&&az_gift_worker_run(1)['accepted']===0&&$giftCalls===1,
    'MySQL repair lost delivery identity or resent a gift.');
echo "MySQL gift scheduling, private response, one-time receipt, recurring reminder and optional recovery passed.\n";

// Existing paid cards and normal commerce survive an incomplete campaign schema.
require_recovery_check(!az_card_campaign_ready($db),'Card campaigns must remain optional.');
az_card_campaign_db();
$profile=az_social_row(100);
az_social_save(['revision'=>(int)($profile['revision']??0),'visibility'=>'public','handle'=>'campaign-recovery'],100);
$zone=new DateTimeZone('America/Phoenix');
$wall=static fn(int $t)=>(new DateTimeImmutable('@'.$t))->setTimezone($zone)->format('Y-m-d\TH:i');
$c=az_card_campaign_save($actor,['id'=>az_id(),'revision'=>0,'title'=>'Recovery launch','description'=>'Reviewed digital launch',
    'kind'=>'collection','access'=>'launch','zone'=>'America/Phoenix','start'=>$wall(time()-300),'end'=>$wall(time()+604800),
    'discountBps'=>1000,'submit'=>true,'showFeed'=>true,'productIds'=>[$digitalProduct],
    'editions'=>[$digitalProduct=>$digital],'productRevisions'=>[$digitalProduct=>(int)az_commerce_row($digitalProduct)['revision']]]);
$c=az_card_campaign_review($actor,['id'=>$c['id'],'revision'=>$c['revision'],'decision'=>'approve','confirmApproval'=>true]);
require_recovery_check(az_schema_version($db)===73&&az_shop_product_available($digitalProduct)['priceCents']===1260,
    'MySQL campaign review did not preserve native edition and price.');
$report=az_card_campaign_sales_report($actor,100,'all');
require_recovery_check(in_array($delivery['order_id'],array_column($report['orders'],'id'),true),'Report omitted the existing verified digital order.');
$db->exec('DROP TABLE creative_card_campaign_audit');
require_recovery_check(!az_card_campaign_ready($db)&&!az_shop_product_available($digitalProduct)['stripeReady']
    &&az_digital_delivery_public($delivery['share_token'])['card']['version_id']===$digital,
    'Optional campaign table loss did not isolate new purchase eligibility from the prior greeting.');
az_card_campaign_db();
require_recovery_check(az_card_campaign_ready($db)&&az_card_campaign_row($db,$c['id'])['state']==='approved'
    &&az_shop_product_available($digitalProduct)['priceCents']===1260&&az_schema_version($db)===73,
    'MySQL replay did not restore the review and current offer.');
echo "MySQL native campaign pricing, previous paid-card reporting and optional recovery passed.\n";
