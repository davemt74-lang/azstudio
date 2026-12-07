<?php
declare(strict_types=1);

/** Personal text belongs to the customer, not the creator or payment provider. */
function az_digital_personalization(mixed $body): array
{
    if ($body instanceof stdClass) $body=get_object_vars($body);
    if (!is_array($body)) throw new AzHttpError(400,'Personalize this greeting before checking out.','digital_personalization_required');
    return [
        'recipient'=>az_creative_library_text($body['recipient']??'',80,'a recipient name'),
        'sender'=>az_creative_library_text($body['sender']??'',80,'a sender name'),
        'message'=>az_creative_library_text($body['message']??'',2000,'a personal message'),
        'animation'=>az_enum($body['animation']??'tap',['tap','auto'],'Opening animation'),
    ];
}
function az_digital_expected_edition(mixed $value): string
{
    return $value === '' ? '' : az_creative_project_id($value);
}
function az_digital_fingerprint(string $edition,array $greeting): string
{
    return hash('sha256',json_encode([$edition,$greeting],JSON_THROW_ON_ERROR));
}
function az_digital_intent(PDO $db,string $attemptId): ?array
{
    if (!az_digital_ready($db)) return null;
    $q=$db->prepare('SELECT * FROM creative_digital_deliveries WHERE attempt_id=? AND source=\'purchase\'');$q->execute([$attemptId]);
    return $q->fetch()?:null;
}
function az_digital_lock_checkout(PDO $db,array $product,string $edition): void
{
    if (!az_digital_ready($db)) throw new AzHttpError(503,'Digital card checkout is temporarily unavailable.','digital_pending');
    // Take the same creator lock as publication/review. A new transaction's
    // snapshot may predate a concurrent publish on MySQL; validate with a
    // current locking read after the owner lock.
    $prior=az_digital_edition($db,$edition);
    az_creative_library_owner_lock($db,(int)$prior['creator_id']);
    $e=az_digital_product_edition($db,$product['id'],true);
    if (!$e||$e['id']!==$edition||(int)$e['product_revision']!==(int)$product['revision']) az_digital_changed();
}
function az_digital_pin_checkout(PDO $db,array $attempt,string $edition,array $greeting): void
{
    $db->prepare("INSERT INTO creative_digital_deliveries(id,owner_id,edition_id,source,attempt_id,mode,recipient,sender,message,animation,request_hash,created_at,updated_at)
        VALUES(?,?,?,'purchase',?,?,?,?,?,?,?,?,?)")->execute([az_id(),(int)$attempt['buyer_id'],$edition,$attempt['id'],$attempt['mode'],
        $greeting['recipient'],$greeting['sender'],$greeting['message'],$greeting['animation'],az_digital_fingerprint($edition,$greeting),az_now(),az_now()]);
}
function az_digital_check_retry(PDO $db,string $attemptId,string $edition,?array $greeting,bool $digital): void
{
    if (!$digital) {
        if ($edition!=='') az_digital_changed();
        return;
    }
    $intent=az_digital_intent($db,$attemptId);
    if (!$intent||$greeting===null||$intent['edition_id']!==$edition
        ||!hash_equals($intent['request_hash'],az_digital_fingerprint($edition,$greeting))) {
        throw new AzHttpError(409,'Start a new checkout for a different personalized greeting.','digital_attempt_mismatch');
    }
}
function az_digital_complete_order(PDO $db,string $orderId,array $attempt): void
{
    $intent=az_digital_intent($db,$attempt['id']);
    if (!$intent||(int)$intent['owner_id']!==(int)$attempt['buyer_id']||$intent['mode']!==$attempt['mode']
        ||(int)$attempt['quantity']!==1||$attempt['fulfillment_method']!=='none'||(int)$attempt['shipping_fee_cents']!==0) {
        throw new AzHttpError(409,'The verified payment cannot be matched to its digital greeting. Retry after reconciliation.','digital_payment_mismatch');
    }
    $e=az_digital_edition($db,$intent['edition_id']);
    $q=$db->prepare('UPDATE creative_digital_deliveries SET order_id=?,share_token=?,updated_at=? WHERE id=? AND order_id IS NULL');
    $q->execute([$orderId,az_id(),az_now(),$intent['id']]);
    if ($q->rowCount()!==1) throw new AzHttpError(409,'This greeting has already been delivered.','digital_payment_mismatch');
    $buyer=(int)$intent['owner_id'];$creator=(int)$e['creator_id'];
    if ($creator!==$buyer) az_commerce_queue('digital-paid:'.$orderId,$buyer,$creator,'digital_sale','Digital greeting sold',
        ($intent['mode']==='test'?'Stripe test mode · ':'').'A verified digital card order was recorded. No print job is required.','digital-card-store.php',true,$db);
}

