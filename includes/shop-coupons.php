<?php
declare(strict_types=1);

function az_upgrade_shop_coupons_schema(PDO $db): void
{
    if(az_schema_version($db)<64||az_schema_version($db)>=65)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Coupon upgrade unavailable.');
    try{
        if(az_schema_version($db)>=65)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_coupons(id CHAR(32) PRIMARY KEY,code VARCHAR(32) NOT NULL UNIQUE,label VARCHAR(100) NOT NULL,
            kind VARCHAR(12) NOT NULL,value_amount BIGINT NOT NULL,min_cents BIGINT NOT NULL DEFAULT 0,starts_epoch BIGINT NULL,ends_epoch BIGINT NULL,
            max_uses INTEGER NULL,per_buyer INTEGER NULL,state VARCHAR(12) NOT NULL DEFAULT 'draft',revision INTEGER NOT NULL DEFAULT 1,
            created_by $uid NOT NULL,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(created_by) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_coupons(cart_id CHAR(32) PRIMARY KEY,code VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(cart_id) REFERENCES shop_carts(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_coupon_uses(source_key CHAR(64) PRIMARY KEY,coupon_id CHAR(32) NOT NULL,source_kind VARCHAR(8) NOT NULL,source_id CHAR(32) NOT NULL,
            code VARCHAR(32) NOT NULL,coupon_revision INTEGER NOT NULL,buyer_id $uid NOT NULL,mode VARCHAR(8) NOT NULL,subtotal_cents BIGINT NOT NULL,discount_cents BIGINT NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'held',provider_coupon VARCHAR(100) NOT NULL UNIQUE,provider_ready INTEGER NOT NULL DEFAULT 0,expires_epoch BIGINT NOT NULL,
            created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,UNIQUE(source_kind,source_id),
            FOREIGN KEY(coupon_id) REFERENCES shop_coupons(id),FOREIGN KEY(buyer_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_single_checkout_payloads(attempt_id CHAR(32) PRIMARY KEY,payload_json TEXT NOT NULL,expires_epoch BIGINT NOT NULL,provider_requested INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_coupon_audit(id CHAR(32) PRIMARY KEY,coupon_id CHAR(32) NOT NULL,actor_id $uid NOT NULL,revision INTEGER NOT NULL,detail VARCHAR(240) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(coupon_id) REFERENCES shop_coupons(id),FOREIGN KEY(actor_id) REFERENCES users(id))$suffix");
        if(!az_stripe_has_column($db,'commerce_orders','provider_refunded_cents'))$db->exec('ALTER TABLE commerce_orders ADD COLUMN provider_refunded_cents BIGINT NULL');
        $hasRequested=$mysql?(function()use($db):bool{$q=$db->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='shop_cart_checkouts' AND column_name='provider_requested'");$q->execute();return (int)$q->fetchColumn()>0;})():in_array('provider_requested',array_column($db->query('PRAGMA table_info(shop_cart_checkouts)')->fetchAll(),'name'),true);
        if(!$hasRequested)$db->exec('ALTER TABLE shop_cart_checkouts ADD COLUMN provider_requested INTEGER NOT NULL DEFAULT 1');
        if(!az_stripe_has_column($db,'commerce_returns','approved_merchandise_cents'))$db->exec('ALTER TABLE commerce_returns ADD COLUMN approved_merchandise_cents BIGINT NULL');
        if($mysql){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute(['shop_coupon_uses','shop_coupon_quota']);if(!(int)$q->fetchColumn())$db->exec('CREATE INDEX shop_coupon_quota ON shop_coupon_uses(coupon_id,mode,status,buyer_id)');$db->beginTransaction();}
        else $db->exec('CREATE INDEX IF NOT EXISTS shop_coupon_quota ON shop_coupon_uses(coupon_id,mode,status,buyer_id)');
        $db->exec('UPDATE studio_schema SET version=65 WHERE id=1');$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_coupon_code(mixed $value): string
{
    $code=strtoupper(az_text($value,32,'Coupon code'));
    if($code!==''&&!preg_match('/\A[A-Z0-9][A-Z0-9-]{2,31}\z/D',$code))throw new AzHttpError(400,'Use a coupon code with 3–32 letters, numbers or dashes.','invalid_coupon');return $code;
}
function az_coupon_row(string $id): array
{
    if(!az_valid_id($id))throw new AzHttpError(404,'Coupon unavailable.','not_found');$q=az_db()->prepare('SELECT * FROM shop_coupons WHERE id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new AzHttpError(404,'Coupon unavailable.','not_found');return $r;
}
function az_coupon_save(array $actor,array $body): array
{
    $id=az_text($body['id']??'',32,'Coupon');$old=$id!==''?az_coupon_row($id):null;$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Coupon revision');
    if($revision!==(int)($old['revision']??0))throw new AzHttpError(409,'This coupon changed. Reload before saving.','revision_conflict');
    $code=az_coupon_code($body['code']??'');$label=az_text($body['label']??'',100,'Coupon name');if($code===''||$label==='')throw new AzHttpError(400,'Enter the coupon code and name.','invalid_coupon');
    if($old&&$old['code']!==$code)throw new AzHttpError(409,'Create a new coupon to use another code. Existing codes keep their purchase history.','code_immutable');
    $kind=az_enum($body['kind']??'percent',['percent','fixed'],'Discount type');$value=az_integer($body['valueAmount']??0,1,$kind==='percent'?10000:95000000,'Discount amount');$min=az_integer($body['minCents']??0,0,95000000,'Minimum items subtotal');
    $start=($body['startsEpoch']??null)===null?null:az_integer($body['startsEpoch'],1,4102444800,'Start');$end=($body['endsEpoch']??null)===null?null:az_integer($body['endsEpoch'],1,4102444800,'End');
    if($start!==null&&$end!==null&&$end<=$start)throw new AzHttpError(400,'End must be after start.','invalid_schedule');
    $max=($body['maxUses']??null)===null?null:az_integer($body['maxUses'],1,10000000,'Usage limit');$per=($body['perBuyer']??null)===null?null:az_integer($body['perBuyer'],1,1000000,'Uses per account');$state=az_enum($body['state']??'draft',['draft','active','paused','archived'],'Coupon state');
    $q=az_db()->prepare('SELECT id FROM shop_coupons WHERE code=?');$q->execute([$code]);$existing=$q->fetchColumn();if($existing&&$existing!==$id)throw new AzHttpError(409,'This code already exists.','coupon_exists');
    $now=az_now();
    if(!$old){$id=az_id();az_db()->prepare('INSERT INTO shop_coupons(id,code,label,kind,value_amount,min_cents,starts_epoch,ends_epoch,max_uses,per_buyer,state,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$code,$label,$kind,$value,$min,$start,$end,$max,$per,$state,$actor['id'],$now,$now]);}
    else az_db()->prepare('UPDATE shop_coupons SET label=?,kind=?,value_amount=?,min_cents=?,starts_epoch=?,ends_epoch=?,max_uses=?,per_buyer=?,state=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$label,$kind,$value,$min,$start,$end,$max,$per,$state,$now,$id]);
    az_db()->prepare('INSERT INTO shop_coupon_audit(id,coupon_id,actor_id,revision,detail,created_at) VALUES(?,?,?,?,?,?)')->execute([az_id(),$id,$actor['id'],$revision+1,$state.' · '.$kind.' · '.$value.' · min '.$min,$now]);return ['id'=>$id,'revision'=>$revision+1];
}
function az_coupon_quote(string $code,int $subtotal,?int $buyer,string $mode,?int $now=null): array
{
    if($code==='')return ['code'=>'','discountCents'=>0,'revision'=>0];
    $q=az_db()->prepare('SELECT * FROM shop_coupons WHERE code=?');$q->execute([az_coupon_code($code)]);$r=$q->fetch();$now=$now??time();
    if(!$r||$r['state']!=='active'||($r['starts_epoch']!==null&&$now<(int)$r['starts_epoch'])||($r['ends_epoch']!==null&&$now>=(int)$r['ends_epoch']))throw new AzHttpError(409,'This coupon is unavailable or outside its dates.','coupon_unavailable');
    if($subtotal<(int)$r['min_cents'])throw new AzHttpError(409,'This coupon needs an items subtotal of $'.number_format((int)$r['min_cents']/100,2).' USD.','coupon_minimum');
    $q=az_db()->prepare("SELECT COUNT(*) AS all_uses,COALESCE(SUM(CASE WHEN buyer_id=? THEN 1 ELSE 0 END),0) AS buyer_uses FROM shop_coupon_uses WHERE coupon_id=? AND mode=? AND status IN ('held','redeemed')");$q->execute([$buyer??0,$r['id'],$mode]);$used=$q->fetch();
    if(($r['max_uses']!==null&&(int)$used['all_uses']>=(int)$r['max_uses'])||($buyer!==null&&$r['per_buyer']!==null&&(int)$used['buyer_uses']>=(int)$r['per_buyer']))throw new AzHttpError(409,'This coupon has reached its usage limit, including open checkouts.','coupon_limit');
    $discount=$r['kind']==='percent'?intdiv($subtotal*(int)$r['value_amount'],10000):min($subtotal,(int)$r['value_amount']);
    if($discount<1||$subtotal-$discount<50)throw new AzHttpError(409,'This coupon must leave at least $0.50 USD in items before shipping and tax.','coupon_payment_minimum');
    return ['code'=>$r['code'],'discountCents'=>$discount,'revision'=>(int)$r['revision'],'row'=>$r];
}
function az_coupon_use(string $kind,string $id): ?array
{
    if(az_schema_version(az_db())<65)return null;$q=az_db()->prepare('SELECT * FROM shop_coupon_uses WHERE source_kind=? AND source_id=?');$q->execute([$kind,$id]);return $q->fetch()?:null;
}
/** Call inside the same serialized transaction as inventory reservations. */
function az_coupon_reserve(string $kind,string $id,string $code,int $subtotal,int $buyer,string $mode,int $expires): ?array
{
    if($code==='')return null;$quote=az_coupon_quote($code,$subtotal,$buyer,$mode);$key=hash('sha256',$kind.'|'.$id);$provider='azh_'.hash_hmac('sha256','coupon|'.$mode.'|'.$key,az_config()['app_secret']);$now=az_now();
    az_db()->prepare('INSERT INTO shop_coupon_uses(source_key,coupon_id,source_kind,source_id,code,coupon_revision,buyer_id,mode,subtotal_cents,discount_cents,provider_coupon,expires_epoch,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$key,$quote['row']['id'],$kind,$id,$quote['code'],$quote['revision'],$buyer,$mode,$subtotal,$quote['discountCents'],$provider,$expires,$now,$now]);return az_coupon_use($kind,$id);
}
function az_coupon_resolve(string $kind,string $id,string $state): void
{
    if(az_schema_version(az_db())<65)return;
    if(!in_array($state,['redeemed','released'],true))throw new InvalidArgumentException('Invalid coupon use state.');
    az_db()->prepare("UPDATE shop_coupon_uses SET status=?,updated_at=? WHERE source_kind=? AND source_id=? AND status='held'")->execute([$state,az_now(),$kind,$id]);
}
function az_coupon_payload(array $payload,?array $use): array
{
    if(!$use)return $payload;$payload['discounts']=[['coupon'=>$use['provider_coupon']]];$payload['metadata']['azh_coupon_use']=$use['source_key'];return $payload;
}
/** A stable fixed coupon makes integer site totals equal Stripe's discount. */
function az_coupon_provider_ready(string $kind,string $id,array $cfg): void
{
    $use=az_coupon_use($kind,$id);if(!$use||(int)$use['provider_ready']===1)return;
    if($use['mode']!==$cfg['mode'])throw new AzHttpError(409,'Restore this checkout’s Stripe mode.','mode_changed');
    $params=['id'=>$use['provider_coupon'],'amount_off'=>(int)$use['discount_cents'],'currency'=>'usd','duration'=>'once','max_redemptions'=>1,
        'name'=>mb_safe_trim('AZHottie '.$use['code'],40),'redeem_by'=>(int)$use['expires_epoch'],'metadata'=>['azh_coupon_use'=>$use['source_key']]];
    $remote=az_provider_stripe_request('POST','/coupons',$params,$cfg,'azh-coupon-'.$use['source_key']);
    if(($remote['id']??'')!==$use['provider_coupon']||($remote['object']??'')!=='coupon'||($remote['amount_off']??null)!==(int)$use['discount_cents']||($remote['currency']??'')!=='usd'
        ||($remote['livemode']??null)!==($use['mode']==='live')||($remote['duration']??'')!=='once'||($remote['max_redemptions']??null)!==1||($remote['metadata']['azh_coupon_use']??'')!==$use['source_key'])throw new AzHttpError(409,'Stripe coupon did not match this checkout. Retry the original request.','coupon_provider_mismatch');
    $lock=az_community_lock();try{az_db()->prepare('UPDATE shop_coupon_uses SET provider_ready=1,updated_at=? WHERE source_key=?')->execute([az_now(),$use['source_key']]);}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_coupon_verify_session(string $kind,string $id,array $session): void
{
    if(az_schema_version(az_db())<65)return;$use=az_coupon_use($kind,$id);
    if(($session['total_details']['amount_discount']??null)!==(int)($use['discount_cents']??0)||($use&&($session['metadata']['azh_coupon_use']??'')!==$use['source_key']))throw new AzHttpError(409,'Stripe discount did not match the saved checkout.','coupon_mismatch');
}
function az_cart_coupon_code(string $id): string
{
    if(az_schema_version(az_db())<65)return '';$q=az_db()->prepare('SELECT code FROM shop_cart_coupons WHERE cart_id=?');$q->execute([$id]);return (string)($q->fetchColumn()?:'');
}
function az_cart_coupon_mutate(string $action,array $body): void
{
    az_account_throttle('cart-coupon',40,900);
    $action=az_enum($action,['applyCoupon','removeCoupon'],'Coupon action');$code=$action==='applyCoupon'?az_coupon_code($body['code']??''):'';if($action==='applyCoupon'&&$code==='')throw new AzHttpError(400,'Enter a coupon code.','invalid_coupon');
    $token=az_text($body['requestToken']??'',32,'Request');if(!az_valid_id($token))throw new AzHttpError(400,'Reload the cart before saving.','invalid_request');$revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Cart revision');$fingerprint=hash('sha256',json_encode([$action,$code,$revision]));
    $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($code,$token,$revision,$fingerprint):array{
        $cart=az_cart_current();if(!$cart)throw new AzHttpError(409,'Add an item first.','empty_cart');
        $q=az_db()->prepare('SELECT fingerprint FROM shop_cart_requests WHERE cart_id=? AND token=?');$q->execute([$cart['id'],$token]);if($old=$q->fetchColumn()){if($old!==$fingerprint)throw new AzHttpError(409,'Request already used for another change.','request_conflict');return [];}
        if(az_cart_open_checkout($cart['id']))throw new AzHttpError(409,'Continue or cancel the current checkout before changing its coupon.','checkout_open');
        if((int)$cart['revision']!==$revision)throw new AzHttpError(409,'Your cart changed. Reload before applying a coupon.','revision_conflict');
        if($code!==''){$prepared=az_cart_prepare($cart,false);az_sale_assert_coupon($code,array_column($prepared['items'],'public'));az_coupon_quote($code,$prepared['subtotal'],$cart['user_id']!==null?(int)$cart['user_id']:null,az_stripe_config()['mode']);}
        az_db()->prepare('DELETE FROM shop_cart_coupons WHERE cart_id=?')->execute([$cart['id']]);if($code!=='')az_db()->prepare('INSERT INTO shop_cart_coupons(cart_id,code,updated_at) VALUES(?,?,?)')->execute([$cart['id'],$code,az_now()]);
        az_db()->prepare('UPDATE shop_carts SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$cart['id']]);
        az_db()->prepare('INSERT INTO shop_cart_requests(cart_id,token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$cart['id'],$token,$fingerprint,'{}',az_now()]);return [];
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_coupon_admin_page(int $page,string $mode): array
{
    $q=az_db()->prepare("SELECT c.*,(SELECT COUNT(*) FROM shop_coupon_uses u WHERE u.coupon_id=c.id AND u.mode=? AND u.status='held') AS held,
        (SELECT COUNT(*) FROM shop_coupon_uses u WHERE u.coupon_id=c.id AND u.mode=? AND u.status='redeemed') AS redeemed FROM shop_coupons c ORDER BY c.created_at DESC,c.id DESC LIMIT 21 OFFSET ".(($page-1)*20));$q->execute([$mode,$mode]);$rows=$q->fetchAll();return ['items'=>array_slice($rows,0,20),'hasMore'=>count($rows)>20];
}
function az_shop_schedule_epoch(mixed $input,string $zone,string $label): ?int
{
    $text=az_text($input,16,$label);if($text==='')return null;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$text,new DateTimeZone($zone));if(!$date||$date->format('Y-m-d\TH:i')!==$text)throw new AzHttpError(400,'Enter a valid '.$label.'.','invalid_schedule');return $date->getTimestamp();
}
/** Cumulative division gives the last returned unit its remaining penny. */
function az_shop_return_merchandise_cents(array $case): int
{
    $total=(int)$case['amount_cents'];$quantity=(int)$case['quantity'];$bought=(int)$case['order_quantity'];if($bought<1)throw new AzHttpError(409,'Order quantity invalid.','invalid_refund_amount');
    if(isset($case['approved_merchandise_cents']))return (int)$case['approved_merchandise_cents'];
    if(empty($case['id'])||empty($case['order_id'])||az_schema_version(az_db())<65||($case['status']??'')==='refunded')return intdiv($total*$quantity,$bought);
    $q=az_db()->prepare("SELECT COALESCE(SUM(quantity),0) FROM commerce_returns WHERE order_id=? AND id<>? AND status='refunded' AND kind='refund'");$q->execute([$case['order_id'],$case['id']]);$before=(int)$q->fetchColumn();
    return max(0,intdiv($total*min($bought,$before+$quantity),$bought)-intdiv($total*min($bought,$before),$bought));
}
function az_shop_single_cancel(string $id): void
{
    $buyer=az_shop_buyer();if(!az_valid_id($id))throw new AzHttpError(404,'Checkout unavailable.','not_found');
    $gift=az_gift_row($id);$owner=$gift&&(int)$gift['recipient_id']===(int)$buyer['id']?(int)$gift['giver_id']:(int)$buyer['id'];
    $q=az_db()->prepare('SELECT * FROM commerce_checkout_attempts WHERE id=? AND buyer_id=? AND NOT EXISTS(SELECT 1 FROM shop_cart_checkout_items i WHERE i.attempt_id=commerce_checkout_attempts.id)');$q->execute([$id,$owner]);if(!$q->fetch())throw new AzHttpError(404,'Checkout unavailable.','not_found');
    $operation=az_provider_operation_lock('single-checkout',$id);try{
        $q->execute([$id,$owner]);$attempt=$q->fetch();if(!in_array($attempt['state'],['creating','open'],true))return;
        $cfg=az_stripe_config();if($attempt['mode']!==$cfg['mode'])throw new AzHttpError(409,'Restore this checkout’s Stripe mode before cancelling.','mode_changed');
        $p=az_db()->prepare('SELECT * FROM shop_single_checkout_payloads WHERE attempt_id=?');$p->execute([$id]);$saved=$p->fetch();
        if(!$attempt['session_id']&&(!$saved||(int)$saved['provider_requested']!==0))throw new AzHttpError(409,'Recover the original Stripe session before cancelling this uncertain checkout.','checkout_needs_review');
        if($attempt['session_id']){
            $remote=az_provider_stripe_request('GET','/checkout/sessions/'.$attempt['session_id'],[],$cfg);
            if(($remote['id']??'')!==$attempt['session_id']||($remote['metadata']['azh_attempt_id']??'')!==$id||($remote['livemode']??null)!==($attempt['mode']==='live'))throw new AzHttpError(409,'Stripe checkout identity did not match.','checkout_mismatch');
            if(($remote['status']??'')==='open')$remote=az_provider_stripe_request('POST','/checkout/sessions/'.$attempt['session_id'].'/expire',[],$cfg,'azh-single-expire-'.$id);
            if(($remote['id']??'')!==$attempt['session_id']||($remote['status']??'')!=='expired'||($remote['metadata']['azh_attempt_id']??'')!==$id||($remote['livemode']??null)!==($attempt['mode']==='live'))throw new AzHttpError(409,'Stripe has not confirmed cancellation. Your reservation remains protected.','checkout_not_expired');
        }
        $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($id):array{
            $q=az_db()->prepare("UPDATE commerce_checkout_attempts SET state='expired',redirect_url=NULL,updated_at=? WHERE id=? AND state IN ('creating','open')");$q->execute([az_now(),$id]);
            if($q->rowCount()===1){if(az_variant_attempt($id))az_variant_resolve($id,'released');else az_inventory_resolve(az_db(),hash('sha256','stripe|'.$id),'released');az_coupon_resolve('single',$id,'released');}return [];
        });}finally{flock($lock,LOCK_UN);fclose($lock);}
    }finally{flock($operation,LOCK_UN);fclose($operation);}
}
