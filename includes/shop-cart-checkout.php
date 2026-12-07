<?php
declare(strict_types=1);

function az_upgrade_cart_checkout_schema(PDO $db): void
{
    if(az_schema_version($db)<61||az_schema_version($db)>=62)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Cart checkout upgrade unavailable.');
    try{
        if(az_schema_version($db)>=62)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        // A payment can contain several independently fulfilled product orders.
        if($mysql){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? AND non_unique=0');$q->execute(['commerce_orders','commerce_provider_payment']);if((int)$q->fetchColumn())$db->exec('DROP INDEX commerce_provider_payment ON commerce_orders');}
        else $db->exec('DROP INDEX IF EXISTS commerce_provider_payment');
        if($mysql){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute(['commerce_orders','commerce_payment_lookup']);if(!(int)$q->fetchColumn())$db->exec('CREATE INDEX commerce_payment_lookup ON commerce_orders(provider,provider_payment_id)');}
        else $db->exec('CREATE INDEX IF NOT EXISTS commerce_payment_lookup ON commerce_orders(provider,provider_payment_id)');
        $db->exec("CREATE TABLE IF NOT EXISTS shop_payment_claims(payment_intent VARCHAR(128) PRIMARY KEY,kind VARCHAR(8) NOT NULL,source_id CHAR(32) NOT NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_checkouts(
            id CHAR(32) PRIMARY KEY,cart_id CHAR(32) NOT NULL,buyer_id $uid NOT NULL,request_key CHAR(64) NOT NULL UNIQUE,client_token CHAR(32) NOT NULL,
            cart_revision INTEGER NOT NULL,fingerprint CHAR(64) NOT NULL,state VARCHAR(20) NOT NULL DEFAULT 'creating',
            mode VARCHAR(8) NOT NULL,amount_cents BIGINT NOT NULL,shipping_cents BIGINT NOT NULL,tax_cents BIGINT NOT NULL DEFAULT 0,
            total_cents BIGINT NOT NULL DEFAULT 0,refunded_cents BIGINT NOT NULL DEFAULT 0,
            session_id VARCHAR(150) NULL UNIQUE,payment_intent VARCHAR(128) NULL UNIQUE,redirect_url TEXT NULL,
            payload_json TEXT NOT NULL,expires_epoch BIGINT NOT NULL,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(cart_id) REFERENCES shop_carts(id),FOREIGN KEY(buyer_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_checkout_items(
            attempt_id CHAR(32) PRIMARY KEY,checkout_id CHAR(32) NOT NULL,cart_line_id CHAR(32) NOT NULL,line_revision INTEGER NOT NULL,
            variant_id CHAR(32) NULL,title VARCHAR(200) NOT NULL,sku VARCHAR(64) NOT NULL DEFAULT '',
            order_id CHAR(32) NULL UNIQUE,stripe_line_id VARCHAR(150) NULL UNIQUE,tax_cents BIGINT NOT NULL DEFAULT 0,
            discount_cents BIGINT NOT NULL DEFAULT 0,total_cents BIGINT NOT NULL DEFAULT 0,
            FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id),FOREIGN KEY(checkout_id) REFERENCES shop_cart_checkouts(id),
            FOREIGN KEY(order_id) REFERENCES commerce_orders(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_refunds(
            id VARCHAR(128) PRIMARY KEY,checkout_id CHAR(32) NOT NULL,order_id CHAR(32) NULL,
            amount_cents BIGINT NOT NULL,status VARCHAR(24) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(checkout_id) REFERENCES shop_cart_checkouts(id),FOREIGN KEY(order_id) REFERENCES commerce_orders(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_refund_allocations(
            refund_id VARCHAR(128) NOT NULL,order_id CHAR(32) NOT NULL,merchandise_cents BIGINT NOT NULL,shipping_tax_cents BIGINT NOT NULL,
            allocated_by $uid NULL,created_at VARCHAR(32) NOT NULL,PRIMARY KEY(refund_id,order_id),
            FOREIGN KEY(refund_id) REFERENCES shop_cart_refunds(id),FOREIGN KEY(order_id) REFERENCES commerce_orders(id),FOREIGN KEY(allocated_by) REFERENCES users(id))$suffix");
        if($mysql)$db->beginTransaction();
        $q=$db->query("SELECT provider_payment_id,id FROM commerce_orders WHERE provider='stripe' AND provider_payment_id IS NOT NULL");
        foreach($q->fetchAll() as $row){$check=$db->prepare('SELECT 1 FROM shop_payment_claims WHERE payment_intent=?');$check->execute([$row['provider_payment_id']]);if(!$check->fetchColumn())$db->prepare("INSERT INTO shop_payment_claims(payment_intent,kind,source_id) VALUES(?,'single',?)")->execute([$row['provider_payment_id'],$row['id']]);}
        $db->exec('UPDATE studio_schema SET version=62 WHERE id=1');$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}

function az_cart_open_checkout(string $cartId): ?array
{
    if(az_schema_version(az_db())<62)return null;
    $q=az_db()->prepare("SELECT * FROM shop_cart_checkouts WHERE cart_id=? AND state IN ('creating','open') ORDER BY created_at DESC,id DESC LIMIT 1");$q->execute([$cartId]);return $q->fetch()?:null;
}
function az_cart_checkout_row(string $id,?int $buyer=null): array
{
    if(!az_valid_id($id))throw new AzHttpError(404,'Checkout not found.','not_found');
    $q=az_db()->prepare('SELECT * FROM shop_cart_checkouts WHERE id=?'.($buyer!==null?' AND buyer_id=?':''));$q->execute($buyer!==null?[$id,$buyer]:[$id]);$r=$q->fetch();if(!$r)throw new AzHttpError(404,'Checkout not found.','not_found');return $r;
}
function az_cart_checkout_items(string $id): array
{
    $q=az_db()->prepare('SELECT a.*,i.checkout_id,i.cart_line_id,i.line_revision,i.variant_id,i.title,i.sku,i.order_id,i.tax_cents,i.discount_cents,i.total_cents FROM shop_cart_checkout_items i JOIN commerce_checkout_attempts a ON a.id=i.attempt_id WHERE i.checkout_id=? ORDER BY i.attempt_id');$q->execute([$id]);return $q->fetchAll();
}
function az_cart_prepare(array $cart,bool $withCoupon=true): array
{
    $q=az_db()->prepare('SELECT * FROM shop_cart_lines WHERE cart_id=? ORDER BY id LIMIT 51');$q->execute([$cart['id']]);$lines=$q->fetchAll();
    if(!$lines)throw new AzHttpError(400,'Add an item to your cart first.','empty_cart');
    if(count($lines)>50)throw new AzHttpError(400,'Review your merged cart and reduce it to 50 different items before checking out.','cart_limit');
    $items=[];$total=0;$fingerprint=[];
    foreach($lines as $line){
        $p=az_cart_line_product($line);$qty=(int)$line['quantity'];$stock=az_fulfillment_row($line['product_id']);$product=az_commerce_row($line['product_id']);
        if($qty<1||$qty>99)throw new AzHttpError(409,'Review the quantity of '.$p['title'].'. Use up to 99.','quantity_changed');
        if(!$p['fulfillment']['inStock']||($p['fulfillment']['available']!==null&&$qty>$p['fulfillment']['available']))throw new AzHttpError(409,'Review stock for '.$p['title'].'.','insufficient_stock');
        if($stock['shipping_enabled']&&$stock['shipping_rate']==='carrier'&&$qty>10)throw new AzHttpError(409,'Use up to 10 of each item requiring live carrier rates.','quantity_limit');
        $amount=$p['priceCents']*$qty;$total+=$amount;
        $fingerprint[]=[$line['id'],$line['revision'],$qty,$p['priceCents'],$product['revision'],$stock['revision'],$line['variant_key'],$p['variantRevision']??0,$p['sale']??null];
        $items[]=['line'=>$line,'public'=>$p,'product'=>$product,'stock'=>$stock,'amount'=>$amount];
    }
    if($total>95000000)throw new AzHttpError(400,'This cart exceeds the payment limit.','amount_limit');
    $coupon=$withCoupon?az_coupon_quote(az_cart_coupon_code($cart['id']),$total,$cart['user_id']!==null?(int)$cart['user_id']:null,az_stripe_config()['mode']):['code'=>'','discountCents'=>0,'revision'=>0];
    az_sale_assert_coupon($coupon['code'],array_column($items,'public'));
    return ['items'=>$items,'subtotal'=>$total,'coupon'=>$coupon,'discountCents'=>$coupon['discountCents'],'fingerprint'=>hash('sha256',json_encode([(int)$cart['revision'],$fingerprint,[$coupon['code'],$coupon['revision'],$coupon['discountCents']]],JSON_THROW_ON_ERROR))];
}

function az_cart_checkout_start(array $body): array
{
    $buyer=az_shop_buyer();$cfg=az_stripe_assert_ready();$token=az_text($body['clientToken']??$body['requestToken']??'',32,'Checkout token');
    az_account_throttle('stripe-cart-checkout',18,900);
    if(!az_valid_id($token))throw new AzHttpError(400,'Refresh the cart before checking out.','invalid_token');
    $lock=az_community_lock();
    try{$checkout=az_creator_club_write(az_db(),function()use($buyer,$body,$token,$cfg):array{
        $cart=az_cart_current();if(!$cart)throw new AzHttpError(400,'Your cart is empty.','empty_cart');
        $key=hash('sha256',$buyer['id'].'|'.$cart['id'].'|'.$token);
        $q=az_db()->prepare('SELECT * FROM shop_cart_checkouts WHERE request_key=?');$q->execute([$key]);$old=$q->fetch();
        if($old){if($old['fingerprint']!==($body['fingerprint']??'')||(int)$old['cart_revision']!==(int)($body['revision']??0))throw new AzHttpError(409,'Checkout token belongs to a different cart revision.','request_conflict');return $old;}
        if($open=az_cart_open_checkout($cart['id']))throw new AzHttpError(409,'Continue or cancel your existing checkout first.','checkout_open');
        $prepared=az_cart_prepare($cart);
        if((int)($body['revision']??0)!==(int)$cart['revision']||!is_string($body['fingerprint']??null)||!hash_equals($prepared['fingerprint'],$body['fingerprint']))throw new AzHttpError(409,'Prices, inventory or your cart changed. Review the cart before paying.','cart_changed');
        $id=az_id();$now=az_now();$expires=time()+1800;$shipping=0;$providerLines=[];$shippingAddressHash=null;
        // The parent, every item snapshot and every stock hold commit together.
        az_db()->prepare("INSERT INTO shop_cart_checkouts(id,cart_id,buyer_id,request_key,client_token,cart_revision,fingerprint,mode,amount_cents,shipping_cents,payload_json,expires_epoch,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,0,'{}',?,?,?)")
            ->execute([$id,$cart['id'],$buyer['id'],$key,$token,$cart['revision'],$prepared['fingerprint'],$cfg['mode'],$prepared['subtotal'],$expires,$now,$now]);
        if(az_schema_version(az_db())>=65)az_db()->prepare('UPDATE shop_cart_checkouts SET provider_requested=0 WHERE id=?')->execute([$id]);
        foreach($prepared['items'] as $item){
            $line=$item['line'];$p=$item['public'];$stock=$item['stock'];$attempt=az_id();$ship=(int)$stock['shipping_enabled']===1;
            $fee=$ship&&$stock['shipping_rate']!=='carrier'?az_fulfillment_shipping_fee($p['id'],$item['amount']):0;
            $campaignTerms=az_card_campaign_checkout_terms(az_db(),$item['product'],(int)$p['priceCents'],(int)$line['quantity'],$buyer,$cfg['mode'],'shop',null,$line['variant_key']);
            if($fresh=$campaignTerms['freshPrice']??null){$p['sale']=$fresh['sale'];$p['regularPriceCents']=$fresh['regularCents'];az_sale_assert_coupon($prepared['coupon']['code'],[$p]);}
            az_db()->prepare("INSERT INTO commerce_checkout_attempts(id,attempt_key,product_id,channel,quantity,unit_cents,amount_cents,commission_bps,currency,mode,shipping_fee_cents,fulfillment_method,buyer_id,created_at,updated_at) VALUES(?,?,?,'shop',?,?,?,?,'USD',?,?,?,?,?,?)")
                ->execute([$attempt,hash('sha256','cart|'.$id.'|'.$line['id']),$p['id'],$line['quantity'],$p['priceCents'],$item['amount'],$campaignTerms['commissionBps']??0,$cfg['mode'],$fee,$ship?'shipping':'none',$buyer['id'],$now,$now]);
            az_card_campaign_pin_attempt(az_db(),$attempt,$campaignTerms);
            az_print_pin_checkout(az_db(),$attempt,$p['id'],(int)$item['product']['revision']);
            az_sale_snapshot($attempt,$p);
            if($ship&&$stock['shipping_rate']==='carrier'){
                $selection=$body['quotes'][$line['id']]??null;if(!is_array($selection))throw new AzHttpError(409,'Choose a current shipping rate for '.$p['title'].'.','shipping_required');
                $quoteProduct=$item['product'];$quoteProduct['price_cents']=$p['priceCents'];
                $selected=az_customer_ship_select(az_db(),$attempt,$quoteProduct,$stock,(int)$line['quantity'],['shippingQuoteId'=>$selection['quoteId']??'','shippingRateId'=>$selection['rateId']??'','variantId'=>$line['variant_key']],$cfg['mode']);$fee=(int)$selected['rateCents'];
                $record=az_customer_ship_selection($attempt);
                if($shippingAddressHash!==null&&!hash_equals($shippingAddressHash,$record['address_hash']))throw new AzHttpError(409,'All cart shipping rates must use the same destination.','address_changed');
                $shippingAddressHash=$record['address_hash'];az_db()->prepare('UPDATE commerce_checkout_attempts SET shipping_fee_cents=? WHERE id=?')->execute([$fee,$attempt]);
            }
            $shipping+=$fee;
            az_db()->prepare('INSERT INTO shop_cart_checkout_items(attempt_id,checkout_id,cart_line_id,line_revision,variant_id,title,sku) VALUES(?,?,?,?,?,?,?)')->execute([$attempt,$id,$line['id'],$line['revision'],$line['variant_key']?:null,$p['title'],$p['variantSku']??$stock['sku']]);
            if($line['variant_key']!==''&&function_exists('az_variant_reserve'))az_variant_reserve($line['variant_key'],(int)$line['quantity'],$attempt);
            else az_inventory_reserve(az_db(),$p['id'],(int)$line['quantity'],hash('sha256','stripe|'.$attempt),'stripe',null,$attempt);
            $providerLines[]=['price_data'=>['currency'=>'usd','unit_amount'=>$p['priceCents'],'product_data'=>['name'=>mb_safe_trim($p['title'],160),'metadata'=>['azh_cart_item'=>$attempt]]],'quantity'=>(int)$line['quantity']];
        }
        if($shipping>1000000)throw new AzHttpError(400,'Cart shipping exceeds the supported limit.','shipping_limit');
        $payload=['mode'=>'payment','payment_method_types'=>['card'],'line_items'=>$providerLines,'client_reference_id'=>$id,
            'metadata'=>['azh_cart_checkout_id'=>$id],'payment_intent_data'=>['metadata'=>['azh_cart_checkout_id'=>$id]],
            'success_url'=>$cfg['base'].'/shop-cart-order.php?id='.$id,'cancel_url'=>$cfg['base'].'/cart.php?cancelled=1','expires_at'=>$expires];
        if(array_filter($prepared['items'],static fn(array $item):bool=>(bool)$item['stock']['shipping_enabled'])){
            $payload['shipping_address_collection']=['allowed_countries'=>['US']];
            $payload['shipping_options']=[['shipping_rate_data'=>['type'=>'fixed_amount','display_name'=>'Shipping for your items','fixed_amount'=>['amount'=>$shipping,'currency'=>'usd']]]];
        }
        if($cfg['automaticTax'])$payload['automatic_tax']=['enabled'=>'true'];
        $payload=az_coupon_payload($payload,az_coupon_reserve('cart',$id,$prepared['coupon']['code'],$prepared['subtotal'],(int)$buyer['id'],$cfg['mode'],$expires));
        az_db()->prepare('UPDATE shop_cart_checkouts SET shipping_cents=?,payload_json=? WHERE id=?')->execute([$shipping,json_encode($payload,JSON_THROW_ON_ERROR),$id]);
        return az_cart_checkout_row($id,(int)$buyer['id']);
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
    if($checkout['mode']!==$cfg['mode'])throw new AzHttpError(409,'Checkout uses a different Stripe mode.','mode_changed');
    if($checkout['state']==='open')return ['checkoutUrl'=>$checkout['redirect_url'],'id'=>$checkout['id']];
    if($checkout['state']!=='creating')throw new AzHttpError(409,'This checkout already finished.','checkout_finished');
    if(time()>strtotime($checkout['created_at'])+23*3600)throw new AzHttpError(409,'This older checkout needs provider reconciliation before it can be retried.','checkout_needs_review');
    $operation=az_provider_operation_lock('cart-checkout',$checkout['id']);try{
    $checkout=az_cart_checkout_row($checkout['id'],(int)$buyer['id']);
    if($checkout['state']==='open')return ['checkoutUrl'=>$checkout['redirect_url'],'id'=>$checkout['id']];
    if($checkout['state']!=='creating')throw new AzHttpError(409,'This checkout already finished.','checkout_finished');
    az_coupon_provider_ready('cart',$checkout['id'],$cfg);
    if(az_schema_version(az_db())>=65)az_db()->prepare('UPDATE shop_cart_checkouts SET provider_requested=1 WHERE id=?')->execute([$checkout['id']]);
    $remote=az_stripe_create_remote(json_decode($checkout['payload_json'],true,64,JSON_THROW_ON_ERROR),$checkout['id'],$cfg['key']);
    $sid=$remote['id']??'';$url=$remote['url']??'';
    if(!is_string($sid)||!preg_match('/\Acs_(?:test_)?[A-Za-z0-9_]{8,}\z/D',$sid)||!is_string($url)||strlen($url)>4000||!preg_match('~\Ahttps://checkout\.stripe\.com/[^\s]*\z~D',$url))throw new AzHttpError(502,'Unexpected Stripe checkout response. Retry the same request.','provider_unavailable');
    $lock=az_community_lock();try{
        az_creator_club_write(az_db(),function()use($checkout,$sid,$url):array{
            $fresh=az_cart_checkout_row($checkout['id']);
            if(!in_array($fresh['state'],['creating','open'],true)||($fresh['session_id']!==null&&$fresh['session_id']!==$sid))throw new AzHttpError(409,'Checkout changed. Review its current status.','checkout_changed');
            az_db()->prepare("UPDATE shop_cart_checkouts SET session_id=?,redirect_url=?,state='open',updated_at=? WHERE id=?")->execute([$sid,$url,az_now(),$checkout['id']]);
            az_db()->prepare("UPDATE commerce_checkout_attempts SET state='open',updated_at=? WHERE id IN(SELECT attempt_id FROM shop_cart_checkout_items WHERE checkout_id=?) AND state='creating'")->execute([az_now(),$checkout['id']]);return [];
        });
    }finally{flock($lock,LOCK_UN);fclose($lock);}
    return ['checkoutUrl'=>$url,'id'=>$checkout['id']];
    }finally{flock($operation,LOCK_UN);fclose($operation);}
}

function az_cart_payment_claim(PDO $db,string $pi,string $kind,string $source): void
{
    $q=$db->prepare('SELECT * FROM shop_payment_claims WHERE payment_intent=?');$q->execute([$pi]);$old=$q->fetch();
    if($old){if($old['kind']!==$kind||$old['source_id']!==$source)throw new AzHttpError(409,'Payment is already linked to another purchase.','payment_reused');return;}
    $db->prepare('INSERT INTO shop_payment_claims(payment_intent,kind,source_id) VALUES(?,?,?)')->execute([$pi,$kind,$source]);
}

function az_cart_session_row(array $session,bool $bindSignedSession=false): array
{
    $id=$session['metadata']['azh_cart_checkout_id']??'';$row=az_cart_checkout_row(is_string($id)?$id:'');
    $details=$session['total_details']??[];
    $sid=$session['id']??'';
    if(!is_string($sid)||!preg_match('/\Acs_[A-Za-z0-9_]{8,}\z/D',$sid)||($row['session_id']!==null&&$sid!==$row['session_id'])||($row['session_id']===null&&(!$bindSignedSession||$row['state']!=='creating'))||($session['client_reference_id']??'')!==$row['id']||($session['mode']??'')!=='payment'
        ||($session['amount_subtotal']??null)!==(int)$row['amount_cents']||($details['amount_shipping']??null)!==(int)$row['shipping_cents']
        ||!is_int($details['amount_tax']??null)||!is_int($details['amount_discount']??null)||!is_int($session['amount_total']??null)
        ||$details['amount_tax']<0||$details['amount_discount']<0||$session['amount_total']!==(int)$row['amount_cents']+(int)$row['shipping_cents']+$details['amount_tax']-$details['amount_discount']
        ||($session['currency']??'')!=='usd'||($session['livemode']??null)!==($row['mode']==='live'))throw new AzHttpError(409,'Stripe cart totals or identity did not match.','checkout_mismatch');
    az_coupon_verify_session('cart',$row['id'],$session);
    // A signed provider event can recover an uncertain creation even after the
    // idempotency retry window. Never release a hold based on a browser return.
    if($row['session_id']===null){az_db()->prepare('UPDATE shop_cart_checkouts SET session_id=?,updated_at=? WHERE id=? AND session_id IS NULL')->execute([$sid,az_now(),$row['id']]);$row['session_id']=$sid;}
    return $row;
}

/** Deterministic integer allocation, used only for a known shared shipping tax. */
function az_cart_allocate(int $amount,array $weights): array
{
    $sum=array_sum($weights);if(!$sum){if($amount)throw new AzHttpError(409,'Shipping tax could not be allocated.','tax_mismatch');return array_fill_keys(array_keys($weights),0);}
    $out=[];$left=$amount;foreach($weights as $id=>$weight){$out[$id]=intdiv($amount*$weight,$sum);$left-=$out[$id];}
    $keys=array_keys($weights);usort($keys,static fn($a,$b):int=>(($amount*$weights[$b])%$sum)<=>(($amount*$weights[$a])%$sum)?:strcmp((string)$a,(string)$b));
    foreach($keys as $key)if($left>0&&$weights[$key]>0){$out[$key]++;$left--;}
    return $out;
}

function az_cart_apply_payment(PDO $db,array $session): void
{
    $parent=az_cart_session_row($session,true);if(($session['payment_status']??'')!=='paid')return;
    $pi=$session['payment_intent']??'';if(!is_string($pi)||!preg_match('/\Api_[A-Za-z0-9_]{6,}\z/D',$pi))throw new AzHttpError(409,'Stripe payment identity missing.','payment_missing');
    if($parent['payment_intent']!==null){if($parent['payment_intent']!==$pi)throw new AzHttpError(409,'Payment identity changed.','payment_reused');return;}
    if(!in_array($parent['state'],['creating','open'],true))throw new AzHttpError(409,'Payment arrived after this checkout closed. Review the provider record.','checkout_closed');
    az_cart_payment_claim($db,$pi,'cart',$parent['id']);$items=az_cart_checkout_items($parent['id']);$known=array_column($items,null,'id');
    $remote=az_provider_stripe_request('GET','/checkout/sessions/'.$parent['session_id'].'/line_items',['limit'=>100,'expand'=>['data.price.product']],az_stripe_config());
    if(($remote['object']??'')!=='list'||!is_array($remote['data']??null)||!empty($remote['has_more'])||count($remote['data'])!==count($items))throw new AzHttpError(409,'Provider line items are incomplete. Retry this event.','items_mismatch');
    $verified=[];$tax=0;$discount=0;
    foreach($remote['data'] as $line){
        $key=$line['price']['product']['metadata']['azh_cart_item']??'';$item=is_string($key)?($known[$key]??null):null;
        if(!$item||isset($verified[$key])||!is_string($line['id']??null)||!preg_match('/\Ali_[A-Za-z0-9_]{4,}\z/D',$line['id'])
            ||($line['quantity']??null)!==(int)$item['quantity']||($line['price']['unit_amount']??null)!==(int)$item['unit_cents']
            ||($line['currency']??'')!=='usd'||($line['amount_subtotal']??null)!==(int)$item['amount_cents']
            ||!is_int($line['amount_tax']??null)||!is_int($line['amount_discount']??null)||$line['amount_tax']<0||$line['amount_discount']<0||$line['amount_discount']>(int)$item['amount_cents']
            ||($line['amount_total']??null)!==(int)$item['amount_cents']+$line['amount_tax']-$line['amount_discount'])throw new AzHttpError(409,'Provider item identity or amount did not match.','items_mismatch');
        $verified[$key]=$line;$tax+=$line['amount_tax'];$discount+=$line['amount_discount'];
    }
    $shippingTax=$session['total_details']['amount_tax']-$tax;
    if($shippingTax<0||$discount!==$session['total_details']['amount_discount']||$shippingTax!==(int)($session['shipping_cost']['amount_tax']??0))throw new AzHttpError(409,'Provider item tax did not match the payment.','tax_mismatch');
    $allocated=az_cart_allocate($shippingTax,array_map(static fn($r)=>(int)$r['shipping_fee_cents'],$known));
    foreach($items as $item){
        $line=$verified[$item['id']];$orderId=az_id();$merch=(int)$item['amount_cents']-$line['amount_discount'];$itemTax=$line['amount_tax']+$allocated[$item['id']];$gross=$merch+$itemTax+(int)$item['shipping_fee_cents'];
        $product=az_commerce_row($item['product_id']);
        $db->prepare("INSERT INTO commerce_orders(id,external_reference,product_id,promotion_id,quantity,amount_cents,currency,commission_bps,commission_cents,state,evidence_reference,recorded_by,created_at,paid_at,updated_at,provider,refunded_cents,provider_payment_id,provider_total_cents,provider_tax_cents,buyer_id)
            VALUES(?,?,?,NULL,?,?,'USD',?,?,'paid',?,?,?,?,?,'stripe',0,?,?,?,?)")
            ->execute([$orderId,'stripe:'.$item['id'],$item['product_id'],$item['quantity'],$merch,(int)$item['commission_bps'],intdiv($merch*(int)$item['commission_bps'],10000),$pi,$product['owner_id'],az_now(),az_now(),az_now(),$pi,$gross,$itemTax,$parent['buyer_id']]);
        az_card_campaign_pin_paid($db,$orderId,$item);
        az_print_pin_paid_order($db,$orderId,$item['id']);
        $db->prepare('UPDATE shop_cart_checkout_items SET order_id=?,stripe_line_id=?,tax_cents=?,discount_cents=?,total_cents=? WHERE attempt_id=?')->execute([$orderId,$line['id'],$itemTax,$line['amount_discount'],$gross,$item['id']]);
        if($item['variant_id']&&function_exists('az_variant_resolve'))az_variant_resolve($item['id'],'consumed');else az_inventory_resolve($db,hash('sha256','stripe|'.$item['id']),'consumed');
        az_fulfillment_create_shipment($db,$orderId,$item,$session,$item['title']);az_customer_ship_inspect_address($db,$orderId,$item,$session,$item['title'],(int)$product['owner_id']);
        $db->prepare("UPDATE commerce_checkout_attempts SET state='paid',updated_at=? WHERE id=?")->execute([az_now(),$item['id']]);
        $db->prepare('DELETE FROM shop_cart_lines WHERE id=? AND cart_id=? AND revision=? AND quantity=?')->execute([$item['cart_line_id'],$parent['cart_id'],$item['line_revision'],$item['quantity']]);
    }
    $db->prepare("UPDATE shop_cart_checkouts SET state='paid',payment_intent=?,tax_cents=?,total_cents=?,updated_at=? WHERE id=?")->execute([$pi,$session['total_details']['amount_tax'],$session['amount_total'],az_now(),$parent['id']]);
    az_coupon_resolve('cart',$parent['id'],'redeemed');
    $db->prepare('UPDATE shop_carts SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$parent['cart_id']]);
    az_commerce_queue_admins('cart-paid:'.$parent['id'],(int)$product['owner_id'],'stripe_paid','Verified cart payment',count($items).' product orders are ready for fulfillment.',true);
    az_shop_notify_cart($parent['id'],'paid','confirmed','Payment confirmed','Your payment of $'.number_format($session['amount_total']/100,2).' USD is confirmed for '.count($items).' products. Each item has its own fulfillment status.');
}

function az_cart_close_checkout(PDO $db,array $parent,string $state): void
{
    if(!in_array($state,['expired','failed'],true))throw new InvalidArgumentException('Checkout state invalid.');
    if(in_array($parent['state'],['expired','failed'],true))return;
    if(!in_array($parent['state'],['creating','open'],true))throw new AzHttpError(409,'A paid checkout cannot release stock.','checkout_paid');
    foreach(az_cart_checkout_items($parent['id']) as $item){
        if($item['variant_id']&&function_exists('az_variant_resolve'))az_variant_resolve($item['id'],'released');else az_inventory_resolve($db,hash('sha256','stripe|'.$item['id']),'released');
        $db->prepare('UPDATE commerce_checkout_attempts SET state=?,updated_at=? WHERE id=?')->execute([$state,az_now(),$item['id']]);
    }
    $db->prepare('UPDATE shop_cart_checkouts SET state=?,redirect_url=NULL,updated_at=? WHERE id=?')->execute([$state,az_now(),$parent['id']]);
    az_coupon_resolve('cart',$parent['id'],'released');
}

function az_cart_checkout_cancel(string $id): void
{
    $buyer=az_shop_buyer();az_cart_checkout_row($id,(int)$buyer['id']);$operation=az_provider_operation_lock('cart-checkout',$id);try{
    $parent=az_cart_checkout_row($id,(int)$buyer['id']);$cfg=az_stripe_config();
    if($parent['mode']!==$cfg['mode'])throw new AzHttpError(409,'Restore the matching Stripe mode to reconcile this checkout.','mode_changed');
    if(!in_array($parent['state'],['creating','open'],true))return;
    if(!$parent['session_id']&&isset($parent['provider_requested'])&&(int)$parent['provider_requested']===0){
        $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($id):array{az_cart_close_checkout(az_db(),az_cart_checkout_row($id),'expired');return [];});}finally{flock($lock,LOCK_UN);fclose($lock);}return;
    }
    if(!$parent['session_id'])throw new AzHttpError(409,'Retry the original checkout to recover its provider session before cancelling.','checkout_needs_review');
    // GET first makes a retry after an uncertain expire request safe.
    $remote=az_provider_stripe_request('GET','/checkout/sessions/'.$parent['session_id'],[],$cfg);
    if(($remote['id']??'')!==$parent['session_id']||($remote['metadata']['azh_cart_checkout_id']??'')!==$id||($remote['livemode']??null)!==($parent['mode']==='live'))throw new AzHttpError(409,'Checkout reconciliation did not match.','checkout_mismatch');
    if(($remote['status']??'')==='open')$remote=az_provider_stripe_request('POST','/checkout/sessions/'.$parent['session_id'].'/expire',[],$cfg,'azh-cart-expire-'.$id);
    if(($remote['id']??'')!==$parent['session_id']||($remote['status']??'')!=='expired'||($remote['metadata']['azh_cart_checkout_id']??'')!==$id||($remote['livemode']??null)!==($parent['mode']==='live'))throw new AzHttpError(409,'Stripe has not confirmed cancellation. Your stock hold remains protected.','checkout_not_expired');
    $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($id):array{az_cart_close_checkout(az_db(),az_cart_checkout_row($id),'expired');return [];});}finally{flock($lock,LOCK_UN);fclose($lock);}
    }finally{flock($operation,LOCK_UN);fclose($operation);}
}