/** Test records remain clearly separate and cannot grant live delivery. */
function az_digital_mode_allowed(string $mode): bool
{
    if ($mode==='live') return true;
    $config=az_stripe_config();
    return $mode==='test'&&$config['mode']==='test'&&(str_starts_with($config['key'],'sk_test_')||(az_config()['features']['creator_club_test_grants']??false));
}
function az_digital_reward_access(PDO $db,int $fan,array $reward,?string $requiredMode=null): ?string
{
    if (!(int)$reward['active']) return null;
    $sql="SELECT e.origin FROM creator_club_entitlements e
        JOIN creator_club_tiers t ON t.id=e.tier_id AND t.creator_id=e.creator_id AND t.state='approved'
        JOIN users fan ON fan.id=e.fan_id AND fan.status='active'
        JOIN users creator ON creator.id=e.creator_id AND creator.status='active'
        WHERE e.fan_id=? AND e.creator_id=? AND e.tier_id=? AND e.revoked_at IS NULL AND e.begins_at<=? AND e.ends_at>?
        AND EXISTS(SELECT 1 FROM user_roles r WHERE r.user_id=e.creator_id AND r.role='model')
        AND ".az_club_access_origin_sql($db)." ORDER BY CASE WHEN e.origin='stripe_club_live' THEN 0 ELSE 1 END,e.ends_at DESC";
    $q=$db->prepare($sql);$q->execute([$fan,$reward['creator_id'],$reward['tier_id'],az_now(),az_now()]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $origin) {
        $mode=$origin==='stripe_club_live'?'live':'test';
        if (($requiredMode===null||$requiredMode===$mode)&&az_digital_mode_allowed($mode)) return $mode;
    }
    return null;
}
function az_digital_reward_product(PDO $db,array $reward): ?array
{
    $q=$db->prepare('SELECT product_id FROM creative_digital_products WHERE edition_id=?');$q->execute([$reward['edition_id']]);
    $id=$q->fetchColumn();
    if (!$id||!($edition=az_digital_product_edition($db,$id))||(int)$edition['creator_id']!==(int)$reward['creator_id']) return null;
    // A removed Shop category or disabled storefront also pauses Club offers.
    try { return az_shop_product_available($id); }
    catch (AzHttpError $e) { if ($e->status!==404) throw $e; return null; }
}
function az_digital_reward_row(PDO $db,string $id): array
{
    $q=$db->prepare('SELECT * FROM creative_digital_rewards WHERE id=?');$q->execute([az_creative_project_id($id)]);
    return $q->fetch()?:az_digital_missing();
}
function az_digital_reward_save(array $actor,array $body): void
{
    $db=az_digital_db();$creator=(int)$actor['id'];az_creator_club_require_creator($actor,$creator,$db);
    $edition=az_creative_project_id($body['edition']??null);$tier=az_creative_project_id($body['tier']??null);
    az_creator_club_write($db,function()use($db,$creator,$edition,$tier):void {
        az_creative_library_owner_lock($db,$creator);
        $e=az_digital_edition($db,$edition);
        $q=$db->prepare("SELECT 1 FROM creator_club_tiers WHERE id=? AND creator_id=? AND state='approved' AND archived=0");$q->execute([$tier,$creator]);
        if (!$q->fetchColumn()||(int)$e['creator_id']!==$creator
            ||!az_digital_reward_product($db,['edition_id'=>$edition,'creator_id'=>$creator])) az_digital_changed();
        $q=$db->prepare('SELECT id,active FROM creative_digital_rewards WHERE tier_id=? AND edition_id=?');$q->execute([$tier,$edition]);
        if ($prior=$q->fetch()) {
            if (!(int)$prior['active']) $db->prepare('UPDATE creative_digital_rewards SET active=1,revision=revision+1 WHERE id=?')->execute([$prior['id']]);
        } else $db->prepare('INSERT INTO creative_digital_rewards(id,creator_id,tier_id,edition_id,created_at) VALUES(?,?,?,?,?)')->execute([az_id(),$creator,$tier,$edition,az_now()]);
    });
}
function az_digital_reward_pause(array $actor,array $body): void
{
    $db=az_digital_db();$creator=(int)$actor['id'];az_creator_club_require_creator($actor,$creator,$db);
    $id=az_creative_project_id($body['id']??null);$revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Reward revision');
    az_creator_club_write($db,function()use($db,$id,$revision,$creator):void {
        az_creative_library_owner_lock($db,$creator);
        $q=$db->prepare('UPDATE creative_digital_rewards SET active=0,revision=revision+1 WHERE id=? AND creator_id=? AND revision=?');
        $q->execute([$id,$creator,$revision]);
        if ($q->rowCount()!==1) az_digital_changed();
    });
}
function az_digital_reward_offers(int $creator,int $fan,bool $includeLocked=false): array
{
    $db=az_db();
    if (!az_digital_ready($db)) return [];
    $q=$db->prepare('SELECT r.*,e.title,t.title AS tier_title,t.state AS tier_state,t.archived AS tier_archived FROM creative_digital_rewards r
        JOIN creative_digital_editions e ON e.id=r.edition_id JOIN creator_club_tiers t ON t.id=r.tier_id
        WHERE r.creator_id=? AND r.active=1 ORDER BY r.created_at DESC LIMIT 50');
    $q->execute([$creator]);$offers=[];
    foreach ($q->fetchAll() as $reward) {
        if (!az_card_campaign_claim_open($db,$reward,az_account_user($fan))||!($product=az_digital_reward_product($db,$reward))) continue;
        $mode=az_digital_reward_access($db,$fan,$reward);
        if (!$mode&&(!$includeLocked||$reward['tier_state']!=='approved'||(int)$reward['tier_archived'])) continue;
        $offers[]=$reward+['mode'=>$mode,'product'=>$product];
    }
    return $offers;
}
function az_digital_claim_reward(array $actor,array $body): array
{
    $db=az_digital_db();$fan=(int)$actor['id'];az_creator_club_require_active($actor,$db);
    $rewardId=az_creative_project_id($body['id']??null);
    $g=az_digital_personalization($body);
    $creator=(int)az_digital_reward_row($db,$rewardId)['creator_id'];
    return az_creator_club_write($db,function()use($db,$fan,$rewardId,$g,$creator):array {
        az_creative_library_owner_lock($db,$creator);
        $reward=az_digital_reward_row($db,$rewardId);
        $mode=az_digital_reward_access($db,$fan,$reward);
        if (!$mode||!az_digital_reward_product($db,$reward)) az_digital_missing();
        // Lock the claimant as well; duplicate claims are idempotent, but never
        // overwrite existing personalization or promote test rewards to live.
        if ($fan!==$creator) az_creative_library_owner_lock($db,$fan);
        $q=$db->prepare('SELECT id FROM creative_digital_deliveries WHERE reward_id=? AND owner_id=? AND mode=?');$q->execute([$rewardId,$fan,$mode]);
        if ($id=$q->fetchColumn()) return ['id'=>$id,'existing'=>true];
        if(!az_card_campaign_claim_open($db,$reward,az_account_user($fan)))az_digital_missing();
        $id=az_id();$edition=$reward['edition_id'];
        $db->prepare("INSERT INTO creative_digital_deliveries(id,owner_id,edition_id,source,reward_id,mode,share_token,recipient,sender,message,animation,request_hash,created_at,updated_at)
            VALUES(?,?,?,'reward',?,?,?,?,?,?,?,?,?,?)")->execute([$id,$fan,$edition,$rewardId,$mode,az_id(),$g['recipient'],$g['sender'],$g['message'],$g['animation'],az_digital_fingerprint($edition,$g),az_now(),az_now()]);
        return ['id'=>$id,'existing'=>false];
    });
}
/** Recheck the underlying payment or membership on every page, face and clip. */
function az_digital_delivery_available(PDO $db,array $delivery,array $edition): bool
{
    if (!az_digital_mode_allowed($delivery['mode'])||$edition['state']!=='approved') return false;
    $buyer=az_account_user((int)$delivery['owner_id']);
    $creator=az_account_user((int)$edition['creator_id']);
    if (!$buyer||$buyer['status']!=='active'||!$creator||!az_creative_can_author($creator)) return false;
    if ($delivery['source']==='purchase'&&$delivery['order_id']!==null) {
        $q=$db->prepare("SELECT 1 FROM commerce_orders o JOIN commerce_checkout_attempts a ON a.id=?
            WHERE o.id=? AND o.buyer_id=? AND a.buyer_id=o.buyer_id AND a.product_id=o.product_id
            AND o.external_reference=? AND o.provider='stripe' AND o.state='paid' AND o.refunded_cents=0 AND COALESCE(o.provider_refunded_cents,0)=0
            AND a.state='paid' AND a.mode=?");
        $q->execute([$delivery['attempt_id'],$delivery['order_id'],$delivery['owner_id'],'stripe:'.$delivery['attempt_id'],$delivery['mode']]);
        return (bool)$q->fetchColumn();
    }
    if ($delivery['source']==='reward'&&$delivery['reward_id']!==null) {
        $reward=az_digital_reward_row($db,$delivery['reward_id']);
        return $reward['edition_id']===$edition['id']&&az_digital_reward_access($db,(int)$delivery['owner_id'],$reward,$delivery['mode'])===$delivery['mode']
            &&az_digital_reward_product($db,$reward)!==null;
    }
    return false;
}
function az_digital_delivery_public(string $token): array
{
    $db=az_creative_db();
    if (!az_digital_ready($db)) az_digital_missing();
    $q=$db->prepare('SELECT * FROM creative_digital_deliveries WHERE share_token=?');$q->execute([az_creative_project_id($token)]);
    if (!$delivery=$q->fetch()) az_digital_missing();
    $edition=az_digital_edition($db,$delivery['edition_id']);
    if (!az_digital_delivery_available($db,$delivery,$edition)) az_digital_missing();
    return ['greeting'=>$delivery,'card'=>az_digital_content($edition,$token)];
}
function az_digital_customer_rows(PDO $db,int $owner,int $page=1): array
{
    $q=$db->prepare("SELECT d.*,e.title,e.state AS edition_state,e.creator_id,e.description,o.state AS order_state,o.refunded_cents
        FROM creative_digital_deliveries d JOIN creative_digital_editions e ON e.id=d.edition_id
        LEFT JOIN commerce_orders o ON o.id=d.order_id WHERE d.owner_id=? AND (d.order_id IS NOT NULL OR d.source='reward')
        ORDER BY d.created_at DESC,d.id DESC LIMIT 25 OFFSET ".(($page-1)*24));
    $q->execute([$owner]);$rows=$q->fetchAll();
    foreach ($rows as &$row) $row['available']=az_digital_delivery_available($db,$row,az_digital_edition($db,$row['edition_id']));
    unset($row);
    return ['items'=>array_slice($rows,0,24),'more'=>count($rows)>24];
}
function az_digital_customer_update(array $actor,array $body): void
{
    $db=az_digital_db();$owner=(int)$actor['id'];az_creator_club_require_active($actor,$db);
    $id=az_creative_project_id($body['id']??null);$revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Greeting revision');
    $action=az_enum($body['action']??'', ['save','rotate','revoke'],'Greeting action');
    az_creator_club_write($db,function()use($db,$owner,$id,$revision,$action,$body):void {
        az_creative_library_owner_lock($db,$owner);
        $q=$db->prepare('SELECT * FROM creative_digital_deliveries WHERE id=? AND owner_id=?');$q->execute([$id,$owner]);
        if (!$delivery=$q->fetch()) az_digital_missing();
        if ((int)$delivery['revision']!==$revision) az_digital_changed();
        if ($action!=='revoke'&&!az_digital_delivery_available($db,$delivery,az_digital_edition($db,$delivery['edition_id']))) az_digital_missing();
        if ($action==='save') {
            $g=az_digital_personalization($body);
            $db->prepare('UPDATE creative_digital_deliveries SET recipient=?,sender=?,message=?,animation=?,revision=revision+1,updated_at=? WHERE id=?')
                ->execute([$g['recipient'],$g['sender'],$g['message'],$g['animation'],az_now(),$id]);
        } else {
            $db->prepare('UPDATE creative_digital_deliveries SET share_token=?,revision=revision+1,updated_at=? WHERE id=?')
                ->execute([$action==='rotate'?az_id():null,az_now(),$id]);
            // An optional gift queue may be missing on a shared host; never
            // prevent revocation of the existing card link in that case.
            try { az_gift_cancel_link_jobs($db,$id); } catch(Throwable $error) { az_log_exception($error); }
        }
    });
}
