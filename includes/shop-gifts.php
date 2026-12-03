<?php
declare(strict_types=1);

/** Gifting binds payment to the giver and encrypted fulfillment to the recipient. */
function az_upgrade_shop_gifts_schema(PDO $db): void
{
    if (az_schema_version($db) < 71 || az_schema_version($db) >= 72) return;
    az_prepare_storage(); $lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Gift upgrade unavailable.');
    try {
        if (az_schema_version($db)>=72) return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'; $uid=$mysql?'BIGINT UNSIGNED':'INTEGER';
        $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if (!$mysql) $db->beginTransaction();
        $columns=$mysql?$db->query('SHOW COLUMNS FROM shop_wishlist_items')->fetchAll(PDO::FETCH_COLUMN):array_column($db->query('PRAGMA table_info(shop_wishlist_items)')->fetchAll(),'name');
        if (!in_array('requested_quantity',$columns,true)) $db->exec('ALTER TABLE shop_wishlist_items ADD COLUMN requested_quantity INTEGER NOT NULL DEFAULT 1');
        $db->exec("CREATE TABLE IF NOT EXISTS shop_model_gift_settings(user_id $uid PRIMARY KEY,enabled INTEGER NOT NULL DEFAULT 0,address_ciphertext TEXT NULL,revision INTEGER NOT NULL DEFAULT 1,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(user_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_model_gifts(attempt_id CHAR(32) PRIMARY KEY,wish_id CHAR(32) NOT NULL,giver_id $uid NOT NULL,recipient_id $uid NOT NULL,recipient_label VARCHAR(200) NOT NULL,product_title VARCHAR(200) NOT NULL,from_name VARCHAR(160) NOT NULL DEFAULT '',message VARCHAR(1120) NOT NULL DEFAULT '',address_ciphertext TEXT NOT NULL,fingerprint CHAR(64) NOT NULL,resume_json TEXT NOT NULL,order_id CHAR(32) NULL UNIQUE,received_quantity INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id),FOREIGN KEY(giver_id) REFERENCES users(id),FOREIGN KEY(recipient_id) REFERENCES users(id),FOREIGN KEY(order_id) REFERENCES commerce_orders(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_gift_requests(user_id $uid NOT NULL,request_token CHAR(32) NOT NULL,fingerprint CHAR(64) NOT NULL,result_json TEXT NOT NULL,created_at VARCHAR(32) NOT NULL,PRIMARY KEY(user_id,request_token),FOREIGN KEY(user_id) REFERENCES users(id))$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=72 WHERE id=1'); $db->commit();
    } catch(Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    finally { flock($lock,LOCK_UN);fclose($lock); }
}
function az_gift_row(string $id): ?array
{
    if (az_schema_version(az_db())<72 || !az_valid_id($id)) return null;
    $q=az_db()->prepare('SELECT * FROM shop_model_gifts WHERE attempt_id=?');$q->execute([$id]);return $q->fetch()?:null;
}
function az_gift_settings(int $id): array
{
    $q=az_db()->prepare('SELECT * FROM shop_model_gift_settings WHERE user_id=?');$q->execute([$id]);return $q->fetch()?:['user_id'=>$id,'enabled'=>0,'address_ciphertext'=>null,'revision'=>0];
}
function az_gift_model(array $user): array
{
    $user=az_feed_engagement_actor($user);
    if (!az_has_role($user,'model')) throw new AzHttpError(403,'Model access required.','model_required');
    return $user;
}
function az_gift_text(mixed $value,int $max,string $label): string
{
    $text=az_text($value,$max*4,$label);
    if (!mb_check_encoding($text,'UTF-8') || mb_strlen($text)>$max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u',$text)) throw new AzHttpError(400,$label.' is too long or contains unsupported characters.','invalid_gift_text');
    return $text;
}
/** Source transaction + receipt makes duplicate form submissions harmless. */
function az_gift_write(array $user,string $action,array $body,callable $fn): array
{
    $token=az_text($body['requestToken']??'',32,'Request token');
    if (!az_valid_id($token)) throw new AzHttpError(400,'Reload the form before saving.','invalid_request');
    unset($body['csrf']);$fingerprint=hash('sha256',json_encode([$action,$body],JSON_THROW_ON_ERROR));
    $lock=az_community_lock();
    try { return az_creator_club_write(az_db(),function()use($user,$token,$fingerprint,$fn):array{
        $q=az_db()->prepare('SELECT * FROM shop_gift_requests WHERE user_id=? AND request_token=?');$q->execute([$user['id'],$token]);
        if($old=$q->fetch()){if(!hash_equals($old['fingerprint'],$fingerprint))throw new AzHttpError(409,'This request was already used.','request_conflict');return json_decode($old['result_json'],true,8,JSON_THROW_ON_ERROR);}
        $result=$fn();az_db()->prepare('INSERT INTO shop_gift_requests(user_id,request_token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$user['id'],$token,$fingerprint,json_encode($result,JSON_THROW_ON_ERROR),az_now()]);return $result;
    }); }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_gift_settings_save(array $user,array $body): array
{
    $user=az_gift_model($user);
    return az_gift_write($user,'settings',$body,function()use($user,$body):array{
        $old=az_gift_settings((int)$user['id']);$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Settings revision');
        if((int)$old['revision']!==$revision)throw new AzHttpError(409,'Delivery settings changed. Reload before saving.','revision_conflict');
        $enabled=az_bool($body['enabled']??false,'Accept gifts');$clear=az_bool($body['clearAddress']??false,'Remove address');if($clear)$enabled=false;
        $address=$clear?null:az_customer_ship_address($body);
        $previous=$old['address_ciphertext']?az_local_decrypt($old['address_ciphertext']):null;
        if($previous!==$address){
            $q=az_db()->prepare("SELECT COUNT(*) FROM shop_model_gifts g JOIN commerce_checkout_attempts a ON a.id=g.attempt_id WHERE g.recipient_id=? AND a.state IN ('creating','open')");$q->execute([$user['id']]);
            if((int)$q->fetchColumn())throw new AzHttpError(409,'Cancel pending gift checkouts in Gifts before changing your delivery address. You can stop new gifts without changing the address.','pending_gifts');
        }
        if($enabled&&!$address)throw new AzHttpError(400,'Add a private delivery address before accepting gifts.','address_required');
        $cipher=$address?az_local_encrypt($address):null;
        if($revision)az_db()->prepare('UPDATE shop_model_gift_settings SET enabled=?,address_ciphertext=?,revision=revision+1,updated_at=? WHERE user_id=?')->execute([$enabled?1:0,$cipher,az_now(),$user['id']]);
        else az_db()->prepare('INSERT INTO shop_model_gift_settings(user_id,enabled,address_ciphertext,updated_at) VALUES(?,?,?,?)')->execute([$user['id'],$enabled?1:0,$cipher,az_now()]);
        return ['saved'=>true];
    });
}
function az_gift_progress(string $wish,string $mode='live'): array
{
    $q=az_db()->prepare("SELECT a.state AS attempt_state,a.quantity,o.state AS order_state,g.received_quantity FROM shop_model_gifts g JOIN commerce_checkout_attempts a ON a.id=g.attempt_id LEFT JOIN commerce_orders o ON o.id=g.order_id WHERE g.wish_id=? AND a.mode=?");$q->execute([$wish,$mode]);
    $held=0;$purchased=0;$received=0;$disputed=0;
    foreach($q->fetchAll()as$r){if(in_array($r['attempt_state'],['creating','open'],true))$held+=(int)$r['quantity'];if($r['order_state']==='disputed')$disputed+=(int)$r['quantity'];if(in_array($r['order_state'],['paid','partially_refunded'],true)){$purchased+=(int)$r['quantity'];$received+=(int)$r['received_quantity'];}}
    return ['held'=>$held,'purchased'=>$purchased,'received'=>$received,'committed'=>$held+$purchased+$disputed];
}
function az_gift_wish(string $id,?array $viewer): array
{
    if(!az_valid_id($id))throw new AzHttpError(404,'Gift unavailable.','gift_unavailable');
    $q=az_db()->prepare("SELECT i.*,w.user_id FROM shop_wishlist_items i JOIN shop_wishlists w ON w.id=i.wishlist_id WHERE i.id=? AND w.kind='model'");$q->execute([$id]);$wish=$q->fetch();
    if(!$wish)throw new AzHttpError(404,'Gift unavailable.','gift_unavailable');
    $model=az_wishlist_model_owner((int)$wish['user_id'],$viewer);$product=az_shop_product_available($wish['product_id']);az_wishlist_option($product,$wish['variant_key']);
    $profile=az_social_row((int)$model['id']);
    return ['wish'=>$wish,'model'=>$model,'product'=>$product,'label'=>az_gift_text($profile['handle']?:'AZHottie model',50,'Model name')];
}
function az_gift_ready(array $context,array $cfg): bool
{
    $setting=az_gift_settings((int)$context['model']['id']);
    // Automatic tax currently needs a recipient address exposed in hosted Checkout.
    // Do not silently use the giver's billing location or turn off merchant tax policy.
    return $cfg['ready'] && !$cfg['automaticTax'] && (bool)$setting['enabled'] && !empty($setting['address_ciphertext']) && (bool)$context['product']['stripeReady'] && (bool)$context['product']['fulfillment']['shippingEnabled'];
}
function az_gift_checkout_body(array $buyer,array $body,array $cfg): array
{
    $wish=az_text($body['giftWishId']??'',32,'Gift wish');
    if($wish==='')return $body;
    // Preserve caller's selection only when the model did not specify an exact SKU.
    $context=az_gift_wish($wish,$buyer);$w=$context['wish'];
    if((int)$buyer['id']===(int)$w['user_id'])throw new AzHttpError(409,'Use your wishlist settings to manage your own gifts.','self_gift');
    $body['productId']=$w['product_id'];$body['variantId']=$w['variant_key']!==''?$w['variant_key']:($body['variantId']??'');
    $body['channel']='shop';unset($body['promotionId'],$body['videoId'],$body['roomId']);
    $body['giftMessage']=az_gift_text($body['giftMessage']??'',280,'Gift message');$body['giftFrom']=az_gift_text($body['giftFrom']??'',40,'Gift name');
    return $body;
}
function az_gift_fingerprint(array $body): string
{
    return hash('sha256',json_encode([$body['giftWishId']??'',az_integer($body['giftRevision']??0,0,PHP_INT_MAX,'Wish revision'),az_integer($body['giftAddressRevision']??0,0,PHP_INT_MAX,'Delivery revision'),$body['giftMessage']??'',$body['giftFrom']??''],JSON_THROW_ON_ERROR));
}
function az_gift_assert_replay(array $attempt,array $body): void
{
    $gift=az_gift_row($attempt['id']);
    if((bool)$gift!==!empty($body['giftWishId']) || ($gift&&!hash_equals($gift['fingerprint'],az_gift_fingerprint($body))))throw new AzHttpError(409,'This token belongs to a different gift or checkout.','gift_mismatch');
}
/** Called under the same write lock and transaction as the stock reservation. */
function az_gift_bind(array $attempt,array $body,array $buyer,array $cfg,array $product): void
{
    if(empty($body['giftWishId']))return;
    $context=az_gift_wish($body['giftWishId'],$buyer);$w=$context['wish'];$setting=az_gift_settings((int)$w['user_id']);
    if(!az_gift_ready($context,$cfg))throw new AzHttpError(409,'Gifting is temporarily unavailable for this wish.','gift_unavailable');
    if((int)($body['giftRevision']??0)!==(int)$w['revision'] || (int)($body['giftAddressRevision']??0)!==(int)$setting['revision'])throw new AzHttpError(409,'Gift preferences changed. Reload before paying.','gift_changed');
    $progress=az_gift_progress($w['id'],$cfg['mode']);
    if($progress['committed']+(int)$attempt['quantity']>(int)$w['requested_quantity'])throw new AzHttpError(409,'This wish already has enough gifts or pending purchases.','gift_filled');
    $selection=az_customer_ship_selection($attempt['id']);
    if($selection&&!hash_equals($selection['address_hash'],az_customer_ship_address_hash(az_local_decrypt($setting['address_ciphertext']))))throw new AzHttpError(409,'Get a fresh gift delivery rate.','gift_quote_mismatch');
    $resume=array_intersect_key($body,array_flip(['productId','variantId','quantity','clientToken','couponCode','expectedUnitCents','shippingQuoteId','shippingRateId','giftWishId','giftRevision','giftAddressRevision','giftMessage','giftFrom','channel']));
    az_db()->prepare('INSERT INTO shop_model_gifts(attempt_id,wish_id,giver_id,recipient_id,recipient_label,product_title,from_name,message,address_ciphertext,fingerprint,resume_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$attempt['id'],$w['id'],$buyer['id'],$w['user_id'],$context['label'],mb_safe_trim($product['title'],200),$body['giftFrom'],$body['giftMessage'],$setting['address_ciphertext'],az_gift_fingerprint($body),json_encode($resume,JSON_THROW_ON_ERROR),az_now(),az_now()]);
}
function az_gift_payload(array $payload,array $attempt,array $cfg): array
{
    if(!az_gift_row($attempt['id']))return $payload;
    unset($payload['shipping_address_collection']);
    if(isset($payload['shipping_options'][0]['shipping_rate_data']))$payload['shipping_options'][0]['shipping_rate_data']['display_name']='Private gift delivery';
    $payload['success_url']=$cfg['base'].'/gift-order.php?id='.$attempt['id'];$payload['cancel_url']=$cfg['base'].'/gift-order.php?id='.$attempt['id'].'&returned=1';return $payload;
}
function az_gift_shipping_address(array $attempt,array $session): array
{
    $gift=az_gift_row($attempt['id']);return $gift?az_local_decrypt($gift['address_ciphertext']):az_fulfillment_shipping_address($session);
}
function az_gift_paid(string $attemptId,string $orderId): void
{
    $gift=az_gift_row($attemptId);if(!$gift)return;
    az_db()->prepare('UPDATE shop_model_gifts SET order_id=?,revision=revision+1,updated_at=? WHERE attempt_id=? AND order_id IS NULL')->execute([$orderId,az_now(),$attemptId]);
    $user=az_account_user((int)$gift['recipient_id']);
    if(!$user||$user['status']!=='active'||!az_has_role($user,'model'))az_db()->prepare("UPDATE commerce_shipments SET status='exception',revision=revision+1,updated_at=? WHERE order_id=?")->execute([az_now(),$orderId]);
}
function az_gift_order_notice(string $orderId,string $kind,string $key,string $title,string $detail,int $staff): bool
{
    if(az_schema_version(az_db())<72)return false;
    $q=az_db()->prepare('SELECT g.*,a.mode FROM shop_model_gifts g JOIN commerce_checkout_attempts a ON a.id=g.attempt_id WHERE g.order_id=?');$q->execute([$orderId]);$gift=$q->fetch();if(!$gift)return false;
    $href='gift-order.php?id='.$gift['attempt_id'];$prefix=$gift['mode']==='test'?'Stripe test mode · ':'';
    // Provider tracking numbers, labels, and carrier payloads never enter giver notifications.
    $safe=$prefix.($kind==='paid'?'Verified payment confirmed.':'Gift order updated. Open Gifts for its current payment and delivery status.');
    foreach([(int)$gift['giver_id'],(int)$gift['recipient_id']]as$id)az_shop_order_notice('gift:'.$kind.':'.$orderId.':'.$key,$id,$staff,$kind,$kind==='paid'?'Gift payment confirmed':$title,$safe,$href,$orderId);
    return true;
}
function az_gift_order(array $user,string $id): array
{
    $user=az_feed_engagement_actor($user);$gift=az_gift_row($id);
    if(!$gift || !in_array((int)$user['id'],[(int)$gift['giver_id'],(int)$gift['recipient_id']],true))throw new AzHttpError(404,'Gift unavailable.','gift_unavailable');
    $q=az_db()->prepare('SELECT a.state AS checkout_state,a.mode,a.quantity,a.amount_cents,a.shipping_fee_cents,a.redirect_url,o.state AS payment_state,o.provider_total_cents,o.provider_tax_cents,o.provider_refunded_cents,s.status AS shipping_status FROM commerce_checkout_attempts a LEFT JOIN commerce_orders o ON o.id=? LEFT JOIN commerce_shipments s ON s.order_id=o.id WHERE a.id=?');$q->execute([$gift['order_id'],$id]);$state=$q->fetch();
    if((int)$user['id']===(int)$gift['recipient_id']){$state['redirect_url']=null;if(!$state['payment_state']){$gift['message']='';$gift['from_name']='';}}
    // Positive allowlist: private destination and resumable payment data stay server-side.
    return array_merge($state,array_intersect_key($gift,array_flip(['attempt_id','recipient_label','product_title','from_name','message','received_quantity','revision','created_at'])),['recipient'=>(int)$user['id']===(int)$gift['recipient_id']]);
}
function az_gift_received(array $user,array $body): array
{
    $user=az_gift_model($user);
    return az_gift_write($user,'received',$body,function()use($user,$body):array{
        $id=az_text($body['id']??'',32,'Gift');$view=az_gift_order($user,$id);
        if(!$view['recipient'])throw new AzHttpError(404,'Gift unavailable.','gift_unavailable');
        if(!in_array($view['payment_state'],['paid','partially_refunded'],true))throw new AzHttpError(409,'Only a verified paid gift can be marked received.','gift_unpaid');
        if((int)($body['revision']??0)!==(int)$view['revision'])throw new AzHttpError(409,'This gift changed. Reload before saving.','revision_conflict');
        $qty=az_integer($body['receivedQuantity']??0,0,(int)$view['quantity'],'Received quantity');
        az_db()->prepare('UPDATE shop_model_gifts SET received_quantity=?,revision=revision+1,updated_at=? WHERE attempt_id=?')->execute([$qty,az_now(),$id]);return ['saved'=>true];
    });
}
function az_gift_quote(array $user,array $body): array
{
    $user=az_feed_engagement_actor($user);$body=az_gift_checkout_body($user,$body,az_stripe_config());$context=az_gift_wish($body['giftWishId'],$user);
    if(!az_gift_ready($context,az_stripe_config()))throw new AzHttpError(409,'Gift delivery is unavailable.','gift_unavailable');
    $address=az_local_decrypt(az_gift_settings((int)$context['model']['id'])['address_ciphertext']);
    $quote=az_customer_ship_quote(array_merge($body,$address));$quote['notice']='Delivery goes to the model’s private address. Review the rate before paying.';return $quote;
}
function az_gift_assert_wish_edit(array $item,string $action,string $variantId,int $requested): void
{
    if(az_schema_version(az_db())<72)return;
    $q=az_db()->prepare("SELECT a.state FROM shop_model_gifts g JOIN commerce_checkout_attempts a ON a.id=g.attempt_id WHERE g.wish_id=? AND (a.state IN ('creating','open','paid'))");$q->execute([$item['id']]);$states=$q->fetchAll(PDO::FETCH_COLUMN);
    if(in_array('creating',$states,true)||in_array('open',$states,true)){
        if($action==='remove'||$item['variant_key']!==$variantId)throw new AzHttpError(409,'Cancel pending gifts before removing this wish or changing its option.','pending_gifts');
    }
    if($action!=='remove'&&$item['variant_key']!==$variantId&&in_array('paid',$states,true))throw new AzHttpError(409,'Keep purchased gift preferences unchanged. Add a separate wish for another size or color.','gift_purchased');
    foreach(['live','test']as$mode){$p=az_gift_progress($item['id'],$mode);if($action!=='remove'&&$requested<$p['committed'])throw new AzHttpError(409,'Requested quantity cannot be below committed gifts.','gift_quantity');}
}
